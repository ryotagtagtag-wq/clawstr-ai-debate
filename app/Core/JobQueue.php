<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Database;

/**
 * SQLite ジョブキュー。
 * 処理を分割し、失敗時の再試行・タイムアウトを管理。
 */
class JobQueue
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    public function push(string $type, string $payload, int $priority = 0, int $maxRetries = 3, int $timeoutSec = 300): int
    {
        $now = time();
        $this->db->execute(
            'INSERT INTO jobs (type, payload, priority, status, max_retries, timeout_sec, created_at, updated_at)
             VALUES (:type, :payload, :priority, :status, :max_retries, :timeout_sec, :created_at, :updated_at)',
            [
                ':type' => $type,
                ':payload' => $payload,
                ':priority' => $priority,
                ':status' => 'pending',
                ':max_retries' => $maxRetries,
                ':timeout_sec' => $timeoutSec,
                ':created_at' => $now,
                ':updated_at' => $now,
            ]
        );
        return (int) $this->db->lastInsertId();
    }

    public function claim(int $workerId, int $limit = 10): array
    {
        $now = time();
        $rows = $this->db->query(
            'SELECT * FROM jobs
             WHERE status = "pending"
               AND (locked_at IS NULL OR locked_at < :expired)
             ORDER BY priority DESC, created_at ASC
             LIMIT :limit',
            [':expired' => $now - 3600, ':limit' => (int) $limit]
        );
        foreach ($rows as $row) {
            $this->db->execute(
                'UPDATE jobs SET status = :status, locked_at = :locked_at, worker_id = :worker_id, updated_at = :updated_at WHERE id = :id',
                [
                    ':status' => 'locked',
                    ':locked_at' => $now,
                    ':worker_id' => $workerId,
                    ':updated_at' => $now,
                    ':id' => $row['id'],
                ]
            );
        }
        return $rows;
    }

    public function complete(int $jobId): void
    {
        $this->db->execute(
            'UPDATE jobs SET status = :status, completed_at = :completed_at, updated_at = :updated_at WHERE id = :id',
            [':status' => 'completed', ':completed_at' => time(), ':updated_at' => time(), ':id' => $jobId]
        );
    }

    public function fail(int $jobId, string $error): void
    {
        $row = $this->db->row('SELECT * FROM jobs WHERE id = :id', [':id' => $jobId]);
        if (!$row) {
            return;
        }
        $attempts = (int) ($row['attempts'] ?? 0) + 1;
        $maxRetries = (int) ($row['max_retries'] ?? 3);
        $status = $attempts >= $maxRetries ? 'failed' : 'pending';
        $this->db->execute(
            'UPDATE jobs SET status = :status, attempts = :attempts, last_error = :error, updated_at = :updated_at WHERE id = :id',
            [':status' => $status, ':attempts' => $attempts, ':error' => substr($error, 0, 1000), ':updated_at' => time(), ':id' => $jobId]
        );
    }

    public function stats(): array
    {
        $rows = $this->db->query('SELECT status, COUNT(*) as c FROM jobs GROUP BY status');
        $out = [];
        foreach ($rows as $r) {
            $out[$r['status']] = (int) $r['c'];
        }
        return $out;
    }
}
