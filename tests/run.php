<?php

declare(strict_types=1);

/**
 * Интеграционные и модульные тесты шаблонов. Чистый PHP, без Composer.
 * Запуск: php tests/run.php
 *
 * Тесты поднимают локальный мок-сервер и два встроенных сервера PHP
 * (webhook Telegram-ассистента и веб-форму ролевого конвейера).
 */

require_once dirname(__DIR__) . '/shared/bootstrap.php';

use RolePipeline\InputExtractor;
use RssDigest\Digest;
use RssDigest\RssFetcher;
use Shared\Env;
use Shared\Http;
use Shared\Ics;
use Shared\Json;
use Shared\JsonException;
use Shared\LlmClient;
use Shared\Logger;
use Shared\Markdown;
use Shared\TelegramClient;
use Shared\Text;
use Shared\UrlFetcher;
use Shared\Vcf;
use Shared\WhisperClient;
use TelegramAssistant\State;

$ROOT = dirname(__DIR__);
$TMP = sys_get_temp_dir() . '/at-tests-' . bin2hex(random_bytes(4));
mkdir($TMP, 0777, true);
$MOCK_DIR = $TMP . '/mock';
mkdir($MOCK_DIR, 0777, true);
$GLOBALS['ROOT'] = $ROOT;
$GLOBALS['TMP'] = $TMP;
$GLOBALS['MOCK_DIR'] = $MOCK_DIR;

$passed = 0;
$failed = 0;
$failures = [];

function test(string $name, callable $fn): void
{
    global $passed, $failed, $failures;
    try {
        $fn();
        $passed++;
        echo "  ✓ {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        $failures[] = $name . ': ' . $e->getMessage();
        echo "  ✗ {$name}\n      " . $e->getMessage() . "\n";
    }
}

function assertTrue(mixed $condition, string $message = 'Условие не выполнено'): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function assertSame(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(($message !== '' ? $message . ': ' : '') . 'ожидалось ' . var_export($expected, true) . ', получено ' . var_export($actual, true));
    }
}

function assertContains(string $needle, string $haystack, string $message = ''): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException(($message !== '' ? $message . ': ' : '') . 'не найдено «' . $needle . '» в ' . Text::truncate($haystack, 300));
    }
}

function assertNotContains(string $needle, string $haystack, string $message = ''): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException(($message !== '' ? $message . ': ' : '') . 'неожиданно найдено «' . $needle . '»');
    }
}

function assertThrows(callable $fn, string $messageContains = ''): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($messageContains !== '' && !str_contains($e->getMessage(), $messageContains)) {
            throw new RuntimeException('Исключение было, но текст не содержит «' . $messageContains . '»: ' . $e->getMessage());
        }
        return;
    }
    throw new RuntimeException('Ожидалось исключение, но его не было');
}

function freePort(): int
{
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$sock) {
        throw new RuntimeException('Не удалось найти свободный порт: ' . $errstr);
    }
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr((string)$name, strrpos((string)$name, ':') + 1);
}

/**
 * @param list<string> $cmd
 * @param array<string, string> $extraEnv
 * @return array{proc:resource, port:int, log:string}
 */
function startServer(array $cmd, int $port, array $extraEnv, string $logFile): array
{
    $baseEnv = getenv();
    if (!is_array($baseEnv)) {
        $baseEnv = [];
    }
    $env = array_merge($baseEnv, $extraEnv);
    $descriptors = [
        0 => ['file', '/dev/null', 'r'],
        1 => ['file', $logFile, 'a'],
        2 => ['file', $logFile, 'a'],
    ];
    $proc = proc_open($cmd, $descriptors, $pipes, $GLOBALS['ROOT'], $env);
    if (!is_resource($proc)) {
        throw new RuntimeException('Не удалось запустить сервер: ' . implode(' ', $cmd));
    }
    $deadline = microtime(true) + 6;
    while (microtime(true) < $deadline) {
        $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($fp) {
            fclose($fp);
            return ['proc' => $proc, 'port' => $port, 'log' => $logFile];
        }
        usleep(100000);
    }
    throw new RuntimeException('Сервер не поднялся на порту ' . $port . '. Лог: ' . @file_get_contents($logFile));
}

function mockReset(): void
{
    Http::request('POST', $GLOBALS['MOCK'] . '/__reset', ['timeout' => 10]);
}

/** @return list<array<string, mixed>> */
function mockLog(?string $uriSuffix = null): array
{
    $file = $GLOBALS['MOCK_DIR'] . '/requests.jsonl';
    $lines = is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
    $out = [];
    foreach ($lines as $line) {
        $row = json_decode($line, true);
        if (!is_array($row)) {
            continue;
        }
        if ($uriSuffix !== null && !str_ends_with((string)($row['uri'] ?? ''), $uriSuffix)) {
            continue;
        }
        $out[] = $row;
    }
    return $out;
}

/** @return array<string, mixed> */
function lastMock(string $uriSuffix): array
{
    $rows = mockLog($uriSuffix);
    if ($rows === []) {
        throw new RuntimeException('В мок-логе нет запроса ' . $uriSuffix);
    }
    return $rows[count($rows) - 1];
}

/** @return list<string> */
function mockUploadContents(string $fileNameSuffix): array
{
    $result = [];
    foreach (glob($GLOBALS['MOCK_DIR'] . '/uploads/*-' . $fileNameSuffix) ?: [] as $file) {
        $content = file_get_contents($file);
        if (is_string($content)) {
            $result[] = $content;
        }
    }
    return $result;
}

function httpReq(string $method, string $url, array $options = []): array
{
    return Http::request($method, $url, $options + ['timeout' => 30, 'connect_timeout' => 5]);
}

// ====================================================================== start servers
echo "Поднимаем тестовые серверы…\n";
$mockPort = freePort();
$GLOBALS['MOCK_PORT'] = $mockPort;
$GLOBALS['MOCK'] = 'http://127.0.0.1:' . $mockPort;
$mockServer = startServer([PHP_BINARY, '-S', '127.0.0.1:' . $mockPort, $ROOT . '/tests/mock_server.php'], $mockPort, [
    'MOCK_STATE_DIR' => $MOCK_DIR,
], $TMP . '/mock-server.log');

$pipePort = freePort();
$GLOBALS['PIPE_BASE'] = 'http://127.0.0.1:' . $pipePort;
$GLOBALS['PIPE_TOKEN'] = 'test-secret-token-1234567890';
$GLOBALS['PIPE_DATA'] = $TMP . '/pipeline-data';
$pipelineServer = startServer([PHP_BINARY, '-S', '127.0.0.1:' . $pipePort, '-t', $ROOT . '/role-pipeline/public'], $pipePort, [
    'AGENT_CONFIG_FILE' => $ROOT . '/role-pipeline/config.example.php',
    'PIPELINE_ACCESS_TOKEN' => $GLOBALS['PIPE_TOKEN'],
    'PIPELINE_DATA_DIR' => $GLOBALS['PIPE_DATA'],
    'LLM_PROVIDER' => 'openai',
    'LLM_BASE_URL' => $GLOBALS['MOCK'] . '/v1',
    'LLM_API_KEY' => 'test-key',
    'LLM_MODEL' => 'mock-model',
    'LLM_TIMEOUT' => '30',
    'APP_TIMEZONE' => 'Europe/Moscow',
], $TMP . '/pipeline-server.log');

$hookPort = freePort();
$GLOBALS['HOOK_BASE'] = 'http://127.0.0.1:' . $hookPort;
$GLOBALS['HOOK_SECRET'] = 'webhook-secret-123';
$GLOBALS['ASSISTANT_DATA'] = $TMP . '/assistant-data';
$hookServer = startServer([PHP_BINARY, '-S', '127.0.0.1:' . $hookPort, '-t', $ROOT . '/telegram-assistant/public'], $hookPort, [
    'AGENT_CONFIG_FILE' => $ROOT . '/telegram-assistant/config.example.php',
    'ASSISTANT_DATA_DIR' => $GLOBALS['ASSISTANT_DATA'],
    'ALLOWED_CHAT_IDS' => '777',
    'APP_TIMEZONE' => 'Europe/Moscow',
    'TELEGRAM_BOT_TOKEN' => 'TEST_TOKEN',
    'TELEGRAM_API_BASE' => $GLOBALS['MOCK'],
    'TELEGRAM_WEBHOOK_SECRET' => $GLOBALS['HOOK_SECRET'],
    'LLM_PROVIDER' => 'openai',
    'LLM_BASE_URL' => $GLOBALS['MOCK'] . '/v1',
    'LLM_API_KEY' => 'test-key',
    'LLM_MODEL' => 'mock-model',
    'LLM_VISION_MODEL' => 'mock-vision',
    'LLM_TIMEOUT' => '30',
    'WHISPER_BASE_URL' => $GLOBALS['MOCK'] . '/v1',
    'WHISPER_API_KEY' => 'test-key',
    'WHISPER_MODEL' => 'whisper-1',
    'WHISPER_LANGUAGE' => 'ru',
], $TMP . '/hook-server.log');

register_shutdown_function(static function () use ($mockServer, $pipelineServer, $hookServer): void {
    foreach ([$hookServer, $pipelineServer, $mockServer] as $server) {
        if (is_resource($server['proc'])) {
            proc_terminate($server['proc']);
            proc_close($server['proc']);
        }
    }
});

mockReset();

// ====================================================================== unit tests
echo "\nМодульные тесты:\n";

test('Env, Json, Text, Markdown', function () use ($TMP): void {
    $envFile = $TMP . '/test.env';
    file_put_contents($envFile, "AT_TEST_FOO=bar\nAT_TEST_QUOTED=\"hello world\"\nAT_TEST_COMMENT=value # comment\nexport AT_TEST_EXPORTED=1\n");
    Env::load($envFile);
    assertSame('bar', Env::get('AT_TEST_FOO'));
    assertSame('hello world', Env::get('AT_TEST_QUOTED'));
    assertSame('value', Env::get('AT_TEST_COMMENT'));
    assertSame('1', Env::get('AT_TEST_EXPORTED'));

    assertSame(['a' => 1], Json::decode("```json\n{\"a\":1,}\n```"));
    assertSame(['a' => ['b' => 2]], Json::decode('текст до {"a":{"b":2}} текст после'));
    assertThrows(static fn() => Json::decodeObject('[1,2]'), 'JSON-объект');

    assertSame('ivan-petrov-kp-2026', Text::slug('Иван Петров — КП 2026'));
    assertSame('Привет мир', Text::stripHtml('<p>Привет <b>мир</b></p><script>alert(1)</script>'));

    $html = Markdown::toHtml("# Заголовок\n\n**bold** и *it* и [ссылка](https://example.com)\n\n- один\n- два\n\n| A | B |\n| --- | --- |\n| 1 | 2 |\n\n<script>alert(1)</script>");
    assertContains('<h1>Заголовок</h1>', $html);
    assertContains('<strong>bold</strong>', $html);
    assertContains('<em>it</em>', $html);
    assertContains('<a href="https://example.com" target="_blank" rel="noopener noreferrer">ссылка</a>', $html);
    assertContains('<li>один</li>', $html);
    assertContains('<table>', $html);
    assertContains('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    assertNotContains('<script>', $html);
    assertNotContains('[ссылка](javascript:', Markdown::toHtml('[ссылка](javascript:alert(1))'));
});

test('Vcf: vCard 3.0, экранирование и свёртка строк', function (): void {
    $vcard = Vcf::build([
        'first_name' => 'Иван',
        'last_name' => 'Петров',
        'org' => 'ООО «Пример; тест»',
        'phones' => ['+7 999 123-45-67'],
        'emails' => ['ivan@example.com'],
        'note' => str_repeat('Очень длинная заметка о контакте, ', 6),
    ]);
    assertTrue(str_starts_with($vcard, "BEGIN:VCARD\r\nVERSION:3.0\r\n"));
    assertContains("N:Петров;Иван;;;\r\n", $vcard);
    assertContains("FN:Иван Петров\r\n", $vcard);
    assertContains("ORG:ООО «Пример\\; тест»\r\n", $vcard);
    assertContains("TEL;TYPE=CELL,VOICE:+7 999 123-45-67\r\n", $vcard);
    assertContains("EMAIL;TYPE=INTERNET:ivan@example.com\r\n", $vcard);
    assertTrue(str_ends_with($vcard, "END:VCARD\r\n"));
    assertContains("\r\n ", $vcard, 'длинные строки должны переноситься');
    foreach (explode("\r\n", $vcard) as $line) {
        assertTrue(strlen($line) <= 75, 'строка vCard длиннее 75 октетов: ' . strlen($line));
    }
});

test('Ics: встреча, часовой пояс, напоминание, all-day', function (): void {
    $ics = Ics::build([
        'title' => 'Встреча; тест, проверка',
        'start' => '2026-12-20 15:00',
        'end' => '2026-12-20 16:30',
        'location' => 'Москва',
        'description' => "Первая строка\nВторая строка",
        'reminder_minutes' => 30,
    ], new DateTimeZone('Europe/Moscow'));
    assertTrue(str_starts_with($ics, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n"));
    assertContains("DTSTART:20261220T120000Z\r\n", $ics);
    assertContains("DTEND:20261220T133000Z\r\n", $ics);
    assertContains("SUMMARY:Встреча\\; тест\\, проверка\r\n", $ics);
    assertContains("DESCRIPTION:Первая строка\\nВторая строка\r\n", $ics);
    assertContains("TRIGGER:-PT30M\r\n", $ics);
    assertContains("END:VCALENDAR\r\n", $ics);
    foreach (explode("\r\n", $ics) as $line) {
        assertTrue(strlen($line) <= 75, 'строка iCalendar длиннее 75 октетов: ' . strlen($line));
    }

    $allDay = Ics::build(['title' => 'Отпуск', 'start' => '2026-12-20', 'all_day' => true], new DateTimeZone('Europe/Moscow'));
    assertContains("DTSTART;VALUE=DATE:20261220\r\n", $allDay);
    assertContains("DTEND;VALUE=DATE:20261221\r\n", $allDay);

    $ru = Ics::build(['title' => 'Тест', 'start' => '20.12.2026 15:00'], new DateTimeZone('Europe/Moscow'));
    assertContains("DTSTART:20261220T120000Z\r\n", $ru);
    assertContains("DTEND:20261220T130000Z\r\n", $ru);

    $defaultAllDay = Ics::build(['title' => 'Событие на день', 'start' => '2026-12-20'], new DateTimeZone('Europe/Moscow'));
    assertContains("DTSTART;VALUE=DATE:20261220\r\n", $defaultAllDay);
    assertThrows(static fn() => Ics::build(['title' => 'Без времени', 'start' => '2026-12-20', 'all_day' => false]), 'время начала');
});

test('UrlFetcher: защита от SSRF и resolveUrl', function (): void {
    assertThrows(static fn() => UrlFetcher::fetch('http://127.0.0.1/x'), 'приватн');
    assertThrows(static fn() => UrlFetcher::assertPublicUrl('http://localhost/x'), 'Локальные');
    assertThrows(static fn() => UrlFetcher::assertPublicUrl('file:///etc/passwd'), 'http/https');
    assertThrows(static fn() => UrlFetcher::assertPublicUrl('http://[::1]/x'), 'приватн');
    assertThrows(static fn() => UrlFetcher::assertPublicUrl('http://10.0.0.5/x'), 'приватн');
    assertThrows(static fn() => UrlFetcher::assertPublicUrl('http://example.com:8080/x'), 'порты');
    assertTrue(UrlFetcher::isPublicIp('8.8.8.8'));
    assertTrue(!UrlFetcher::isPublicIp('127.0.0.1'));
    assertTrue(!UrlFetcher::isPublicIp('100.64.0.1'));
    assertTrue(!UrlFetcher::isPublicIp('::ffff:127.0.0.1'));
    assertTrue(!UrlFetcher::isPublicIp('fc00::1'));
    assertSame('https://example.com/a/d?y=2', UrlFetcher::resolveUrl('https://example.com/a/b/c?x=1', '../d?y=2'));
    assertSame('https://other.example/x', UrlFetcher::resolveUrl('https://example.com/a', '//other.example/x'));
});

test('InputExtractor: TXT, DOCX, неизвестный формат', function () use ($TMP): void {
    $txt = $TMP . '/note.txt';
    file_put_contents($txt, "Привет, мир!\r\nВторая строка");
    $res = InputExtractor::extract($txt, 'Заметка.txt');
    assertContains('Привет, мир!', $res['text']);
    assertSame('', $res['note']);

    $docx = $TMP . '/test.docx';
    $zip = new ZipArchive();
    assertTrue($zip->open($docx, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'не удалось создать docx');
    $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Привет</w:t></w:r></w:p><w:p><w:r><w:t>Мир</w:t></w:r></w:p></w:body></w:document>');
    $zip->close();
    $docxRes = InputExtractor::extract($docx, 'Документ.docx');
    assertContains("Привет\nМир", $docxRes['text']);

    $bin = $TMP . '/file.bin';
    file_put_contents($bin, 'binary');
    $binRes = InputExtractor::extract($bin, 'file.bin');
    assertSame('', $binRes['text']);
    assertContains('не поддерживается', $binRes['note']);
});

test('LlmClient: OpenAI tool-calling и Anthropic Messages (system, image, tools)', function (): void {
    mockReset();
    $llm = new LlmClient([
        'provider' => 'openai',
        'api_key' => 'test-key',
        'base_url' => $GLOBALS['MOCK'] . '/v1',
        'model' => 'mock-model',
        'temperature' => 0.2,
        'max_tokens' => 200,
        'timeout' => 20,
    ]);
    $tools = [[
        'type' => 'function',
        'function' => [
            'name' => 'create_contact',
            'description' => 'test',
            'parameters' => ['type' => 'object', 'properties' => ['first_name' => ['type' => 'string']]],
        ],
    ]];
    $res = $llm->chat([['role' => 'user', 'content' => 'Создай контакт Иван Петров']], ['tools' => $tools]);
    assertSame('create_contact', $res['tool_calls'][0]['name']);
    assertSame('Иван', $res['tool_calls'][0]['arguments']['first_name']);
    $req = json_decode((string)lastMock('/v1/chat/completions')['raw'], true);
    assertSame('auto', $req['tool_choice']);

    $anthropic = new LlmClient([
        'provider' => 'anthropic',
        'api_key' => 'test-key',
        'base_url' => $GLOBALS['MOCK'] . '/v1',
        'model' => 'claude-mock',
        'temperature' => 0.2,
        'max_tokens' => 200,
        'timeout' => 20,
    ]);
    $text = $anthropic->vision('Что на фото?', 'PNGDATA', 'image/png');
    assertSame('anthropic-ok', $text);
    $body = json_decode((string)lastMock('/v1/messages')['raw'], true);
    $blocks = $body['messages'][0]['content'];
    assertSame('Что на фото?', $blocks[0]['text']);
    assertSame('image', $blocks[1]['type']);
    assertSame('base64', $blocks[1]['source']['type']);
    assertSame('image/png', $blocks[1]['source']['media_type']);
    assertSame(base64_encode('PNGDATA'), $blocks[1]['source']['data']);

    $anthropic->chat([
        ['role' => 'system', 'content' => 'Ты ассистент'],
        ['role' => 'user', 'content' => 'Привет'],
        ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'create_contact', 'arguments' => '{"first_name":"Иван"}']]]],
        ['role' => 'tool', 'tool_call_id' => 'call_1', 'content' => '{"status":"ok"}'],
    ], ['tools' => $tools]);
    $body = json_decode((string)lastMock('/v1/messages')['raw'], true);
    assertSame('Ты ассистент', $body['system']);
    assertSame('tool_use', $body['messages'][1]['content'][0]['type']);
    assertSame('Иван', $body['messages'][1]['content'][0]['input']['first_name']);
    assertSame('tool_result', $body['messages'][2]['content'][0]['type']);
    assertSame('call_1', $body['messages'][2]['content'][0]['tool_use_id']);
    assertSame('create_contact', $body['tools'][0]['name']);
    assertSame('object', $body['tools'][0]['input_schema']['type']);
});

test('WhisperClient: multipart-запрос к /audio/transcriptions', function () use ($TMP): void {
    mockReset();
    $audio = $TMP . '/voice.oga';
    file_put_contents($audio, 'OggS-test');
    $whisper = new WhisperClient([
        'api_key' => 'test-key',
        'base_url' => $GLOBALS['MOCK'] . '/v1',
        'model' => 'whisper-1',
        'language' => 'ru',
        'timeout' => 20,
    ]);
    $text = $whisper->transcribe($audio, 'audio/ogg', 'voice.oga');
    assertSame('Создай встречу 20 декабря 2026 в 15:00 с командой', $text);
    $row = lastMock('/v1/audio/transcriptions');
    assertSame('whisper-1', $row['post']['model'] ?? null);
    assertSame('ru', $row['post']['language'] ?? null);
    assertTrue(!empty($row['files']['file']));
});

test('RssFetcher: RSS, Atom, 304 Not Modified', function (): void {
    mockReset();
    $fetcher = new RssFetcher(10, 'test-agent');
    $rss = $fetcher->fetch($GLOBALS['MOCK'] . '/feed.xml');
    assertSame(false, $rss['not_modified']);
    assertSame(5, count($rss['items']));
    assertContains('Новая нейросеть ускорила работу аналитиков', $rss['items'][0]['title']);
    assertTrue($rss['items'][0]['published'] !== null);
    $notModified = $fetcher->fetch($GLOBALS['MOCK'] . '/feed.xml', $rss['etag']);
    assertSame(true, $notModified['not_modified']);
    assertSame([], $notModified['items']);

    $atom = $fetcher->fetch($GLOBALS['MOCK'] . '/atom.xml');
    assertSame(1, count($atom['items']));
    assertSame('LLM помогает разработчикам', $atom['items'][0]['title']);
    assertSame('https://example.com/atom/llm', $atom['items'][0]['link']);
});

test('RSS-дайджест: полный цикл, дедупликация, состояние и fallback LLM', function () use ($TMP): void {
    mockReset();
    $dir = $TMP . '/rss-1';
    $makeConfig = static function (string $model) use ($dir): array {
        return [
            'timezone' => 'Europe/Moscow',
            'feeds' => [['name' => 'Test Feed', 'url' => $GLOBALS['MOCK'] . '/feed.xml']],
            'keywords' => ['нейросет', 'LLM'],
            'exclude_keywords' => ['реклам'],
            'max_items_per_feed' => 20,
            'max_age_hours' => 36,
            'max_candidates' => 20,
            'digest_size' => 5,
            'seen_ttl_days' => 30,
            'notify_when_empty' => true,
            'send_formats' => ['md', 'html'],
            'telegram' => ['token' => 'TEST_TOKEN', 'chat_id' => 777, 'api_base' => $GLOBALS['MOCK'], 'timeout' => 15],
            'llm' => ['provider' => 'openai', 'api_key' => 'test-key', 'base_url' => $GLOBALS['MOCK'] . '/v1', 'model' => $model, 'temperature' => 0.2, 'max_tokens' => 1500, 'timeout' => 30],
            'fetch' => ['timeout' => 10, 'user_agent' => 'test-agent'],
            'storage' => [
                'data_dir' => $dir,
                'state_file' => $dir . '/state.json',
                'reports_dir' => $dir . '/reports',
                'logs_dir' => $dir . '/logs',
                'lock_file' => $dir . '/run.lock',
            ],
            'prompts_dir' => $GLOBALS['ROOT'] . '/rss-digest/prompts',
        ];
    };
    $logger = new Logger($dir . '/logs', 'digest');
    $fetcher = new RssFetcher(10, 'test-agent');
    $telegram = new TelegramClient('TEST_TOKEN', $GLOBALS['MOCK'], 15);

    // dry-run ничего не отправляет и не пишет состояние.
    $dry = (new Digest($makeConfig('mock-model'), $fetcher, new LlmClient($makeConfig('mock-model')['llm']), $telegram, $logger))->run(true);
    assertSame('ok', $dry['status']);
    assertSame(1, $dry['items']);
    assertSame(false, $dry['sent']);
    assertTrue(!is_file($dir . '/state.json'));
    assertSame([], mockLog('/sendMessage'));
    assertContains('Новая нейросеть ускорила работу аналитиков', (string)$dry['markdown']);
    assertNotContains('Старая нейросеть', (string)$dry['markdown']);
    assertNotContains('Реклама', (string)$dry['markdown']);
    assertNotContains('Рецепт домашнего борща', (string)$dry['markdown']);
    assertContains('https://example.com/news/ai-1)', (string)$dry['markdown'], 'utm-метки должны удаляться из ссылки');
    assertNotContains('utm_source=rss', (string)$dry['markdown']);

    // Боевой запуск.
    $result = (new Digest($makeConfig('mock-model'), $fetcher, new LlmClient($makeConfig('mock-model')['llm']), $telegram, $logger))->run(false);
    assertSame('ok', $result['status']);
    assertSame(1, $result['items']);
    assertSame(true, $result['sent']);
    assertSame(2, count($result['reports']));
    assertTrue(is_file($dir . '/reports/' . $result['date'] . '-digest.md'));
    assertTrue(is_file($dir . '/reports/' . $result['date'] . '-digest.html'));
    $reportMd = (string)file_get_contents($dir . '/reports/' . $result['date'] . '-digest.md');
    assertContains('Почему это важно', $reportMd);
    assertContains('Главная тема дня — новые возможности ИИ для аналитиков.', $reportMd);

    $messages = mockLog('/sendMessage');
    assertSame(1, count($messages));
    $payload = json_decode((string)$messages[0]['raw'], true);
    assertContains('Дайджест за', (string)$payload['text']);
    assertContains('Новая нейросеть ускорила работу аналитиков', (string)$payload['text']);
    assertSame((string)777, (string)$payload['chat_id']);

    $docs = mockLog('/sendDocument');
    assertSame(2, count($docs));
    $names = array_map(static fn(array $r): string => (string)($r['files']['document']['name'] ?? ''), $docs);
    assertTrue((bool)array_filter($names, static fn(string $n): bool => str_ends_with($n, '.md')), 'нет .md-отчёта');
    assertTrue((bool)array_filter($names, static fn(string $n): bool => str_ends_with($n, '.html')), 'нет .html-отчёта');

    // Повторный запуск: лента отдаёт 304, повторной отправки материалов нет.
    $second = (new Digest($makeConfig('mock-model'), $fetcher, new LlmClient($makeConfig('mock-model')['llm']), $telegram, $logger))->run(false);
    assertSame('empty', $second['status']);
    assertSame(0, $second['items']);
    assertSame(1, $second['not_modified']);
    assertSame(2, count(mockLog('/sendMessage')));
    assertSame(2, count(mockLog('/sendDocument')));

    // Fallback: LLM вернул не-JSON — отчёт всё равно собирается.
    $fallbackDir = $TMP . '/rss-fallback';
    $dir = $fallbackDir;
    $fallbackConfig = $makeConfig('mock-bad');
    $fallbackConfig['storage']['data_dir'] = $fallbackDir;
    $fallbackConfig['storage']['state_file'] = $fallbackDir . '/state.json';
    $fallbackConfig['storage']['reports_dir'] = $fallbackDir . '/reports';
    $fallbackConfig['storage']['logs_dir'] = $fallbackDir . '/logs';
    $fallbackConfig['storage']['lock_file'] = $fallbackDir . '/run.lock';
    $fallback = (new Digest($fallbackConfig, $fetcher, new LlmClient($fallbackConfig['llm']), $telegram, new Logger($fallbackDir . '/logs', 'digest')))->run(false);
    assertSame('ok', $fallback['status']);
    assertSame(true, $fallback['fallback']);
    assertSame(1, $fallback['items']);
    assertContains('LLM недоступен', (string)$fallback['markdown']);
    assertContains('Новая нейросеть ускорила работу аналитиков', (string)$fallback['markdown']);
    assertTrue(is_file($fallbackDir . '/reports/' . $fallback['date'] . '-digest.md'));
});

// ====================================================================== Telegram assistant E2E
echo "\nTelegram-ассистент (webhook → мок Telegram/LLM/Whisper):\n";

function sendTelegramUpdate(array $update, ?string $secret = null): array
{
    return httpReq('POST', $GLOBALS['HOOK_BASE'] . '/webhook.php', [
        'headers' => ['X-Telegram-Bot-Api-Secret-Token' => $secret ?? $GLOBALS['HOOK_SECRET'], 'Content-Type' => 'application/json'],
        'body' => json_encode($update, JSON_UNESCAPED_UNICODE),
    ]);
}

function tgUpdateText(string $text, int $chatId = 777, int $messageId = 1): array
{
    return [
        'update_id' => random_int(1, 1000000),
        'message' => [
            'message_id' => $messageId,
            'from' => ['id' => $chatId, 'is_bot' => false, 'first_name' => 'Владелец'],
            'chat' => ['id' => $chatId, 'type' => 'private', 'first_name' => 'Владелец'],
            'date' => time(),
            'text' => $text,
        ],
    ];
}

function lastTelegramText(): string
{
    $row = lastMock('/sendMessage');
    $payload = json_decode((string)$row['raw'], true);
    return (string)($payload['text'] ?? '');
}

test('Telegram: health, проверка секрета и белого списка', function (): void {
    mockReset();
    $health = httpReq('GET', $GLOBALS['HOOK_BASE'] . '/index.php');
    assertSame(200, $health['status']);
    $healthJson = json_decode($health['body'], true);
    assertSame(true, $healthJson['ok'] ?? null);

    $bad = sendTelegramUpdate(tgUpdateText('Привет'), 'wrong-secret');
    assertSame(403, $bad['status']);

    $stranger = sendTelegramUpdate(tgUpdateText('Привет', 888));
    assertSame(200, $stranger['status']);
    assertSame('ok', trim($stranger['body']));
    assertSame([], mockLog('/sendMessage'), 'сообщения из чужого чата не должны обрабатываться');
});

test('Telegram: /start, /id, /help и /cancel', function (): void {
    mockReset();
    $res = sendTelegramUpdate(tgUpdateText('/start'));
    assertSame(200, $res['status']);
    assertContains('Я — ваш личный Telegram-ассистент', lastTelegramText());

    sendTelegramUpdate(tgUpdateText('/id'));
    assertContains('chat_id: 777', lastTelegramText());

    sendTelegramUpdate(tgUpdateText('/cancel'));
    assertContains('Незавершённых черновиков нет', lastTelegramText());

    sendTelegramUpdate(tgUpdateText('/help'));
    assertContains('Сохранять контакты в .vcf', lastTelegramText());
});

test('Telegram: контакт с уточняющим вопросом → черновик → .vcf', function (): void {
    mockReset();
    $res = sendTelegramUpdate(tgUpdateText('Создай контакт Иван Петров', 777, 10));
    assertSame('ok', trim($res['body']));
    $question = lastTelegramText();
    assertContains('уточните', mb_strtolower($question, 'UTF-8'));
    assertContains('телефон', mb_strtolower($question, 'UTF-8'));
    assertSame([], mockLog('/sendDocument'), 'до уточнения файл отправляться не должен');

    $state = new State($GLOBALS['ASSISTANT_DATA'] . '/assistant.sqlite');
    $draft = $state->getDraft(777);
    assertTrue($draft !== null && $draft['kind'] === 'contact', 'черновик контакта не сохранён');
    assertSame('Иван', $draft['data']['first_name'] ?? null);

    $res2 = sendTelegramUpdate(tgUpdateText('Телефон +7 999 123-45-67', 777, 11));
    assertSame('ok', trim($res2['body']));
    $docs = mockLog('/sendDocument');
    assertSame(1, count($docs));
    $fileName = (string)($docs[0]['files']['document']['name'] ?? '');
    assertTrue(str_ends_with($fileName, '.vcf'), 'ожидался .vcf, получено: ' . $fileName);
    assertSame('777', (string)($docs[0]['post']['chat_id'] ?? ''));
    $contents = mockUploadContents($fileName);
    assertTrue($contents !== [], 'мок не сохранил отправленный .vcf');
    $vcard = $contents[count($contents) - 1];
    assertContains('FN:Иван Петров', $vcard);
    assertContains('TEL;TYPE=CELL,VOICE:+7 999 123-45-67', $vcard);
    assertContains('EMAIL;TYPE=INTERNET:ivan.petrov@example.com', $vcard);
    assertContains('ORG:ООО «Пример»', $vcard);
    $final = lastTelegramText();
    assertContains('Готово', $final);
    assertContains('vcf', $final);
    assertTrue($state->getDraft(777) === null, 'черновик должен быть очищен после сохранения');
    $files = glob($GLOBALS['ASSISTANT_DATA'] . '/users/777/contacts/*.vcf') ?: [];
    assertSame(1, count($files), 'копия .vcf должна лежать в папке пользователя');
    assertContains('FN:Иван Петров', (string)file_get_contents($files[0]));
});

test('Telegram: встреча — уточнение времени, черновик, затем .ics', function (): void {
    mockReset();
    sendTelegramUpdate(tgUpdateText('Создай встречу завтра', 777, 20));
    $question = lastTelegramText();
    assertContains('время начала', $question);
    assertSame([], mockLog('/sendDocument'));

    sendTelegramUpdate(tgUpdateText('в 15:00', 777, 21));
    $docs = mockLog('/sendDocument');
    assertSame(1, count($docs));
    $fileName = (string)($docs[0]['files']['document']['name'] ?? '');
    assertTrue(str_ends_with($fileName, '.ics'), 'ожидался .ics');
    $contents = mockUploadContents($fileName);
    assertTrue($contents !== []);
    $ics = $contents[count($contents) - 1];
    assertContains("DTSTART:20261221T120000Z\r\n", $ics, '15:00 МСК = 12:00 UTC');
    assertContains("DTEND:20261221T130000Z\r\n", $ics);
    assertContains('SUMMARY:Планёрка команды', $ics);
    assertContains('LOCATION:Переговорная «Москва»', $ics);
    assertContains('BEGIN:VALARM', $ics);
    assertContains('Готово', lastTelegramText());
    $files = glob($GLOBALS['ASSISTANT_DATA'] . '/users/777/events/*.ics') ?: [];
    assertSame(1, count($files));
    $state = new State($GLOBALS['ASSISTANT_DATA'] . '/assistant.sqlite');
    assertTrue($state->getDraft(777) === null);
});

test('Telegram: пересланный контакт сохраняется в .vcf', function (): void {
    mockReset();
    $update = [
        'update_id' => 5001,
        'message' => [
            'message_id' => 30,
            'from' => ['id' => 777, 'is_bot' => false, 'first_name' => 'Владелец'],
            'chat' => ['id' => 777, 'type' => 'private'],
            'date' => time(),
            'contact' => [
                'phone_number' => '+7 495 000-00-00',
                'first_name' => 'Сергей',
                'last_name' => 'Волков',
                'user_id' => 12345,
            ],
        ],
    ];
    $res = sendTelegramUpdate($update);
    assertSame('ok', trim($res['body']));
    $docs = mockLog('/sendDocument');
    assertSame(1, count($docs));
    $fileName = (string)($docs[0]['files']['document']['name'] ?? '');
    assertTrue(str_ends_with($fileName, '.vcf'));
    $contents = mockUploadContents($fileName);
    $vcard = $contents[count($contents) - 1] ?? '';
    assertContains('FN:Сергей Волков', $vcard);
    assertContains('TEL;TYPE=CELL,VOICE:+7 495 000-00-00', $vcard);
    assertContains('X-TELEGRAM:tg://user?id=12345', $vcard);
    assertContains('Пересланный контакт Telegram', $vcard);
    assertContains('сохранён', lastTelegramText());
    assertSame([], mockLog('/v1/chat/completions'), 'пересланный контакт обрабатывается без LLM');
});

test('Telegram: фото с визитки → vision → .vcf', function (): void {
    mockReset();
    $update = [
        'update_id' => 5002,
        'message' => [
            'message_id' => 40,
            'from' => ['id' => 777, 'is_bot' => false, 'first_name' => 'Владелец'],
            'chat' => ['id' => 777, 'type' => 'private'],
            'date' => time(),
            'caption' => 'Извлеки контакт с визитки в .vcf',
            'photo' => [
                ['file_id' => 'photo-small', 'width' => 90, 'height' => 60, 'file_unique_id' => 'u1'],
                ['file_id' => 'photo1', 'width' => 900, 'height' => 600, 'file_unique_id' => 'u2'],
            ],
        ],
    ];
    sendTelegramUpdate($update);
    $vision = mockLog('/v1/chat/completions');
    assertTrue(count($vision) >= 2, 'ожидались вызовы vision и оркестратора');
    $docs = mockLog('/sendDocument');
    assertSame(1, count($docs));
    $fileName = (string)($docs[0]['files']['document']['name'] ?? '');
    assertTrue(str_ends_with($fileName, '.vcf'));
    $vcard = mockUploadContents($fileName)[0] ?? '';
    assertContains('FN:Мария Соколова', $vcard);
    assertContains('ORG:Клиника «Вектор»', $vcard);
    assertContains('TEL;TYPE=CELL,VOICE:+7 495 111-22-33', $vcard);
    assertContains('EMAIL;TYPE=INTERNET:m.sokolova@vektor.example', $vcard);
    assertContains('TITLE:Директор по закупкам', $vcard);
    assertContains('URL:https://vektor.example', $vcard);
});

test('Telegram: фото — вопрос и заметка', function (): void {
    mockReset();
    $photoMessage = static function (string $caption, string $fileId): array {
        return [
            'update_id' => random_int(1, 999999),
            'message' => [
                'message_id' => random_int(100, 999),
                'from' => ['id' => 777, 'is_bot' => false, 'first_name' => 'Владелец'],
                'chat' => ['id' => 777, 'type' => 'private'],
                'date' => time(),
                'caption' => $caption,
                'photo' => [['file_id' => $fileId, 'width' => 800, 'height' => 600, 'file_unique_id' => 'u']],
            ],
        ];
    };

    sendTelegramUpdate($photoMessage('Что написано на фото?', 'photo2'));
    assertContains('На фото написано: тестовый текст.', lastTelegramText());
    assertSame([], mockLog('/sendDocument'), 'на вопрос по фото не нужно создавать файл');

    sendTelegramUpdate($photoMessage('Сохрани как заметку', 'photo3'));
    $docs = mockLog('/sendDocument');
    assertSame(1, count($docs));
    $fileName = (string)($docs[0]['files']['document']['name'] ?? '');
    assertTrue(str_ends_with($fileName, '.md'), 'ожидалась заметка .md');
    $note = mockUploadContents($fileName)[0] ?? '';
    assertContains('# Рецепт', $note);
    assertContains('Рецепт тестового блюда', $note);
    assertContains('Готово', lastTelegramText());
});

test('Telegram: голосовое → Whisper → оркестратор → .ics', function (): void {
    mockReset();
    $update = [
        'update_id' => 5003,
        'message' => [
            'message_id' => 50,
            'from' => ['id' => 777, 'is_bot' => false, 'first_name' => 'Владелец'],
            'chat' => ['id' => 777, 'type' => 'private'],
            'date' => time(),
            'voice' => ['file_id' => 'voice1', 'file_unique_id' => 'vu1', 'duration' => 3, 'mime_type' => 'audio/ogg'],
        ],
    ];
    sendTelegramUpdate($update);
    $whisper = mockLog('/v1/audio/transcriptions');
    assertSame(1, count($whisper));
    $docs = mockLog('/sendDocument');
    assertSame(1, count($docs));
    $fileName = (string)($docs[0]['files']['document']['name'] ?? '');
    assertTrue(str_ends_with($fileName, '.ics'));
    $ics = mockUploadContents($fileName)[0] ?? '';
    assertContains('SUMMARY:Планёрка команды', $ics);
    assertContains("DTSTART:20261220T120000Z\r\n", $ics);
});

// ====================================================================== Pipeline E2E
echo "\nРолевой конвейер (HTTP-форма → роли → артефакты → HTML/MD):\n";

test('Pipeline: вход по токену, CSRF, форма и создание задачи', function () use ($TMP): void {
    mockReset();
    $base = $GLOBALS['PIPE_BASE'];

    $loginPage = httpReq('GET', $base . '/');
    assertSame(200, $loginPage['status']);
    assertContains('Вход в ролевой конвейер', $loginPage['body']);

    $badLogin = httpReq('POST', $base . '/?action=login', ['form' => ['token' => 'wrong']]);
    assertSame(401, $badLogin['status']);
    assertContains('Неверный токен', $badLogin['body']);

    $login = httpReq('POST', $base . '/?action=login', ['form' => ['token' => $GLOBALS['PIPE_TOKEN']]]);
    assertSame(303, $login['status']);
    $setCookie = (string)($login['headers']['set-cookie'] ?? '');
    assertContains('role_pipeline_auth=', $setCookie);
    $cookie = explode(';', $setCookie)[0];
    $GLOBALS['PIPE_COOKIE'] = $cookie;

    $form = httpReq('GET', $base . '/', ['headers' => ['Cookie' => $cookie]]);
    assertSame(200, $form['status']);
    assertContains('Документ, который пишут', $form['body']);
    if (!preg_match('/name="csrf" value="([a-f0-9]+)"/', $form['body'], $m)) {
        throw new RuntimeException('Не найден CSRF-токен в форме');
    }
    $GLOBALS['PIPE_CSRF'] = $m[1];

    // Токен в query-параметре тоже работает (устанавливает cookie и убирает себя из URL).
    $tokenLogin = httpReq('GET', $base . '/?token=' . rawurlencode($GLOBALS['PIPE_TOKEN']));
    assertSame(303, $tokenLogin['status']);
    assertContains('role_pipeline_auth=', (string)($tokenLogin['headers']['set-cookie'] ?? ''));

    // Валидация: пустая тема.
    $empty = httpReq('POST', $base . '/?action=create', [
        'headers' => ['Cookie' => $cookie],
        'multipart' => ['csrf' => $GLOBALS['PIPE_CSRF'], 'topic' => '', 'doc_type' => 'Коммерческое предложение', 'brief' => ''],
    ]);
    assertSame(422, $empty['status']);
    assertContains('Укажите тему документа', $empty['body']);
});

test('Pipeline: полный цикл ролей, доработка критиком, артефакты и скачивание', function () use ($TMP): void {
    $base = $GLOBALS['PIPE_BASE'];
    $cookie = $GLOBALS['PIPE_COOKIE'];
    $csrf = $GLOBALS['PIPE_CSRF'];
    mockReset();

    $attachment = $TMP . '/brief-extra.txt';
    file_put_contents($attachment, 'Дополнительный факт из файла: 12 клиник и 40 000 пациентов в год.');

    $create = httpReq('POST', $base . '/?action=create', [
        'headers' => ['Cookie' => $cookie],
        'multipart' => [
            'csrf' => $csrf,
            'topic' => 'КП на внедрение чат-бота для сети клиник «Здоровье»',
            'doc_type' => 'Коммерческое предложение',
            'brief' => 'Клиент — сеть частных клиник, 12 филиалов. Нужно КП для руководства: снизить нагрузку на колл-центр и ускорить запись пациентов. Бюджет и сроки не раскрыты.',
            'urls' => 'http://127.0.0.1/page.html',
            'attachments[0]' => new CURLFile($attachment, 'text/plain', 'brief-extra.txt'),
        ],
    ]);
    assertSame(303, $create['status'], 'ожидался редирект на страницу задачи: ' . Text::truncate($create['body'], 300));
    $location = (string)($create['headers']['location'] ?? '');
    assertTrue((bool)preg_match('/action=job&id=([a-f0-9]{16})/', $location, $m), 'в Location нет id задачи: ' . $location);
    $jobId = $m[1];
    $GLOBALS['PIPE_JOB_ID'] = $jobId;

    // Страница задачи.
    $jobPage = httpReq('GET', $base . '/?action=job&id=' . $jobId, ['headers' => ['Cookie' => $cookie]]);
    assertSame(200, $jobPage['status']);
    assertContains('data-job-id="' . $jobId . '"', $jobPage['body']);
    assertContains('assets/app.js', $jobPage['body']);

    // Без cookie state/tick недоступны.
    $unauthState = httpReq('GET', $base . '/?action=state&id=' . $jobId);
    assertSame(401, $unauthState['status']);
    $unauthDownload = httpReq('GET', $base . '/?action=download&id=' . $jobId . '&format=md');
    assertSame(401, $unauthDownload['status']);
    assertNotContains('COPYWRITER_ARTIFACT', $unauthDownload['body']);

    // Неверный CSRF.
    $badCsrf = httpReq('POST', $base . '/?action=tick&id=' . $jobId, [
        'headers' => ['Cookie' => $cookie],
        'form' => ['csrf' => 'bad', 'id' => $jobId],
    ]);
    assertSame(419, $badCsrf['status']);

    $post = static function (string $action) use ($base, $jobId, $cookie, $csrf): array {
        $res = httpReq('POST', $base . '/?action=' . $action . '&id=' . $jobId, [
            'headers' => ['Cookie' => $cookie],
            'form' => ['csrf' => $csrf, 'id' => $jobId],
        ]);
        assertSame(200, $res['status'], $action . ' вернул HTTP ' . $res['status'] . ': ' . Text::truncate($res['body'], 300));
        $json = json_decode($res['body'], true);
        if (!is_array($json) || ($json['ok'] ?? false) !== true) {
            throw new RuntimeException('Некорректный JSON от ' . $action . ': ' . Text::truncate($res['body'], 300));
        }
        return $json;
    };

    $phases = [];
    $finalJob = null;
    for ($i = 0; $i < 15; $i++) {
        $json = $post('tick');
        $job = $json['job'];
        $phases[] = $job['phase'];
        if ($job['status'] === 'done' || $job['status'] === 'failed') {
            $finalJob = $job;
            break;
        }
    }
    assertTrue($finalJob !== null, 'конвейер не завершился за 15 шагов');
    assertSame('done', $finalJob['status'], 'конвейер упал: ' . (string)($finalJob['error'] ?? ''));
    assertSame(
        ['researcher', 'analyst', 'copywriter', 'critic', 'copywriter', 'critic', 'done'],
        $phases,
        'неожиданная последовательность этапов'
    );
    assertSame(1, $finalJob['revision']);
    assertSame(2, $finalJob['max_revisions']);
    assertTrue(is_array($finalJob['links']) && isset($finalJob['links']['md'], $finalJob['links']['html'], $finalJob['links']['view']));
    assertSame(6, count($finalJob['artifacts']), 'ожидалось 6 артефактов: исследователь, аналитик, 2 копирайтера, 2 критика');

    $roles = array_map(static fn(array $a): string => $a['role_key'], $finalJob['artifacts']);
    assertSame(['researcher', 'analyst', 'copywriter', 'critic', 'copywriter', 'critic'], $roles);
    assertSame('revise', $finalJob['artifacts'][3]['verdict']);
    assertSame('approve', $finalJob['artifacts'][5]['verdict']);
    assertContains('RESEARCH_ARTIFACT', $finalJob['artifacts'][0]['html']);
    assertContains('ANALYST_ARTIFACT', $finalJob['artifacts'][1]['html']);
    assertContains('ВЕРСИЯ 0', $finalJob['artifacts'][2]['html']);
    assertContains('ВЕРСИЯ 1', $finalJob['artifacts'][4]['html']);
    assertContains('Добавьте раздел о сроках', $finalJob['artifacts'][3]['html']);
    assertContains('&lt;script&gt;alert', $finalJob['artifacts'][4]['html']);
    assertNotContains('<script>alert', $finalJob['artifacts'][4]['html']);
    assertSame([], $finalJob['input_notes'], 'TXT-файл должен разобраться без ошибок');
    assertSame(1, count($finalJob['attachments']));
    assertTrue(count($finalJob['source_notes']) >= 1, 'должна быть заметка о заблокированной ссылке');
    assertContains('не загружена', implode(' ', $finalJob['source_notes']));
    assertContains('приватн', mb_strtolower(implode(' ', $finalJob['source_notes']), 'UTF-8'));

    // state возвращает то же состояние.
    $stateRes = httpReq('GET', $base . '/?action=state&id=' . $jobId, ['headers' => ['Cookie' => $cookie]]);
    assertSame(200, $stateRes['status']);
    $stateJson = json_decode($stateRes['body'], true);
    assertSame('done', $stateJson['job']['status'] ?? null);
    assertSame(6, count($stateJson['job']['artifacts'] ?? []));

    // Готовый HTML для просмотра/печати.
    $view = httpReq('GET', $base . '/?action=view&id=' . $jobId, ['headers' => ['Cookie' => $cookie]]);
    assertSame(200, $view['status']);
    assertContains('Печать / сохранить PDF', $view['body']);
    assertContains('ВЕРСИЯ 1', $view['body']);
    assertNotContains('ВЕРСИЯ 0', $view['body']);
    assertContains('&lt;script&gt;alert', $view['body']);
    assertNotContains('<script>alert', $view['body']);
    assertContains('<table>', $view['body']);
    assertContains('Сроки', $view['body']);

    // Скачивание .md.
    $download = httpReq('GET', $base . '/?action=download&id=' . $jobId . '&format=md', ['headers' => ['Cookie' => $cookie]]);
    assertSame(200, $download['status']);
    assertContains('attachment; filename="', (string)($download['headers']['content-disposition'] ?? ''));
    assertContains('text/markdown', (string)($download['headers']['content-type'] ?? ''));
    assertContains('COPYWRITER_ARTIFACT', $download['body']);
    assertContains('ВЕРСИЯ 1', $download['body']);
    assertNotContains('ВЕРСИЯ 0', $download['body']);

    // Скачивание .html.
    $downloadHtml = httpReq('GET', $base . '/?action=download&id=' . $jobId . '&format=html', ['headers' => ['Cookie' => $cookie]]);
    assertSame(200, $downloadHtml['status']);
    assertContains('<!DOCTYPE html>', $downloadHtml['body']);
    assertContains('ВЕРСИЯ 1', $downloadHtml['body']);

    // После завершения tick ничего не делает.
    $after = $post('tick');
    assertSame('done', $after['job']['status']);
    assertSame(6, count($after['job']['artifacts']));

    // Несуществующая/некорректная задача.
    $notFound = httpReq('GET', $base . '/?action=job&id=../../etc/passwd', ['headers' => ['Cookie' => $cookie]]);
    assertSame(404, $notFound['status']);
    $tickMissing = httpReq('POST', $base . '/?action=tick&id=0123456789abcdef', [
        'headers' => ['Cookie' => $cookie],
        'form' => ['csrf' => $csrf, 'id' => '0123456789abcdef'],
    ]);
    assertSame(404, $tickMissing['status']);

    // На диске есть все артефакты и финальные файлы.
    $jobDir = $GLOBALS['PIPE_DATA'] . '/jobs/' . $jobId;
    assertTrue(is_file($jobDir . '/final/document.md'));
    assertTrue(is_file($jobDir . '/final/document.html'));
    assertTrue(is_file($jobDir . '/artifacts/01-researcher.md'));
    assertTrue(is_file($jobDir . '/artifacts/02-analyst.md'));
    assertTrue(is_file($jobDir . '/artifacts/03-copywriter-v0.md'));
    assertTrue(is_file($jobDir . '/artifacts/03-copywriter-v1.md'));
    assertTrue(is_file($jobDir . '/artifacts/04-critic-v0.json'));
    assertTrue(is_file($jobDir . '/artifacts/04-critic-v1.md'));
    assertTrue(is_file($jobDir . '/inputs/sources.md'));
    assertTrue(is_file($jobDir . '/inputs/attachment-1.txt'));
});

test('Pipeline: пустой ответ reasoning-модели — повтор с увеличенным лимитом и понятная ошибка', function (): void {
    $base = $GLOBALS['PIPE_BASE'];
    $cookie = $GLOBALS['PIPE_COOKIE'];
    $csrf = $GLOBALS['PIPE_CSRF'];

    $createJob = static function (string $topic, string $brief) use ($base, $cookie, $csrf): string {
        $res = httpReq('POST', $base . '/?action=create', [
            'headers' => ['Cookie' => $cookie],
            'multipart' => ['csrf' => $csrf, 'topic' => $topic, 'doc_type' => 'Коммерческое предложение', 'brief' => $brief],
        ]);
        assertSame(303, $res['status'], 'не удалось создать задачу: ' . Text::truncate($res['body'], 300));
        $loc = (string)($res['headers']['location'] ?? '');
        if (!preg_match('/id=([a-f0-9]{16})/', $loc, $m)) {
            throw new RuntimeException('В Location нет id: ' . $loc);
        }
        return $m[1];
    };
    $tick = static function (string $id) use ($base, $cookie, $csrf): array {
        $res = httpReq('POST', $base . '/?action=tick&id=' . $id, [
            'headers' => ['Cookie' => $cookie],
            'form' => ['csrf' => $csrf, 'id' => $id],
        ]);
        assertSame(200, $res['status']);
        $json = json_decode($res['body'], true);
        return is_array($json) ? $json['job'] : [];
    };

    // Первый вызов копирайтера возвращает пустой content (как reasoning-модель при нехватке токенов),
    // повторный — нормальный документ. Задача должна завершиться успешно.
    mockReset();
    $retryId = $createJob('EMPTY_RETRY: КП на внедрение чат-бота', 'Сеть клиник из 12 филиалов, бюджет не раскрыт.');
    $job = [];
    for ($i = 0; $i < 15; $i++) {
        $job = $tick($retryId);
        if (in_array($job['status'] ?? '', ['done', 'failed'], true)) {
            break;
        }
    }
    assertSame('done', $job['status'] ?? null, 'после повтора задача должна завершиться: ' . (string)($job['error'] ?? ''));
    assertSame(6, count($job['artifacts'] ?? []));
    $copyCalls = array_values(array_filter(mockLog('/v1/chat/completions'), static function (array $row): bool {
        $raw = json_decode((string)$row['raw'], true);
        $text = json_encode($raw['messages'] ?? [], JSON_UNESCAPED_UNICODE);
        return is_string($text) && str_contains($text, 'РОЛЬ: КОПИРАЙТЕР') && str_contains($text, 'EMPTY_RETRY');
    }));
    assertTrue(count($copyCalls) >= 3, 'ожидались пустой вызов копирайтера, повтор и доработка');
    $firstReq = json_decode((string)$copyCalls[0]['raw'], true);
    $secondReq = json_decode((string)$copyCalls[1]['raw'], true);
    assertTrue((int)($secondReq['max_tokens'] ?? 0) > (int)($firstReq['max_tokens'] ?? 0), 'на повторе должен увеличиваться max_tokens');

    // Если модель всегда возвращает пустой ответ — задача падает с понятным сообщением, а не с пустым документом.
    mockReset();
    $failId = $createJob('EMPTY_FAIL: КП на внедрение чат-бота', 'Сеть клиник из 12 филиалов, бюджет не раскрыт.');
    $job = [];
    for ($i = 0; $i < 15; $i++) {
        $job = $tick($failId);
        if (in_array($job['status'] ?? '', ['done', 'failed'], true)) {
            break;
        }
    }
    assertSame('failed', $job['status'] ?? null);
    assertSame('copywriter', $job['phase'] ?? null);
    $error = (string)($job['error'] ?? '');
    assertContains('пустой ответ', $error);
    assertContains('лимит токенов', $error);
    assertContains('PIPELINE_*_MAX_TOKENS', $error);
    assertSame(2, count($job['artifacts'] ?? []));
    assertTrue(!is_file($GLOBALS['PIPE_DATA'] . '/jobs/' . $failId . '/final/document.md'), 'пустой документ не должен сохраняться как готовый');
});

// ====================================================================== summary
echo "\nИтого: {$passed} успешно, {$failed} с ошибками.\n";
if ($failed > 0) {
    echo "Ошибки:\n";
    foreach ($failures as $failure) {
        echo "  - {$failure}\n";
    }
}
exit($failed > 0 ? 1 : 0);
