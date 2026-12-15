<?php

declare(strict_types=1);

namespace Tests;

use App\Clawstr\ClawstrClient;
use App\Clawstr\Discovery;
use App\Core\App;
use App\Core\CronRunner;
use App\Core\Database;
use App\AI\DebateEngine;
use PHPUnit\Framework\TestCase;

class MainRunFlowTest extends BaseTestCase
{
    private Database $db;
    private CronRunner $runner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = App::instance()->db;

        $clawstr = $this->createMock(ClawstrClient::class);

        $discovery = $this->createMock(Discovery::class);
        $discovery->method('discoverIncremental')->willReturn([
            'new' => 3, 'observed' => 10, 'errors' => [],
        ]);
        $discovery->method('clawstr')->willReturn($clawstr);
        $discovery->method('getParticipationCandidates')->willReturn([]);

        $debate = $this->createMock(DebateEngine::class);

        // 自動運転を有効にして runMain が実行されるようにする
        App::instance()->limits->setLimit('auto_pilot', true);

        $this->runner = new CronRunner(App::instance(), $discovery, $debate);
    }

    public function testRunMainExecutesFullFlowAndReleasesLock(): void
    {
        $result = $this->runner->runMain();

        $this->assertTrue($result['success']);
        $this->assertSame(3, $result['discover']['new']);
        $this->assertSame(0, $result['debate']['posted']);

        // 実行ログに success が記録されているか
        $log = $this->db->row(
            "SELECT * FROM execution_logs WHERE task='main_run' AND status='success' ORDER BY started_at DESC LIMIT 1"
        );
        $this->assertNotNull($log);
        $this->assertStringContainsString('discovered=3', $log['message']);
        $this->assertNotNull($log['finished_at']);
        $this->assertGreaterThanOrEqual(0, (float) $log['duration_sec']);

        // ロックが解放されているため、再実行可能
        $result2 = $this->runner->runMain();
        $this->assertTrue($result2['success']);
    }

    public function testRunMainSkipsWhenAutoPilotDisabled(): void
    {
        App::instance()->limits->setLimit('auto_pilot', false);
        $clawstr = $this->createMock(ClawstrClient::class);
        $discovery = $this->createMock(Discovery::class);
        $discovery->method('clawstr')->willReturn($clawstr);
        $runner = new CronRunner(App::instance(), $discovery, $this->createMock(DebateEngine::class));

        $result = $runner->runMain();
        $this->assertTrue($result['skipped']);
        $this->assertSame('auto_pilot_disabled', $result['reason']);

        $log = $this->db->row(
            "SELECT * FROM execution_logs WHERE task='main_run' AND status='skipped' ORDER BY started_at DESC LIMIT 1"
        );
        $this->assertNotNull($log);
    }

    public function testRunMainSkipsWhenLockHeld(): void
    {
        // 別の Lock インスタンスで排他ロックを保持
        $lockDir = App::instance()->config->get('paths.keys_dir');
        $heldLock = new \App\Core\Lock('cron-main-run', $lockDir);
        $this->assertTrue($heldLock->acquire(0));

        $clawstr = $this->createMock(ClawstrClient::class);
        $discovery = $this->createMock(Discovery::class);
        $discovery->method('clawstr')->willReturn($clawstr);
        $runner = new CronRunner(App::instance(), $discovery, $this->createMock(DebateEngine::class));

        $result = $runner->runMain();
        $this->assertTrue($result['skipped']);
        $this->assertSame('locked', $result['reason']);

        $heldLock->release();
    }
}
