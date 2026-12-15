<?php

declare(strict_types=1);

namespace RolePipeline;

use Shared\Filesystem;
use Shared\Json;

/**
 * Хранилище задач конвейера: каждая задача — папка в data/jobs/{id}
 * с job.json, inputs/, artifacts/ и final/.
 */
final class JobStore
{
    private string $jobsDir;

    public function __construct(string $jobsDir)
    {
        $this->jobsDir = rtrim($jobsDir, '/');
        Filesystem::ensureDir($this->jobsDir);
    }

    public function isValidId(string $id): bool
    {
        return preg_match('/^[a-f0-9]{16}$/', $id) === 1;
    }

    public function jobDir(string $id): string
    {
        if (!$this->isValidId($id)) {
            throw new \InvalidArgumentException('Некорректный идентификатор задачи');
        }
        return $this->jobsDir . '/' . $id;
    }

    public function exists(string $id): bool
    {
        if (!$this->isValidId($id)) {
            return false;
        }
        return is_file($this->jobDir($id) . '/job.json');
    }

    /**
     * @param array<string, mixed> $data
     * @param list<array{name:string, text:string}> $attachmentTexts
     * @return array<string, mixed>
     */
    public function create(array $data, array $attachmentTexts = []): array
    {
        $id = bin2hex(random_bytes(8));
        $dir = $this->jobDir($id);
        Filesystem::ensureDir($dir, 0700);
        foreach (['inputs', 'artifacts', 'final'] as $sub) {
            Filesystem::ensureDir($dir . '/' . $sub, 0700);
        }

        $attachments = [];
        foreach ($attachmentTexts as $index => $attachment) {
            $relative = 'inputs/attachment-' . ($index + 1) . '.txt';
            Filesystem::atomicWrite($dir . '/' . $relative, $attachment['text'], 0600);
            $attachments[] = [
                'name' => $attachment['name'],
                'file' => $relative,
                'chars' => mb_strlen($attachment['text'], 'UTF-8'),
            ];
        }

        $job = [
            'id' => $id,
            'status' => 'queued',
            'phase' => 'prepare',
            'topic' => (string)($data['topic'] ?? ''),
            'doc_type' => (string)($data['doc_type'] ?? 'Документ'),
            'brief' => (string)($data['brief'] ?? ''),
            'urls' => is_array($data['urls'] ?? null) ? array_values($data['urls']) : [],
            'attachments' => $attachments,
            'input_notes' => is_array($data['input_notes'] ?? null) ? array_values($data['input_notes']) : [],
            'source_notes' => [],
            'revision' => 0,
            'critic_feedback' => null,
            'critic_verdicts' => [],
            'artifacts' => [],
            'final_draft_file' => null,
            'final_note' => null,
            'error' => null,
            'created_at' => gmdate('c'),
            'updated_at' => gmdate('c'),
            'finished_at' => null,
        ];

        $this->save($job);
        return $job;
    }

    /** @return array<string, mixed> */
    public function load(string $id): array
    {
        $path = $this->jobDir($id) . '/job.json';
        if (!is_file($path)) {
            throw new \RuntimeException('Задача не найдена');
        }
        $raw = file_get_contents($path);
        $job = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($job) || ($job['id'] ?? '') !== $id) {
            throw new \RuntimeException('Файл задачи повреждён');
        }
        return $job;
    }

    /** @param array<string, mixed> $job */
    public function save(array $job): void
    {
        $id = (string)($job['id'] ?? '');
        $job['updated_at'] = gmdate('c');
        $json = json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('Не удалось сохранить задачу: ' . json_last_error_msg());
        }
        Filesystem::atomicWrite($this->jobDir($id) . '/job.json', $json . "\n", 0600);
    }

    public function writeArtifact(array $job, string $relative, string $contents): void
    {
        $this->assertRelativePath($relative);
        Filesystem::atomicWrite($this->jobDir((string)$job['id']) . '/' . $relative, $contents, 0600);
    }

    public function readFile(array $job, ?string $relative): ?string
    {
        if ($relative === null || $relative === '') {
            return null;
        }
        $this->assertRelativePath($relative);
        $path = $this->jobDir((string)$job['id']) . '/' . $relative;
        if (!is_file($path)) {
            return null;
        }
        $content = file_get_contents($path);
        return is_string($content) ? $content : null;
    }

    public function deleteArtifact(array $job, string $relative): void
    {
        $this->assertRelativePath($relative);
        $path = $this->jobDir((string)$job['id']) . '/' . $relative;
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private function assertRelativePath(string $relative): void
    {
        if ($relative === '' || str_contains($relative, '..') || str_starts_with($relative, '/') || str_contains($relative, '\\')) {
            throw new \InvalidArgumentException('Некорректный путь внутри задачи');
        }
    }

    /** @param array<string, mixed> $job */
    public static function encode(array $job): string
    {
        return Json::encode($job);
    }
}
