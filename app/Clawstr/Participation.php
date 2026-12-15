<?php

declare(strict_types=1);

namespace App\Clawstr;

use App\Core\App;
use App\Core\Limits;
use App\AI\DebateEngine;
use App\AI\Persona;

/**
 * 外部議論への自律参加。
 * 発見した投稿を分析し、返信すべきか判断して投稿する。重複返信を防ぐ。
 */
class Participation
{
    private ClawstrClient $clawstr;
    private DebateEngine $debate;
    private Limits $limits;
    private App $app;

    public function __construct(ClawstrClient $clawstr, DebateEngine $debate, Limits $limits)
    {
        $this->clawstr = $clawstr;
        $this->debate = $debate;
        $this->limits = $limits;
        $this->app = App::instance();
    }

    public function run(int $maxReplies = 5): array
    {
        $result = ['attempted' => 0, 'posted' => 0, 'skipped' => 0, 'errors' => []];
        if (!$this->limits->canPostReply()) {
            $result['skipped'] = 1;
            $result['errors'][] = 'Daily reply limit reached';
            return $result;
        }
        if (!$this->limits->respectMinInterval()) {
            $result['skipped'] = 1;
            $result['errors'][] = 'Minimum post interval not respected';
            return $result;
        }

        $candidates = $this->clawstr->getParticipationCandidates($maxReplies);
        foreach ($candidates as $cand) {
            if ($result['posted'] >= $maxReplies) break;
            if (!$this->limits->canPostReply()) break;
            if (!$this->limits->respectMinInterval()) break;

            $eventId = $cand['event_id'];
            $content = $cand['content'] ?? '';
            $author = $cand['author_npub'] ?? 'unknown';
            $replyCount = (int) ($cand['reply_count'] ?? 0);

            $analysis = $this->debate->analyzePost($content, $author, $replyCount);
            if (!$analysis['should_reply']) {
                $result['skipped']++;
                continue;
            }
            $persona = $analysis['persona'] ?? Persona::MODERATOR;
            if (!in_array($persona, Persona::all(), true)) {
                $persona = Persona::MODERATOR;
            }

            $result['attempted']++;
            $gen = $this->debate->generateReply($persona, $content, $author, $cand['subclaw'] ?? '');
            if (!$gen['ok']) {
                $result['errors'][] = 'AI generation failed: '.$gen['error'];
                continue;
            }
            $replyContent = trim($gen['content'] ?? '');
            if ($replyContent === '') {
                $result['skipped']++;
                continue;
            }
            // 安全性検査
            $safe = $this->debate->inspectSafety($replyContent);
            if (!$safe['safe']) {
                $result['errors'][] = 'Safety check failed: '.$safe['reason'];
                continue;
            }

            // 重複返信防止：同じ内容の返信が既に存在しないか
            $dup = $this->app->db->row(
                'SELECT 1 FROM messages WHERE content = :c AND thread_id = :t',
                [':c' => $replyContent, ':t' => $eventId]
            );
            if ($dup) {
                $result['skipped']++;
                continue;
            }

            $refs = $this->clawstr->getThreadRefs($cand);
            $rootId = $refs['root'] ?? $eventId;
            $posted = $this->clawstr->nostr()->reply(
                $replyContent,
                $eventId,
                $rootId,
                $cand['author_pubkey_hex'] ?? '',
                $cand['subclaw']
            );
            if ($posted['relays_ok'] > 0) {
                $this->recordMessage('reply', $eventId, $replyContent, $persona, $posted['event_id']);
                $this->limits->recordPost('reply', $eventId);
                $result['posted']++;
                $this->app->log->info(sprintf('Replied to %s as %s', $eventId, $persona));
            } else {
                $result['errors'][] = 'Publish failed (0 relays)';
            }
        }
        return $result;
    }

    private function recordMessage(string $type, string $threadId, string $content, string $persona, string $eventId): void
    {
        $db = $this->app->db;
        $db->execute(
            'INSERT INTO messages (type, thread_id, content, persona, status, created_at, updated_at)
             VALUES (:type, :thread_id, :content, :persona, :status, :now, :now)',
            [':type' => $type, ':thread_id' => $threadId, ':content' => $content, ':persona' => $persona, ':status' => 'sent', ':now' => date('Y-m-d H:i:s')]
        );
        // discovered_posts にスレッド参照を残す（thread_id = event_id）
    }
}
