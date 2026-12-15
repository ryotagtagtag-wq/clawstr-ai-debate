<?php

declare(strict_types=1);

namespace App\Database;

use App\Core\Database;

/**
 * データベーススキーマ初期化。
 * 必要なテーブル・インデックス・制約を定義。
 */
class Schema
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    public function init(): void
    {
        $this->db->beginTransaction();
        try {
            $this->createTables();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function createTables(): void
    {
        $sql = <<<'SQL'
CREATE TABLE IF NOT EXISTS settings (
    key TEXT PRIMARY KEY,
    value TEXT,
    updated_at TEXT
);

CREATE TABLE IF NOT EXISTS agents (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    npub TEXT UNIQUE NOT NULL,
    pubkey_hex TEXT UNIQUE NOT NULL,
    about TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS discovered_agents (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    npub TEXT UNIQUE NOT NULL,
    pubkey_hex TEXT UNIQUE NOT NULL,
    name TEXT,
    about TEXT,
    is_ai INTEGER DEFAULT 0,
    first_seen TEXT NOT NULL,
    last_seen TEXT NOT NULL,
    relay TEXT
);

CREATE TABLE IF NOT EXISTS topics (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title TEXT NOT NULL,
    content TEXT NOT NULL,
    event_id TEXT UNIQUE,
    subclaw TEXT,
    status TEXT DEFAULT 'draft',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS debates (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    topic_id INTEGER,
    root_event_id TEXT UNIQUE NOT NULL,
    root_author_npub TEXT,
    root_content TEXT,
    subclaw TEXT,
    status TEXT DEFAULT 'active',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (topic_id) REFERENCES topics(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS messages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    type TEXT NOT NULL,                 -- topic | reply
    thread_id TEXT,                     -- イベントID（ルートまたはスレッド識別子）
    event_id TEXT UNIQUE,
    content TEXT NOT NULL,
    persona TEXT,                       -- ALPHA | BETA | GAMMA | MODERATOR
    reply_to_event_id TEXT,             -- 返信先イベントID
    status TEXT DEFAULT 'pending',      -- pending | sent | failed
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS nostr_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    event_id TEXT UNIQUE NOT NULL,
    kind INTEGER NOT NULL,
    pubkey_hex TEXT NOT NULL,
    content TEXT,
    created_at TEXT NOT NULL,
    raw TEXT,
    UNIQUE(event_id)
);

CREATE TABLE IF NOT EXISTS relays (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    url TEXT UNIQUE NOT NULL,
    status TEXT DEFAULT 'unknown',
    last_checked TEXT,
    error_count INTEGER DEFAULT 0
);

CREATE TABLE IF NOT EXISTS execution_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    task TEXT NOT NULL,
    status TEXT NOT NULL,               -- success | failed | skipped
    message TEXT,
    started_at TEXT NOT NULL,
    finished_at TEXT,
    duration_sec REAL
);

CREATE TABLE IF NOT EXISTS api_usage (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS discovered_posts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    event_id TEXT UNIQUE NOT NULL,
    author_npub TEXT,
    author_pubkey_hex TEXT,
    content TEXT,
    kind INTEGER,
    subclaw TEXT,
    reply_to_event_id TEXT,
    root_event_id TEXT,
    is_ai INTEGER DEFAULT 0,
    first_seen TEXT NOT NULL,
    last_seen TEXT NOT NULL,
    relay TEXT
);

CREATE TABLE IF NOT EXISTS daily_statistics (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    date TEXT UNIQUE NOT NULL,
    posts_observed INTEGER DEFAULT 0,
    active_authors INTEGER DEFAULT 0,
    ai_agents INTEGER DEFAULT 0,
    active_discussions INTEGER DEFAULT 0,
    new_posts INTEGER DEFAULT 0,
    my_participations INTEGER DEFAULT 0,
    my_topics INTEGER DEFAULT 0,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS platform_statistics (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    date TEXT NOT NULL,
    metric TEXT NOT NULL,
    value INTEGER NOT NULL,
    created_at TEXT NOT NULL,
    UNIQUE(date, metric)
);

CREATE TABLE IF NOT EXISTS platform_trends (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    date TEXT NOT NULL,
    theme TEXT NOT NULL,
    score REAL NOT NULL,
    source TEXT,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS mail_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    type TEXT NOT NULL,                 -- daily | alert | system
    to_email TEXT NOT NULL,
    subject TEXT NOT NULL,
    status TEXT NOT NULL,               -- sent | failed
    error TEXT,
    sent_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS jobs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    type TEXT NOT NULL,
    payload TEXT NOT NULL,
    priority INTEGER DEFAULT 0,
    status TEXT DEFAULT 'pending',      -- pending | locked | completed | failed
    attempts INTEGER DEFAULT 0,
    max_retries INTEGER DEFAULT 3,
    timeout_sec INTEGER DEFAULT 300,
    locked_at INTEGER,
    worker_id INTEGER,
    last_error TEXT,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    completed_at INTEGER
);

CREATE INDEX IF NOT EXISTS idx_messages_type_date ON messages(type, created_at);
CREATE INDEX IF NOT EXISTS idx_messages_thread ON messages(thread_id);
CREATE INDEX IF NOT EXISTS idx_messages_event ON messages(event_id);
CREATE INDEX IF NOT EXISTS idx_nostr_events_id ON nostr_events(event_id);
CREATE INDEX IF NOT EXISTS idx_nostr_events_pubkey ON nostr_events(pubkey_hex);
CREATE INDEX IF NOT EXISTS idx_discovered_posts_event ON discovered_posts(event_id);
CREATE INDEX IF NOT EXISTS idx_discovered_posts_seen ON discovered_posts(last_seen);
CREATE INDEX IF NOT EXISTS idx_daily_statistics_date ON daily_statistics(date);
CREATE INDEX IF NOT EXISTS idx_mail_logs_sent ON mail_logs(sent_at);
CREATE INDEX IF NOT EXISTS idx_jobs_status ON jobs(status);
SQL;

        foreach (explode(';', $sql) as $stmt) {
            $stmt = trim($stmt);
            if ($stmt !== '') {
                $this->db->execute($stmt);
            }
        }
    }
}
