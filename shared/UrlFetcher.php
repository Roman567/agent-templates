<?php

declare(strict_types=1);

namespace Shared;

/**
 * Загрузка текста веб-страниц по URL с защитой от SSRF:
 *  - только http/https и порты 80/443;
 *  - DNS-имя резолвится до проверки, соединение пинится на публичный IP;
 *  - приватные, петлевые, link-local и зарезервированные диапазоны запрещены;
 *  - редиректы обрабатываются вручную с повторной проверкой.
 */
final class UrlFetcher
{
    /**
     * @return array{url:string, title:string, text:string, status:int}
     */
    public static function fetch(string $url, int $maxBytes = 2000000, int $timeout = 15): array
    {
        $current = trim($url);
        for ($hop = 0; $hop <= 3; $hop++) {
            $target = self::assertPublicUrl($current);
            try {
                $response = Http::request('GET', $target['url'], [
                    'headers' => [
                        'Accept' => 'text/html,application/xhtml+xml,text/plain;q=0.9,*/*;q=0.1',
                        'Accept-Language' => 'ru,en;q=0.7',
                    ],
                    'timeout' => $timeout,
                    'connect_timeout' => 8,
                    'max_body' => $maxBytes,
                    'follow' => false,
                    'resolve' => [$target['host'] . ':' . $target['port'] . ':' . $target['ip']],
                    'user_agent' => 'AgentTemplates/1.0 (+link reader)',
                ]);
            } catch (\RuntimeException $e) {
                throw new \RuntimeException('Не удалось загрузить страницу: ' . $e->getMessage(), 0, $e);
            }

            $status = $response['status'];
            if ($status >= 300 && $status < 400 && isset($response['headers']['location'])) {
                if ($hop === 3) {
                    throw new \RuntimeException('Слишком много перенаправлений');
                }
                $current = self::resolveUrl($current, $response['headers']['location']);
                continue;
            }
            if ($status < 200 || $status >= 300) {
                throw new \RuntimeException('Страница вернула HTTP ' . $status);
            }

            $contentType = strtolower((string)($response['headers']['content-type'] ?? ''));
            $mime = trim(explode(';', $contentType)[0]);
            if ($mime !== '' && !str_starts_with($mime, 'text/') && !in_array($mime, ['application/xhtml+xml', 'application/xml', 'application/json'], true)) {
                throw new \RuntimeException('Формат страницы не поддерживается: ' . $mime);
            }

            $body = $response['body'];
            $title = '';
            if (preg_match('#<title[^>]*>(.*?)</title>#is', $body, $m)) {
                $title = Text::truncate(Text::normalizeSpace(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 200);
            }
            if (str_starts_with($mime, 'text/plain')) {
                $text = Text::normalizeSpace(Text::toUtf8($body));
            } else {
                $text = Text::stripHtml($body);
            }
            if ($text === '') {
                throw new \RuntimeException('Страница не содержит читаемого текста');
            }
            return [
                'url' => $target['url'],
                'title' => $title,
                'text' => $text,
                'status' => $status,
            ];
        }
        throw new \RuntimeException('Не удалось загрузить страницу');
    }

    /**
     * Проверить URL и вернуть параметры для CURLOPT_RESOLVE.
     *
     * @return array{url:string, scheme:string, host:string, port:int, ip:string}
     */
    public static function assertPublicUrl(string $url): array
    {
        $url = trim($url);
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme'])) {
            throw new \RuntimeException('Некорректный URL');
        }
        $scheme = strtolower((string)$parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \RuntimeException('Разрешены только http/https-ссылки');
        }
        if (empty($parts['host'])) {
            throw new \RuntimeException('Некорректный URL');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new \RuntimeException('Ссылки с логином/паролем запрещены');
        }
        $host = strtolower(rtrim((string)$parts['host'], '.'));
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw new \RuntimeException('Локальные адреса запрещены');
        }
        $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);
        if (!in_array($port, [80, 443], true)) {
            throw new \RuntimeException('Разрешены только порты 80 и 443');
        }

        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $ips[] = $host;
        } else {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (!empty($record['ip'])) {
                        $ips[] = (string)$record['ip'];
                    }
                    if (!empty($record['ipv6'])) {
                        $ips[] = (string)$record['ipv6'];
                    }
                }
            }
            if ($ips === []) {
                $v4 = @gethostbynamel($host);
                if (is_array($v4)) {
                    $ips = array_merge($ips, $v4);
                }
            }
        }
        if ($ips === []) {
            throw new \RuntimeException('Не удалось определить IP-адрес сайта');
        }
        $publicIp = null;
        foreach (array_unique($ips) as $ip) {
            if (!self::isPublicIp($ip)) {
                throw new \RuntimeException('Ссылка ведёт на приватный или зарезервированный адрес');
            }
            // Предпочитаем IPv4 для CURLOPT_RESOLVE — проще и надёжнее на shared-хостинге.
            if ($publicIp === null || (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && filter_var($publicIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false)) {
                $publicIp = $ip;
            }
        }
        if ($publicIp === null) {
            throw new \RuntimeException('Нет доступного публичного адреса');
        }
        $displayHost = str_contains($host, ':') ? '[' . $host . ']' : $host;
        $normalized = $scheme . '://' . $displayHost . ((($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) ? '' : ':' . $port);
        if (isset($parts['path']) && $parts['path'] !== '') {
            $normalized .= $parts['path'];
        }
        if (isset($parts['query']) && $parts['query'] !== '') {
            $normalized .= '?' . $parts['query'];
        }

        return ['url' => $normalized, 'scheme' => $scheme, 'host' => $host, 'port' => $port, 'ip' => $publicIp];
    }

    public static function isPublicIp(string $ip): bool
    {
        $ip = trim($ip, '[]');
        // IPv4-mapped IPv6 (::ffff:127.0.0.1) — проверяем как IPv4.
        if (str_contains($ip, ':')) {
            $packed = @inet_pton($ip);
            if ($packed !== false && strlen($packed) === 16) {
                $prefix = substr($packed, 0, 12);
                if ($prefix === str_repeat("\x00", 10) . "\xFF\xFF") {
                    $v4 = inet_ntop(substr($packed, 12, 4));
                    if (is_string($v4)) {
                        return self::isPublicIp($v4);
                    }
                }
            }
            $lower = strtolower($ip);
            if ($lower === '::' || $lower === '::1') {
                return false;
            }
            // fc00::/7 (ULA), fe80::/10 (link-local), ff00::/8 (multicast), 2001:db8::/32 (doc), 64:ff9b::/96 (NAT64)
            $first = strtolower((string)strtok($lower, ':'));
            $firstVal = $first !== '' ? hexdec($first) : 0;
            if (($firstVal & 0xFE00) === 0xFC00 || ($firstVal & 0xFFC0) === 0xFE80 || ($firstVal & 0xFF00) === 0xFF00) {
                return false;
            }
            if (str_starts_with($lower, '2001:db8:') || $lower === '2001:db8::' || str_starts_with($lower, '64:ff9b:')) {
                return false;
            }
            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }
        $long = ip2long($ip);
        if ($long === false) {
            return false;
        }
        $long = (int)sprintf('%u', $long);
        $blocked = [
            ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8],
            ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24],
            ['192.168.0.0', 16], ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24],
            ['224.0.0.0', 4], ['240.0.0.0', 4],
        ];
        foreach ($blocked as [$network, $bits]) {
            $netLong = (int)sprintf('%u', ip2long($network));
            $mask = $bits === 0 ? 0 : ((0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF);
            if (($long & $mask) === ($netLong & $mask)) {
                return false;
            }
        }
        return true;
    }

    /** Разрешить относительную ссылку относительно базового URL. */
    public static function resolveUrl(string $base, string $relative): string
    {
        $relative = trim($relative);
        if ($relative === '') {
            return $base;
        }
        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $relative)) {
            return $relative;
        }
        $b = parse_url($base);
        if (!is_array($b) || empty($b['scheme']) || empty($b['host'])) {
            return $relative;
        }
        $scheme = $b['scheme'];
        $authority = $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
        $origin = $scheme . '://' . $authority;
        if (str_starts_with($relative, '//')) {
            return $scheme . ':' . $relative;
        }
        if (str_starts_with($relative, '/')) {
            return $origin . $relative;
        }
        $basePath = $b['path'] ?? '/';
        if (str_starts_with($relative, '?')) {
            return $origin . $basePath . $relative;
        }
        if (str_starts_with($relative, '#')) {
            $query = isset($b['query']) ? '?' . $b['query'] : '';
            return $origin . $basePath . $query . $relative;
        }
        $fragment = '';
        if (($hashPos = strpos($relative, '#')) !== false) {
            $fragment = substr($relative, $hashPos);
            $relative = substr($relative, 0, $hashPos);
        }
        $query = '';
        if (($qPos = strpos($relative, '?')) !== false) {
            $query = substr($relative, $qPos);
            $relative = substr($relative, 0, $qPos);
        }
        $dir = preg_replace('#/[^/]*$#', '/', $basePath) ?? '/';
        $path = $dir . $relative;
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '.') {
                $segments[] = $segment;
            }
        }
        $normalized = implode('/', $segments);
        if (!str_starts_with($normalized, '/')) {
            $normalized = '/' . $normalized;
        }
        return $origin . $normalized . $query . $fragment;
    }
}
