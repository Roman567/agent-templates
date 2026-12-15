<?php

declare(strict_types=1);

/**
 * Telegram webhook. Это единственная точка входа, доступная из интернета.
 * Секреты, конфиг и данные лежат уровнем выше (вне webroot).
 */

// Код агента лежит вне webroot. При деплое рядом создаётся _agent_root.php
// с абсолютным путём к каталогу агента; локально используется родительский каталог.
$agentRoot = dirname(__DIR__);
$rootFile = __DIR__ . '/_agent_root.php';
if (is_file($rootFile)) {
    $resolved = require $rootFile;
    if (is_string($resolved) && is_dir($resolved) && is_file($resolved . '/bootstrap.php')) {
        $agentRoot = rtrim($resolved, '/');
    }
}
require_once $agentRoot . '/bootstrap.php';

use TelegramAssistant\App;
use TelegramAssistant\Handler;
use Shared\Logger;

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
set_time_limit(180);
ignore_user_abort(true);
header('Content-Type: text/plain; charset=utf-8');

$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'POST') {
    http_response_code(405);
    echo 'Method Not Allowed';
    exit;
}

$logger = null;
try {
    $logger = App::logger($config);
    $secret = (string)($config['telegram']['webhook_secret'] ?? '');
    $provided = (string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');

    if ($secret === '' || !hash_equals($secret, $provided)) {
        $logger->warning('Отклонён webhook-запрос с неверным секретом', ['ip' => $_SERVER['REMOTE_ADDR'] ?? '']);
        http_response_code(403);
        echo 'Forbidden';
        exit;
    }

    $raw = file_get_contents('php://input');
    $update = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($update)) {
        http_response_code(400);
        echo 'Bad Request';
        exit;
    }

    // Собираем зависимости до подтверждения 200: ошибка конфигурации вернёт 500 и попадёт в лог.
    /** @var Handler $handler */
    $handler = App::handler($config);

    // Отвечаем Telegram сразу, затем обрабатываем сообщение (если PHP-FPM позволяет).
    http_response_code(200);
    header('Content-Length: 2');
    header('Connection: close');
    echo 'ok';
    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
    } else {
        @flush();
    }

    $handler->handle($update);
} catch (\Throwable $e) {
    if ($logger !== null) {
        $logger->error('Критическая ошибка webhook', [
            'exception' => get_class($e),
            'error' => $e->getMessage(),
        ]);
    }
    if (!headers_sent()) {
        http_response_code(500);
        echo 'Internal Server Error';
    }
}
