<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

/**
 * Ежедневный запуск RSS-дайджеста (по cron).
 *
 * Использование:
 *   php bin/run.php             — собрать, отправить в Telegram, обновить состояние
 *   php bin/run.php --dry-run   — только показать Markdown в консоли, ничего не отправлять
 *   php bin/run.php --force     — игнорировать список уже отправленных материалов
 */

require_once dirname(__DIR__) . '/bootstrap.php';

use RssDigest\Digest;
use RssDigest\RssFetcher;
use Shared\Filesystem;
use Shared\LlmClient;
use Shared\Logger;
use Shared\TelegramClient;

$args = array_slice($argv, 1);
if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
    echo "Использование: php bin/run.php [--dry-run] [--force]\n";
    exit(0);
}
$dryRun = in_array('--dry-run', $args, true);
$force = in_array('--force', $args, true);

$lockHandle = null;
$logger = null;
try {
    $storage = $config['storage'];
    Filesystem::ensureDir((string)$storage['data_dir']);
    $logger = new Logger((string)$storage['logs_dir'], 'digest');

    $lockHandle = fopen((string)$storage['lock_file'], 'c');
    if ($lockHandle === false) {
        throw new RuntimeException('Не удалось открыть lock-файл');
    }
    if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
        fwrite(STDERR, "Дайджест уже запущен другим процессом — выходим.\n");
        exit(0);
    }

    $token = trim((string)($config['telegram']['token'] ?? ''));
    if ($token === '' && !$dryRun) {
        throw new RuntimeException('Не задан TELEGRAM_BOT_TOKEN');
    }
    $telegram = new TelegramClient(
        $token !== '' ? $token : 'dry-run-token',
        (string)($config['telegram']['api_base'] ?? 'https://api.telegram.org'),
        (int)($config['telegram']['timeout'] ?? 30)
    );
    $fetcher = new RssFetcher(
        (int)($config['fetch']['timeout'] ?? 20),
        (string)($config['fetch']['user_agent'] ?? 'AgentTemplates RSS Digest/1.0 (+PHP)')
    );
    $llm = new LlmClient($config['llm']);
    $digest = new Digest($config, $fetcher, $llm, $telegram, $logger);

    $result = $digest->run($dryRun, $force);

    if ($dryRun) {
        echo (string)($result['markdown'] ?? '') . "\n";
        if (!empty($result['feed_errors'])) {
            fwrite(STDERR, 'Не удалось загрузить ленты: ' . implode('; ', $result['feed_errors']) . "\n");
        }
    } else {
        $summary = $result;
        unset($summary['markdown'], $summary['html'], $summary['short_message'], $summary['overview']);
        echo json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }
    $logger->info('Запуск дайджеста завершён', [
        'dry_run' => $dryRun,
        'status' => $result['status'] ?? 'unknown',
        'items' => $result['items'] ?? 0,
        'candidates' => $result['candidates_found'] ?? 0,
        'feed_errors' => count($result['feed_errors'] ?? []),
    ]);

    exit(($result['status'] ?? 'ok') === 'error' ? 1 : 0);
} catch (Throwable $e) {
    if ($logger !== null) {
        $logger->error('Критическая ошибка RSS-дайджеста', [
            'exception' => get_class($e),
            'error' => $e->getMessage(),
        ]);
    }
    fwrite(STDERR, 'Ошибка RSS-дайджеста: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    if (is_resource($lockHandle)) {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
}
