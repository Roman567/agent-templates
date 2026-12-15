<?php

declare(strict_types=1);

namespace Shared;

/**
 * Атомарное JSON-хранилище в файле (для состояния RSS-агента и job-файлов).
 */
final class JsonStore
{
    private string $path;

    public function __construct(string $path)
    {
        $this->path = $path;
    }

    public function path(): string
    {
        return $this->path;
    }

    /** @return array<string, mixed> */
    public function read(array $default = []): array
    {
        if (!is_file($this->path)) {
            return $default;
        }
        $raw = @file_get_contents($this->path);
        if ($raw === false || trim($raw) === '') {
            return $default;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : $default;
    }

    public function write(array $data): void
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('Не удалось сериализовать JSON-хранилище: ' . json_last_error_msg());
        }
        Filesystem::atomicWrite($this->path, $json . "\n");
    }

    public function exists(): bool
    {
        return is_file($this->path);
    }
}
