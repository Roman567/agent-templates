<?php

declare(strict_types=1);

namespace Shared;

final class Prompt
{
    /**
     * Прочитать промпт из файла и подставить {{переменные}}.
     *
     * @param array<string, scalar|null> $vars
     */
    public static function render(string $file, array $vars = []): string
    {
        if (!is_file($file)) {
            throw new \RuntimeException('Не найден файл промпта: ' . basename($file));
        }
        $template = file_get_contents($file);
        if ($template === false) {
            throw new \RuntimeException('Не удалось прочитать промпт: ' . basename($file));
        }
        $replace = [];
        foreach ($vars as $key => $value) {
            $replace['{{' . $key . '}}'] = (string)($value ?? '');
        }
        return strtr($template, $replace);
    }

    /** Удалить из промпта незаполненные плейсхолдеры (кроме явно оставленных). */
    public static function missingVars(string $rendered): array
    {
        if (!preg_match_all('/\{\{([a-zA-Z0-9_]+)\}\}/', $rendered, $m)) {
            return [];
        }
        return array_values(array_unique($m[1]));
    }
}
