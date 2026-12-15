<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once dirname(__DIR__) . '/bootstrap.php';

use TelegramAssistant\App;

$args = array_slice($argv, 1);
$info = in_array('--info', $args, true);
$delete = in_array('--delete', $args, true);
$dropPending = in_array('--drop-pending', $args, true);
$url = '';
foreach ($args as $arg) {
    if (!str_starts_with($arg, '--')) {
        $url = trim($arg);
        break;
    }
}

try {
    $telegram = App::telegram($config);
    if ($info) {
        echo json_encode($telegram->getWebhookInfo(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        exit(0);
    }
    if ($delete) {
        $result = $telegram->deleteWebhook($dropPending);
        echo json_encode(['deleted' => true, 'result' => $result], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
        exit(0);
    }

    if ($url === '') {
        $url = trim((string)($config['telegram']['webhook_url'] ?? ''));
    }
    if ($url === '') {
        throw new RuntimeException('Укажите URL webhook: php bin/set-webhook.php https://example.com/agents/telegram-assistant/webhook.php');
    }
    if (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url)) {
        throw new RuntimeException('Некорректный URL webhook');
    }
    $secret = trim((string)($config['telegram']['webhook_secret'] ?? ''));
    if ($secret === '') {
        throw new RuntimeException('Сначала задайте TELEGRAM_WEBHOOK_SECRET в .env (например: openssl rand -hex 32)');
    }
    if (str_starts_with(strtolower($url), 'http://') && !str_contains(strtolower($url), '127.0.0.1') && !str_contains(strtolower($url), 'localhost')) {
        fwrite(STDERR, "Внимание: Telegram требует HTTPS для боевого webhook.\n");
    }

    $result = $telegram->setWebhook($url, $secret, ['message'], $dropPending);
    echo json_encode([
        'webhook' => $url,
        'secret_set' => true,
        'result' => $result,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Ошибка: ' . $e->getMessage() . "\n");
    exit(1);
}
