<?php

declare(strict_types=1);

namespace Shared;

/**
 * Чтение переменных окружения и загрузка простого .env-файла.
 * .env лежит вне webroot и не коммитится в git.
 */
final class Env
{
    /** @var array<string, string> */
    private static array $loaded = [];

    public static function load(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            return;
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return;
        }
        foreach ($lines as $lineNumber => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = trim(substr($line, 7));
            }
            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }
            $key = trim(substr($line, 0, $eq));
            $value = trim(substr($line, $eq + 1));
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
                continue;
            }
            $value = self::parseValue($value);
            // Уже заданные реальные переменные окружения имеют приоритет.
            if (getenv($key) !== false || array_key_exists($key, $_ENV) || array_key_exists($key, $_SERVER)) {
                continue;
            }
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
            self::$loaded[$key] = $value;
        }
    }

    private static function parseValue(string $value): string
    {
        if ($value === '') {
            return '';
        }
        $first = $value[0];
        if (($first === '"' || $first === "'") && str_ends_with($value, $first) && strlen($value) >= 2) {
            $inner = substr($value, 1, -1);
            if ($first === '"') {
                return str_replace(['\\n', '\\r', '\\t', '\\"', '\\\\'], ["\n", "\r", "\t", '"', '\\'], $inner);
            }
            return str_replace("\\'", "'", $inner);
        }
        // Комментарий в конце неэкранированной строки: value # comment
        $hash = strpos($value, ' #');
        if ($hash !== false) {
            $value = rtrim(substr($value, 0, $hash));
        }
        return $value;
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $value = getenv($key);
        if ($value === false) {
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? null;
        }
        if ($value === null || $value === '') {
            return $default;
        }
        return (string)$value;
    }

    public static function require(string $key): string
    {
        $value = self::get($key);
        if ($value === null) {
            throw new \RuntimeException('Не задана переменная окружения ' . $key);
        }
        return $value;
    }

    public static function int(string $key, int $default): int
    {
        $value = self::get($key);
        return $value === null ? $default : (int)$value;
    }

    public static function float(string $key, float $default): float
    {
        $value = self::get($key);
        return $value === null ? $default : (float)str_replace(',', '.', $value);
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::get($key);
        if ($value === null) {
            return $default;
        }
        return in_array(strtolower($value), ['1', 'true', 'yes', 'on', 'да'], true);
    }

    /** @return list<int> Список числовых ID из строки "123, -456". */
    public static function ids(string $key, string $default = ''): array
    {
        $raw = self::get($key, $default) ?? '';
        $ids = [];
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $part) {
            if ($part !== '' && preg_match('/^-?\d+$/', $part)) {
                $ids[] = (int)$part;
            }
        }
        return array_values(array_unique($ids));
    }

    /** @return list<string> Значения через запятую/перенос строки. */
    public static function list(string $key, string $default = ''): array
    {
        $raw = self::get($key, $default) ?? '';
        $items = [];
        foreach (preg_split('/[\r\n,]+/', $raw) ?: [] as $part) {
            $part = trim($part);
            if ($part !== '') {
                $items[] = $part;
            }
        }
        return array_values(array_unique($items));
    }
}
