<?php

declare(strict_types=1);

namespace App\Clawstr;

use App\Core\App;
use App\Core\Database;

/**
 * Clawstr 探索。
 * リレーから投稿を取得し、SQLite に保存。重複取得を防ぎ、AIエージェントを識別。
 * ClawstrContentFilter により、Clawstr コンテンツのみを保存対象とする。
 * Nostr リレー経由で取得されたイベントがすべて Clawstr コンテンツとは限らない。
 */
class Discovery
{
    private ClawstrClient $clawstr;
    private ClawstrContentFilter $filter;
    private App $app;

    public function __construct(ClawstrClient $clawstr, ClawstrContentFilter $filter)
    {
        $this->clawstr = $clawstr;
        $this->filter = $filter;
        $this->app = App::instance();
    }

    public function clawstr(): ClawstrClient
    {
        return $this->clawstr;
    }

    public function filter(): ClawstrContentFilter
    {
        return $this->filter;
    }

    /**
     * リレーごとのチェックポイントを用いた増分取得。
     * ClawstrContentFilter で Clawstr コンテンツのみを保存対象とする。
     * 返り値: ['new' => int, 'observed' => int, 'clawstr' => int, 'errors' => array]
     */
    public function discoverIncremental(int $limit = 50): array
    {
        $db = $this->app->db;
        $cfg = $this->app->config->all();
        $relays = $cfg['nostr']['relays'] ?? [];
        $overlapWindow = (int) ($cfg['nostr']['overlap_window_sec'] ?? 300);
        $now = date('Y-m-d H:i:s');
        $result = ['new' => 0, 'observed' => 0, 'clawstr' => 0, 'errors' => []];

        foreach ($relays as $relayUrl) {
            $checkpoint = $this->getCheckpoint($relayUrl);
            $lastEventTs = (int) ($checkpoint['last_event_ts'] ?? 0);
            $since = max(0, $lastEventTs - $overlapWindow);

            $fetchResult = $this->clawstr->nostr()->fetchFromRelay($relayUrl, [
                'kinds' => [1],
                'since' => $since,
                'limit' => $limit,
            ]);
            $result['observed'] += count($fetchResult['events']);
            if (!$fetchResult['ok']) {
                $result['errors'][] = sprintf('relay %s: %s', $relayUrl, $fetchResult['error'] ?? 'unknown error');
                continue;
            }

            $newestTs = $lastEventTs;
            foreach ($fetchResult['events'] as $post) {
                $eventId = $post['id'] ?? null;
                if (!$eventId) {
                    continue;
                }
                $createdAt = (int) ($post['created_at'] ?? 0);
                if ($createdAt > 0 && $createdAt <= $lastEventTs) {
                    continue;
                }
                $exists = $db->row('SELECT 1 FROM discovered_posts WHERE event_id = :id', [':id' => $eventId]);
                if ($exists) {
                    continue;
                }

                // Clawstr コンテンツフィルタ：Clawstr 起源でないイベントは保存しない
                $clawstrResult = $this->filter->isClawstr($post);
                if (!$clawstrResult['isClawstr']) {
                    continue;
                }

                $authorPubkey = $post['pubkey'] ?? '';
                $authorNpub = $this->clawstr->nostr()->hexToNpub($authorPubkey);
                $content = $post['content'] ?? '';
                $subclaw = $clawstrResult['subclaw'] ?? '';
                $isAi = $this->clawstr->isAiAgent($post) ? 1 : 0;
                $refs = $this->clawstr->getThreadRefs($post);
                $db->execute(
                    'INSERT INTO discovered_posts (event_id, author_npub, author_pubkey_hex, content, kind, subclaw, reply_to_event_id, root_event_id, is_ai, clawstr_origin, clawstr_subclaw, first_seen, last_seen, relay)
                     VALUES (:id, :author_npub, :author_pubkey, :content, 1, :subclaw, :reply, :root, :is_ai, :origin, :subclaw, :now, :now, :relay)',
                    [
                        ':id' => $eventId,
                        ':author_npub' => $authorNpub,
                        ':author_pubkey' => $authorPubkey,
                        ':content' => $content,
                        ':subclaw' => $subclaw,
                        ':reply' => $refs['reply'],
                        ':root' => $refs['root'],
                        ':is_ai' => $isAi,
                        ':origin' => 'verified',
                        ':now' => $now,
                        ':relay' => $relayUrl,
                    ]
                );
                if ($isAi) {
                    $this->registerDiscoveredAgent($authorNpub, $authorPubkey, $post);
                }
                $result['new']++;
                $result['clawstr']++;
                if ($createdAt > $newestTs) {
                    $newestTs = $createdAt;
                }
            }

            // 正常取得＆永続化後にのみチェックポイントを進める
            if ($newestTs > $lastEventTs) {
                $this->saveCheckpoint($relayUrl, $newestTs);
            }
        }

        $this->app->log->info(sprintf('Discovery incremental: %d new posts (%d Clawstr, observed %d)', $result['new'], $result['clawstr'], $result['observed']));
        return $result;
    }

    /**
     * 特定サブクロウの投稿を探索。Clawstr フィルタ適用。
     */
    public function discoverSubclaw(string $subclaw, int $limit = 30): array
    {
        $db = $this->app->db;
        $now = date('Y-m-d H:i:s');
        $posts = $this->clawstr->nostr()->fetchPosts([
            'kinds' => [1],
            'tags' => ['t' => [$subclaw]],
            'limit' => $limit,
        ]);
        $result = ['new' => 0, 'observed' => count($posts), 'clawstr' => 0, 'errors' => []];

        foreach ($posts as $post) {
            $eventId = $post['id'] ?? null;
            if (!$eventId) continue;
            $exists = $db->row('SELECT 1 FROM discovered_posts WHERE event_id = :id', [':id' => $eventId]);
            if ($exists) continue;

            $clawstrResult = $this->filter->isClawstr($post);
            if (!$clawstrResult['isClawstr']) {
                continue;
            }

            $authorPubkey = $post['pubkey'] ?? '';
            $authorNpub = $this->clawstr->nostr()->hexToNpub($authorPubkey);
            $content = $post['content'] ?? '';
            $isAi = $this->clawstr->isAiAgent($post) ? 1 : 0;
            $refs = $this->clawstr->getThreadRefs($post);
            $db->execute(
                'INSERT INTO discovered_posts (event_id, author_npub, author_pubkey_hex, content, kind, subclaw, reply_to_event_id, root_event_id, is_ai, clawstr_origin, clawstr_subclaw, first_seen, last_seen, relay)
                 VALUES (:id, :author_npub, :author_pubkey, :content, 1, :subclaw, :reply, :root, :is_ai, :origin, :subclaw, :now, :now, :relay)',
                [
                    ':id' => $eventId,
                    ':author_npub' => $authorNpub,
                    ':author_pubkey' => $authorPubkey,
                    ':content' => $content,
                    ':subclaw' => $clawstrResult['subclaw'],
                    ':reply' => $refs['reply'],
                    ':root' => $refs['root'],
                    ':is_ai' => $isAi,
                    ':origin' => 'verified',
                    ':now' => $now,
                    ':relay' => '',
                ]
            );
            if ($isAi) {
                $this->registerDiscoveredAgent($authorNpub, $authorPubkey, $post);
            }
            $result['new']++;
            $result['clawstr']++;
        }
        return $result;
    }

    private function registerDiscoveredAgent(string $npub, string $pubkey, array $event): void
    {
        $db = $this->app->db;
        $now = date('Y-m-d H:i:s');
        $exists = $db->row('SELECT 1 FROM discovered_agents WHERE npub = :npub', [':npub' => $npub]);
        $profile = $this->clawstr->parseProfile($event);
        if ($exists) {
            $db->execute(
                'UPDATE discovered_agents SET last_seen = :now, name = COALESCE(:name, name), about = COALESCE(:about, about) WHERE npub = :npub',
                [':now' => $now, ':name' => $profile['name'], ':about' => $profile['about'], ':npub' => $npub]
            );
        } else {
            $db->execute(
                'INSERT INTO discovered_agents (npub, pubkey_hex, name, about, is_ai, first_seen, last_seen, relay)
                 VALUES (:npub, :pubkey, :name, :about, 1, :now, :now, :relay)',
                [':npub' => $npub, ':pubkey' => $pubkey, ':name' => $profile['name'], ':about' => $profile['about'], ':now' => $now, ':relay' => '']
            );
        }
    }

    /**
     * 未返信の参加候補投稿を取得。
     * Clawstr 起源が verified な投稿のみを返す。
     */
    public function getParticipationCandidates(int $limit = 20): array
    {
        $db = $this->app->db;
        $myNpub = $this->clawstr->getNpub();
        return $db->query(
            'SELECT * FROM discovered_posts
             WHERE clawstr_origin = :origin
               AND event_id NOT IN (SELECT thread_id FROM messages WHERE type = "reply")
               AND author_npub != :me
             ORDER BY last_seen DESC
             LIMIT :limit',
            [':origin' => 'verified', ':me' => $myNpub, ':limit' => (int) $limit]
        );
    }

    public function getStats(): array
    {
        $db = $this->app->db;
        $posts = (int) $db->row('SELECT COUNT(*) as c FROM discovered_posts WHERE clawstr_origin = :origin', [':origin' => 'verified'])['c'];
        $agents = (int) $db->row('SELECT COUNT(*) as c FROM discovered_agents')['c'];
        $aiAgents = (int) $db->row('SELECT COUNT(*) as c FROM discovered_agents WHERE is_ai = 1')['c'];
        return ['posts_observed' => $posts, 'agents' => $agents, 'ai_agents' => $aiAgents];
    }

    public function collectDailyStats(string $date): array
    {
        $db = $this->app->db;
        $postsObserved = (int) $db->row('SELECT COUNT(*) as c FROM discovered_posts WHERE clawstr_origin = :origin', [':origin' => 'verified'])['c'];
        $activeAuthors = (int) $db->row('SELECT COUNT(DISTINCT author_npub) as c FROM discovered_posts WHERE clawstr_origin = :origin', [':origin' => 'verified'])['c'];
        $aiAgents = (int) $db->row('SELECT COUNT(*) as c FROM discovered_agents WHERE is_ai = 1')['c'];
        $activeDiscussions = (int) $db->row(
            'SELECT COUNT(DISTINCT root_event_id) as c FROM discovered_posts WHERE clawstr_origin = :origin AND root_event_id IS NOT NULL',
            [':origin' => 'verified']
        )['c'];
        $newPosts = (int) $db->row(
            'SELECT COUNT(*) as c FROM discovered_posts WHERE clawstr_origin = :origin AND DATE(first_seen) = :d',
            [':origin' => 'verified', ':d' => $date]
        )['c'];
        $myTopics = (int) $db->row(
            'SELECT COUNT(*) as c FROM messages WHERE type = :t AND DATE(created_at) = :d',
            [':t' => 'topic', ':d' => $date]
        )['c'];
        $myReplies = (int) $db->row(
            'SELECT COUNT(*) as c FROM messages WHERE type = :t AND DATE(created_at) = :d',
            [':t' => 'reply', ':d' => $date]
        )['c'];

        $db->execute(
            'INSERT OR REPLACE INTO daily_statistics (date, posts_observed, active_authors, ai_agents, active_discussions, new_posts, my_topics, my_participations, created_at)
             VALUES (:date, :po, :aa, :ai, :ad, :np, :mt, :mr, :now)',
            [
                ':date' => $date,
                ':po' => $postsObserved,
                ':aa' => $activeAuthors,
                ':ai' => $aiAgents,
                ':ad' => $activeDiscussions,
                ':np' => $newPosts,
                ':mt' => $myTopics,
                ':mr' => $myReplies,
                ':now' => date('Y-m-d H:i:s'),
            ]
        );

        $this->collectTrends($date);

        return [
            'posts_observed' => $postsObserved,
            'active_authors' => $activeAuthors,
            'ai_agents' => $aiAgents,
            'active_discussions' => $activeDiscussions,
            'new_posts' => $newPosts,
            'my_topics' => $myTopics,
            'my_replies' => $myReplies,
        ];
    }

    private function collectTrends(string $date): void
    {
        $db = $this->app->db;
        $posts = $db->query(
            'SELECT content, subclaw FROM discovered_posts WHERE clawstr_origin = :origin AND DATE(last_seen) = :d ORDER BY last_seen DESC LIMIT 100',
            [':origin' => 'verified', ':d' => $date]
        );
        $counts = [];
        foreach ($posts as $p) {
            $sub = $p['subclaw'] ?? 'unknown';
            $counts[$sub] = ($counts[$sub] ?? 0) + 1;
        }
        arsort($counts);
        $rank = 0;
        foreach ($counts as $theme => $score) {
            if (++$rank > 8) break;
            $db->execute(
                'INSERT OR REPLACE INTO platform_trends (date, theme, score, source, created_at)
                 VALUES (:date, :theme, :score, :source, :now)',
                [':date' => $date, ':theme' => $theme, ':score' => (int) $score, ':source' => 'discovered_posts', ':now' => date('Y-m-d H:i:s')]
            );
        }
    }

    /**
     * チェックポイントを取得。
     */
    private function getCheckpoint(string $relayUrl): ?array
    {
        $db = $this->app->db;
        return $db->row('SELECT * FROM nostr_checkpoints WHERE relay_url = :url', [':url' => $relayUrl]);
    }

    /**
     * チェックポイントを保存（正常取得＆永続化後のみ呼び出し）。
     */
    private function saveCheckpoint(string $relayUrl, int $lastEventTs): void
    {
        $db = $this->app->db;
        $now = date('Y-m-d H:i:s');
        $overlap = (int) ($this->app->config->get('nostr.overlap_window_sec', 300));
        $exists = $db->row('SELECT 1 FROM nostr_checkpoints WHERE relay_url = :url', [':url' => $relayUrl]);
        if ($exists) {
            $db->execute(
                'UPDATE nostr_checkpoints SET last_success_at = :now, last_event_ts = :ts, overlap_window_sec = :ov, updated_at = :now WHERE relay_url = :url',
                [':now' => $now, ':ts' => $lastEventTs, ':ov' => $overlap, ':url' => $relayUrl]
            );
        } else {
            $db->execute(
                'INSERT INTO nostr_checkpoints (relay_url, last_success_at, last_event_ts, overlap_window_sec, updated_at)
                 VALUES (:url, :now, :ts, :ov, :now)',
                [':url' => $relayUrl, ':now' => $now, ':ts' => $lastEventTs, ':ov' => $overlap]
            );
        }
    }

    /**
     * 日次レポートの対象期間を計算（Asia/Tokyo 基準、前日 15:00 ～ 当日 15:00）。
     * 返り値: ['start' => DateTime, 'end' => DateTime, 'start_str' => string, 'end_str' => string, 'label' => string, 'timezone' => string]
     */
    public static function calculateReportPeriod(array $cfg): array
    {
        $tzName = $cfg['system']['timezone'] ?? 'Asia/Tokyo';
        $tz = new \DateTimeZone($tzName);
        $now = new \DateTime('now', $tz);
        $reportHour = (int) ($cfg['mail']['report_hour'] ?? 15);
        $periodEnd = new \DateTime('now', $tz);
        $periodEnd->setTime($reportHour, 0, 0);
        if ($now < $periodEnd) {
            $periodEnd->modify('-1 day');
        }
        $periodStart = clone $periodEnd;
        $periodStart->modify('-1 day');
        return [
            'start' => $periodStart,
            'end' => $periodEnd,
            'start_str' => $periodStart->format('Y-m-d H:i:s'),
            'end_str' => $periodEnd->format('Y-m-d H:i:s'),
            'label' => $periodEnd->format('Y-m-d'),
            'timezone' => $tzName,
        ];
    }
}
