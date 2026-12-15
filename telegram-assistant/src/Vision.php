<?php

declare(strict_types=1);

namespace TelegramAssistant;

use Shared\Json;
use Shared\JsonException;
use Shared\LlmClient;
use Shared\Logger;
use Shared\Prompt;
use Shared\Text;

/**
 * Разбор фотографии через vision-LLM. Возвращает нормализованный результат:
 * описание, извлечённый текст, рекомендуемое действие, контакт и заметку.
 */
final class Vision
{
    private LlmClient $llm;
    private string $promptFile;
    private Logger $logger;

    public function __construct(LlmClient $llm, string $promptFile, Logger $logger)
    {
        $this->llm = $llm;
        $this->promptFile = $promptFile;
        $this->logger = $logger;
    }

    /**
     * @return array{
     *   summary:string, extracted_text:string, recommended_action:string, answer:string,
     *   contact:array<string,mixed>, note:array{title:string, content:string}, parse_error?:bool
     * }
     */
    public function analyze(string $imagePath, string $mime, string $caption = ''): array
    {
        $bytes = file_get_contents($imagePath);
        if ($bytes === false || $bytes === '') {
            throw new \RuntimeException('Не удалось прочитать изображение');
        }
        $prompt = Prompt::render($this->promptFile, [
            'caption' => $caption !== '' ? $caption : '(нет)',
        ]);
        $raw = $this->llm->vision($prompt, $bytes, $mime, [
            'max_tokens' => 1800,
            'temperature' => 0.0,
        ]);
        try {
            $data = Json::decodeObject($raw);
            return $this->normalize($data);
        } catch (JsonException $e) {
            $this->logger->warning('Vision вернул не-JSON, передаю описание как есть', [
                'error' => $e->getMessage(),
            ]);
            return [
                'summary' => Text::truncate($raw, 3000),
                'extracted_text' => Text::truncate($raw, 6000),
                'recommended_action' => 'unknown',
                'answer' => '',
                'contact' => [],
                'note' => ['title' => '', 'content' => ''],
                'parse_error' => true,
            ];
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array{summary:string, extracted_text:string, recommended_action:string, answer:string, contact:array<string,mixed>, note:array{title:string, content:string}}
     */
    private function normalize(array $data): array
    {
        $action = strtolower(trim((string)($data['recommended_action'] ?? 'unknown')));
        if (!in_array($action, ['contact', 'read_text', 'answer', 'note', 'unknown'], true)) {
            $action = 'unknown';
        }
        $contactRaw = is_array($data['contact'] ?? null) ? $data['contact'] : [];
        $contact = [
            'first_name' => $this->str($contactRaw['first_name'] ?? ''),
            'last_name' => $this->str($contactRaw['last_name'] ?? ''),
            'org' => $this->str($contactRaw['org'] ?? ''),
            'title' => $this->str($contactRaw['title'] ?? ''),
            'phones' => $this->strList($contactRaw['phones'] ?? ($contactRaw['phone'] ?? [])),
            'emails' => $this->strList($contactRaw['emails'] ?? ($contactRaw['email'] ?? [])),
            'website' => $this->str($contactRaw['website'] ?? ''),
            'address' => $this->str($contactRaw['address'] ?? ''),
            'telegram' => $this->str($contactRaw['telegram'] ?? ''),
            'note' => $this->str($contactRaw['note'] ?? ''),
        ];
        // Убираем пустые поля, чтобы оркестратор не передавал их как данные.
        $contact = array_filter($contact, static fn($value): bool => $value !== '' && $value !== []);
        $noteRaw = is_array($data['note'] ?? null) ? $data['note'] : [];
        $extracted = $this->str($data['extracted_text'] ?? '');
        $note = [
            'title' => $this->str($noteRaw['title'] ?? ''),
            'content' => $this->str($noteRaw['content'] ?? ''),
        ];
        if ($note['content'] === '' && $action === 'note') {
            $note['content'] = $extracted;
        }
        return [
            'summary' => $this->str($data['summary'] ?? ''),
            'extracted_text' => $extracted,
            'recommended_action' => $action,
            'answer' => $this->str($data['answer'] ?? ''),
            'contact' => $contact,
            'note' => $note,
        ];
    }

    private function str(mixed $value): string
    {
        if (is_array($value)) {
            $value = implode(', ', array_map(static fn($v) => is_scalar($v) ? (string)$v : '', $value));
        }
        return is_scalar($value) ? trim((string)$value) : '';
    }

    /** @return list<string> */
    private function strList(mixed $value): array
    {
        if (is_scalar($value)) {
            $value = preg_split('/[\r\n,;]+/', (string)$value) ?: [];
        }
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (is_scalar($item) && trim((string)$item) !== '') {
                $out[] = trim((string)$item);
            }
        }
        return array_values(array_unique($out));
    }
}
