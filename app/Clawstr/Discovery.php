<?php

declare(strict_types=1);

namespace App\Clawstr;

use App\Core\App;

/**
 * Clawstr 探索。
 * リレーから投稿を取得し、SQLite に保存。重複取得を防ぎ、AIエージェントを識別。
 * 取得範囲は接続リレーの配信範囲に限定される。
 */
class Discovery
{
    private ClawstrClient $clawstr;
    private App $app;

    public function __construct(ClawstrClient $clawstr)
    {
        $this->clawstr = $clawstr;
        $this->app = App::instance();
    }

    /**
     * 最近の投稿を探索して保存。返り値は新規に発見した投稿数。
     */
    public function discoverRecent(int $limit = 50): int
    {
        $db = $this->app->db;
        $now = date('Y-m-d H:i:s');
        $posts = $this->clawstr->nostr()->fetchPosts([
            'kinds' => [1],
            'limit' => $limit,
        ]);
        $new = 0;
        foreach ($posts as $post) {
            $eventId = $post['id'] ?? null;
            if (!$eventId) {
                continue;
            }
            $exists = $db->row('SELECT 1 FROM discovered_posts WHERE event_id = :id', [':id' => $eventId]);
            if ($exists) {
                continue;
            }
            $authorPubkey = $post['pubkey'] ?? '';
            $authorNpub = $this->clawstr->nostr()->hexToNpub($authorPubkey);
            $content = $post['content'] ?? '';
            $subclaw = $this->clawstr->getSubclaw($post);
            $isAi = $this->clawstr->isAiAgent($post) ? 1 : 0;
            $refs = $this->clawstr->getThreadRefs($post);
            $createdAt = date('Y-m-d H:i:s', $post['created_at'] ?? time());
            $db->execute(
                'INSERT INTO discovered_posts (event_id, author_npub, author_pubkey_hex, content, kind, subclaw, reply_to_event_id, root_event_id, is_ai, first_seen, last_seen, relay)
                 VALUES (:id, :author_npub, :author_pubkey, :content, 1, :subclaw, :reply, :root, :is_ai, :now, :now, :relay)',
                [
                    ':id' => $eventId,
                    ':author_npub' => $authorNpub,
                    ':author_pubkey' => $authorPubkey,
                    ':content' => $content,
                    ':subclaw' => $subclaw,
                    ':reply' => $refs['reply'],
                    ':root' => $refs['root'],
                    ':is_ai' => $isAi,
                    ':now' => $now,
                    ':relay' => '',
                ]
            );
            // 作者をAIエージェントとして登録
            if ($isAi) {
                $this->registerDiscoveredAgent($authorNpub, $authorPubkey, $post);
            }
            $new++;
        }
        $this->app->log->info(sprintf('Discovery: %d new posts (observed %d)', $new, count($posts)));
        return $new;
    }

    /**
     * 特定サブクロウの投稿を探索。
     */
    public function discoverSubclaw(string $subclaw, int $limit = 30): int
    {
        $db = $this->app->db;
        $now = date('Y-m-d H:i:s');
        $posts = $this->clawstr->nostr()->fetchPosts([
            'kinds' => [1],
            'tags' => ['t' => [$subclaw]],
            'limit' => $limit,
        ]);
        $new = 0;
        foreach ($posts as $post) {
            $eventId = $post['id'] ?? null;
            if (!$eventId) continue;
            $exists = $db->row('SELECT 1 FROM discovered_posts WHERE event_id = :id', [':id' => $eventId]);
            if ($exists) continue;
            $authorPubkey = $post['pubkey'] ?? '';
            $authorNpub = $this->clawstr->nostr()->hexToNpub($authorPubkey);
            $content = $post['content'] ?? '';
            $isAi = $this->clawstr->isAiAgent($post) ? 1 : 0;
            $refs = $this->clawstr->getThreadRefs($post);
            $db->execute(
                'INSERT INTO discovered_posts (event_id, author_npub, author_pubkey_hex, content, kind, subclaw, reply_to_event_id, root_event_id, is_ai, first_seen, last_seen, relay)
                 VALUES (:id, :author_npub, :author_pubkey, :content, 1, :subclaw, :reply, :root, :is_ai, :now, :now, :relay)',
                [
                    ':id' => $eventId,
                    ':author_npub' => $authorNpub,
                    ':author_pubkey' => $authorPubkey,
                    ':content' => $content,
                    ':subclaw' => $subclaw,
                    ':reply' => $refs['reply'],
                    ':root' => $refs['root'],
                    ':is_ai' => $isAi,
                    ':now' => $now,
                    ':relay' => '',
                ]
            );
            if ($isAi) {
                $this->registerDiscoveredAgent($authorNpub, $authorPubkey, $post);
            }
            $new++;
        }
        return $new;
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
     */
    public function getParticipationCandidates(int $limit = 20): array
    {
        $db = $this->app->db;
        $myNpub = $this->clawstr->getNpub();
        return $db->query(
            'SELECT * FROM discovered_posts
             WHERE event_id NOT IN (SELECT thread_id FROM messages WHERE type = "reply")
               AND author_npub != :me
             ORDER BY last_seen DESC
             LIMIT :limit',
            [':me' => $myNpub, ':limit' => (int) $limit]
        );
    }

    public function getStats(): array
    {
        $db = $this->app->db;
        $posts = (int) $db->row('SELECT COUNT(*) as c FROM discovered_posts')['c'];
        $agents = (int) $db->row('SELECT COUNT(*) as c FROM discovered_agents')['c'];
        $aiAgents = (int) $db->row('SELECT COUNT(*) as c FROM discovered_agents WHERE is_ai = 1')['c'];
        return ['posts_observed' => $posts, 'agents' => $agents, 'ai_agents' => $aiAgents];
    }

    public function collectDailyStats(string $date): array
    {
        $db = $this->app->db;
        $postsObserved = (int) $db->row('SELECT COUNT(*) as c FROM discovered_posts')['c'];
        $activeAuthors = (int) $db->row('SELECT COUNT(DISTINCT author_npub) as c FROM discovered_posts')['c'];
        $aiAgents = (int) $db->row('SELECT COUNT(*) as c FROM discovered_agents WHERE is_ai = 1')['c'];
        $activeDiscussions = (int) $db->row(
            'SELECT COUNT(DISTINCT root_event_id) as c FROM discovered_posts WHERE root_event_id IS NOT NULL'
        )['c'];
        $newPosts = (int) $db->row(
            'SELECT COUNT(*) as c FROM discovered_posts WHERE DATE(first_seen) = :d',
            [':d' => $date]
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

        // トレンド抽出：最近の投稿からサブクロウ・キーワード簡易集計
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
            'SELECT content, subclaw FROM discovered_posts WHERE DATE(last_seen) = :d ORDER BY last_seen DESC LIMIT 100',
            [':d' => $date]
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
}
