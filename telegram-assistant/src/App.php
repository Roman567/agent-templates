<?php

declare(strict_types=1);

namespace TelegramAssistant;

use Shared\LlmClient;
use Shared\Logger;
use Shared\TelegramClient;
use Shared\WhisperClient;

/**
 * Сборка зависимостей Telegram-ассистента из конфигурации.
 */
final class App
{
    public static function logger(array $config): Logger
    {
        return new Logger((string)$config['storage']['logs_dir'], 'assistant');
    }

    public static function telegram(array $config): TelegramClient
    {
        return new TelegramClient(
            (string)$config['telegram']['token'],
            (string)($config['telegram']['api_base'] ?? 'https://api.telegram.org'),
            (int)($config['telegram']['timeout'] ?? 30)
        );
    }

    public static function state(array $config): State
    {
        return new State((string)$config['storage']['database']);
    }

    public static function llm(array $config): LlmClient
    {
        return new LlmClient($config['llm']);
    }

    public static function whisper(array $config): WhisperClient
    {
        return new WhisperClient($config['whisper']);
    }

    public static function handler(array $config): Handler
    {
        return new Handler(
            $config,
            self::telegram($config),
            self::state($config),
            self::llm($config),
            self::whisper($config),
            self::logger($config)
        );
    }
}
