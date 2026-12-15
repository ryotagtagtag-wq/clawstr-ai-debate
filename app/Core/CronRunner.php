<?php

declare(strict_types=1);

namespace App\Core;

use App\AI\ApiClient;
use App\AI\DebateEngine;
use App\Clawstr\ClawstrClient;
use App\Clawstr\ClawstrContentFilter;
use App\Clawstr\Discovery;
use App\Clawstr\Participation;
use App\Clawstr\TopicGenerator;
use App\Nostr\EventBuilder;
use App\Nostr\KeyManager;
use App\Nostr\NostrClient;
use App\Nostr\RelayClient;

/**
 * Cron 実行フローのオーケストレータ。
 * 排他ロック・増分取得・議論参加・統計記録・ロック解放を一貫して管理する。
 */
class CronRunner
{
    private App $app;
    private array $cfg;
    private Discovery $discovery;
    private DebateEngine $debate;
    private Limits $limits;
    private Logger $log;
    private string $keysDir;
    private ClawstrClient $clawstr;
    private ClawstrContentFilter $filter;

    public function __construct(App $app, ?Discovery $discovery = null, ?DebateEngine $debate = null)
    {
        $this->app = $app;
        $this->cfg = $app->config->all();
        $this->log = $app->log;
        $this->limits = $app->limits;
        $this->keysDir = $this->cfg['paths']['keys_dir'] ?? $app->config->get('paths.keys_dir', '');

        if ($discovery !== null) {
            $this->discovery = $discovery;
            $this->clawstr = $discovery->clawstr();
        } else {
            $publishRelays = $this->cfg['nostr']['publish_relays'] ?? $this->cfg['nostr']['relays'] ?? [];
            $fetchRelays = $this->cfg['nostr']['relays'] ?? [];
            $ai = new ApiClient($this->cfg['ai'] ?? []);
            $keyManager = new KeyManager($this->keysDir);
            $keyManager->setCrypto($app->crypto);
            $eventBuilder = new EventBuilder($keyManager->getPublicKeyHex());
            $relayClient = new RelayClient(
                $publishRelays,
                $fetchRelays,
                (int) ($this->cfg['nostr']['fetch_limit'] ?? 50),
                (int) ($this->cfg['nostr']['fetch_timeout_sec'] ?? 20),
                (int) ($this->cfg['nostr']['fetch_max_retries'] ?? 2),
                (int) ($this->cfg['nostr']['fetch_retry_delay'] ?? 3)
            );
            $nostr = new NostrClient($keyManager, $eventBuilder, $relayClient);
            $this->clawstr = new ClawstrClient($nostr);
            $this->filter = new ClawstrContentFilter($this->log);
            $this->discovery = new Discovery($this->clawstr, $this->filter);
        }
        $this->debate = $debate ?? new DebateEngine(new ApiClient($this->cfg['ai'] ?? []));
    }

    public function discovery(): Discovery
    {
        return $this->discovery;
    }

    public function clawstr(): ClawstrClient
    {
        return $this->clawstr;
    }

    public function debate(): DebateEngine
    {
        return $this->debate;
    }

    public function limits(): Limits
    {
        return $this->limits;
    }

    /**
     * メイン自動実行フロー（2 分ごと）。
     * ロック取得 → 探索 → 永続化 → 議論参加 → 統計記録 → ロック解放。
     */
    public function runMain(): array
    {
        $lockName = 'cron-main-run';
        $lock = new Lock($lockName, $this->keysDir);
        $startedAt = time();
        $acquired = false;

        try {
            $acquired = $lock->acquire(0);
            if (!$acquired) {
                $this->recordExecution('main_run', 'skipped', 'Another instance is running (lock held)', $startedAt, null, 0);
                return ['skipped' => true, 'reason' => 'locked'];
            }

            try {
                // 自動運転が無効ならスキップ
                if (!$this->limits->isAutoPilotEnabled()) {
                    $this->recordExecution('main_run', 'skipped', 'Auto pilot is disabled', $startedAt, null, 0);
                    return ['skipped' => true, 'reason' => 'auto_pilot_disabled'];
                }

                // 1. Nostr 増分探索と SQLite 永続化
                $fetchLimit = (int) ($this->cfg['nostr']['fetch_limit'] ?? 50);
                $discoverResult = $this->discovery->discoverIncremental($fetchLimit);

                // 2. 議論候補の特定と AI による参加（返信投稿）
                $maxReplies = (int) ($this->cfg['limits']['replies_per_day'] ?? 10);
                $debateResult = (new Participation(
                    $this->discovery,
                    $this->debate,
                    $this->limits
                ))->run($maxReplies);

                // 3. 実行統計記録
                $finishedAt = time();
                $duration = (float) ($finishedAt - $startedAt);
                $message = sprintf(
                    'discovered=%d observed=%d attempted=%d posted=%d skipped=%d',
                    $discoverResult['new'],
                    $discoverResult['observed'],
                    $debateResult['attempted'],
                    $debateResult['posted'],
                    $debateResult['skipped']
                );
                $this->recordExecution('main_run', 'success', $message, $startedAt, $finishedAt, $duration);

                return [
                    'success' => true,
                    'discover' => $discoverResult,
                    'debate' => $debateResult,
                ];
            } finally {
                if ($acquired) {
                    $lock->release();
                }
            }
        } catch (\Throwable $e) {
            $finishedAt = time();
            $duration = (float) ($finishedAt - $startedAt);
            $this->recordExecution('main_run', 'failed', $e->getMessage(), $startedAt, $finishedAt, $duration);
            throw $e;
        }
    }

    /**
     * 日次レポート生成・送信（毎日 15:00 JST、独立実行）。
     */
    public function runReport(): array
    {
        $lockName = 'cron-report';
        $lock = new Lock($lockName, $this->keysDir);
        $startedAt = time();
        $acquired = false;

        try {
            $acquired = $lock->acquire(0);
            if (!$acquired) {
                $this->recordExecution('daily_report', 'skipped', 'Another instance is running (lock held)', $startedAt, null, 0);
                return ['skipped' => true, 'reason' => 'locked'];
            }

            try {
                require $this->cfg['paths']['scripts_dir'] . '/daily-report.php';
                $clawstr = $this->clawstr;
                $clawstrDebate = $this->debate;
                $result = generateDailyReport($clawstr, $clawstrDebate, $this->cfg);

                $finishedAt = time();
                $duration = (float) ($finishedAt - $startedAt);
                if (is_array($result) && isset($result['ok']) && $result['ok'] === true) {
                    $this->recordExecution('daily_report', 'success', 'Daily report sent', $startedAt, $finishedAt, $duration);
                    return ['success' => true, 'report' => $result];
                }
                $this->recordExecution('daily_report', 'failed', is_array($result) ? ($result['error'] ?? 'unknown') : 'unknown result', $startedAt, $finishedAt, $duration);
                return ['success' => false, 'error' => is_array($result) ? ($result['error'] ?? 'unknown') : 'unknown'];
            } finally {
                if ($acquired) {
                    $lock->release();
                }
            }
        } catch (\Throwable $e) {
            $finishedAt = time();
            $duration = (float) ($finishedAt - $startedAt);
            $this->recordExecution('daily_report', 'failed', $e->getMessage(), $startedAt, $finishedAt, $duration);
            throw $e;
        }
    }

    /**
     * 自主議題生成（2 分ごとのメイン実行には含めない）。
     */
    public function runTopic(): array
    {
        $maxTopics = (int) ($this->cfg['limits']['new_topics_per_day'] ?? 3);
        $result = (new TopicGenerator(
            $this->clawstr,
            $this->debate,
            $this->limits,
            $this->filter
        ))->run($maxTopics);
        $this->recordExecution('topic_generation', !empty($result['errors']) ? 'failed' : 'success', json_encode($result, JSON_UNESCAPED_UNICODE), time(), time(), 0.0);
        return $result;
    }

    /**
     * 探索のみ実行。
     */
    public function runDiscover(): array
    {
        $fetchLimit = (int) ($this->cfg['nostr']['fetch_limit'] ?? 50);
        return $this->discovery->discoverIncremental($fetchLimit);
    }

    /**
     * 議論参加のみ実行。
     */
    public function runDebate(): array
    {
        $maxReplies = (int) ($this->cfg['limits']['replies_per_day'] ?? 10);
        return (new Participation(
            $this->discovery,
            $this->debate,
            $this->limits
        ))->run($maxReplies);
    }

    private function recordExecution(string $task, string $status, ?string $message, ?int $startedAt, ?int $finishedAt, float $duration): void
    {
        $started = $startedAt !== null ? date('Y-m-d H:i:s', $startedAt) : date('Y-m-d H:i:s');
        $finished = $finishedAt !== null ? date('Y-m-d H:i:s', $finishedAt) : null;
        $this->app->db->execute(
            'INSERT INTO execution_logs (task, status, message, started_at, finished_at, duration_sec)
             VALUES (:task, :status, :message, :started_at, :finished_at, :duration)',
            [
                ':task' => $task,
                ':status' => $status,
                ':message' => $message,
                ':started_at' => $started,
                ':finished_at' => $finished,
                ':duration' => $duration,
            ]
        );
    }
}
