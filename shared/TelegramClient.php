<?php

declare(strict_types=1);

namespace Shared;

/**
 * Минимальный клиент Telegram Bot API (JSON + multipart).
 * Базовый URL можно переопределить (TELEGRAM_API_BASE) для тестового шлюза.
 */
final class TelegramClient
{
    private string $token;
    private string $baseUrl;
    private int $timeout;

    public function __construct(string $token, string $baseUrl = 'https://api.telegram.org', int $timeout = 30)
    {
        $this->token = trim($token);
        if ($this->token === '') {
            throw new \InvalidArgumentException('Не задан TELEGRAM_BOT_TOKEN');
        }
        $base = trim($baseUrl);
        $this->baseUrl = rtrim($base !== '' ? $base : 'https://api.telegram.org', '/');
        $this->timeout = max(5, $timeout);
    }

    /**
     * @param array<string, mixed> $params
     * @return mixed result из ответа Telegram
     */
    public function call(string $method, array $params = []): mixed
    {
        $url = $this->baseUrl . '/bot' . $this->token . '/' . $method;
        $options = [
            'timeout' => $this->timeout,
            'connect_timeout' => 10,
            'max_body' => 10 * 1024 * 1024,
        ];
        if (self::hasFile($params)) {
            $options['multipart'] = $params;
        } else {
            $options['json'] = $params === [] ? new \stdClass() : $params;
        }

        try {
            $response = Http::request('POST', $url, $options);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException('Telegram API недоступен: ' . $e->getMessage(), 0, $e);
        }

        $data = json_decode($response['body'], true);
        if (!is_array($data)) {
            throw new \RuntimeException('Telegram API вернул некорректный ответ (HTTP ' . $response['status'] . ')');
        }
        if (($data['ok'] ?? false) !== true) {
            $description = (string)($data['description'] ?? ('HTTP ' . $response['status']));
            $code = isset($data['error_code']) ? ' ' . (string)$data['error_code'] : '';
            throw new \RuntimeException('Telegram API error' . $code . ': ' . $description);
        }
        return $data['result'] ?? null;
    }

    /**
     * Отправить текст, разбивая длинные сообщения на части.
     *
     * @return list<mixed>
     */
    public function sendMessage(int|string $chatId, string $text, ?array $replyMarkup = null): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }
        $results = [];
        foreach (self::splitMessage($text, 4000) as $chunk) {
            $params = [
                'chat_id' => $chatId,
                'text' => $chunk,
                'disable_web_page_preview' => true,
            ];
            if ($replyMarkup !== null) {
                $params['reply_markup'] = $replyMarkup;
            }
            $results[] = $this->call('sendMessage', $params);
        }
        return $results;
    }

    /**
     * @param array<string, mixed> $extra
     * @return mixed
     */
    public function sendDocument(int|string $chatId, string $filePath, string $caption = '', string $mime = '', array $extra = []): mixed
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new \RuntimeException('Файл для отправки не найден: ' . basename($filePath));
        }
        $filename = basename($filePath);
        $mime = $mime !== '' ? $mime : self::guessMime($filename);
        $params = array_merge([
            'chat_id' => $chatId,
            'document' => new \CURLFile($filePath, $mime, $filename),
        ], $extra);
        if ($caption !== '') {
            $params['caption'] = Text::truncate($caption, 1000);
        }
        return $this->call('sendDocument', $params);
    }

    public function sendChatAction(int|string $chatId, string $action = 'typing'): void
    {
        try {
            $this->call('sendChatAction', ['chat_id' => $chatId, 'action' => $action]);
        } catch (\Throwable) {
            // индикатор набора — необязательный вызов
        }
    }

    /**
     * @return array<string, mixed> объект File с полями file_id, file_path, file_size
     */
    public function getFile(string $fileId): array
    {
        $result = $this->call('getFile', ['file_id' => $fileId]);
        if (!is_array($result) || !isset($result['file_path'])) {
            throw new \RuntimeException('Telegram не вернул путь к файлу');
        }
        return $result;
    }

    /** Скачать файл по file_path (голос, фото) в локальный путь. */
    public function downloadFile(string $filePath, string $destination): void
    {
        if (!preg_match('#^[A-Za-z0-9_\-./]+$#', $filePath) || str_contains($filePath, '..')) {
            throw new \RuntimeException('Некорректный путь к файлу Telegram');
        }
        $url = $this->baseUrl . '/file/bot' . $this->token . '/' . ltrim($filePath, '/');
        try {
            $response = Http::request('GET', $url, [
                'timeout' => max(60, $this->timeout),
                'connect_timeout' => 10,
                'max_body' => 25 * 1024 * 1024,
            ]);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException('Не удалось скачать файл из Telegram: ' . $e->getMessage(), 0, $e);
        }
        if ($response['status'] !== 200) {
            throw new \RuntimeException('Не удалось скачать файл из Telegram (HTTP ' . $response['status'] . ')');
        }
        Filesystem::atomicWrite($destination, $response['body']);
    }

    /**
     * @param list<string> $allowedUpdates
     * @return mixed
     */
    public function setWebhook(string $url, string $secretToken, array $allowedUpdates = ['message'], bool $dropPendingUpdates = false): mixed
    {
        $params = [
            'url' => $url,
            'allowed_updates' => array_values($allowedUpdates),
        ];
        if ($secretToken !== '') {
            $params['secret_token'] = $secretToken;
        }
        if ($dropPendingUpdates) {
            $params['drop_pending_updates'] = true;
        }
        return $this->call('setWebhook', $params);
    }

    /** @return array<string, mixed> */
    public function getWebhookInfo(): array
    {
        $result = $this->call('getWebhookInfo');
        return is_array($result) ? $result : [];
    }

    /** @return array<string, mixed> */
    public function getMe(): array
    {
        $result = $this->call('getMe');
        return is_array($result) ? $result : [];
    }

    public function deleteWebhook(bool $dropPendingUpdates = false): mixed
    {
        return $this->call('deleteWebhook', ['drop_pending_updates' => $dropPendingUpdates]);
    }

    /** @param array<mixed> $params */
    private static function hasFile(array $params): bool
    {
        foreach ($params as $value) {
            if ($value instanceof \CURLFile) {
                return true;
            }
            if (is_array($value) && self::hasFile($value)) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> */
    public static function splitMessage(string $text, int $limit = 4000): array
    {
        $chunks = [];
        while (mb_strlen($text, 'UTF-8') > $limit) {
            $part = mb_substr($text, 0, $limit, 'UTF-8');
            $cut = mb_strrpos($part, "\n", 0, 'UTF-8');
            if ($cut === false || $cut < (int)($limit * 0.5)) {
                $cut = mb_strrpos($part, ' ', 0, 'UTF-8');
            }
            if ($cut === false || $cut < (int)($limit * 0.5)) {
                $cut = $limit;
            }
            $chunks[] = rtrim(mb_substr($text, 0, $cut, 'UTF-8'));
            $text = ltrim(mb_substr($text, $cut, null, 'UTF-8'));
        }
        if (trim($text) !== '') {
            $chunks[] = trim($text);
        }
        return $chunks;
    }

    public static function guessMime(string $filename): string
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return match ($ext) {
            'vcf' => 'text/vcard',
            'ics' => 'text/calendar',
            'md' => 'text/markdown',
            'html', 'htm' => 'text/html',
            'txt' => 'text/plain',
            'json' => 'application/json',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'ogg', 'oga', 'opus' => 'audio/ogg',
            'mp3' => 'audio/mpeg',
            'm4a' => 'audio/mp4',
            'pdf' => 'application/pdf',
            default => 'application/octet-stream',
        };
    }
}
