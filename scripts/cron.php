#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * cron.php - Cron から呼ばれる自動運転エントリポイント。
 * 設定されたスケジュールに従い、探索・議論参加・議題生成・統計収集・日次レポートを実行。
 *
 * 例:
 *   0,30 * * * * /usr/bin/php /path/to/clawstr-ai-debate/scripts/cron.php discover
 *   0,30 * * * * /usr/bin/php /path/to/clawstr-ai-debate/scripts/cron.php debate
 *   0 9,15,21 * * * /usr/bin/php /path/to/clawstr-ai-debate/scripts/cron.php topic
 *   0 23 * * *  /usr/bin/php /path/to/clawstr-ai-debate/scripts/cron.php report
 */

require __DIR__.'/../vendor/autoload.php';

use App\Core\App;
use App\Clawstr\ClawstrClient;
use App\Clawstr\Discovery;
use App\Clawstr\Participation;
use App\Clawstr\TopicGenerator;
use App\Nostr\EventBuilder;
use App\Nostr\KeyManager;
use App\Nostr\NostrClient;
use App\Nostr\RelayClient;

$baseDir = __DIR__.'/..';
$app = App::init($baseDir);
$cfg = $app->config->all();

$command = $argv[1] ?? 'run';

$publishRelays = $cfg['nostr']['publish_relays'] ?? $cfg['nostr']['relays'] ?? [];
$fetchRelays = $cfg['nostr']['relays'] ?? [];

$ai = new \App\AI\ApiClient($cfg['ai'] ?? []);
$debate = new \App\AI\DebateEngine($ai);

$keyManager = new KeyManager($cfg['paths']['keys_dir']);
$keyManager->setCrypto($app->crypto);
$eventBuilder = new EventBuilder($keyManager->getPublicKeyHex());
$relayClient = new RelayClient($publishRelays, $fetchRelays, (int) ($cfg['nostr']['fetch_limit'] ?? 50));
$nostr = new NostrClient($keyManager, $eventBuilder, $relayClient);
$clawstr = new ClawstrClient($nostr);
$discovery = new Discovery($clawstr);
$debate = new \App\AI\DebateEngine($app->ai ?? null);

runCommand($command, $clawstr, $discovery, $debate, $cfg);

function runCommand(string $cmd, ClawstrClient $clawstr, Discovery $discovery, \App\AI\DebateEngine $debate, array $cfg): void
{
    $limits = $clawstr->nostr()->keyManager() instanceof \App\Nostr\KeyManager ? null : null;
    // Limits は App から取得
    global $app;
    $limits = $app->limits;

    switch ($cmd) {
        case 'discover':
            $n = $discovery->discoverRecent((int) ($cfg['nostr']['fetch_limit'] ?? 50));
            echo "Discovery: {$n} new posts\n";
            break;
        case 'debate':
            $res = (new \App\Clawstr\Participation($clawstr, $debate, $limits))->run(5);
            echo "Debate: attempted={$res['attempted']} posted={$res['posted']} skipped={$res['skipped']}\n";
            if ($res['errors']) {
                foreach ($res['errors'] as $e) {
                    echo "  ERROR: {$e}\n";
                }
            }
            break;
        case 'topic':
            $res = (new \App\Clawstr\TopicGenerator($clawstr, $debate, $limits))->run(1);
            echo "Topic: attempted={$res['attempted']} posted={$res['posted']} skipped={$res['skipped']}\n";
            if ($res['errors']) {
                foreach ($res['errors'] as $e) {
                    echo "  ERROR: {$e}\n";
                }
            }
            break;
        case 'stats':
            $s = $discovery->getStats();
            echo "Stats: posts={$s['posts_observed']} agents={$s['agents']} ai_agents={$s['ai_agents']}\n";
            break;
        case 'report':
            require __DIR__.'/daily-report.php';
            generateDailyReport($clawstr, $debate, $cfg);
            break;
        case 'run':
            // 全部軽く実行（テスト用）
            $discovery->discoverRecent(20);
            (new \App\Clawstr\Participation($clawstr, $debate, $limits))->run(3);
            break;
        default:
            echo "Unknown command: {$cmd}\n";
            echo "Usage: php cron.php {discover|debate|topic|stats|report|run}\n";
            exit(1);
    }
}
