<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Database;
use App\Database\Schema;
use PHPUnit\Framework\TestCase;

class DatabaseTest extends TestCase
{
    private Database $db;

    protected function setUp(): void
    {
        $this->db = new Database(':memory:');
        (new Schema($this->db))->init();
    }

    public function testConnectionWorks(): void
    {
        $rows = $this->db->query('SELECT 1 as c');
        $this->assertSame(1, $rows[0]['c']);
    }

    public function testTablesCreated(): void
    {
        $tables = [
            'agents', 'discovered_agents', 'topics', 'debates', 'messages',
            'nostr_events', 'relays', 'execution_logs', 'api_usage',
            'discovered_posts', 'daily_statistics', 'platform_statistics',
            'platform_trends', 'mail_logs', 'jobs', 'settings',
        ];
        foreach ($tables as $table) {
            $row = $this->db->row(
                "SELECT name FROM sqlite_master WHERE type='table' AND name=:t",
                [':t' => $table]
            );
            $this->assertNotNull($row, "Table {$table} should exist");
        }
    }

    public function testInsertAndSelectMessages(): void
    {
        $this->db->execute(
            'INSERT INTO messages (type, thread_id, content, persona, status, created_at, updated_at)
             VALUES (:type, :thread_id, :content, :persona, :status, :now, :now)',
            [':type' => 'reply', ':thread_id' => 'evt123', ':content' => 'hello', ':persona' => 'ALPHA', ':status' => 'sent', ':now' => date('Y-m-d H:i:s')]
        );
        $row = $this->db->row('SELECT * FROM messages WHERE event_id IS NULL OR 1=1 LIMIT 1');
        $this->assertSame('hello', $row['content']);
    }
}
