<?php

declare(strict_types=1);

namespace RolePipeline;

use Shared\Logger;
use Shared\Text;
use Shared\UrlFetcher;

/**
 * Сбор материалов для исследователя: приложенные файлы (уже извлечённые)
 * и текст страниц по ссылкам (с защитой от SSRF и лимитами).
 */
final class InputCollector
{
    /**
     * @param array<string, mixed> $job
     * @param array<string, mixed> $config
     * @return array{sources:string, notes:list<string>}
     */
    public static function collect(array $job, JobStore $store, array $config, Logger $logger): array
    {
        $limits = is_array($config['limits'] ?? null) ? $config['limits'] : [];
        $maxTotal = max(5000, (int)($limits['max_total_source_chars'] ?? 45000));
        $maxUrlChars = max(1000, (int)($limits['max_url_chars'] ?? 12000));
        $urlTimeout = max(5, (int)($limits['url_timeout'] ?? 12));
        $urlBudget = max(10, (int)($limits['url_budget_seconds'] ?? 45));
        $maxUrls = max(1, (int)($limits['max_urls'] ?? 8));

        $sections = [];
        $notes = [];

        foreach (($job['attachments'] ?? []) as $attachment) {
            if (!is_array($attachment)) {
                continue;
            }
            $name = (string)($attachment['name'] ?? 'файл');
            $text = $store->readFile($job, isset($attachment['file']) ? (string)$attachment['file'] : null);
            if ($text === null || trim($text) === '') {
                continue;
            }
            $sections[] = "## Файл: " . $name . "\n\n" . trim($text);
            $notes[] = 'Файл «' . $name . '»: ' . mb_strlen($text, 'UTF-8') . ' симв.';
        }

        $urls = is_array($job['urls'] ?? null) ? array_slice($job['urls'], 0, $maxUrls) : [];
        $startedAt = microtime(true);
        foreach ($urls as $url) {
            $url = trim((string)$url);
            if ($url === '') {
                continue;
            }
            if ((microtime(true) - $startedAt) > $urlBudget) {
                $notes[] = 'Ссылка ' . $url . ': пропущена — исчерпан лимит времени на загрузку ссылок.';
                continue;
            }
            try {
                $page = UrlFetcher::fetch($url, 1500000, $urlTimeout);
                $text = Text::truncate($page['text'], $maxUrlChars);
                $title = $page['title'] !== '' ? $page['title'] : 'Без заголовка';
                $sections[] = "## Ссылка: " . $page['url'] . "\nЗаголовок: " . $title . "\n\n" . $text;
                $notes[] = 'Ссылка ' . $page['url'] . ': загружено ' . mb_strlen($text, 'UTF-8') . ' симв.';
            } catch (\Throwable $e) {
                $message = Text::truncate($e->getMessage(), 220);
                $notes[] = 'Ссылка ' . $url . ': не загружена — ' . $message;
                $logger->warning('Не удалось загрузить ссылку для конвейера', ['url' => $url, 'error' => $e->getMessage()]);
            }
        }

        // Ограничиваем общий объём материалов.
        $kept = [];
        $used = 0;
        $truncated = false;
        foreach ($sections as $section) {
            $length = mb_strlen($section, 'UTF-8');
            $remaining = $maxTotal - $used;
            if ($remaining <= 200) {
                $truncated = true;
                break;
            }
            if ($length > $remaining) {
                $kept[] = Text::truncate($section, $remaining);
                $used += $remaining;
                $truncated = true;
                break;
            }
            $kept[] = $section;
            $used += $length;
        }
        if ($truncated) {
            $notes[] = 'Общий объём материалов ограничен ' . $maxTotal . ' символами.';
        }

        $sources = $kept !== []
            ? implode("\n\n---\n\n", $kept)
            : '_Дополнительных материалов (файлов и ссылок) нет — используй только бриф._';

        return ['sources' => $sources, 'notes' => $notes];
    }
}
