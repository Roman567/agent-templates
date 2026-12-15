<?php

declare(strict_types=1);

/**
 * Проверка настройки трёх шаблонов без раскрытия секретов.
 *
 * Запуск из корня репозитория:
 *   php .opencode/skills/agent-setup/scripts/check.php
 *   php .opencode/skills/agent-setup/scripts/check.php --live   # + платные/сетевые проверки LLM и Telegram
 *
 * Для каждого агента берётся <agent>/config.php и <agent>/.env.
 * Можно переопределить путями (удобно для тестов):
 *   CHECK_TELEGRAM_CONFIG, CHECK_TELEGRAM_ENV, CHECK_RSS_CONFIG, CHECK_RSS_ENV,
 *   CHECK_PIPELINE_CONFIG, CHECK_PIPELINE_ENV
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$root = dirname(__DIR__, 4);
require_once $root . '/shared/bootstrap.php';

use Shared\Config;
use Shared\Filesystem;
use Shared\LlmClient;
use Shared\TelegramClient;

$args = array_slice($argv, 1);
if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
    echo "Использование: php .opencode/skills/agent-setup/scripts/check.php [--live]\n";
    exit(0);
}
$live = in_array('--live', $args, true);

$errors = [];
$warnings = [];

function out(string $level, string $message): void
{
    $prefix = match ($level) {
        'ok' => '  [OK]   ',
        'warn' => '  [WARN] ',
        'err' => '  [ERR]  ',
        'info' => '  [i]    ',
        default => '         ',
    };
    echo $prefix . $message . "\n";
}

function fail(string $message): void
{
    global $errors;
    $errors[] = $message;
    out('err', $message);
}

function warn(string $message): void
{
    global $warnings;
    $warnings[] = $message;
    out('warn', $message);
}

function ok(string $message): void
{
    out('ok', $message);
}

function checkWritable(string $dir, string $label): bool
{
    try {
        Filesystem::ensureDir($dir, 0700);
    } catch (Throwable $e) {
        fail($label . ': не удалось создать каталог ' . $dir . ' — ' . $e->getMessage());
        return false;
    }
    if (!is_writable($dir)) {
        fail($label . ': каталог недоступен для записи — ' . $dir);
        return false;
    }
    $probe = rtrim($dir, '/') . '/.write-test-' . bin2hex(random_bytes(3));
    if (@file_put_contents($probe, 'ok') === false) {
        fail($label . ': не удалось записать тестовый файл в ' . $dir);
        return false;
    }
    @unlink($probe);
    return true;
}

function checkLlmConfig(array $llm, string $agent): void
{
    $provider = strtolower(trim((string)($llm['provider'] ?? '')));
    if (!in_array($provider, ['openai', 'anthropic'], true)) {
        fail($agent . ': LLM_PROVIDER должен быть openai или anthropic');
    } else {
        ok($agent . ': провайдер LLM — ' . $provider);
    }
    if (trim((string)($llm['api_key'] ?? '')) === '') {
        fail($agent . ': не задан LLM_API_KEY');
    } else {
        ok($agent . ': LLM_API_KEY задан');
    }
    if (trim((string)($llm['model'] ?? '')) === '') {
        fail($agent . ': не задана модель LLM (LLM_MODEL)');
    } else {
        ok($agent . ': модель LLM — ' . (string)$llm['model']);
    }
    $base = trim((string)($llm['base_url'] ?? ''));
    if ($base !== '' && !preg_match('#^https?://#i', $base)) {
        fail($agent . ': LLM_BASE_URL должен начинаться с http(s)://');
    }
}

function checkEnvFile(string $path, string $agent): void
{
    if (!is_file($path)) {
        warn($agent . ': файл .env не найден (' . basename($path) . ') — переменные окружения должны быть заданы другим способом');
        return;
    }
    $perms = fileperms($path) & 0777;
    if (($perms & 0077) !== 0) {
        warn($agent . ': .env доступен группе/другим (права ' . sprintf('%o', $perms) . '). Рекомендуется chmod 600');
    } else {
        ok($agent . ': .env защищён правами ' . sprintf('%o', $perms));
    }
}

echo "Проверка окружения и шаблонов\n";
echo "Корень: {$root}\n\n";

// ------------------------------------------------------------------ PHP и расширения
echo "PHP:\n";
if (version_compare(PHP_VERSION, '8.1.0', '<')) {
    fail('Нужен PHP 8.1+, установлен ' . PHP_VERSION);
} else {
    ok('PHP ' . PHP_VERSION);
}
$requiredExt = ['curl', 'openssl', 'pdo_sqlite', 'mbstring', 'dom', 'json', 'libxml', 'fileinfo'];
foreach ($requiredExt as $ext) {
    if (!extension_loaded($ext)) {
        fail('Не установлено расширение PHP: ' . $ext);
    }
}
if (!extension_loaded('zip')) {
    warn('Расширение zip не установлено — DOCX в ролевом конвейере разбираться не будет');
}
if ($errors === []) {
    ok('Обязательные расширения PHP на месте: ' . implode(', ', $requiredExt));
}
echo "\n";

$liveLlmConfig = null;

// ------------------------------------------------------------------ Telegram-ассистент
echo "Telegram-ассистент:\n";
$agent = 'telegram-assistant';
$configPath = getenv('CHECK_TELEGRAM_CONFIG') ?: $root . '/' . $agent . '/config.php';
$envPath = getenv('CHECK_TELEGRAM_ENV') ?: $root . '/' . $agent . '/.env';
if (!is_file($configPath)) {
    warn($agent . ': не настроен — нет config.php (скопируйте config.example.php в config.php)');
} else {
    checkEnvFile($envPath, $agent);
    try {
        $config = Config::load($configPath, $envPath);
        checkLlmConfig($config['llm'] ?? [], $agent);
        if ($liveLlmConfig === null) {
            $liveLlmConfig = [$agent, $config['llm'] ?? []];
        }
        if (trim((string)($config['llm']['vision_model'] ?? '')) === '') {
            warn($agent . ': LLM_VISION_MODEL не задан — фото будут отправляться в LLM_MODEL (нужна vision-модель)');
        } else {
            ok($agent . ': vision-модель — ' . (string)$config['llm']['vision_model']);
        }
        $allowed = $config['allowed_chat_ids'] ?? [];
        if (!is_array($allowed) || $allowed === []) {
            fail($agent . ': ALLOWED_CHAT_IDS пуст — бот не будет отвечать никому');
        } else {
            ok($agent . ': белый список — ' . count($allowed) . ' chat_id');
        }
        $secret = trim((string)($config['telegram']['webhook_secret'] ?? ''));
        if ($secret === '') {
            fail($agent . ': не задан TELEGRAM_WEBHOOK_SECRET — webhook отклонит все запросы');
        } elseif (strlen($secret) < 16) {
            warn($agent . ': TELEGRAM_WEBHOOK_SECRET короче 16 символов — используйте openssl rand -hex 32');
        } else {
            ok($agent . ': TELEGRAM_WEBHOOK_SECRET задан');
        }
        if (trim((string)($config['telegram']['token'] ?? '')) === '') {
            fail($agent . ': не задан TELEGRAM_BOT_TOKEN');
        } else {
            ok($agent . ': TELEGRAM_BOT_TOKEN задан');
        }
        if (trim((string)($config['whisper']['api_key'] ?? '')) === '') {
            fail($agent . ': не задан WHISPER_API_KEY (или LLM_API_KEY как запасной)');
        } else {
            ok($agent . ': ключ Whisper задан');
        }
        $tz = (string)($config['timezone'] ?? '');
        try {
            new DateTimeZone($tz);
            ok($agent . ': часовой пояс — ' . $tz);
        } catch (Throwable) {
            fail($agent . ': неизвестный часовой пояс ' . $tz);
        }
        $storage = $config['storage'] ?? [];
        if (checkWritable((string)($storage['users_dir'] ?? ''), $agent . ' users_dir')
            && checkWritable((string)($storage['uploads_dir'] ?? ''), $agent . ' uploads_dir')
            && checkWritable(dirname((string)($storage['database'] ?? '')), $agent . ' database dir')
            && checkWritable((string)($storage['logs_dir'] ?? ''), $agent . ' logs_dir')) {
            ok($agent . ': каталоги данных доступны для записи');
        }
        if (trim((string)($config['telegram']['webhook_url'] ?? '')) === '') {
            warn($agent . ': TELEGRAM_WEBHOOK_URL не задан — передайте URL аргументом bin/set-webhook.php');
        }
    } catch (Throwable $e) {
        fail($agent . ': ошибка конфигурации — ' . $e->getMessage());
    }
}
echo "\n";

// ------------------------------------------------------------------ RSS-дайджест
echo "RSS-дайджест:\n";
$agent = 'rss-digest';
$configPath = getenv('CHECK_RSS_CONFIG') ?: $root . '/' . $agent . '/config.php';
$envPath = getenv('CHECK_RSS_ENV') ?: $root . '/' . $agent . '/.env';
if (!is_file($configPath)) {
    warn($agent . ': не настроен — нет config.php (скопируйте config.example.php в config.php)');
} else {
    checkEnvFile($envPath, $agent);
    try {
        $config = Config::load($configPath, $envPath);
        checkLlmConfig($config['llm'] ?? [], $agent);
        if ($liveLlmConfig === null) {
            $liveLlmConfig = [$agent, $config['llm'] ?? []];
        }
        $feeds = is_array($config['feeds'] ?? null) ? $config['feeds'] : [];
        $validFeeds = 0;
        foreach ($feeds as $feed) {
            if (is_array($feed) && !empty($feed['url']) && filter_var((string)$feed['url'], FILTER_VALIDATE_URL) && preg_match('#^https?://#i', (string)$feed['url'])) {
                $validFeeds++;
            }
        }
        if ($validFeeds === 0) {
            fail($agent . ': в config.php нет ни одной корректной RSS-ленты');
        } else {
            ok($agent . ': RSS-лент — ' . $validFeeds);
        }
        $keywords = is_array($config['keywords'] ?? null) ? array_filter($config['keywords']) : [];
        if ($keywords === []) {
            fail($agent . ': не заданы ключевые слова (keywords)');
        } else {
            ok($agent . ': ключевых слов — ' . count($keywords));
        }
        if (trim((string)($config['telegram']['token'] ?? '')) === '') {
            fail($agent . ': не задан TELEGRAM_BOT_TOKEN');
        } else {
            ok($agent . ': TELEGRAM_BOT_TOKEN задан');
        }
        if ((int)($config['telegram']['chat_id'] ?? 0) === 0) {
            fail($agent . ': не задан получатель — DIGEST_CHAT_ID (или ALLOWED_CHAT_IDS)');
        } else {
            ok($agent . ': получатель дайджеста задан');
        }
        $storage = $config['storage'] ?? [];
        $okDirs = checkWritable(dirname((string)($storage['state_file'] ?? '')), $agent . ' state dir')
            && checkWritable((string)($storage['reports_dir'] ?? ''), $agent . ' reports_dir')
            && checkWritable((string)($storage['logs_dir'] ?? ''), $agent . ' logs_dir')
            && checkWritable(dirname((string)($storage['lock_file'] ?? '')), $agent . ' lock dir');
        if ($okDirs) {
            ok($agent . ': каталоги состояния и отчётов доступны для записи');
        }
    } catch (Throwable $e) {
        fail($agent . ': ошибка конфигурации — ' . $e->getMessage());
    }
}
echo "\n";

// ------------------------------------------------------------------ Ролевой конвейер
echo "Ролевой конвейер:\n";
$agent = 'role-pipeline';
$configPath = getenv('CHECK_PIPELINE_CONFIG') ?: $root . '/' . $agent . '/config.php';
$envPath = getenv('CHECK_PIPELINE_ENV') ?: $root . '/' . $agent . '/.env';
if (!is_file($configPath)) {
    warn($agent . ': не настроен — нет config.php (скопируйте config.example.php в config.php)');
} else {
    checkEnvFile($envPath, $agent);
    try {
        $config = Config::load($configPath, $envPath);
        checkLlmConfig($config['llm'] ?? [], $agent);
        if ($liveLlmConfig === null) {
            $liveLlmConfig = [$agent, $config['llm'] ?? []];
        }
        $token = trim((string)($config['access_token'] ?? ''));
        if ($token === '') {
            fail($agent . ': не задан PIPELINE_ACCESS_TOKEN — веб-форма будет закрыта');
        } elseif (strlen($token) < 16) {
            warn($agent . ': PIPELINE_ACCESS_TOKEN короче 16 символов — используйте openssl rand -hex 24');
        } else {
            ok($agent . ': PIPELINE_ACCESS_TOKEN задан');
        }
        $maxRev = (int)($config['max_revisions'] ?? 2);
        if ($maxRev < 0 || $maxRev > 2) {
            warn($agent . ': PIPELINE_MAX_REVISIONS=' . $maxRev . ' будет ограничен диапазоном 0..2');
        } else {
            ok($agent . ': лимит доработок критиком — ' . $maxRev);
        }
        $promptsDir = rtrim((string)($config['prompts_dir'] ?? ''), '/');
        foreach (['researcher.md', 'analyst.md', 'copywriter.md', 'critic.md'] as $file) {
            if (!is_file($promptsDir . '/' . $file)) {
                fail($agent . ': не найден промпт ' . $file);
            }
        }
        if ($promptsDir !== '' && is_dir($promptsDir)) {
            ok($agent . ': промпты четырёх ролей на месте');
        }
        $storage = $config['storage'] ?? [];
        $okDirs = checkWritable((string)($storage['jobs_dir'] ?? ''), $agent . ' jobs_dir')
            && checkWritable((string)($storage['logs_dir'] ?? ''), $agent . ' logs_dir');
        if ($okDirs) {
            ok($agent . ': каталоги задач и логов доступны для записи');
        }
    } catch (Throwable $e) {
        fail($agent . ': ошибка конфигурации — ' . $e->getMessage());
    }
}
echo "\n";

// ------------------------------------------------------------------ Живые проверки
echo "Сетевые проверки:\n";
if (!$live) {
    out('info', 'живые проверки LLM и Telegram пропущены (запустите с --live, если готовы потратить немного токенов)');
} else {
    if ($liveLlmConfig === null) {
        warn('LLM: нет ни одного настроенного агента для проверки');
    } else {
        [$agentName, $llmConfig] = $liveLlmConfig;
        try {
            $client = new LlmClient($llmConfig);
            $response = $client->chat([
                ['role' => 'user', 'content' => 'Ответь одним словом: ok'],
            ], ['max_tokens' => 8, 'temperature' => 0.0, 'timeout' => 25]);
            if (trim($response['content']) !== '') {
                ok('LLM (' . $agentName . '): ответ получен — ' . mb_substr(trim($response['content']), 0, 60));
            } else {
                fail('LLM (' . $agentName . '): пустой ответ модели');
            }
        } catch (Throwable $e) {
            fail('LLM (' . $agentName . '): ' . mb_substr($e->getMessage(), 0, 240));
        }
    }

    // Telegram getMe — по первому агенту, где задан токен.
    $tgToken = '';
    foreach (['telegram-assistant', 'rss-digest'] as $name) {
        $cfgPath = $name === 'telegram-assistant'
            ? (getenv('CHECK_TELEGRAM_CONFIG') ?: $root . '/telegram-assistant/config.php')
            : (getenv('CHECK_RSS_CONFIG') ?: $root . '/rss-digest/config.php');
        $envFile = $name === 'telegram-assistant'
            ? (getenv('CHECK_TELEGRAM_ENV') ?: $root . '/telegram-assistant/.env')
            : (getenv('CHECK_RSS_ENV') ?: $root . '/rss-digest/.env');
        if (is_file($cfgPath)) {
            try {
                $cfg = Config::load($cfgPath, $envFile);
                $tgToken = trim((string)($cfg['telegram']['token'] ?? ''));
                if ($tgToken !== '') {
                    break;
                }
            } catch (Throwable) {
                // ошибки конфигурации уже показаны выше
            }
        }
    }
    if ($tgToken === '') {
        warn('Telegram: токен не задан — getMe пропущен');
    } else {
        try {
            $telegram = new TelegramClient($tgToken, 'https://api.telegram.org', 20);
            $me = $telegram->getMe();
            ok('Telegram: бот @' . (string)($me['username'] ?? 'unknown') . ' доступен');
        } catch (Throwable $e) {
            fail('Telegram: ' . mb_substr($e->getMessage(), 0, 240));
        }
    }
}

echo "\nИтого: ошибок — " . count($errors) . ', предупреждений — ' . count($warnings) . ".\n";
exit($errors === [] ? 0 : 1);
