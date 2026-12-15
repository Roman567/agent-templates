<?php

declare(strict_types=1);

namespace Shared;

final class Text
{
    public static function truncate(string $text, int $maxChars, string $suffix = '…'): string
    {
        $text = trim($text);
        if ($maxChars <= 0) {
            return '';
        }
        if (mb_strlen($text, 'UTF-8') <= $maxChars) {
            return $text;
        }
        return rtrim(mb_substr($text, 0, max(0, $maxChars - mb_strlen($suffix, 'UTF-8')), 'UTF-8')) . $suffix;
    }

    /** Транслитерация в безопасное ASCII-имя файла. */
    public static function slug(string $text, string $fallback = 'file', int $maxLength = 60): string
    {
        $map = [
            'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e',
            'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm',
            'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
            'ф' => 'f', 'х' => 'h', 'ц' => 'ts', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch', 'ъ' => '',
            'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
            'А' => 'A', 'Б' => 'B', 'В' => 'V', 'Г' => 'G', 'Д' => 'D', 'Е' => 'E', 'Ё' => 'E',
            'Ж' => 'Zh', 'З' => 'Z', 'И' => 'I', 'Й' => 'Y', 'К' => 'K', 'Л' => 'L', 'М' => 'M',
            'Н' => 'N', 'О' => 'O', 'П' => 'P', 'Р' => 'R', 'С' => 'S', 'Т' => 'T', 'У' => 'U',
            'Ф' => 'F', 'Х' => 'H', 'Ц' => 'Ts', 'Ч' => 'Ch', 'Ш' => 'Sh', 'Щ' => 'Sch', 'Ъ' => '',
            'Ы' => 'Y', 'Ь' => '', 'Э' => 'E', 'Ю' => 'Yu', 'Я' => 'Ya',
        ];
        $text = strtr($text, $map);
        $text = strtolower($text);
        $text = preg_replace('/[^a-z0-9]+/', '-', $text) ?? '';
        $text = trim($text, '-');
        if ($text === '') {
            $text = $fallback;
        }
        if (strlen($text) > $maxLength) {
            $text = rtrim(substr($text, 0, $maxLength), '-');
        }
        return $text !== '' ? $text : $fallback;
    }

    /** Очистить имя файла от путей и управляющих символов (для показа пользователю). */
    public static function safeDisplayFilename(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $name = basename($name);
        $name = preg_replace('/[\x00-\x1F\x7F]+/u', '', $name) ?? $name;
        $name = trim($name);
        return $name !== '' && $name !== '.' && $name !== '..' ? $name : 'file';
    }

    /** Превратить HTML-страницу или фрагмент в читаемый текст. */
    public static function stripHtml(string $html): string
    {
        $html = preg_replace('#<(script|style|noscript|svg|template)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        $html = preg_replace('#<!--.*?-->#s', ' ', $html) ?? $html;
        $html = preg_replace('#<(br|/p|/div|/li|/tr|/h[1-6]|/section|/article|/blockquote)\b[^>]*>#i', "\n", $html) ?? $html;
        $html = preg_replace('#<li\b[^>]*>#i', "\n• ", $html) ?? $html;
        $html = preg_replace('#</t[dh]\s*>#i', ' | ', $html) ?? $html;
        $text = strip_tags($html);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\r\n", "\r", "\xC2\xA0"], ["\n", "\n", ' '], $text);
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/ *\n */u', "\n", $text) ?? $text;
        $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;
        return trim($text);
    }

    public static function normalizeSpace(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\xC2\xA0", "\t"], ["\n", "\n", ' ', ' '], $text);
        $text = preg_replace('/[ ]{2,}/u', ' ', $text) ?? $text;
        return trim($text);
    }

    /** Привести строку к UTF-8 (часто встречается Windows-1251 в txt/csv). */
    public static function toUtf8(string $text): string
    {
        if ($text === '' || mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }
        $converted = @mb_convert_encoding($text, 'UTF-8', 'Windows-1251');
        return is_string($converted) ? $converted : $text;
    }

    /** @return list<string> */
    public static function extractUrls(string $text): array
    {
        if (preg_match_all('#https?://[^\s<>"\'\]]+#iu', $text, $m)) {
            $urls = [];
            foreach ($m[0] as $url) {
                $url = rtrim($url, ".,;:!?)");
                if (filter_var($url, FILTER_VALIDATE_URL)) {
                    $urls[] = $url;
                }
            }
            return array_values(array_unique($urls));
        }
        return [];
    }

    /** @param list<string> $items */
    public static function bullets(array $items): string
    {
        $out = [];
        foreach ($items as $item) {
            $item = trim((string)$item);
            if ($item !== '') {
                $out[] = '- ' . $item;
            }
        }
        return implode("\n", $out);
    }
}
