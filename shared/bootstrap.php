<?php
/**
 * Общее ядро шаблонов агентов.
 * Чистый PHP 8.1+: без Composer, без фоновых демонов.
 */

declare(strict_types=1);

if (!defined('AT_ROOT')) {
    define('AT_ROOT', dirname(__DIR__));
}

spl_autoload_register(static function (string $class): void {
    $map = [
        'Shared\\' => __DIR__,
        'TelegramAssistant\\' => AT_ROOT . '/telegram-assistant/src',
        'RssDigest\\' => AT_ROOT . '/rss-digest/src',
        'RolePipeline\\' => AT_ROOT . '/role-pipeline/src',
    ];
    foreach ($map as $prefix => $dir) {
        if (!str_starts_with($class, $prefix)) {
            continue;
        }
        $relative = substr($class, strlen($prefix));
        $file = $dir . '/' . str_replace('\\', '/', $relative) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
        return;
    }
});

if (!ini_get('date.timezone')) {
    date_default_timezone_set('UTC');
}

/** Экранирование для HTML-шаблонов. */
function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Загрузить конфиг агента с учётом AGENT_CONFIG_FILE / AGENT_ENV_FILE. */
function agent_load_config(string $agentDir): array
{
    $configFile = getenv('AGENT_CONFIG_FILE');
    if (!is_string($configFile) || $configFile === '') {
        $configFile = $agentDir . '/config.php';
    }
    $envFile = getenv('AGENT_ENV_FILE');
    if (!is_string($envFile) || $envFile === '') {
        $envFile = $agentDir . '/.env';
    }

    return Shared\Config::load($configFile, $envFile);
}
