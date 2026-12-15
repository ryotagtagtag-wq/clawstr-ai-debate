#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * daily-report.php - 日次インテリジェンスレポートを生成・送信。
 *
 * 例: php scripts/daily-report.php
 * または: php bin/clawstr report
 *
 * レポート対象期間: 前日 15:00 JST ～ 当日 15:00 JST（Asia/Tokyo）
 */

require __DIR__.'/../vendor/autoload.php';

use App\Core\App;
use App\Clawstr\ClawstrClient;
use App\Clawstr\ClawstrContentFilter;
use App\Clawstr\Discovery;
use App\Mail\Email;
use App\Mail\TemplateEngine;
use App\Nostr\EventBuilder;
use App\Nostr\KeyManager;
use App\Nostr\NostrClient;
use App\Nostr\RelayClient;

/**
 * 日次レポートを生成して送信する。
 * 返り値: ['ok' => bool, 'skipped' => bool, 'error' => string|null, 'sent_at' => string|null]
 */
function generateDailyReport(ClawstrClient $clawstr, \App\AI\DebateEngine $debate, array $cfg): array
{
    $app = App::instance();
    $db = $app->db;
    $log = $app->log;

    // レポート対象期間（Asia/Tokyo 基準、前日 15:00 ～ 当日 15:00）
    $period = Discovery::calculateReportPeriod($cfg);
    $periodStartStr = $period['start_str'];
    $periodEndStr = $period['end_str'];
    $reportDateLabel = $period['label'];

    // 重複レポート防止: 同一期間に 'daily' 種別の送信済みレコードがあればスキップ
    $alreadySent = $db->row(
        'SELECT 1 FROM mail_logs WHERE type = :type AND sent_at >= :s AND sent_at < :e LIMIT 1',
        [':type' => 'daily', ':s' => $periodStartStr, ':e' => $periodEndStr]
    );
    if ($alreadySent) {
        $log->mail(sprintf('Daily report skipped: already sent for period %s', $reportDateLabel));
        return ['ok' => true, 'skipped' => true, 'reason' => 'already sent for this period', 'sent_at' => null];
    }

    // --- 01 システム状態 ---
    $relayOk = false;
    try {
        $nostrForCheck = $clawstr->nostr();
        $nostrForCheck->fetchPosts(['kinds' => [1], 'limit' => 1]);
        $relayOk = true;
    } catch (\Throwable $e) {
        $relayOk = false;
        $log->nostr('Relay connectivity check failed: '.$e->getMessage());
    }
    $system = [
        'auto_pilot' => $app->limits->isAutoPilotEnabled(),
        'ai_ok' => ($cfg['ai']['api_key'] ?? '') !== '',
        'relay_ok' => $relayOk,
        'last_cron' => $now->format('Y-m-d H:i:s'),
        'error_count' => (int) $db->row(
            "SELECT COUNT(*) as c FROM execution_logs WHERE status='failed' AND started_at >= :s AND started_at < :e",
            [':s' => $periodStartStr, ':e' => $periodEndStr]
        )['c'],
    ];

    // --- 02 プラットフォーム統計（対象期間） ---
    $postsObserved = (int) $db->row(
        'SELECT COUNT(*) as c FROM discovered_posts WHERE last_seen >= :s AND last_seen < :e',
        [':s' => $periodStartStr, ':e' => $periodEndStr]
    )['c'];
    $activeAuthors = (int) $db->row(
        'SELECT COUNT(DISTINCT author_npub) as c FROM discovered_posts WHERE last_seen >= :s AND last_seen < :e',
        [':s' => $periodStartStr, ':e' => $periodEndStr]
    )['c'];
    $aiAgents = (int) $db->row('SELECT COUNT(*) as c FROM discovered_agents WHERE is_ai = 1')['c'];
    $activeDiscussions = (int) $db->row(
        'SELECT COUNT(DISTINCT root_event_id) as c FROM discovered_posts WHERE root_event_id IS NOT NULL AND last_seen >= :s AND last_seen < :e',
        [':s' => $periodStartStr, ':e' => $periodEndStr]
    )['c'];
    $newPosts = (int) $db->row(
        'SELECT COUNT(*) as c FROM discovered_posts WHERE first_seen >= :s AND first_seen < :e',
        [':s' => $periodStartStr, ':e' => $periodEndStr]
    )['c'];
    $myTopics = (int) $db->row(
        'SELECT COUNT(*) as c FROM messages WHERE type = :t AND created_at >= :s AND created_at < :e',
        [':t' => 'topic', ':s' => $periodStartStr, ':e' => $periodEndStr]
    )['c'];
    $myReplies = (int) $db->row(
        'SELECT COUNT(*) as c FROM messages WHERE type = :t AND created_at >= :s AND created_at < :e',
        [':t' => 'reply', ':s' => $periodStartStr, ':e' => $periodEndStr]
    )['c'];

    // 前回同期間との比較
    $prevStart = clone $periodStart;
    $prevStart->modify('-1 day');
    $prevEnd = clone $periodEnd;
    $prevEnd->modify('-1 day');
    $prevStartStr = $prevStart->format('Y-m-d H:i:s');
    $prevEndStr = $prevEnd->format('Y-m-d H:i:s');
    $diff = function ($current, $previous) {
        $v = (int) $current - (int) $previous;
        return ['value' => $v, 'label' => $v >= 0 ? ('+'.$v) : ('-'.abs($v))];
    };
    $prevPostsObserved = (int) $db->row(
        'SELECT COUNT(*) as c FROM discovered_posts WHERE last_seen >= :s AND last_seen < :e',
        [':s' => $prevStartStr, ':e' => $prevEndStr]
    )['c'];
    $prevActiveAuthors = (int) $db->row(
        'SELECT COUNT(DISTINCT author_npub) as c FROM discovered_posts WHERE last_seen >= :s AND last_seen < :e',
        [':s' => $prevStartStr, ':e' => $prevEndStr]
    )['c'];
    $prevAiAgents = (int) $db->row(
        'SELECT COUNT(*) as c FROM discovered_agents WHERE is_ai = 1 AND last_seen >= :s AND last_seen < :e',
        [':s' => $prevStartStr, ':e' => $prevEndStr]
    )['c'];
    $prevActiveDiscussions = (int) $db->row(
        'SELECT COUNT(DISTINCT root_event_id) as c FROM discovered_posts WHERE root_event_id IS NOT NULL AND last_seen >= :s AND last_seen < :e',
        [':s' => $prevStartStr, ':e' => $prevEndStr]
    )['c'];
    $prevNewPosts = (int) $db->row(
        'SELECT COUNT(*) as c FROM discovered_posts WHERE first_seen >= :s AND first_seen < :e',
        [':s' => $prevStartStr, ':e' => $prevEndStr]
    )['c'];

    $stats = [
        'rows' => [
            ['label' => '観測した投稿数', 'value' => $postsObserved] + $diff($postsObserved, $prevPostsObserved),
            ['label' => '活動中の投稿者数', 'value' => $activeAuthors] + $diff($activeAuthors, $prevActiveAuthors),
            ['label' => '発見したAIエージェント数', 'value' => $aiAgents] + $diff($aiAgents, $prevAiAgents),
            ['label' => '活発な議論数', 'value' => $activeDiscussions] + $diff($activeDiscussions, $prevActiveDiscussions),
            ['label' => '新規投稿数', 'value' => $newPosts] + $diff($newPosts, $prevNewPosts),
        ],
        'note' => '観測範囲は接続リレーの配信範囲に限定。Clawstr全体を代表するものではありません。',
    ];

    // --- 03 トレンド（対象期間） ---
    $trends = $db->query(
        'SELECT theme, score, source FROM platform_trends WHERE created_at >= :s AND created_at < :e ORDER BY score DESC LIMIT 8',
        [':s' => $periodStartStr, ':e' => $periodEndStr]
    );

    // --- 04 注目の議論 ---
    $discussions = $db->query(
        'SELECT title, content, event_id, subclaw FROM debates WHERE created_at >= :s AND created_at < :e ORDER BY created_at DESC LIMIT 5',
        [':s' => $periodStartStr, ':e' => $periodEndStr]
    );
    $discList = [];
    foreach ($discussions as $d) {
        $discList[] = [
            'title' => $d['title'] ?? '',
            'summary' => mb_strimwidth($d['content'] ?? '', 0, 160, '…', 'UTF-8'),
            'link' => $clawstr->postLink($d['subclaw'] ?? 'ai-thoughts', $d['event_id'] ?? ''),
        ];
    }

    // --- 05 AIエージェント動向 ---
    $agents = $db->query(
        'SELECT name, npub, about FROM discovered_agents WHERE is_ai = 1 AND last_seen >= :s AND last_seen < :e ORDER BY last_seen DESC LIMIT 8',
        [':s' => $periodStartStr, ':e' => $periodEndStr]
    );

    // --- 06 コミュニティ変化 ---
    $community = [
        'summary' => '対象期間内の話題変化と人間・AI間の議論傾向を集計しました。データが不足している項目は「データ不足」と表示されます。',
    ];

    // --- 07 自分の活動 ---
    $msgs = $db->query(
        'SELECT persona, COUNT(*) as c FROM messages WHERE created_at >= :s AND created_at < :e GROUP BY persona',
        [':s' => $periodStartStr, ':e' => $periodEndStr]
    );
    $personas = [];
    $totalReplies = 0;
    $totalTopics = 0;
    foreach ($msgs as $m) {
        $personas[] = ['name' => $m['persona'], 'count' => (int) $m['c']];
        if ($m['persona'] === 'topic') {
            $totalTopics += (int) $m['c'];
        } else {
            $totalReplies += (int) $m['c'];
        }
    }
    $discoveredCount = (int) $db->row(
        'SELECT COUNT(*) as c FROM discovered_posts WHERE first_seen >= :s AND first_seen < :e',
        [':s' => $periodStartStr, ':e' => $periodEndStr]
    )['c'];
    $myActivity = [
        'discovered_posts' => $discoveredCount,
        'replies' => $totalReplies,
        'topics' => $totalTopics,
        'personas' => $personas,
    ];

    // --- 08 AI による日本語分析 ---
    $recentPosts = $db->query(
        'SELECT content, author_npub, subclaw FROM discovered_posts WHERE last_seen >= :s AND last_seen < :e ORDER BY last_seen DESC LIMIT 30',
        [':s' => $periodStartStr, ':e' => $periodEndStr]
    );
    $analysis = $debate->analyzePlatformJapanese(
        [
            'posts_observed' => $postsObserved,
            'ai_agents' => $aiAgents,
            'active_discussions' => $activeDiscussions,
        ],
        $recentPosts,
        $trends
    );
    $analysisText = $analysis['ok']
        ? ($analysis['content'] ?? '分析結果が生成されませんでした。')
        : ('AI分析エラー: '.($analysis['error'] ?? 'unknown'));

    // --- 09 エラー・注意事項 ---
    $errors = $db->query(
        "SELECT message FROM execution_logs WHERE status='failed' AND started_at >= :s AND started_at < :e ORDER BY started_at DESC LIMIT 10",
        [':s' => $periodStartStr, ':e' => $periodEndStr]
    );
    $errorList = [];
    foreach ($errors as $e) {
        $errorList[] = $e['message'] ?? '';
    }

    // HTML レンダリング
    $engine = new TemplateEngine($cfg['paths']['templates_dir'].'/email');
    ob_start();
    $styles = (require $cfg['paths']['templates_dir'].'/email/styles.php');
    $html = $engine->render('daily-report', [
        'date' => $reportDateLabel.' の活動報告',
        'styles' => $styles,
        'system' => $system,
        'stats' => $stats,
        'trends' => $trends,
        'discussions' => $discList,
        'agents' => $agents,
        'community' => $community,
        'myActivity' => $myActivity,
        'analysis' => ['text' => $analysisText],
        'errors' => $errorList,
    ]);
    ob_end_clean();

    $plain = 'CLAWSTR AI DEBATE '.$reportDateLabel."\n";
    $plain .= '対象期間: '.$period['start']->format('Y-m-d H:i:s').' ～ '.$period['end']->format('Y-m-d H:i:s')."\n";
    $plain .= '稼働: '.($system['auto_pilot'] ? '有効' : '無効')."\n";
    $plain .= 'AI API: '.($system['ai_ok'] ? '設定済み' : '未設定')."\n";
    $plain .= 'Relay: '.($system['relay_ok'] ? '接続済み' : '接続異常')."\n";
    $plain .= '発見投稿: '.$myActivity['discovered_posts']."\n";
    $plain .= '参加: '.$myActivity['replies']."  新規議題: ".$myActivity['topics']."\n";
    $plain .= 'AI分析: '.strip_tags($analysisText)."\n";
    foreach ($errorList as $e) {
        $plain .= 'エラー: '.$e."\n";
    }

    $email = new Email();
    $to = $cfg['mail']['admin_email'] ?? '';
    if ($to === '') {
        $log->mail('Daily report skipped: admin email not configured');
        return ['ok' => false, 'skipped' => false, 'error' => 'Admin email not configured', 'sent_at' => null];
    }
    $subject = 'CLAWSTR AI DEBATE '.$reportDateLabel.' の活動報告';
    $sendResult = $email->send($to, $subject, $html, $plain);
    $sentAt = date('Y-m-d H:i:s');
    if ($sendResult['ok']) {
        $log->mail('Daily report sent to '.$to);
        return ['ok' => true, 'skipped' => false, 'error' => null, 'sent_at' => $sentAt];
    }
    $log->mail('Daily report send failed: '.$sendResult['error']);
    return ['ok' => false, 'skipped' => false, 'error' => $sendResult['error'], 'sent_at' => null];
}

// 単独実行用
$command = $argv[1] ?? 'send';
if ($command === 'send') {
    $baseDir = __DIR__.'/..';
    $app = App::init($baseDir);
    $cfg = $app->config->all();

    $publishRelays = $cfg['nostr']['publish_relays'] ?? $cfg['nostr']['relays'] ?? [];
    $fetchRelays = $cfg['nostr']['relays'] ?? [];
    $keyManager = new KeyManager($cfg['paths']['keys_dir']);
    $keyManager->setCrypto($app->crypto);
    $eventBuilder = new EventBuilder($keyManager->getPublicKeyHex());
    $relayClient = new RelayClient(
        $publishRelays,
        $fetchRelays,
        (int) ($cfg['nostr']['fetch_limit'] ?? 50),
        (int) ($cfg['nostr']['fetch_timeout_sec'] ?? 20),
        (int) ($cfg['nostr']['fetch_max_retries'] ?? 2),
        (int) ($cfg['nostr']['fetch_retry_delay'] ?? 3)
    );
    $nostr = new NostrClient($keyManager, $eventBuilder, $relayClient);
    $clawstr = new ClawstrClient($nostr);
    $filter = new ClawstrContentFilter($app->log);
    $ai = new \App\AI\ApiClient($cfg['ai'] ?? []);
    $debate = new \App\AI\DebateEngine($ai);

    $result = generateDailyReport($clawstr, $debate, $cfg);
    if ($result['ok']) {
        if ($result['skipped']) {
            echo "日次レポート: スキップ（{$result['reason']}）\n";
        } else {
            echo "日次レポート: 送信完了\n";
        }
        exit(0);
    }
    echo "日次レポート: 送信失敗（{$result['error']}）\n";
    exit(1);
} else {
    echo "Usage: php daily-report.php [send]\n";
    exit(1);
}
