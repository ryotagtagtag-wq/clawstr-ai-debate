#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * cron.php - Cron から呼ばれる自動運転エントリポイント。
 * 設定されたスケジュールに従い、探索・議論参加・統計記録・日次レポートを実行。
 *
 * 実際の PHP 実行パスとプロジェクトディレクトリは環境に合わせて設定してください。
 * 詳細な Cron 登録例はコマンド実行時のヘルプ（--help）を参照してください。
 */

require __DIR__.'/../vendor/autoload.php';

use App\Core\App;
use App\Core\CronRunner;

$baseDir = __DIR__.'/..';
$app = App::init($baseDir);
$runner = new CronRunner($app);

$command = $argv[1] ?? 'help';

try {
    switch ($command) {
        case 'run':
            $res = $runner->runMain();
            if (isset($res['skipped'])) {
                echo "自動運転: スキップ（{$res['reason']}）\n";
            } else {
                $d = $res['discover'];
                $b = $res['debate'];
                echo "自動運転: 探索新規={$d['new']} 観測={$d['observed']} "
                    ."試行={$b['attempted']} 投稿={$b['posted']} スキップ={$b['skipped']}\n";
                if ($b['errors']) {
                    foreach ($b['errors'] as $e) {
                        echo "  議論エラー: {$e}\n";
                    }
                }
                if ($d['errors']) {
                    foreach ($d['errors'] as $e) {
                        echo "  探索エラー: {$e}\n";
                    }
                }
            }
            break;

        case 'report':
            $res = $runner->runReport();
            if (isset($res['skipped'])) {
                echo "日次レポート: スキップ（{$res['reason']}）\n";
            } elseif ($res['success']) {
                echo "日次レポート: 送信完了\n";
            } else {
                echo "日次レポート: 送信失敗（{$res['error']}）\n";
                exit(1);
            }
            break;

        case 'topic':
            $res = $runner->runTopic();
            echo "自主議題生成: 試行={$res['attempted']} 投稿={$res['posted']} スキップ={$res['skipped']}\n";
            if ($res['errors']) {
                foreach ($res['errors'] as $e) {
                    echo "  議題エラー: {$e}\n";
                }
            }
            break;

        case 'discover':
            $res = $runner->runDiscover();
            echo "探索: 新規={$res['new']} 観測={$res['observed']}\n";
            if ($res['errors']) {
                foreach ($res['errors'] as $e) {
                    echo "  探索エラー: {$e}\n";
                }
            }
            break;

        case 'debate':
            $res = $runner->runDebate();
            echo "議論参加: 試行={$res['attempted']} 投稿={$res['posted']} スキップ={$res['skipped']}\n";
            if ($res['errors']) {
                foreach ($res['errors'] as $e) {
                    echo "  議論エラー: {$e}\n";
                }
            }
            break;

        case 'help':
        case '--help':
        case '-h':
        default:
            echo <<<HELP
========================================
       CLAWSTR AI DEBATE
       Cron エントリポイント
========================================

利用可能なコマンド:

  run      メイン自動実行（探索→議論参加→統計、2 分ごと想定）
  report   日次レポート生成・送信（毎日 15:00 JST 想定）
  topic    自主議題生成（メイン実行には含めない）
  discover Nostr 増分探索のみ実行
  debate   議論参加のみ実行
  help     このヘルプを表示

Cron 設定例（crontab -e）:

  */2 * * * * /usr/bin/php /path/to/clawstr-ai-debate/scripts/cron.php run
  0 15 * * *  /usr/bin/php /path/to/clawstr-ai-debate/scripts/cron.php report
  0 9,15,21 * * * /usr/bin/php /path/to/clawstr-ai-debate/scripts/cron.php topic

HELP;
            exit($command === 'help' ? 0 : 1);
    }
} catch (\Throwable $e) {
    echo "エラー: {$e->getMessage()}\n";
    exit(1);
}
