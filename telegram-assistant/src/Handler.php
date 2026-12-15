<?php

declare(strict_types=1);

namespace TelegramAssistant;

use Shared\Filesystem;
use Shared\Json;
use Shared\LlmClient;
use Shared\Logger;
use Shared\TelegramClient;
use Shared\Text;
use Shared\WhisperClient;

/**
 * Маршрутизация входящих обновлений Telegram:
 * текст → оркестратор, голос → Whisper → оркестратор,
 * фото → vision-LLM → оркестратор, контакт Telegram → .vcf.
 */
final class Handler
{
    private array $config;
    private TelegramClient $telegram;
    private State $state;
    private Logger $logger;
    private WhisperClient $whisper;
    private Tools $tools;
    private Orchestrator $orchestrator;
    private Vision $vision;
    private string $uploadsDir;

    public function __construct(
        array $config,
        TelegramClient $telegram,
        State $state,
        LlmClient $llm,
        WhisperClient $whisper,
        Logger $logger
    ) {
        $this->config = $config;
        $this->telegram = $telegram;
        $this->state = $state;
        $this->logger = $logger;
        $this->whisper = $whisper;

        $this->uploadsDir = rtrim((string)$config['storage']['uploads_dir'], '/');
        Filesystem::ensureDir($this->uploadsDir);

        $this->tools = new Tools($config, $telegram, $state, $logger);
        $this->orchestrator = new Orchestrator($llm, $state, $this->tools, $logger, $config);
        $promptsDir = rtrim((string)($config['prompts_dir'] ?? (__DIR__ . '/../prompts')), '/');
        $this->vision = new Vision($llm, $promptsDir . '/vision.md', $logger);
    }

    /**
     * @param array<string, mixed> $update
     */
    public function handle(array $update): void
    {
        $message = $update['message'] ?? null;
        if (!is_array($message)) {
            return;
        }
        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
        $chatId = (int)($chat['id'] ?? 0);
        if ($chatId === 0) {
            return;
        }
        $chatType = (string)($chat['type'] ?? '');
        if ($chatType !== 'private') {
            $this->logger->info('Игнорирую сообщение не из личного чата', ['chat_id' => $chatId, 'type' => $chatType]);
            return;
        }
        if (!$this->isAllowed($chatId)) {
            $this->logger->warning('Игнорирую сообщение из чата вне белого списка', ['chat_id' => $chatId]);
            return;
        }

        try {
            $this->route($message, $chatId);
        } catch (\Throwable $e) {
            $this->logger->error('Ошибка обработки сообщения', [
                'chat_id' => $chatId,
                'exception' => get_class($e),
                'error' => Text::truncate($e->getMessage(), 500),
            ]);
            try {
                $this->telegram->sendMessage($chatId, 'Не получилось обработать сообщение. Попробуйте ещё раз или напишите /help.');
            } catch (\Throwable) {
                // соединение с Telegram тоже недоступно — только лог
            }
        }
    }

    private function isAllowed(int $chatId): bool
    {
        $allowed = $this->config['allowed_chat_ids'] ?? [];
        if (!is_array($allowed)) {
            return false;
        }
        foreach ($allowed as $id) {
            if ((string)$id === (string)$chatId) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $message
     */
    private function route(array $message, int $chatId): void
    {
        $text = trim((string)($message['text'] ?? ''));

        if ($text !== '' && str_starts_with($text, '/')) {
            $this->handleCommand($text, $message, $chatId);
            return;
        }

        if (isset($message['contact']) && is_array($message['contact'])) {
            $this->handleContact($message['contact'], $chatId);
            return;
        }

        if (isset($message['photo']) && is_array($message['photo']) && $message['photo'] !== []) {
            $caption = trim((string)($message['caption'] ?? ''));
            $this->handlePhoto($message['photo'], $caption, $chatId);
            return;
        }

        if (isset($message['voice']) && is_array($message['voice'])) {
            $this->handleVoice($message['voice'], $chatId);
            return;
        }

        if ($text !== '') {
            $this->telegram->sendChatAction($chatId, 'typing');
            $reply = $this->orchestrator->handleTurn($chatId, $text, $text);
            $this->telegram->sendMessage($chatId, $reply);
            return;
        }

        if (isset($message['document']) || isset($message['audio']) || isset($message['video']) || isset($message['sticker']) || isset($message['animation'])) {
            $this->telegram->sendMessage(
                $chatId,
                'Такой тип файлов пока не поддерживается. Пришлите текст, голосовое, фото или контакт Telegram — или сохраните документ как заметку текстом.'
            );
            return;
        }

        $this->telegram->sendMessage(
            $chatId,
            "Поддерживаются:\n• текст и голосовые сообщения;\n• фото с подписью и без;\n• пересланные контакты Telegram.\n\nНапример: «Создай контакт: Иван Петров, +7 999 123-45-67» или «Встреча завтра в 15:00 с командой»."
        );
    }

    /**
     * @param array<string, mixed> $message
     */
    private function handleCommand(string $text, array $message, int $chatId): void
    {
        $parts = preg_split('/\s+/u', $text) ?: [];
        $command = strtolower((string)($parts[0] ?? ''));
        $command = explode('@', $command)[0];

        switch ($command) {
            case '/start':
            case '/help':
                $this->telegram->sendMessage($chatId, $this->helpText());
                return;
            case '/id':
                $from = is_array($message['from'] ?? null) ? $message['from'] : [];
                $reply = 'chat_id: ' . $chatId . "\nuser_id: " . (int)($from['id'] ?? $chatId);
                $this->telegram->sendMessage($chatId, $reply);
                return;
            case '/cancel':
                $draft = $this->state->getDraft($chatId);
                $this->state->clearDraft($chatId);
                $this->telegram->sendMessage(
                    $chatId,
                    $draft !== null ? 'Черновик отменён. Можно начать заново.' : 'Незавершённых черновиков нет.'
                );
                return;
            case '/reset':
                $this->state->clearHistory($chatId);
                $this->state->clearDraft($chatId);
                $this->telegram->sendMessage($chatId, 'История диалога и черновик очищены.');
                return;
            default:
                $this->telegram->sendMessage($chatId, "Неизвестная команда. Доступные: /help, /cancel, /reset, /id");
        }
    }

    private function helpText(): string
    {
        return "Я — ваш личный Telegram-ассистент. Умею:\n\n"
            . "• 💬 Понимать текст и голосовые (расшифровка через Whisper).\n"
            . "• 👤 Сохранять контакты в .vcf: «Создай контакт: Иван Петров, +7 999 123-45-67, ivan@example.com».\n"
            . "• 📅 Создавать встречи в .ics: «Встреча завтра в 15:00 с командой, на час».\n"
            . "• 🖼 Разбирать фото: извлечь контакт с визитки, прочитать текст, ответить на вопрос или сохранить заметку.\n"
            . "• 📇 Сохранять пересланные контакты Telegram.\n"
            . "• 📝 Сохранять заметки в .md.\n\n"
            . "Готовые файлы приходят документом в этот чат и сохраняются на сервере.\n"
            . "Команды: /help — помощь, /cancel — отменить черновик, /reset — очистить историю, /id — ваш chat_id.\n"
            . "Если каких-то данных не хватает, я задам уточняющий вопрос и продолжу после ответа.";
    }

    /**
     * @param array<string, mixed> $contact
     */
    private function handleContact(array $contact, int $chatId): void
    {
        $data = [
            'first_name' => trim((string)($contact['first_name'] ?? '')),
            'last_name' => trim((string)($contact['last_name'] ?? '')),
            'phones' => [],
            'telegram' => '',
            'note' => 'Пересланный контакт Telegram',
        ];
        $phone = trim((string)($contact['phone_number'] ?? ''));
        if ($phone !== '') {
            $data['phones'][] = $phone;
        }
        if (isset($contact['user_id']) && (int)$contact['user_id'] > 0) {
            $data['telegram'] = 'tg://user?id=' . (int)$contact['user_id'];
        }
        if (isset($contact['vcard']) && is_string($contact['vcard']) && $contact['vcard'] !== '') {
            // Сохраняем исходную vCard-строку в заметку, чтобы не потерять дополнительные поля.
            $data['note'] .= "\nИсходная vCard:\n" . Text::truncate($contact['vcard'], 1200);
        }

        // useDraft = false: пересланный контакт не должен смешиваться с текущим черновиком.
        $result = $this->tools->execute('create_contact', $data, $chatId, false);
        if (($result['status'] ?? '') === 'ok') {
            $this->telegram->sendMessage($chatId, (string)$result['message']);
        } else {
            $this->telegram->sendMessage($chatId, 'Не удалось сохранить контакт: ' . (string)($result['message'] ?? 'недостаточно данных.'));
        }
    }

    /**
     * @param list<array<string, mixed>> $photos
     */
    private function handlePhoto(array $photos, string $caption, int $chatId): void
    {
        $best = null;
        $bestArea = -1;
        foreach ($photos as $photo) {
            if (!is_array($photo) || empty($photo['file_id'])) {
                continue;
            }
            $area = (int)($photo['width'] ?? 0) * (int)($photo['height'] ?? 0);
            if ($area > $bestArea) {
                $bestArea = $area;
                $best = $photo;
            }
        }
        if ($best === null) {
            $this->telegram->sendMessage($chatId, 'Не удалось определить фото. Пришлите изображение ещё раз.');
            return;
        }

        $limit = (int)($this->config['limits']['max_photo_bytes'] ?? (10 * 1024 * 1024));
        $this->telegram->sendChatAction($chatId, 'typing');

        try {
            $file = $this->telegram->getFile((string)$best['file_id']);
            if (isset($file['file_size']) && (int)$file['file_size'] > $limit) {
                $this->telegram->sendMessage($chatId, 'Фото слишком большое (лимит ' . (int)($limit / 1024 / 1024) . ' МБ). Пришлите версию поменьше.');
                return;
            }
            $filePath = (string)$file['file_path'];
            $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                $ext = 'jpg';
            }
            $dest = $this->uploadsDir . '/' . $chatId . '-photo-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.' . $ext;
            $this->telegram->downloadFile($filePath, $dest);
            if (filesize($dest) > $limit) {
                @unlink($dest);
                $this->telegram->sendMessage($chatId, 'Фото слишком большое. Пришлите версию поменьше.');
                return;
            }
            $mime = 'image/jpeg';
            if (function_exists('finfo_open')) {
                $finfo = @finfo_open(FILEINFO_MIME_TYPE);
                if ($finfo !== false) {
                    $detected = @finfo_file($finfo, $dest);
                    finfo_close($finfo);
                    if (is_string($detected) && str_starts_with($detected, 'image/')) {
                        $mime = $detected;
                    }
                }
            }
            $analysis = $this->vision->analyze($dest, $mime, $caption);
        } catch (\Throwable $e) {
            $this->logger->error('Не удалось получить или разобрать фото', [
                'chat_id' => $chatId,
                'error' => Text::truncate($e->getMessage(), 400),
            ]);
            $this->telegram->sendMessage($chatId, 'Не удалось обработать фото. Попробуйте отправить его ещё раз или напишите текстом.');
            return;
        }

        $visible = $caption !== '' ? '🖼 Фото: ' . $caption : '🖼 Фото';
        $input = "Пользователь прислал фотографию.\n"
            . 'Подпись пользователя: ' . ($caption !== '' ? $caption : '(нет)') . "\n\n"
            . "Результат vision-анализа (JSON):\n" . Json::encode($analysis) . "\n\n"
            . 'Выполни действие по подписи и результату анализа. Если recommended_action = contact — вызови create_contact с полями из contact; '
            . 'если note — вызови save_note; если answer или read_text — ответь текстом; если unknown — коротко опиши изображение и спроси, что с ним сделать.';
        $reply = $this->orchestrator->handleTurn($chatId, $visible, $input);
        $this->telegram->sendMessage($chatId, $reply);
    }

    /**
     * @param array<string, mixed> $voice
     */
    private function handleVoice(array $voice, int $chatId): void
    {
        if (empty($voice['file_id'])) {
            $this->telegram->sendMessage($chatId, 'Не удалось получить голосовое сообщение. Запишите его ещё раз.');
            return;
        }
        $limit = (int)($this->config['limits']['max_voice_bytes'] ?? (20 * 1024 * 1024));
        $this->telegram->sendChatAction($chatId, 'typing');

        try {
            $file = $this->telegram->getFile((string)$voice['file_id']);
            if (isset($file['file_size']) && (int)$file['file_size'] > $limit) {
                $this->telegram->sendMessage($chatId, 'Голосовое сообщение слишком длинное. Запишите покороче.');
                return;
            }
            $filePath = (string)$file['file_path'];
            $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
            if (!in_array($ext, ['oga', 'ogg', 'opus', 'mp3', 'm4a', 'wav', 'flac'], true)) {
                $ext = 'oga';
            }
            $dest = $this->uploadsDir . '/' . $chatId . '-voice-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.' . $ext;
            $this->telegram->downloadFile($filePath, $dest);
            if (filesize($dest) > $limit) {
                @unlink($dest);
                $this->telegram->sendMessage($chatId, 'Голосовое сообщение слишком длинное. Запишите покороче.');
                return;
            }
            $mime = $ext === 'mp3' ? 'audio/mpeg' : ($ext === 'm4a' ? 'audio/mp4' : ($ext === 'wav' ? 'audio/wav' : 'audio/ogg'));
        } catch (\Throwable $e) {
            $this->logger->error('Не удалось скачать голосовое', [
                'chat_id' => $chatId,
                'error' => Text::truncate($e->getMessage(), 400),
            ]);
            $this->telegram->sendMessage($chatId, 'Не удалось получить голосовое сообщение. Попробуйте ещё раз.');
            return;
        }

        try {
            $transcript = $this->whisper->transcribe($dest, $mime, basename($dest));
        } catch (\Throwable $e) {
            $this->logger->error('Ошибка распознавания речи', [
                'chat_id' => $chatId,
                'error' => Text::truncate($e->getMessage(), 400),
            ]);
            $this->telegram->sendMessage($chatId, 'Не удалось распознать речь. Попробуйте записать ещё раз или напишите текстом.');
            return;
        }
        if ($transcript === '') {
            $this->telegram->sendMessage($chatId, 'Не удалось распознать речь — кажется, в записи нет слов. Попробуйте ещё раз.');
            return;
        }

        $this->telegram->sendChatAction($chatId, 'typing');
        $reply = $this->orchestrator->handleTurn($chatId, '🎤 ' . $transcript, $transcript);
        $this->telegram->sendMessage($chatId, $reply);
    }
}
