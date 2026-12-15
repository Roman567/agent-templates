<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once dirname(__DIR__) . '/bootstrap.php';

use TelegramAssistant\App;
use Shared\Filesystem;

/**
 * Фоновое обслуживание по cron:
 *  - чистит временные загрузки (фото/голос) старше N дней;
 *  - подрезает старую историю сообщений;
 *  - удаляет давно заброшенные черновики.
 */
try {
    $state = App::state($config);
    $logger = App::logger($config);
    $keepDays = max(1, (int)($config['limits']['keep_uploads_days'] ?? 7));
    $historyKeep = max(100, ((int)($config['limits']['history_messages'] ?? 20)) * 5);

    $uploads = Filesystem::pruneOlderThan((string)$config['storage']['uploads_dir'], $keepDays);
    $db = $state->cleanup($historyKeep, 30);

    $summary = [
        'uploads_removed' => $uploads,
        'messages_trimmed' => $db['messages_trimmed'],
        'drafts_removed' => $db['drafts_removed'],
    ];
    $logger->info('Cron cleanup выполнен', $summary);
    echo json_encode($summary, JSON_UNESCAPED_UNICODE) . "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Ошибка cron: ' . $e->getMessage() . "\n");
    exit(1);
}
