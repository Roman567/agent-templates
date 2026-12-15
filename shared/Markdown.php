<?php

declare(strict_types=1);

namespace Shared;

/**
 * Небольшой безопасный Markdown → HTML рендерер без внешних зависимостей.
 * Сырой HTML из исходника экранируется; поддерживаются заголовки, списки,
 * таблицы, цитаты, блоки кода, ссылки, **жирный**, *курсив*, `код`.
 */
final class Markdown
{
    public static function toHtml(string $markdown): string
    {
        $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
        $markdown = preg_replace('/^\xEF\xBB\xBF/', '', $markdown) ?? $markdown;
        $lines = explode("\n", $markdown);
        $count = count($lines);
        $html = [];
        $i = 0;

        while ($i < $count) {
            $line = $lines[$i];
            if (trim($line) === '') {
                $i++;
                continue;
            }

            // Блок кода ```
            if (preg_match('/^\s*```\s*([A-Za-z0-9_+\-]*)\s*$/', $line, $m)) {
                $lang = $m[1];
                $code = [];
                $i++;
                while ($i < $count && !preg_match('/^\s*```\s*$/', $lines[$i])) {
                    $code[] = $lines[$i];
                    $i++;
                }
                if ($i < $count) {
                    $i++;
                }
                $class = $lang !== '' ? ' class="language-' . e($lang) . '"' : '';
                $html[] = '<pre><code' . $class . '>' . e(implode("\n", $code)) . "</code></pre>";
                continue;
            }

            // Заголовок
            if (preg_match('/^(#{1,6})\s+(.+?)\s*#*\s*$/u', $line, $m)) {
                $level = strlen($m[1]);
                $html[] = '<h' . $level . '>' . self::inline($m[2]) . '</h' . $level . '>';
                $i++;
                continue;
            }

            // Горизонтальная линия
            if (preg_match('/^\s*([-*_])(?:\s*\1){2,}\s*$/', $line)) {
                $html[] = '<hr>';
                $i++;
                continue;
            }

            // Цитата
            if (preg_match('/^\s*>\s?(.*)$/u', $line)) {
                $quote = [];
                while ($i < $count && preg_match('/^\s*>\s?(.*)$/u', $lines[$i], $qm)) {
                    $quote[] = $qm[1];
                    $i++;
                }
                $html[] = '<blockquote>' . self::toHtml(implode("\n", $quote)) . '</blockquote>';
                continue;
            }

            // Таблица
            if (str_contains($line, '|') && isset($lines[$i + 1]) && self::isTableSeparator($lines[$i + 1])) {
                $header = self::splitTableRow($line);
                $aligns = [];
                foreach (self::splitTableRow($lines[$i + 1]) as $sep) {
                    $sep = trim($sep);
                    $left = str_starts_with($sep, ':');
                    $right = str_ends_with($sep, ':');
                    $aligns[] = $left && $right ? 'center' : ($right ? 'right' : ($left ? 'left' : ''));
                }
                $i += 2;
                $rows = [];
                while ($i < $count && trim($lines[$i]) !== '' && str_contains($lines[$i], '|')) {
                    $rows[] = self::splitTableRow($lines[$i]);
                    $i++;
                }
                $th = '';
                foreach ($header as $index => $cell) {
                    $class = ($aligns[$index] ?? '') !== '' ? ' class="text-' . $aligns[$index] . '"' : '';
                    $th .= '<th' . $class . '>' . self::inline($cell) . '</th>';
                }
                $tbody = '';
                foreach ($rows as $row) {
                    $tr = '';
                    for ($c = 0; $c < count($header); $c++) {
                        $class = ($aligns[$c] ?? '') !== '' ? ' class="text-' . $aligns[$c] . '"' : '';
                        $tr .= '<td' . $class . '>' . self::inline($row[$c] ?? '') . '</td>';
                    }
                    $tbody .= '<tr>' . $tr . '</tr>';
                }
                $html[] = '<div class="table-wrap"><table><thead><tr>' . $th . '</tr></thead><tbody>' . $tbody . '</tbody></table></div>';
                continue;
            }

            // Списки
            if (preg_match('/^\s*(?:([-*+])|(\d+)[.)])\s+/u', $line, $lm)) {
                $ordered = isset($lm[2]) && $lm[2] !== '';
                $items = [];
                while ($i < $count && preg_match('/^\s*(?:([-*+])|(\d+)[.)])\s+(.*)$/u', $lines[$i], $im)) {
                    $itemOrdered = isset($im[2]) && $im[2] !== '';
                    if ($itemOrdered !== $ordered) {
                        break;
                    }
                    $text = $im[3] ?? '';
                    $i++;
                    // Продолжение пункта: строки с отступом или без маркера до пустой строки.
                    while ($i < $count && trim($lines[$i]) !== '' && !preg_match('/^\s*(?:[-*+]|\d+[.)])\s+/u', $lines[$i])) {
                        if (preg_match('/^(#{1,6})\s+/u', $lines[$i]) || preg_match('/^\s*```/', $lines[$i])) {
                            break;
                        }
                        $text .= ' ' . trim($lines[$i]);
                        $i++;
                    }
                    $items[] = $text;
                }
                $tag = $ordered ? 'ol' : 'ul';
                $out = '<' . $tag . '>';
                foreach ($items as $item) {
                    $checkbox = '';
                    if (!$ordered && preg_match('/^\[([ xX])\]\s+(.*)$/u', $item, $cm)) {
                        $checked = strtolower($cm[1]) === 'x';
                        $checkbox = '<input type="checkbox" disabled' . ($checked ? ' checked' : '') . '> ';
                        $item = $cm[2];
                    }
                    $out .= '<li>' . $checkbox . self::inline($item) . '</li>';
                }
                $out .= '</' . $tag . '>';
                $html[] = $out;
                continue;
            }

            // Абзац
            $paragraph = [];
            while ($i < $count && trim($lines[$i]) !== '') {
                $current = $lines[$i];
                if ($paragraph !== [] && (
                    preg_match('/^(#{1,6})\s+/u', $current)
                    || preg_match('/^\s*```/', $current)
                    || preg_match('/^\s*>\s?/u', $current)
                    || preg_match('/^\s*(?:[-*+]|\d+[.)])\s+/u', $current)
                    || preg_match('/^\s*([-*_])(?:\s*\1){2,}\s*$/', $current)
                )) {
                    break;
                }
                $paragraph[] = trim($current);
                $i++;
            }
            if ($paragraph === []) {
                // Защита от зацикливания на нестандартной строке.
                $paragraph[] = trim($line);
                $i++;
            }
            $html[] = '<p>' . self::inline(implode("\n", $paragraph)) . '</p>';
        }

        return implode("\n", $html);
    }

    public static function inline(string $text): string
    {
        $text = str_replace("\x1A", '', $text);
        $text = e($text);

        $codeSpans = [];
        $text = preg_replace_callback('/`([^`\n]+)`/u', static function (array $m) use (&$codeSpans): string {
            $index = count($codeSpans);
            $codeSpans[] = '<code>' . $m[1] . '</code>';
            return "\x1A" . $index . "\x1A";
        }, $text) ?? $text;

        // Изображения (только http/https)
        $text = preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)\)/u', static function (array $m): string {
            $url = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (!preg_match('#^https?://#i', $url)) {
                return $m[1];
            }
            return '<img src="' . e($url) . '" alt="' . $m[1] . '" loading="lazy">';
        }, $text) ?? $text;

        // Ссылки [текст](url)
        $text = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)(?:\s+&quot;[^&]*&quot;)?\)/u', static function (array $m): string {
            $url = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $url = trim($url);
            $safe = preg_match('#^(https?://|mailto:|tel:)#i', $url) || str_starts_with($url, '#') || str_starts_with($url, '/');
            if (!$safe) {
                return $m[1];
            }
            $external = preg_match('#^https?://#i', $url) === 1;
            return '<a href="' . e($url) . '"' . ($external ? ' target="_blank" rel="noopener noreferrer"' : '') . '>' . $m[1] . '</a>';
        }, $text) ?? $text;

        // **жирный**
        $text = preg_replace('/\*\*(?!\s)(.+?)(?<!\s)\*\*/us', '<strong>$1</strong>', $text) ?? $text;
        $text = preg_replace('/(?<![\p{L}\p{N}_])__(?!\s)(.+?)(?<!\s)__(?![\p{L}\p{N}_])/us', '<strong>$1</strong>', $text) ?? $text;

        // *курсив*
        $text = preg_replace('/(?<!\*)\*(?!\s)([^*]+?)(?<!\s)\*(?!\*)/us', '<em>$1</em>', $text) ?? $text;
        $text = preg_replace('/(?<![\p{L}\p{N}_])_(?!\s)([^_]+?)(?<!\s)_(?![\p{L}\p{N}_])/us', '<em>$1</em>', $text) ?? $text;

        // ~~зачёркнутый~~
        $text = preg_replace('/~~(?!\s)(.+?)(?<!\s)~~/us', '<del>$1</del>', $text) ?? $text;

        // Переносы строк внутри абзаца/пункта списка.
        $text = str_replace("\n", "<br>\n", $text);

        foreach ($codeSpans as $index => $code) {
            $text = str_replace("\x1A" . $index . "\x1A", $code, $text);
        }
        return $text;
    }

    private static function isTableSeparator(string $line): bool
    {
        $line = trim($line);
        if (!str_contains($line, '-') || !str_contains($line, '|')) {
            return false;
        }
        $cells = self::splitTableRow($line);
        if ($cells === []) {
            return false;
        }
        foreach ($cells as $cell) {
            if (!preg_match('/^:?-{2,}:?$/', trim($cell))) {
                return false;
            }
        }
        return true;
    }

    /** @return list<string> */
    private static function splitTableRow(string $line): array
    {
        $line = trim($line);
        $line = preg_replace('/^\|/', '', $line) ?? $line;
        $line = preg_replace('/\|$/', '', $line) ?? $line;
        $parts = preg_split('/(?<!\\\\)\|/', $line) ?: [];
        return array_map(static fn(string $cell): string => trim(str_replace('\|', '|', $cell)), $parts);
    }
}

/** Короткий помощник экранирования для шаблонов. */
function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
