<?php

declare(strict_types=1);

namespace Shared;

/**
 * Распознавание речи через Whisper-совместимый API:
 * POST {base_url}/audio/transcriptions (multipart).
 */
final class WhisperClient
{
    private string $apiKey;
    private string $baseUrl;
    private string $model;
    private string $language;
    private int $timeout;

    /**
     * @param array<string, mixed> $config api_key, base_url, model, language, timeout
     */
    public function __construct(array $config)
    {
        $this->apiKey = trim((string)($config['api_key'] ?? ''));
        $base = trim((string)($config['base_url'] ?? ''));
        $this->baseUrl = rtrim($base !== '' ? $base : 'https://api.openai.com/v1', '/');
        $this->model = trim((string)($config['model'] ?? 'whisper-1'));
        $this->language = trim((string)($config['language'] ?? 'ru'));
        $this->timeout = max(10, (int)($config['timeout'] ?? 120));
    }

    public function transcribe(string $filePath, string $mime = 'audio/ogg', ?string $filename = null): string
    {
        if ($this->apiKey === '') {
            throw new \RuntimeException('Не задан WHISPER_API_KEY');
        }
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new \RuntimeException('Аудиофайл недоступен для распознавания');
        }
        $multipart = [
            'file' => new \CURLFile($filePath, $mime, $filename ?? basename($filePath)),
            'model' => $this->model,
            'response_format' => 'json',
        ];
        if ($this->language !== '') {
            $multipart['language'] = $this->language;
        }

        try {
            $response = Http::request('POST', $this->baseUrl . '/audio/transcriptions', [
                'headers' => ['Authorization: Bearer ' . $this->apiKey],
                'multipart' => $multipart,
                'timeout' => $this->timeout,
                'connect_timeout' => 10,
                'max_body' => 5 * 1024 * 1024,
            ]);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException('Whisper API недоступен: ' . $e->getMessage(), 0, $e);
        }

        $data = json_decode($response['body'], true);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            $detail = is_array($data) ? (string)($data['error']['message'] ?? $data['error'] ?? '') : '';
            if ($detail === '') {
                $detail = Text::truncate(trim(strip_tags($response['body'])), 300);
            }
            throw new \RuntimeException('Whisper API HTTP ' . $response['status'] . ($detail !== '' ? ': ' . $detail : ''));
        }
        if (!is_array($data) || !isset($data['text']) || !is_string($data['text'])) {
            throw new \RuntimeException('Whisper API вернул ответ без текста');
        }
        return trim($data['text']);
    }
}
