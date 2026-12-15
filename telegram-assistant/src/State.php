<?php

declare(strict_types=1);

namespace TelegramAssistant;

use PDO;
use Shared\Database;
use Shared\Json;

/**
 * Состояние диалога в SQLite: история сообщений и незавершённые черновики.
 */
final class State
{
    private Database $db;

    public function __construct(string $databasePath)
    {
        $this->db = new Database($databasePath);
        $pdo = $this->db->pdo();
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                chat_id INTEGER NOT NULL,
                role TEXT NOT NULL,
                content TEXT NOT NULL,
                created_at TEXT NOT NULL
            )'
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_messages_chat ON messages(chat_id, id)');
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS drafts (
                chat_id INTEGER PRIMARY KEY,
                kind TEXT NOT NULL,
                data TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )'
        );
    }

    public function addMessage(int $chatId, string $role, string $content): void
    {
        $this->db->execute(
            'INSERT INTO messages (chat_id, role, content, created_at) VALUES (:chat_id, :role, :content, :created_at)',
            [
                'chat_id' => $chatId,
                'role' => $role,
                'content' => $content,
                'created_at' => gmdate('c'),
            ]
        );
    }

    /**
     * Последние N сообщений в хронологическом порядке (старые → новые).
     *
     * @return list<array{role:string, content:string}>
     */
    public function history(int $chatId, int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));
        $rows = $this->db->fetchAll(
            'SELECT role, content FROM messages WHERE chat_id = :chat_id ORDER BY id DESC LIMIT ' . $limit,
            ['chat_id' => $chatId]
        );
        $rows = array_reverse($rows);
        return array_map(static fn(array $row): array => [
            'role' => (string)$row['role'],
            'content' => (string)$row['content'],
        ], $rows);
    }

    public function clearHistory(int $chatId): void
    {
        $this->db->execute('DELETE FROM messages WHERE chat_id = :chat_id', ['chat_id' => $chatId]);
    }

    /** @return array{kind:string, data:array<string,mixed>}|null */
    public function getDraft(int $chatId): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT kind, data FROM drafts WHERE chat_id = :chat_id',
            ['chat_id' => $chatId]
        );
        if ($row === null) {
            return null;
        }
        $data = json_decode((string)$row['data'], true);
        return [
            'kind' => (string)$row['kind'],
            'data' => is_array($data) ? $data : [],
        ];
    }

    /** @param array<string, mixed> $data */
    public function saveDraft(int $chatId, string $kind, array $data): void
    {
        $this->db->execute(
            'INSERT INTO drafts (chat_id, kind, data, updated_at) VALUES (:chat_id, :kind, :data, :updated_at)
             ON CONFLICT(chat_id) DO UPDATE SET kind = excluded.kind, data = excluded.data, updated_at = excluded.updated_at',
            [
                'chat_id' => $chatId,
                'kind' => $kind,
                'data' => Json::encode($data),
                'updated_at' => gmdate('c'),
            ]
        );
    }

    public function clearDraft(int $chatId): void
    {
        $this->db->execute('DELETE FROM drafts WHERE chat_id = :chat_id', ['chat_id' => $chatId]);
    }

    /** @return list<int> */
    public function chatIds(): array
    {
        $rows = $this->db->fetchAll('SELECT DISTINCT chat_id FROM messages');
        return array_map(static fn(array $row): int => (int)$row['chat_id'], $rows);
    }

    public function cleanup(int $historyKeepPerChat = 100, int $draftTtlDays = 30): array
    {
        $trimmed = 0;
        foreach ($this->chatIds() as $chatId) {
            $keep = max(1, $historyKeepPerChat);
            $deleted = $this->db->execute(
                'DELETE FROM messages WHERE chat_id = :chat_id AND id NOT IN (
                    SELECT id FROM messages WHERE chat_id = :chat_id2 ORDER BY id DESC LIMIT ' . $keep . '
                )',
                ['chat_id' => $chatId, 'chat_id2' => $chatId]
            );
            $trimmed += $deleted;
        }
        $cutoff = gmdate('c', time() - max(1, $draftTtlDays) * 86400);
        $drafts = $this->db->execute('DELETE FROM drafts WHERE updated_at < :cutoff', ['cutoff' => $cutoff]);
        return ['messages_trimmed' => $trimmed, 'drafts_removed' => $drafts];
    }
}
