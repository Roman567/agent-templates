<?php

declare(strict_types=1);

namespace Shared;

final class Logger
{
    private string $file;

    public function __construct(string $logDir, string $channel = 'app')
    {
        Filesystem::ensureDir($logDir);
        $this->file = rtrim($logDir, '/') . '/' . preg_replace('/[^a-z0-9_-]/i', '', $channel) . '.log';
    }

    public function info(string $message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    public function warning(string $message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function log(string $level, string $message, array $context = []): void
    {
        try {
            if (is_file($this->file) && filesize($this->file) > 5 * 1024 * 1024) {
                @rename($this->file, $this->file . '.1');
            }
            $line = Json::encode([
                'ts' => gmdate('c'),
                'level' => $level,
                'message' => $message,
                'context' => $context,
            ]) . "\n";
            @file_put_contents($this->file, $line, FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
            // Логирование не должно ронять основной сценарий.
        }
    }
}
