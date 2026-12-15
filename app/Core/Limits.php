<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Database;

/**
 * 投稿制限・安全性管理。
 * 1日あたりの上限、最低投稿間隔、API呼び出し上限をSQLiteで管理。
 */
class Limits
{
    private Database $db;
    private array $cfg;

    public function __construct(Database $db, array $cfg)
    {
        $this->db = $db;
        $this->cfg = $cfg;
    }

    public function canPostNewTopic(): bool
    {
        $max = (int) ($this->cfg['limits']['new_topics_per_day'] ?? 3);
        $today = date('Y-m-d');
        $row = $this->db->row(
            'SELECT COUNT(*) as c FROM messages WHERE type = :type AND DATE(created_at) = :today',
            [':type' => 'topic', ':today' => $today]
        );
        return (int) ($row['c'] ?? 0) < $max;
    }

    public function canPostReply(): bool
    {
        $max = (int) ($this->cfg['limits']['replies_per_day'] ?? 10);
        $today = date('Y-m-d');
        $row = $this->db->row(
            'SELECT COUNT(*) as c FROM messages WHERE type = :type AND DATE(created_at) = :today',
            [':type' => 'reply', ':today' => $today]
        );
        return (int) ($row['c'] ?? 0) < $max;
    }

    public function canReplyToThread(string $threadId): bool
    {
        $max = (int) ($this->cfg['limits']['replies_per_thread_per_day'] ?? 2);
        $today = date('Y-m-d');
        $row = $this->db->row(
            'SELECT COUNT(*) as c FROM messages WHERE thread_id = :thread AND type = :type AND DATE(created_at) = :today',
            [':thread' => $threadId, ':type' => 'reply', ':today' => $today]
        );
        return (int) ($row['c'] ?? 0) < $max;
    }

    public function respectMinInterval(): bool
    {
        $min = (int) ($this->cfg['limits']['min_post_interval_sec'] ?? 60);
        $row = $this->db->row(
            'SELECT created_at FROM messages ORDER BY created_at DESC LIMIT 1'
        );
        if (!$row) {
            return true;
        }
        return (time() - strtotime($row['created_at'])) >= $min;
    }

    public function canApiCall(): bool
    {
        $max = (int) ($this->cfg['limits']['api_calls_per_day'] ?? 100);
        $today = date('Y-m-d');
        $row = $this->db->row(
            'SELECT COUNT(*) as c FROM api_usage WHERE DATE(created_at) = :today',
            [':today' => $today]
        );
        return (int) ($row['c'] ?? 0) < $max;
    }

    public function recordApiCall(): void
    {
        $this->db->execute(
            'INSERT INTO api_usage (created_at) VALUES (:created_at)',
            [':created_at' => date('Y-m-d H:i:s')]
        );
    }

    public function recordPost(string $type, ?string $threadId = null): void
    {
        $this->db->execute(
            'INSERT INTO messages (type, thread_id, created_at) VALUES (:type, :thread_id, :created_at)',
            [':type' => $type, ':thread_id' => $threadId, ':created_at' => date('Y-m-d H:i:s')]
        );
    }

    public function isAutoPilotEnabled(): bool
    {
        // 設定テーブルを優先（CLI からの変更を反映）
        $row = $this->db->row("SELECT value FROM settings WHERE `key` = 'limit.auto_pilot'");
        if ($row !== null) {
            return $row['value'] === '1';
        }
        return (bool) ($this->cfg['limits']['auto_pilot'] ?? false);
    }

    public function getLimit(string $name)
    {
        // 設定テーブルを優先
        $row = $this->db->row("SELECT value FROM settings WHERE `key` = :key", [':key' => 'limit.' . $name]);
        if ($row !== null) {
            return $row['value'];
        }
        return $this->cfg['limits'][$name] ?? null;
    }

    public function setLimit(string $name, $value): void
    {
        $this->cfg['limits'][$name] = $value;
        // 設定テーブルにも永続化（CLI からの変更を次回実行時に反映）
        $this->db->execute(
            'INSERT OR REPLACE INTO settings (`key`, value, updated_at) VALUES (:key, :value, :updated_at)',
            [
                ':key' => 'limit.' . $name,
                ':value' => is_bool($value) ? ($value ? '1' : '0') : (string) $value,
                ':updated_at' => date('Y-m-d H:i:s'),
            ]
        );
    }
}
