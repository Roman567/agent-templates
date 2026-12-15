<?php

declare(strict_types=1);

namespace RssDigest;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Shared\Http;
use Shared\Text;
use Shared\UrlFetcher;

/**
 * Загрузка и разбор RSS 2.0 / Atom / RDF (RSS 1.0) без внешних библиотек.
 */
final class RssFetcher
{
    private int $timeout;
    private string $userAgent;

    public function __construct(int $timeout = 20, string $userAgent = 'AgentTemplates RSS Digest/1.0 (+PHP)')
    {
        $this->timeout = max(5, $timeout);
        $this->userAgent = $userAgent;
    }

    /**
     * @return array{not_modified:bool, items:list<array{title:string, link:string, summary:string, published:?int, source:string, guid:string}>, etag:?string, last_modified:?string}
     */
    public function fetch(string $url, ?string $etag = null, ?string $lastModified = null): array
    {
        $headers = [
            'Accept' => 'application/rss+xml, application/atom+xml, application/xml, text/xml, */*;q=0.1',
        ];
        if ($etag !== null && $etag !== '') {
            $headers['If-None-Match'] = $etag;
        }
        if ($lastModified !== null && $lastModified !== '') {
            $headers['If-Modified-Since'] = $lastModified;
        }
        $response = Http::request('GET', $url, [
            'headers' => $headers,
            'timeout' => $this->timeout,
            'connect_timeout' => 10,
            'follow' => true,
            'max_redirects' => 4,
            'max_body' => 5 * 1024 * 1024,
            'user_agent' => $this->userAgent,
        ]);

        $newEtag = $response['headers']['etag'] ?? $etag;
        $newLastModified = $response['headers']['last-modified'] ?? $lastModified;
        if ($response['status'] === 304) {
            return [
                'not_modified' => true,
                'items' => [],
                'etag' => $newEtag,
                'last_modified' => $newLastModified,
            ];
        }
        if ($response['status'] < 200 || $response['status'] >= 300) {
            throw new \RuntimeException('HTTP ' . $response['status']);
        }

        $items = $this->parse($response['body'], $response['url'] !== '' ? $response['url'] : $url);
        return [
            'not_modified' => false,
            'items' => $items,
            'etag' => $newEtag,
            'last_modified' => $newLastModified,
        ];
    }

    /**
     * @return list<array{title:string, link:string, summary:string, published:?int, source:string, guid:string}>
     */
    public function parse(string $xml, string $feedUrl = ''): array
    {
        if (trim($xml) === '') {
            throw new \RuntimeException('Пустой ответ ленты');
        }
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $dom = new DOMDocument();
        $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded || $dom->documentElement === null) {
            throw new \RuntimeException('Лента не является корректным XML');
        }

        $root = strtolower((string)$dom->documentElement->localName);
        $xpath = new DOMXPath($dom);
        if ($root === 'feed') {
            $nodes = $xpath->query('//*[local-name()="entry"]');
            $isAtom = true;
        } else {
            $nodes = $xpath->query('//*[local-name()="item"]');
            $isAtom = false;
        }
        if ($nodes === false) {
            return [];
        }

        $items = [];
        foreach ($nodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $titleRaw = $this->firstText($xpath, $node, ['title']);
            $title = Text::truncate($this->cleanText($titleRaw), 400);

            $link = $isAtom ? $this->atomLink($xpath, $node) : trim($this->firstText($xpath, $node, ['link']));
            $guid = trim($this->firstText($xpath, $node, $isAtom ? ['id'] : ['guid']));
            if ($link === '' && preg_match('#^https?://#i', $guid)) {
                $link = $guid;
            }
            if ($link === '') {
                continue;
            }
            if ($feedUrl !== '' && !preg_match('#^https?://#i', $link)) {
                $link = UrlFetcher::resolveUrl($feedUrl, $link);
            }
            if (!preg_match('#^https?://#i', $link)) {
                continue;
            }

            $summaryRaw = $isAtom
                ? $this->firstText($xpath, $node, ['summary', 'content'])
                : $this->firstText($xpath, $node, ['description', 'encoded', 'content']);
            $summary = Text::truncate($this->cleanText($summaryRaw), 2500);

            $dateRaw = $isAtom
                ? $this->firstText($xpath, $node, ['published', 'updated'])
                : $this->firstText($xpath, $node, ['pubDate', 'published', 'updated', 'date']);
            $published = $this->parseDate($dateRaw);

            if ($title === '') {
                $title = Text::truncate($summary, 100) ?: 'Без заголовка';
            }
            $items[] = [
                'title' => $title,
                'link' => $link,
                'summary' => $summary,
                'published' => $published,
                'source' => '',
                'guid' => $guid,
            ];
        }
        return $items;
    }

    /**
     * @param list<string> $localNames
     */
    private function firstText(DOMXPath $xpath, DOMElement $context, array $localNames): string
    {
        foreach ($localNames as $localName) {
            $query = './*[local-name()="' . $localName . '"]';
            $nodes = $xpath->query($query, $context);
            if ($nodes === false || $nodes->length === 0) {
                continue;
            }
            $node = $nodes->item(0);
            if ($node !== null) {
                $text = trim((string)$node->textContent);
                if ($text !== '') {
                    return $text;
                }
            }
        }
        return '';
    }

    private function atomLink(DOMXPath $xpath, DOMElement $context): string
    {
        $nodes = $xpath->query('./*[local-name()="link"]', $context);
        if ($nodes === false || $nodes->length === 0) {
            return '';
        }
        $fallback = '';
        foreach ($nodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $href = trim($node->getAttribute('href'));
            $rel = strtolower(trim($node->getAttribute('rel')));
            if ($href === '') {
                $href = trim((string)$node->textContent);
            }
            if ($href === '') {
                continue;
            }
            if ($rel === '' || $rel === 'alternate') {
                return $href;
            }
            if ($fallback === '' && $rel !== 'self' && $rel !== 'enclosure') {
                $fallback = $href;
            }
        }
        return $fallback;
    }

    private function cleanText(string $raw): string
    {
        if ($raw === '') {
            return '';
        }
        // Описания в RSS часто содержат HTML (иногда дважды экранированный).
        $text = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = Text::stripHtml($text);
        return Text::normalizeSpace($text);
    }

    private function parseDate(string $raw): ?int
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        try {
            $date = new \DateTimeImmutable($raw);
            return $date->getTimestamp();
        } catch (\Throwable) {
            $ts = strtotime($raw);
            return $ts === false ? null : $ts;
        }
    }
}
