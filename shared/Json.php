<?php

declare(strict_types=1);

namespace Shared;

final class JsonException extends \RuntimeException
{
}

final class Json
{
    /**
     * Достать JSON-объект/массив из ответа модели: допускает ```json-обёртку,
     * текст до/после JSON и висячие запятые.
     */
    public static function decode(string $text): mixed
    {
        $text = trim(preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text);
        if ($text === '') {
            throw new JsonException('Пустой ответ вместо JSON');
        }

        // 1. Чистый JSON.
        $decoded = json_decode($text, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }

        // 2. Содержимое code fence.
        if (preg_match('/```(?:json)?\s*(.+?)```/is', $text, $m)) {
            $candidate = trim($m[1]);
            $decoded = json_decode($candidate, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded;
            }
            $text = $candidate;
        }

        // 3. Первый сбалансированный объект или массив.
        $candidates = self::balancedCandidates($text);
        foreach ($candidates as $candidate) {
            foreach ([$candidate, self::removeTrailingCommas($candidate)] as $try) {
                $decoded = json_decode($try, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    return $decoded;
                }
            }
        }

        throw new JsonException('Не удалось разобрать JSON: ' . Text::truncate($text, 200));
    }

    /** @return array<string, mixed> */
    public static function decodeObject(string $text): array
    {
        $value = self::decode($text);
        if (!is_array($value) || array_is_list($value)) {
            throw new JsonException('Ожидался JSON-объект');
        }
        return $value;
    }

    /** @return list<mixed> */
    public static function decodeList(string $text): array
    {
        $value = self::decode($text);
        if (!is_array($value) || !array_is_list($value)) {
            throw new JsonException('Ожидался JSON-массив');
        }
        return $value;
    }

    /** @return list<string> */
    private static function balancedCandidates(string $text): array
    {
        $result = [];
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($char !== '{' && $char !== '[') {
                continue;
            }
            $close = $char === '{' ? '}' : ']';
            $depth = 0;
            $inString = false;
            $escaped = false;
            for ($j = $i; $j < $length; $j++) {
                $c = $text[$j];
                if ($inString) {
                    if ($escaped) {
                        $escaped = false;
                    } elseif ($c === '\\') {
                        $escaped = true;
                    } elseif ($c === '"') {
                        $inString = false;
                    }
                    continue;
                }
                if ($c === '"') {
                    $inString = true;
                } elseif ($c === '{' || $c === '[') {
                    $depth++;
                } elseif ($c === '}' || $c === ']') {
                    $depth--;
                    if ($depth === 0) {
                        if ($c === $close) {
                            $result[] = substr($text, $i, $j - $i + 1);
                        }
                        break;
                    }
                }
            }
            if ($result !== []) {
                break;
            }
        }
        return $result;
    }

    private static function removeTrailingCommas(string $json): string
    {
        $out = '';
        $length = strlen($json);
        $inString = false;
        $escaped = false;
        for ($i = 0; $i < $length; $i++) {
            $c = $json[$i];
            if ($inString) {
                $out .= $c;
                if ($escaped) {
                    $escaped = false;
                } elseif ($c === '\\') {
                    $escaped = true;
                } elseif ($c === '"') {
                    $inString = false;
                }
                continue;
            }
            if ($c === '"') {
                $inString = true;
                $out .= $c;
                continue;
            }
            if ($c === ',') {
                $next = $i + 1;
                while ($next < $length && ctype_space($json[$next])) {
                    $next++;
                }
                if ($next < $length && ($json[$next] === '}' || $json[$next] === ']')) {
                    continue;
                }
            }
            $out .= $c;
        }
        return $out;
    }

    /** Быстрый JSON для логов/БД. */
    public static function encode(mixed $value): string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $encoded === false ? 'null' : $encoded;
    }
}
