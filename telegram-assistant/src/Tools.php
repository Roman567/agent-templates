<?php

declare(strict_types=1);

namespace TelegramAssistant;

use DateTimeZone;
use Shared\Filesystem;
use Shared\Ics;
use Shared\Logger;
use Shared\TelegramClient;
use Shared\Text;
use Shared\Vcf;

/**
 * Инструменты оркестратора. PHP валидирует аргументы, хранит незавершённые
 * черновики и только потом исполняет действие (создаёт файл и отправляет его).
 */
final class Tools
{
    private TelegramClient $telegram;
    private State $state;
    private Logger $logger;
    private string $usersDir;
    private DateTimeZone $timezone;

    public function __construct(array $config, TelegramClient $telegram, State $state, Logger $logger)
    {
        $this->telegram = $telegram;
        $this->state = $state;
        $this->logger = $logger;
        $this->usersDir = rtrim((string)$config['storage']['users_dir'], '/');
        $this->timezone = new DateTimeZone((string)($config['timezone'] ?? 'Europe/Moscow'));
    }

    /** @return list<array<string, mixed>> */
    public function definitions(): array
    {
        return [
            [
                'type' => 'function',
                'function' => [
                    'name' => 'create_contact',
                    'description' => 'Создать контакт: сохранить .vcf на сервере и отправить файл пользователю в Telegram. Если обязательных полей не хватает, PHP сам задаст уточняющий вопрос и сохранит черновик — просто передай все известные поля.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'first_name' => ['type' => 'string', 'description' => 'Имя человека'],
                            'last_name' => ['type' => 'string', 'description' => 'Фамилия'],
                            'org' => ['type' => 'string', 'description' => 'Организация'],
                            'title' => ['type' => 'string', 'description' => 'Должность'],
                            'phones' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Телефоны списком'],
                            'emails' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Email списком'],
                            'website' => ['type' => 'string', 'description' => 'Сайт'],
                            'address' => ['type' => 'string', 'description' => 'Адрес'],
                            'telegram' => ['type' => 'string', 'description' => 'Telegram-username или ссылка'],
                            'note' => ['type' => 'string', 'description' => 'Заметка о контакте'],
                        ],
                        'required' => [],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'create_event',
                    'description' => 'Создать встречу: сохранить .ics на сервере и отправить файл пользователю в Telegram. Даты и время передавай в формате ISO или «ДД.ММ.ГГГГ ЧЧ:ММ» по местному времени пользователя. Если данных не хватает, PHP задаст уточняющий вопрос.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'title' => ['type' => 'string', 'description' => 'Название встречи'],
                            'start' => ['type' => 'string', 'description' => 'Дата и время начала, например 2026-12-20 15:00'],
                            'end' => ['type' => 'string', 'description' => 'Дата и время окончания (необязательно, по умолчанию +1 час)'],
                            'all_day' => ['type' => 'boolean', 'description' => 'Событие на весь день (тогда start и end — даты YYYY-MM-DD)'],
                            'location' => ['type' => 'string', 'description' => 'Место или ссылка на созвон'],
                            'description' => ['type' => 'string', 'description' => 'Описание встречи'],
                            'reminder_minutes' => ['type' => 'integer', 'description' => 'За сколько минут напомнить (по умолчанию 15; 0 — без напоминания)'],
                        ],
                        'required' => [],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'save_note',
                    'description' => 'Сохранить заметку в Markdown-файл на сервере и отправить файл пользователю.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'title' => ['type' => 'string', 'description' => 'Заголовок заметки'],
                            'content' => ['type' => 'string', 'description' => 'Текст заметки'],
                        ],
                        'required' => [],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'ask_user',
                    'description' => 'Задать пользователю уточняющий вопрос. Если вопрос относится к незавершённому контакту, встрече или заметке, передай draft_kind и уже известные поля в draft — они сохранятся до следующего ответа пользователя.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'question' => ['type' => 'string', 'description' => 'Короткий уточняющий вопрос на русском'],
                            'draft_kind' => ['type' => 'string', 'enum' => ['contact', 'event', 'note', 'none'], 'description' => 'Тип черновика; none — вопрос без черновика'],
                            'draft' => ['type' => 'object', 'description' => 'Известные поля черновика'],
                        ],
                        'required' => ['question'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'cancel_draft',
                    'description' => 'Отменить текущий незавершённый черновик контакта, встречи или заметки.',
                    'parameters' => ['type' => 'object', 'properties' => new \stdClass()],
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function execute(string $name, array $args, int $chatId, bool $useDraft = true): array
    {
        if (!in_array($name, ['create_contact', 'create_event', 'save_note', 'ask_user', 'cancel_draft'], true)) {
            return ['status' => 'error', 'message' => 'Неизвестный инструмент: ' . $name];
        }
        try {
            return match ($name) {
                'create_contact' => $this->createContact($args, $chatId, $useDraft),
                'create_event' => $this->createEvent($args, $chatId, $useDraft),
                'save_note' => $this->saveNote($args, $chatId, $useDraft),
                'ask_user' => $this->askUser($args, $chatId),
                'cancel_draft' => $this->cancelDraft($chatId),
            };
        } catch (\Throwable $e) {
            $this->logger->error('Ошибка инструмента ' . $name, [
                'chat_id' => $chatId,
                'error' => $e->getMessage(),
            ]);
            return ['status' => 'error', 'message' => 'Не удалось выполнить действие: ' . Text::truncate($e->getMessage(), 200)];
        }
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function createContact(array $args, int $chatId, bool $useDraft): array
    {
        $data = $this->normalizeContact($args);
        if ($useDraft) {
            $data = $this->mergeDraft('contact', $data, $chatId);
        }

        $nameLabel = trim(($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? ''));
        if ($nameLabel === '') {
            $nameLabel = (string)($data['org'] ?? '');
        }
        $hasName = $nameLabel !== '';
        $hasChannel = ($data['phones'] ?? []) !== [] || ($data['emails'] ?? []) !== []
            || ($data['website'] ?? '') !== '' || ($data['telegram'] ?? '') !== ''
            || ($data['address'] ?? '') !== '';

        if (!$hasName || !$hasChannel) {
            $parts = [];
            if (!$hasName && !$hasChannel) {
                $question = 'Чтобы сохранить контакт, уточните, пожалуйста, имя (или название организации) и способ связи: телефон, email, Telegram или сайт.';
            } elseif (!$hasName) {
                $question = 'Уточните, пожалуйста, имя или название организации для контакта.';
            } else {
                $question = 'Уточните, пожалуйста, телефон, email, Telegram или сайт для контакта «' . $nameLabel . '».';
            }
            return $this->needsClarification($chatId, 'contact', $data, $question);
        }

        $vcard = Vcf::build($data);
        $dir = $this->usersDir . '/' . $chatId . '/contacts';
        $path = Filesystem::uniquePath($dir, Vcf::defaultFilename($data) . '-' . date('Ymd-His'), 'vcf');
        Filesystem::atomicWrite($path, $vcard, 0600);
        if ($useDraft) {
            $this->state->clearDraft($chatId);
        }
        $fn = $nameLabel !== '' ? $nameLabel : ($data['org'] ?? 'Контакт');
        $delivered = $this->deliverFile($chatId, $path, 'Контакт: ' . $fn);
        $message = $delivered
            ? 'Контакт «' . $fn . '» сохранён и отправлен файлом .vcf.'
            : 'Контакт «' . $fn . '» сохранён на сервере, но отправить файл в Telegram сейчас не удалось.';
        return [
            'status' => 'ok',
            'message' => $message,
            'file' => 'contacts/' . basename($path),
            'delivered' => $delivered,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function createEvent(array $args, int $chatId, bool $useDraft): array
    {
        $data = $this->normalizeEvent($args);
        if ($useDraft) {
            $data = $this->mergeDraft('event', $data, $chatId);
        }
        if (!isset($data['reminder_minutes']) || $data['reminder_minutes'] === null) {
            $data['reminder_minutes'] = 15;
        }

        $missing = [];
        if (($data['title'] ?? '') === '') {
            $missing[] = 'название';
        }
        if (($data['start'] ?? '') === '') {
            $missing[] = 'дату и время начала';
        }
        if ($missing !== []) {
            $question = 'Чтобы создать встречу, уточните, пожалуйста: ' . implode(' и ', $missing) . '.';
            return $this->needsClarification($chatId, 'event', $data, $question);
        }

        try {
            $ics = Ics::build([
                'title' => $data['title'],
                'start' => $data['start'],
                'end' => $data['end'] ?? '',
                'all_day' => (bool)($data['all_day'] ?? false),
                'location' => $data['location'] ?? '',
                'description' => $data['description'] ?? '',
                'reminder_minutes' => (int)$data['reminder_minutes'],
            ], $this->timezone);
        } catch (\InvalidArgumentException $e) {
            $raw = $e->getMessage();
            if (str_contains($raw, 'время начала')) {
                $question = 'Укажите, пожалуйста, время начала встречи (например: 20.12.2026 15:00).';
            } elseif (str_contains($raw, 'позже времени начала')) {
                $question = 'Время окончания должно быть позже времени начала. Уточните, пожалуйста, время окончания.';
            } elseif (str_contains($raw, 'раньше даты начала')) {
                $question = 'Дата окончания не может быть раньше даты начала. Уточните, пожалуйста, дату окончания.';
            } elseif (str_contains($raw, 'разобрать дату')) {
                $question = 'Не удалось разобрать дату или время. Укажите, пожалуйста, в формате «ДД.ММ.ГГГГ ЧЧ:ММ», например 20.12.2026 15:00.';
            } else {
                $question = 'Уточните, пожалуйста, дату и время встречи: ' . $raw . '.';
            }
            return $this->needsClarification($chatId, 'event', $data, $question);
        }

        $dir = $this->usersDir . '/' . $chatId . '/events';
        $base = Text::slug((string)$data['title'], 'event', 40) . '-' . date('Ymd-His');
        $path = Filesystem::uniquePath($dir, $base, 'ics');
        Filesystem::atomicWrite($path, $ics, 0600);
        if ($useDraft) {
            $this->state->clearDraft($chatId);
        }
        $delivered = $this->deliverFile($chatId, $path, 'Встреча: ' . $data['title']);
        $message = $delivered
            ? 'Встреча «' . $data['title'] . '» сохранена и отправлена файлом .ics.'
            : 'Встреча «' . $data['title'] . '» сохранена на сервере, но отправить файл в Telegram сейчас не удалось.';
        return [
            'status' => 'ok',
            'message' => $message,
            'file' => 'events/' . basename($path),
            'delivered' => $delivered,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function saveNote(array $args, int $chatId, bool $useDraft): array
    {
        $data = $this->normalizeNote($args);
        if ($useDraft) {
            $data = $this->mergeDraft('note', $data, $chatId);
        }
        $content = trim((string)($data['content'] ?? ''));
        if ($content === '') {
            return $this->needsClarification($chatId, 'note', $data, 'Что записать в заметку? Пришлите текст или фото с подписью.');
        }
        $title = trim((string)($data['title'] ?? ''));
        if ($title === '') {
            $firstLine = trim(strtok($content, "\n") ?: 'Заметка');
            $title = Text::truncate($firstLine, 60);
        }
        $markdown = '# ' . $title . "\n\n" . $content . "\n";
        $dir = $this->usersDir . '/' . $chatId . '/notes';
        $path = Filesystem::uniquePath($dir, Text::slug($title, 'note', 40) . '-' . date('Ymd-His'), 'md');
        Filesystem::atomicWrite($path, $markdown, 0600);
        if ($useDraft) {
            $this->state->clearDraft($chatId);
        }
        $delivered = $this->deliverFile($chatId, $path, 'Заметка: ' . $title);
        return [
            'status' => 'ok',
            'message' => $delivered
                ? 'Заметка «' . $title . '» сохранена и отправлена файлом .md.'
                : 'Заметка «' . $title . '» сохранена на сервере, но отправить файл в Telegram сейчас не удалось.',
            'file' => 'notes/' . basename($path),
            'delivered' => $delivered,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function askUser(array $args, int $chatId): array
    {
        $question = trim((string)($args['question'] ?? ''));
        if ($question === '') {
            $question = 'Уточните, пожалуйста, детали.';
        }
        $kind = (string)($args['draft_kind'] ?? '');
        $draft = isset($args['draft']) && is_array($args['draft']) ? $args['draft'] : [];

        if ($kind === 'none') {
            $this->state->clearDraft($chatId);
        } elseif (in_array($kind, ['contact', 'event', 'note'], true)) {
            $normalized = match ($kind) {
                'contact' => $this->normalizeContact($draft),
                'event' => $this->normalizeEvent($draft),
                default => $this->normalizeNote($draft),
            };
            $merged = $this->mergeDraft($kind, $normalized, $chatId);
            $this->state->saveDraft($chatId, $kind, $merged);
        }
        // Если kind пустой — существующий черновик не трогаем.

        return [
            'status' => 'needs_clarification',
            'question' => $question,
            '_forced_reply' => $question,
        ];
    }

    /** @return array<string, mixed> */
    private function cancelDraft(int $chatId): array
    {
        $this->state->clearDraft($chatId);
        return ['status' => 'ok', 'message' => 'Черновик отменён.'];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function needsClarification(int $chatId, string $kind, array $data, string $question): array
    {
        $this->state->saveDraft($chatId, $kind, $data);
        return [
            'status' => 'needs_clarification',
            'question' => $question,
            'missing' => true,
            '_forced_reply' => $question,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function mergeDraft(string $kind, array $data, int $chatId): array
    {
        $draft = $this->state->getDraft($chatId);
        if ($draft === null || $draft['kind'] !== $kind) {
            return $data;
        }
        $merged = $draft['data'];
        foreach ($data as $key => $value) {
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            $merged[$key] = $value;
        }
        return $merged;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function normalizeContact(array $args): array
    {
        $phones = $this->listArg($args, 'phones', ['phone'], false);
        $emails = $this->listArg($args, 'emails', ['email'], true);
        return [
            'first_name' => Text::truncate($this->strArg($args, 'first_name'), 120),
            'last_name' => Text::truncate($this->strArg($args, 'last_name'), 120),
            'org' => Text::truncate($this->strArg($args, 'org'), 200),
            'title' => Text::truncate($this->strArg($args, 'title'), 200),
            'phones' => array_slice($phones, 0, 10),
            'emails' => array_slice($emails, 0, 10),
            'website' => Text::truncate($this->strArg($args, 'website'), 300),
            'address' => Text::truncate($this->strArg($args, 'address'), 300),
            'telegram' => Text::truncate($this->strArg($args, 'telegram'), 200),
            'note' => Text::truncate($this->strArg($args, 'note'), 1500),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function normalizeEvent(array $args): array
    {
        $data = [
            'title' => Text::truncate($this->strArg($args, 'title'), 200),
            'start' => Text::truncate($this->strArg($args, 'start'), 60),
            'end' => Text::truncate($this->strArg($args, 'end'), 60),
            'location' => Text::truncate($this->strArg($args, 'location'), 300),
            'description' => Text::truncate($this->strArg($args, 'description'), 2000),
        ];
        if (array_key_exists('all_day', $args) && $args['all_day'] !== null && $args['all_day'] !== '') {
            $data['all_day'] = $this->boolArg($args['all_day']);
        }
        if (array_key_exists('reminder_minutes', $args) && $args['reminder_minutes'] !== '' && $args['reminder_minutes'] !== null) {
            $data['reminder_minutes'] = max(0, min(10080, (int)$args['reminder_minutes']));
        }
        return $data;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function normalizeNote(array $args): array
    {
        return [
            'title' => Text::truncate($this->strArg($args, 'title'), 150),
            'content' => Text::truncate($this->strArg($args, 'content'), 12000),
        ];
    }

    /** @param array<string, mixed> $args */
    private function strArg(array $args, string $key): string
    {
        $value = $args[$key] ?? '';
        if (is_array($value)) {
            $value = implode(', ', array_map(static fn($v) => is_scalar($v) ? (string)$v : '', $value));
        }
        if (!is_scalar($value)) {
            return '';
        }
        return trim((string)$value);
    }

    /**
     * @param array<string, mixed> $args
     * @param list<string> $aliases
     * @return list<string>
     */
    private function listArg(array $args, string $key, array $aliases, bool $splitComma): array
    {
        $values = [];
        foreach (array_merge([$key], $aliases) as $name) {
            if (!array_key_exists($name, $args)) {
                continue;
            }
            $raw = $args[$name];
            if (is_array($raw)) {
                foreach ($raw as $item) {
                    if (is_scalar($item) && trim((string)$item) !== '') {
                        $values[] = trim((string)$item);
                    }
                }
            } elseif (is_scalar($raw)) {
                $pattern = $splitComma ? '/[\r\n,;]+/' : '/[\r\n;]+/';
                foreach (preg_split($pattern, (string)$raw) ?: [] as $item) {
                    $item = trim($item);
                    if ($item !== '') {
                        $values[] = $item;
                    }
                }
            }
        }
        return array_values(array_unique($values));
    }

    private function boolArg(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }
        return in_array(strtolower(trim((string)$value)), ['1', 'true', 'yes', 'on', 'да'], true);
    }

    private function deliverFile(int $chatId, string $path, string $caption): bool
    {
        try {
            $this->telegram->sendDocument($chatId, $path, $caption);
            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Не удалось отправить документ в Telegram', [
                'chat_id' => $chatId,
                'file' => basename($path),
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }
}
