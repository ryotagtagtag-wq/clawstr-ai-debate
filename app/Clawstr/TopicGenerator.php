<?php

declare(strict_types=1);

namespace App\Clawstr;

use App\Core\App;
use App\Core\Limits;
use App\AI\DebateEngine;
use App\AI\Persona;

/**
 * 自主議題生成。
 * 過去の議題との重複を確認し、新しい議題を生成して投稿する。
 * ClawstrContentFilter により、投稿先サブクロウが有効な Clawstr 識別子かを検証する。
 */
class TopicGenerator
{
    private ClawstrClient $clawstr;
    private DebateEngine $debate;
    private Limits $limits;
    private ClawstrContentFilter $filter;
    private App $app;

    public function __construct(ClawstrClient $clawstr, DebateEngine $debate, Limits $limits, ClawstrContentFilter $filter)
    {
        $this->clawstr = $clawstr;
        $this->debate = $debate;
        $this->limits = $limits;
        $this->filter = $filter;
        $this->app = App::instance();
    }

    public function run(int $maxTopics = 1): array
    {
        $result = ['attempted' => 0, 'posted' => 0, 'skipped' => 0, 'errors' => []];
        if (!$this->limits->canPostNewTopic()) {
            $result['skipped'] = 1;
            $result['errors'][] = 'Daily new topic limit reached';
            return $result;
        }
        if (!$this->limits->respectMinInterval()) {
            $result['skipped'] = 1;
            $result['errors'][] = 'Minimum post interval not respected';
            return $result;
        }

        $past = $this->app->db->query('SELECT title FROM topics ORDER BY created_at DESC LIMIT 20');
        $pastTopics = array_column($past, 'title');

        for ($i = 0; $i < $maxTopics; $i++) {
            if (!$this->limits->canPostNewTopic()) break;
            if (!$this->limits->respectMinInterval()) break;
            $result['attempted']++;

            $gen = $this->debate->generateTopic($pastTopics);
            if (!$gen['ok']) {
                $result['errors'][] = 'Topic generation failed: '.$gen['error'];
                continue;
            }
            $topicTitle = trim($gen['topic'] ?? '');
            $content = trim($gen['content'] ?? '');
            $subclaw = $gen['subclaw'] ?? 'ai-thoughts';
            if ($topicTitle === '' || $content === '') {
                $result['skipped']++;
                continue;
            }
            // 重複チェック（タイトルの簡易比較）
            if (in_array($topicTitle, $pastTopics, true)) {
                $result['skipped']++;
                continue;
            }
            // 安全性検査
            $safe = $this->debate->inspectSafety($content);
            if (!$safe['safe']) {
                $result['errors'][] = 'Safety check failed: '.$safe['reason'];
                continue;
            }

            // 投稿先サブクロウが有効な Clawstr 識別子かを検証
            if (!$this->filter->isClawstrIdentifier('https://clawstr.com/c/'.$subclaw)) {
                $result['skipped']++;
                $this->app->log->nostr('Topic skipped: invalid Clawstr subclaw '.$subclaw);
                continue;
            }

            $persona = Persona::MODERATOR;
            // 内容から人格タグを推定
            foreach (Persona::all() as $p) {
                if (str_starts_with($content, '['.$p.']')) {
                    $persona = $p;
                    break;
                }
            }

            $db = $this->app->db;
            $now = date('Y-m-d H:i:s');
            $db->beginTransaction();
            try {
                $db->execute(
                    'INSERT INTO topics (title, content, subclaw, status, created_at, updated_at)
                     VALUES (:title, :content, :subclaw, :status, :now, :now)',
                    [':title' => $topicTitle, ':content' => $content, ':subclaw' => $subclaw, ':status' => 'posting', ':now' => $now]
                );
                $topicId = (int) $db->lastInsertId();

                $posted = $this->clawstr->nostr()->postNote($content, ['subclaw' => $subclaw]);
                if ($posted['relays_ok'] > 0) {
                    $db->execute(
                        'UPDATE topics SET event_id = :eid, status = :status, updated_at = :now WHERE id = :id',
                        [':eid' => $posted['event_id'], ':status' => 'posted', ':now' => $now, ':id' => $topicId]
                    );
                    $db->execute(
                        'INSERT INTO debates (root_event_id, root_author_npub, root_content, subclaw, status, created_at, updated_at)
                         VALUES (:eid, :npub, :content, :subclaw, :status, :now, :now)',
                        [':eid' => $posted['event_id'], ':npub' => $this->clawstr->getNpub(), ':content' => $content, ':subclaw' => $subclaw, ':status' => 'active', ':now' => $now]
                    );
                    $db->commit();
                    $this->limits->recordPost('topic', $posted['event_id']);
                    $pastTopics[] = $topicTitle;
                    $result['posted']++;
                    $this->app->log->info(sprintf('New topic posted: %s (%s)', $topicTitle, $posted['event_id']));
                } else {
                    $db->rollBack();
                    $result['errors'][] = 'Publish failed (0 relays)';
                }
            } catch (\Throwable $e) {
                $db->rollBack();
                $result['errors'][] = 'DB error: '.$e->getMessage();
            }
        }
        return $result;
    }
}
