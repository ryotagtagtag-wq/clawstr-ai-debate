#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * worker.php - ジョブキュー処理ワーカー。
 * SQLite ジョブキューから処理を取り出して順次実行。
 * Cron や手動実行から呼び出す。
 *
 * 例:
 *   php scripts/worker.php
 */

require __DIR__.'/../vendor/autoload.php';

use App\Core\App;
use App\Core\JobQueue;

$baseDir = __DIR__.'/..';
$app = App::init($baseDir);

$jobs = $app->jobs;
$workerId = (int) getmypid();

$claimed = $jobs->claim($workerId, 10);
echo "ワーカー #{$workerId}: ".count($claimed)." 件のジョブを取得\n";

foreach ($claimed as $job) {
    $jobId = (int) $job['id'];
    $type = $job['type'];
    $payload = json_decode($job['payload'] ?? '{}', true);
    echo "ジョブ #{$jobId} [{$type}] 処理中...\n";
    try {
        switch ($type) {
            case 'discover':
                // 実際の探索処理は scripts/cron.php discover と同様
                echo "  discover ジョブ (未実装: cron.php を使用)\n";
                break;
            case 'debate':
                echo "  debate ジョブ (未実装: cron.php を使用)\n";
                break;
            case 'topic':
                echo "  topic ジョブ (未実装: cron.php を使用)\n";
                break;
            case 'report':
                echo "  report ジョブ (未実装: daily-report.php を使用)\n";
                break;
            default:
                echo "  不明なジョブタイプ: {$type}\n";
        }
        $jobs->complete($jobId);
        echo "ジョブ #{$jobId} 完了\n";
    } catch (\Throwable $e) {
        $jobs->fail($jobId, $e->getMessage());
        echo "ジョブ #{$jobId} 失敗: ".$e->getMessage()."\n";
    }
}

echo "ワーカー #{$workerId}: 終了\n";
