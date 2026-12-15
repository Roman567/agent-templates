<?php

declare(strict_types=1);

/**
 * Мок-сервер для интеграционных тестов (запускается через `php -S`).
 * Имитирует OpenAI-совместимый LLM, Anthropic, Whisper, Telegram Bot API и RSS-ленты.
 * Состояние (лог запросов, загруженные файлы, счётчики) хранится в MOCK_STATE_DIR.
 */

$stateDir = getenv('MOCK_STATE_DIR');
if (!is_string($stateDir) || $stateDir === '') {
    http_response_code(500);
    echo 'MOCK_STATE_DIR is not set';
    exit;
}
@mkdir($stateDir, 0777, true);
@mkdir($stateDir . '/uploads', 0777, true);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$raw = file_get_contents('php://input');
if (!is_string($raw)) {
    $raw = '';
}

function mock_respond(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function mock_raw(string $body, int $status = 200, string $contentType = 'application/xml; charset=utf-8', array $headers = []): never
{
    http_response_code($status);
    header('Content-Type: ' . $contentType);
    foreach ($headers as $name => $value) {
        header($name . ': ' . $value);
    }
    echo $body;
    exit;
}

function mock_log(string $stateDir, array $entry): void
{
    $entry['time'] = microtime(true);
    file_put_contents($stateDir . '/requests.jsonl', json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
}

function mock_stringify(mixed $content): string
{
    if (is_string($content)) {
        return $content;
    }
    if (is_array($content)) {
        $parts = [];
        foreach ($content as $part) {
            if (is_string($part)) {
                $parts[] = $part;
            } elseif (is_array($part) && isset($part['text'])) {
                $parts[] = (string)$part['text'];
            }
        }
        return implode("\n", $parts);
    }
    return '';
}

function mock_openai_text(string $content): array
{
    return [
        'id' => 'chatcmpl-mock',
        'object' => 'chat.completion',
        'created' => time(),
        'model' => 'mock-model',
        'choices' => [[
            'index' => 0,
            'message' => ['role' => 'assistant', 'content' => $content],
            'finish_reason' => 'stop',
        ]],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 10, 'total_tokens' => 20],
    ];
}

function mock_openai_empty(): array
{
    return [
        'id' => 'chatcmpl-mock',
        'object' => 'chat.completion',
        'created' => time(),
        'model' => 'mock-model',
        'choices' => [[
            'index' => 0,
            'message' => ['role' => 'assistant', 'content' => null, 'reasoning' => 'Модель израсходовала лимит на рассуждения.'],
            'finish_reason' => 'length',
        ]],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 10, 'total_tokens' => 20],
    ];
}

function mock_openai_tool(string $name, array $args): array
{
    return [
        'id' => 'chatcmpl-mock',
        'object' => 'chat.completion',
        'created' => time(),
        'model' => 'mock-model',
        'choices' => [[
            'index' => 0,
            'message' => [
                'role' => 'assistant',
                'content' => null,
                'tool_calls' => [[
                    'id' => 'call_' . bin2hex(random_bytes(4)),
                    'type' => 'function',
                    'function' => [
                        'name' => $name,
                        'arguments' => json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ],
                ]],
            ],
            'finish_reason' => 'tool_calls',
        ]],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 10, 'total_tokens' => 20],
    ];
}

// ------------------------------------------------------------------ reset
if ($uri === '/__reset' && $method === 'POST') {
    @file_put_contents($stateDir . '/requests.jsonl', '');
    @unlink($stateDir . '/critic_count.txt');
    @unlink($stateDir . '/copywriter_empty_count.txt');
    array_map('unlink', glob($stateDir . '/uploads/*') ?: []);
    mock_respond(['ok' => true]);
}

// Логируем все запросы (кроме самого reset).
$logEntry = [
    'method' => $method,
    'uri' => $uri,
    'query' => $_GET,
    'post' => $_POST,
    'raw' => $raw,
    'headers' => [
        'content_type' => $_SERVER['CONTENT_TYPE'] ?? '',
        'x_secret' => $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '',
    ],
];
if (!empty($_FILES)) {
    $logEntry['files'] = [];
    foreach ($_FILES as $field => $file) {
        $logEntry['files'][$field] = [
            'name' => is_array($file['name']) ? $file['name'] : (string)$file['name'],
            'size' => is_array($file['size']) ? $file['size'] : (int)$file['size'],
            'error' => is_array($file['error']) ? $file['error'] : (int)$file['error'],
        ];
    }
}
mock_log($stateDir, $logEntry);

// ------------------------------------------------------------------ RSS / Atom
if ($uri === '/feed.xml' && $method === 'GET') {
    $etag = '"feed-v1"';
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        mock_raw('', 304, 'application/rss+xml; charset=utf-8', ['ETag' => $etag]);
    }
    $now = time();
    $items = [
        [
            'title' => 'Новая нейросеть ускорила работу аналитиков',
            'link' => 'https://example.com/news/ai-1?utm_source=rss&utm_medium=feed',
            'desc' => '<![CDATA[<p>Компания представила <b>нейросеть</b>, которая помогает аналитикам быстрее готовить отчёты.</p>]]>',
            'ts' => $now - 3600,
        ],
        [
            'title' => 'Старая нейросеть установила рекорд',
            'link' => 'https://example.com/news/old',
            'desc' => 'Давно вышедшая новость про нейросети.',
            'ts' => $now - 5 * 86400,
        ],
        [
            'title' => 'Реклама: скидки на нейросети',
            'link' => 'https://example.com/news/ads',
            'desc' => 'Только сегодня скидки на нейросети!',
            'ts' => $now - 7200,
        ],
        [
            'title' => 'Рецепт домашнего борща',
            'link' => 'https://example.com/news/borscht',
            'desc' => 'Пошаговый рецепт борща со сметаной и чесноком.',
            'ts' => $now - 1800,
        ],
        [
            'title' => 'Новая нейросеть ускорила работу аналитиков',
            'link' => 'https://example.com/news/ai-1-copy',
            'desc' => 'Дубликат новости.',
            'ts' => $now - 3500,
        ],
    ];
    $xml = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>Test Feed</title><link>https://example.com/</link><description>Mock RSS</description>';
    foreach ($items as $item) {
        $xml .= '<item><title>' . htmlspecialchars($item['title'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</title>'
            . '<link>' . htmlspecialchars($item['link'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</link>'
            . '<description>' . $item['desc'] . '</description>'
            . '<pubDate>' . gmdate('D, d M Y H:i:s \G\M\T', $item['ts']) . '</pubDate>'
            . '<guid isPermaLink="false">guid-' . md5($item['link']) . '</guid></item>';
    }
    $xml .= '</channel></rss>';
    mock_raw($xml, 200, 'application/rss+xml; charset=utf-8', ['ETag' => $etag]);
}

if ($uri === '/atom.xml' && $method === 'GET') {
    $now = time();
    $xml = '<?xml version="1.0" encoding="utf-8"?><feed xmlns="http://www.w3.org/2005/Atom"><title>Test Atom</title><id>urn:test:atom</id><updated>' . gmdate('c', $now) . '</updated>'
        . '<entry><title>LLM помогает разработчикам</title><link rel="alternate" href="https://example.com/atom/llm"/><id>urn:test:llm</id><updated>' . gmdate('c', $now - 1800) . '</updated><summary>Новый инструмент на базе LLM ускоряет разработку.</summary></entry>'
        . '<entry><title>Без ссылки</title><id>urn:test:nolink</id><updated>' . gmdate('c', $now) . '</updated><summary>Запись без ссылки.</summary></entry>'
        . '</feed>';
    mock_raw($xml, 200, 'application/atom+xml; charset=utf-8');
}

// ------------------------------------------------------------------ Whisper
if ($uri === '/v1/audio/transcriptions' && $method === 'POST') {
    if (empty($_FILES['file']) || empty($_POST['model'])) {
        mock_respond(['error' => ['message' => 'file and model are required']], 400);
    }
    mock_respond(['text' => 'Создай встречу 20 декабря 2026 в 15:00 с командой']);
}

// ------------------------------------------------------------------ Anthropic mock
if ($uri === '/v1/messages' && $method === 'POST') {
    $req = json_decode($raw, true);
    $model = is_array($req) ? (string)($req['model'] ?? 'claude-mock') : 'claude-mock';
    mock_respond([
        'id' => 'msg_mock',
        'type' => 'message',
        'role' => 'assistant',
        'model' => $model,
        'content' => [['type' => 'text', 'text' => 'anthropic-ok']],
        'stop_reason' => 'end_turn',
        'usage' => ['input_tokens' => 10, 'output_tokens' => 2],
    ]);
}

// ------------------------------------------------------------------ OpenAI-compatible LLM
if ($uri === '/v1/chat/completions' && $method === 'POST') {
    $req = json_decode($raw, true);
    if (!is_array($req)) {
        mock_respond(['error' => ['message' => 'bad json']], 400);
    }
    $model = (string)($req['model'] ?? '');
    $messages = is_array($req['messages'] ?? null) ? $req['messages'] : [];
    $tools = is_array($req['tools'] ?? null) ? $req['tools'] : [];

    $system = '';
    $lastUser = '';
    foreach ($messages as $msg) {
        if (($msg['role'] ?? '') === 'system') {
            $system .= mock_stringify($msg['content'] ?? '') . "\n";
        }
    }
    for ($i = count($messages) - 1; $i >= 0; $i--) {
        if (($messages[$i]['role'] ?? '') === 'user') {
            $lastUser = mock_stringify($messages[$i]['content'] ?? '');
            break;
        }
    }
    $last = $messages[count($messages) - 1] ?? [];
    $lastRole = (string)($last['role'] ?? '');

    // ---- Vision
    if ($model === 'mock-vision') {
        $caption = '';
        if (preg_match('/Подпись пользователя к фото \(может быть пустой\):\s*(.+)/u', $lastUser, $cm)) {
            $caption = trim($cm[1]);
        }
        $lowerCaption = mb_strtolower($caption, 'UTF-8');
        if (str_contains($lowerCaption, 'заметк')) {
            $analysis = [
                'summary' => 'Фото с текстом рецепта.',
                'extracted_text' => 'Рецепт тестового блюда: ингредиенты и шаги.',
                'recommended_action' => 'note',
                'answer' => '',
                'contact' => [],
                'note' => ['title' => 'Рецепт', 'content' => 'Рецепт тестового блюда: ингредиенты и шаги.'],
            ];
        } elseif (str_contains($lowerCaption, '?')) {
            $analysis = [
                'summary' => 'Скриншот с тестовым текстом.',
                'extracted_text' => 'тестовый текст',
                'recommended_action' => 'answer',
                'answer' => 'На фото написано: тестовый текст.',
                'contact' => [],
                'note' => ['title' => '', 'content' => ''],
            ];
        } else {
            $analysis = [
                'summary' => 'Визитная карточка Марии Соколовой.',
                'extracted_text' => "Мария Соколова\nДиректор по закупкам\nКлиника «Вектор»\n+7 495 111-22-33\nm.sokolova@vektor.example",
                'recommended_action' => 'contact',
                'answer' => '',
                'contact' => [
                    'first_name' => 'Мария',
                    'last_name' => 'Соколова',
                    'org' => 'Клиника «Вектор»',
                    'title' => 'Директор по закупкам',
                    'phones' => ['+7 495 111-22-33'],
                    'emails' => ['m.sokolova@vektor.example'],
                    'website' => 'vektor.example',
                    'address' => '',
                    'telegram' => '',
                    'note' => '',
                ],
                'note' => ['title' => '', 'content' => ''],
            ];
        }
        mock_respond(mock_openai_text(json_encode($analysis, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
    }

    // ---- Orchestrator (tools present)
    if ($tools !== []) {
        if ($lastRole === 'tool') {
            $result = json_decode((string)($last['content'] ?? ''), true);
            if (is_array($result) && ($result['status'] ?? '') === 'ok') {
                $message = trim((string)($result['message'] ?? 'Готово.'));
                mock_respond(mock_openai_text('Готово: ' . $message));
            }
            if (is_array($result) && ($result['status'] ?? '') === 'needs_clarification') {
                mock_respond(mock_openai_text((string)($result['question'] ?? 'Уточните, пожалуйста.')));
            }
            $error = is_array($result) ? (string)($result['message'] ?? 'неизвестная ошибка') : 'неизвестная ошибка';
            mock_respond(mock_openai_text('Не получилось: ' . $error));
        }

        $lowerUser = mb_strtolower($lastUser, 'UTF-8');
        $pendingContact = str_contains($system, 'Тип: contact');
        $pendingEvent = str_contains($system, 'Тип: event');

        // Результат vision-анализа.
        if (str_contains($lowerUser, 'результат vision-анализа')) {
            if (preg_match('/"recommended_action"\s*:\s*"contact"/', $lastUser)) {
                mock_respond(mock_openai_tool('create_contact', [
                    'first_name' => 'Мария',
                    'last_name' => 'Соколова',
                    'org' => 'Клиника «Вектор»',
                    'title' => 'Директор по закупкам',
                    'phones' => ['+7 495 111-22-33'],
                    'emails' => ['m.sokolova@vektor.example'],
                    'website' => 'vektor.example',
                ]));
            }
            if (preg_match('/"recommended_action"\s*:\s*"note"/', $lastUser)) {
                mock_respond(mock_openai_tool('save_note', [
                    'title' => 'Рецепт',
                    'content' => 'Рецепт тестового блюда: ингредиенты и шаги.',
                ]));
            }
            if (preg_match('/"recommended_action"\s*:\s*"answer"/', $lastUser)) {
                mock_respond(mock_openai_text('На фото написано: тестовый текст.'));
            }
            if (preg_match('/"recommended_action"\s*:\s*"read_text"/', $lastUser)) {
                mock_respond(mock_openai_text('Текст с изображения: тестовый текст.'));
            }
            mock_respond(mock_openai_text('На фото — тестовый документ. Сохранить его как контакт, заметку или просто прочитать текст?'));
        }

        // Продолжение черновика встречи: пользователь уточнил время.
        if ($pendingEvent && preg_match('/15[:.]00/u', $lastUser)) {
            mock_respond(mock_openai_tool('create_event', ['start' => '2026-12-21 15:00']));
        }

        // Встречи.
        if (str_contains($lowerUser, 'встреч')) {
            if (preg_match('/15[:.]00|15 часов/u', $lowerUser)) {
                mock_respond(mock_openai_tool('create_event', [
                    'title' => 'Планёрка команды',
                    'start' => '2026-12-20 15:00',
                    'end' => '2026-12-20 16:00',
                    'location' => 'Переговорная «Москва»',
                    'description' => 'Обсудить запуск проекта.',
                    'reminder_minutes' => 30,
                ]));
            }
            mock_respond(mock_openai_tool('create_event', [
                'title' => 'Планёрка команды',
                'start' => '2026-12-21',
                'location' => 'Переговорная «Москва»',
            ]));
        }

        // Продолжение черновика контакта: пользователь прислал телефон.
        if ($pendingContact && preg_match('/\+?\d[\d\s\-()]{6,}/u', $lastUser)) {
            $phone = '+7 999 123-45-67';
            if (preg_match('/\+?\d[\d\s\-()]{6,}/u', $lastUser, $pm)) {
                $phone = trim($pm[0]);
            }
            mock_respond(mock_openai_tool('create_contact', [
                'phones' => [$phone],
                'emails' => ['ivan.petrov@example.com'],
                'org' => 'ООО «Пример»',
            ]));
        }

        // Контакты.
        if (str_contains($lowerUser, 'контакт') || str_contains($lowerUser, 'иван') || str_contains($lowerUser, 'петров')) {
            if (preg_match('/\+?\d[\d\s\-()]{6,}/u', $lastUser, $pm)) {
                mock_respond(mock_openai_tool('create_contact', [
                    'first_name' => 'Иван',
                    'last_name' => 'Петров',
                    'phones' => [trim($pm[0])],
                    'emails' => ['ivan.petrov@example.com'],
                    'org' => 'ООО «Пример»',
                ]));
            }
            mock_respond(mock_openai_tool('create_contact', [
                'first_name' => 'Иван',
                'last_name' => 'Петров',
            ]));
        }

        // Заметки.
        if (str_contains($lowerUser, 'заметк')) {
            mock_respond(mock_openai_tool('save_note', [
                'title' => 'Идея',
                'content' => 'Тестовый текст заметки для проверки.',
            ]));
        }

        mock_respond(mock_openai_text('Привет! Я на связи. Расскажите, что нужно сохранить.'));
    }

    // ---- Digest / role pipeline (no tools)
    if ($model === 'mock-bad') {
        mock_respond(mock_openai_text('извините, это не json'));
    }

    if (str_contains($system, 'редактор новостного дайджеста')) {
        $candidates = [];
        if (preg_match('/Материалы:\s*(\[.*\])\s*$/s', $lastUser, $m)) {
            $decoded = json_decode($m[1], true);
            if (is_array($decoded)) {
                $candidates = $decoded;
            }
        }
        if ($candidates === []) {
            mock_respond(mock_openai_text(json_encode(['overview' => 'Новых материалов нет.', 'items' => []], JSON_UNESCAPED_UNICODE)));
        }
        $first = $candidates[0];
        $summary = trim((string)($first['summary'] ?? ''));
        if ($summary === '') {
            $summary = 'Краткое описание материала.';
        }
        $payload = [
            'overview' => 'Главная тема дня — новые возможности ИИ для аналитиков.',
            'items' => [[
                'id' => (int)($first['id'] ?? 1),
                'title' => (string)($first['title'] ?? 'Материал'),
                'summary' => 'Краткое содержание: ' . $summary,
                'why_it_matters' => 'Это важно для принятия решений.',
            ]],
        ];
        mock_respond(mock_openai_text(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
    }

    // Роли конвейера.
    if (str_contains($lastUser, 'РОЛЬ: ИССЛЕДОВАТЕЛЬ')) {
        mock_respond(mock_openai_text("# Исследование: тест\n\nRESEARCH_ARTIFACT\n\n## Ключевые факты\n- Факт из брифа [Бриф]\n- Факт из файла [Файл: test.txt]\n\n## Ограничения и пробелы\n- Не указан бюджет."));
    }
    if (str_contains($lastUser, 'РОЛЬ: АНАЛИТИК')) {
        mock_respond(mock_openai_text("# Анализ: тест\n\nANALYST_ARTIFACT\n\n## Главная мысль\nАвтоматизация поддержки повышает скорость ответа.\n\n## Структура документа\n1. **Задача** — боль клиники.\n2. **Решение** — чат-бот."));
    }
    if (str_contains($lastUser, 'РОЛЬ: КОПИРАЙТЕР')) {
        $emptyMarker = str_contains($lastUser, 'EMPTY_FAIL') || str_contains($lastUser, 'EMPTY_RETRY');
        if ($emptyMarker) {
            $counterFile = $stateDir . '/copywriter_empty_count.txt';
            $count = (int)@file_get_contents($counterFile) + 1;
            file_put_contents($counterFile, (string)$count);
            if (str_contains($lastUser, 'EMPTY_FAIL') || $count === 1) {
                mock_respond(mock_openai_empty());
            }
        }
        $revision = 0;
        if (preg_match('/Номер доработки:\s*(\d+)/u', $lastUser, $m)) {
            $revision = (int)$m[1];
        }
        $doc = "# Коммерческое предложение\n\nCOPYWRITER_ARTIFACT\n\nВЕРСИЯ " . $revision . "\n\n"
            . "## Задача клиента\nСеть клиник хочет быстрее отвечать пациентам.\n\n"
            . "<script>alert('xss')</script>\n\n"
            . "## Этапы\n\n| Этап | Срок |\n| --- | --- |\n| Пилот | 2 недели |\n| Запуск | 1 месяц |\n\n"
            . "## Следующий шаг\nОбсудим детали на встрече.\n";
        if ($revision > 0) {
            $doc .= "\n## Сроки\nПилот — 2 недели, запуск — 1 месяц.\n";
        }
        mock_respond(mock_openai_text($doc));
    }
    if (str_contains($lastUser, 'РОЛЬ: КРИТИК')) {
        $counterFile = $stateDir . '/critic_count.txt';
        $count = (int)@file_get_contents($counterFile) + 1;
        file_put_contents($counterFile, (string)$count);
        if ($count === 1) {
            $verdict = [
                'verdict' => 'revise',
                'score' => 6,
                'summary' => 'Есть замечания к полноте документа.',
                'issues' => ['Не раскрыты сроки внедрения.'],
                'instructions' => 'Добавьте раздел о сроках и этапах.',
            ];
        } else {
            $verdict = [
                'verdict' => 'approve',
                'score' => 9,
                'summary' => 'Документ готов к отправке.',
                'issues' => [],
                'instructions' => '',
            ];
        }
        mock_respond(mock_openai_text(json_encode($verdict, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
    }

    mock_respond(mock_openai_text('mock-text-response'));
}

// ------------------------------------------------------------------ Telegram file download
if (preg_match('#^/file/bot[^/]+/(.+)$#', $uri, $m) && $method === 'GET') {
    $path = $m[1];
    if (str_contains($path, 'voice')) {
        mock_raw("OggS-mock-voice-bytes", 200, 'audio/ogg');
    }
    mock_raw("\xFF\xD8\xFF\xE0mock-jpeg-bytes", 200, 'image/jpeg');
}

// ------------------------------------------------------------------ Telegram Bot API methods
if (preg_match('#^/bot[^/]+/([A-Za-z]+)$#', $uri, $m) && $method === 'POST') {
    $apiMethod = $m[1];
    $params = $_POST;
    if ($params === [] && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $params = $decoded;
        }
    }
    switch ($apiMethod) {
        case 'getFile':
            $fileId = (string)($params['file_id'] ?? 'file');
            $path = str_starts_with($fileId, 'voice') ? 'voice/' . $fileId . '.oga' : 'photos/' . $fileId . '.jpg';
            mock_respond(['ok' => true, 'result' => ['file_id' => $fileId, 'file_size' => 128, 'file_path' => $path]]);

        case 'sendDocument':
            $saved = null;
            if (!empty($_FILES['document']) && is_uploaded_file($_FILES['document']['tmp_name'])) {
                $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)$_FILES['document']['name']) ?: 'file';
                $saved = $stateDir . '/uploads/' . uniqid('', true) . '-' . $safeName;
                move_uploaded_file($_FILES['document']['tmp_name'], $saved);
            }
            mock_respond(['ok' => true, 'result' => ['message_id' => random_int(100, 9999), 'saved_file' => $saved]]);

        case 'sendMessage':
            mock_respond(['ok' => true, 'result' => ['message_id' => random_int(100, 9999), 'chat' => ['id' => $params['chat_id'] ?? 0], 'text' => $params['text'] ?? '']]);

        case 'getMe':
            mock_respond(['ok' => true, 'result' => ['id' => 1, 'is_bot' => true, 'first_name' => 'Mock', 'username' => 'mock_bot']]);

        case 'getWebhookInfo':
            mock_respond(['ok' => true, 'result' => ['url' => 'https://example.test/webhook', 'pending_update_count' => 0]]);

        case 'sendChatAction':
        case 'setWebhook':
        case 'deleteWebhook':
            mock_respond(['ok' => true, 'result' => true]);

        default:
            mock_respond(['ok' => true, 'result' => true]);
    }
}

mock_respond(['error' => 'not_found', 'uri' => $uri], 404);
