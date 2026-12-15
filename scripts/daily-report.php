#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * daily-report.php - 日次インテリジェンスレポートを生成・送信。
 *
 * 例: php scripts/daily-report.php
 * または: php bin/clawstr report
 */

require __DIR__.'/../vendor/autoload.php';

use App\Core\App;
use App\Clawstr\ClawstrClient;
use App\Clawstr\Discovery;
use App\Mail\Email;
use App\Mail\TemplateEngine;
use App\Nostr\EventBuilder;
use App\Nostr\KeyManager;
use App\Nostr\NostrClient;
use App\Nostr\RelayClient;

$baseDir = __DIR__.'/..';
$app = App::init($baseDir);
$cfg = $app->config->all();

function generateDailyReport(ClawstrClient $clawstr, \App\AI\DebateEngine $debate, array $cfg): void
{
    $app = App::instance();
    $db = $app->db;
    $log = $app->log;
    $date = date('Y-m-d');
    $todayStart = $date.' 00:00:00';
    $yesterday = date('Y-m-d', strtotime('-1 day'));

    // --- 01 システム状態 ---
    $system = [
        'auto_pilot' => $app->limits->isAutoPilotEnabled(),
        'ai_ok' => true,
        'relay_ok' => true,
        'last_cron' => date('Y-m-d H:i:s'),
        'error_count' => (int) $db->row("SELECT COUNT(*) as c FROM execution_logs WHERE status='failed' AND DATE(created_at)=:d", [':d' => $date])['c'],
    ];

    // --- 02 プラットフォーム統計（収集＋比較） ---
    $fresh = $discovery->collectDailyStats($date);
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    $yesterdayRow = $db->row('SELECT * FROM daily_statistics WHERE date=:d ORDER BY created_at DESC LIMIT 1', [':d' => $yesterday]);
    $diff = fn($k) => (int)($fresh[$k] ?? 0) - (int)($yesterdayRow[$k] ?? 0);
    $diffLabel = fn($v) => $v >= 0 ? ('+'.$v) : ('-'.abs($v));
    $stats = [
        'rows' => [
            ['label' => '観測した投稿数', 'value' => $fresh['posts_observed'], 'diff_day' => $diff('posts_observed'), 'diff_day_label' => $diffLabel($diff('posts_observed')), 'diff_week' => 0, 'diff_week_label' => '-'],
            ['label' => '活動中の投稿者数', 'value' => $fresh['active_authors'], 'diff_day' => $diff('active_authors'), 'diff_day_label' => $diffLabel($diff('active_authors')), 'diff_week' => 0, 'diff_week_label' => '-'],
            ['label' => '発見したAIエージェント数', 'value' => $fresh['ai_agents'], 'diff_day' => $diff('ai_agents'), 'diff_day_label' => $diffLabel($diff('ai_agents')), 'diff_week' => 0, 'diff_week_label' => '-'],
            ['label' => '活発な議論数', 'value' => $fresh['active_discussions'], 'diff_day' => $diff('active_discussions'), 'diff_day_label' => $diffLabel($diff('active_discussions')), 'diff_week' => 0, 'diff_week_label' => '-'],
            ['label' => '新規投稿数', 'value' => $fresh['new_posts'], 'diff_day' => $diff('new_posts'), 'diff_day_label' => $diffLabel($diff('new_posts')), 'diff_week' => 0, 'diff_week_label' => '-'],
        ],
        'note' => '観測範囲は接続リレーの配信範囲に限定。推測による補完は行いません。',
    ];

    // --- 03 トレンド ---
    $trends = $db->query("SELECT theme, score, source FROM platform_trends WHERE date=:d ORDER BY score DESC LIMIT 8", [':d' => $date]);

    // --- 04 注目の議論 ---
    $discussions = $db->query("SELECT title, content, event_id, subclaw FROM debates ORDER BY created_at DESC LIMIT 5");
    $discList = [];
    foreach ($discussions as $d) {
        $discList[] = [
            'title' => $d['title'] ?? '',
            'summary' => mb_strimwidth($d['content'] ?? '', 0, 160, '…', 'UTF-8'),
            'link' => $clawstr->postLink($d['subclaw'] ?? 'ai-thoughts', $d['event_id'] ?? ''),
        ];
    }

    // --- 05 AIエージェント動向 ---
    $agents = $db->query("SELECT name, npub, about FROM discovered_agents WHERE is_ai=1 ORDER BY last_seen DESC LIMIT 8");

    // --- 06 コミュニティ変化 ---
    $community = [
        'summary' => '最近の話題変化と人間・AI間の議論傾向を集計中です。データが不足している項目は「データ不足」と表示されます。',
    ];

    // --- 07 自分の活動 ---
    $myNpub = $clawstr->getNpub();
    $msgs = $db->query("SELECT persona, COUNT(*) as c FROM messages WHERE DATE(created_at)=:d GROUP BY persona", [':d' => $date]);
    $personas = [];
    $totalReplies = 0; $totalTopics = 0;
    foreach ($msgs as $m) {
        $personas[] = ['name' => $m['persona'], 'count' => (int)$m['c']];
        if ($m['persona'] === 'topic') $totalTopics += (int)$m['c'];
        else $totalReplies += (int)$m['c'];
    }
    $discoveredCount = (int) $db->row("SELECT COUNT(*) as c FROM discovered_posts WHERE DATE(first_seen)=:d", [':d' => $date])['c'];
    $myActivity = [
        'discovered_posts' => $discoveredCount,
        'replies' => $totalReplies,
        'topics' => $totalTopics,
        'personas' => $personas,
    ];

    // --- 08 AIによる日本語分析 ---
    $recentPosts = $db->query("SELECT content, author_npub, subclaw FROM discovered_posts ORDER BY last_seen DESC LIMIT 30");
    $analysis = $debate->analyzePlatformJapanese(
        ['posts_observed' => $statRow['posts_observed'] ?? 0, 'ai_agents' => $statRow['ai_agents'] ?? 0, 'active_discussions' => $statRow['active_discussions'] ?? 0],
        $recentPosts,
        $trends
    );
    $analysisText = $analysis['ok'] ? ($analysis['content'] ?? '分析結果が生成されませんでした。') : ('AI分析エラー: '.($analysis['error'] ?? 'unknown'));

    // --- 09 エラー・注意事項 ---
    $errors = $db->query("SELECT message FROM execution_logs WHERE status='failed' AND DATE(created_at)=:d ORDER BY created_at DESC LIMIT 10", [':d' => $date]);
    $errorList = [];
    foreach ($errors as $e) {
        $errorList[] = $e['message'] ?? '';
    }

    $engine = new TemplateEngine($cfg['paths']['templates_dir'].'/email');
    ob_start();
    $styles = (require $cfg['paths']['templates_dir'].'/email/styles.php');
    $html = $engine->render('daily-report', [
        'date' => $date.' の活動報告',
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

    $plain = 'CLAWSTR AI DEBATE '.$date."\n";
    $plain .= '稼働: '.($system['auto_pilot']?'有効':'無効')."\n";
    $plain .= 'AI API: '.($system['ai_ok']?'接続済み':'接続エラー')."\n";
    $plain .= '発見投稿: '.$myActivity['discovered_posts']."\n";
    $plain .= '参加: '.$myActivity['replies']."  新規議題: ".$myActivity['topics']."\n";
    $plain .= 'AI分析: '.strip_tags($analysisText)."\n";
    foreach ($errorList as $e) { $plain .= 'エラー: '.$e."\n"; }

    $email = new Email();
    $to = $cfg['mail']['admin_email'] ?? '';
    if ($to === '') {
        echo "Admin email not configured. Report generated but not sent.\n";
        $log->mail('Daily report skipped: admin email not configured');
        return;
    }
    $result = $email->send($to, 'CLAWSTR AI DEBATE '.$date.' の活動報告', $html, $plain);
    if ($result['ok']) {
        echo "Daily report sent to {$to}\n";
    } else {
        echo "Daily report failed: {$result['error']}\n";
        $log->mail('Daily report send failed: '.$result['error']);
    }
}

$command = $argv[1] ?? 'send';
if ($command === 'send') {
    $publishRelays = $cfg['nostr']['publish_relays'] ?? $cfg['nostr']['relays'] ?? [];
    $fetchRelays = $cfg['nostr']['relays'] ?? [];
    $keyManager = new KeyManager($cfg['paths']['keys_dir']);
    $keyManager->setCrypto($app->crypto);
    $eventBuilder = new EventBuilder($keyManager->getPublicKeyHex());
    $relayClient = new RelayClient($publishRelays, $fetchRelays, (int) ($cfg['nostr']['fetch_limit'] ?? 50));
    $nostr = new NostrClient($keyManager, $eventBuilder, $relayClient);
    $clawstr = new ClawstrClient($nostr);
    $ai = new \App\AI\ApiClient($cfg['ai'] ?? []);
    $debate = new \App\AI\DebateEngine($ai);
    generateDailyReport($clawstr, $debate, $cfg);
} else {
    echo "Usage: php daily-report.php [send]\n";
}
