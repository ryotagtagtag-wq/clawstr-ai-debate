<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Lock;
use PHPUnit\Framework\TestCase;

class LockTest extends TestCase
{
    private string $lockDir;

    protected function setUp(): void
    {
        $this->lockDir = sys_get_temp_dir().'/clawstr-lock-test-'.uniqid('', true);
        @mkdir($this->lockDir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->lockDir.'/*.lock') as $file) {
            @unlink($file);
        }
        @rmdir($this->lockDir);
    }

    public function testAcquireAndRelease(): void
    {
        $lock = new Lock('test-lock', $this->lockDir);
        $this->assertTrue($lock->acquire(0));
        $lock->release();
        // 解放後は再取得可能
        $lock2 = new Lock('test-lock', $this->lockDir);
        $this->assertTrue($lock2->acquire(0));
        $lock2->release();
    }

    public function testConcurrentPrevention(): void
    {
        $lock1 = new Lock('concurrent-lock', $this->lockDir);
        $this->assertTrue($lock1->acquire(0));

        $lock2 = new Lock('concurrent-lock', $this->lockDir);
        $this->assertFalse($lock2->acquire(0));

        $lock1->release();
        // 解放後は取得可能
        $this->assertTrue($lock2->acquire(0));
        $lock2->release();
    }

    public function testDestructReleasesLock(): void
    {
        $lock = new Lock('destruct-lock', $this->lockDir);
        $this->assertTrue($lock->acquire(0));
        unset($lock);
        // デストラクタで解放されるため再取得可能
        $lock2 = new Lock('destruct-lock', $this->lockDir);
        $this->assertTrue($lock2->acquire(0));
        $lock2->release();
    }

    public function testAcquireWithTimeoutReturnsFalseImmediately(): void
    {
        $lock = new Lock('timeout-lock', $this->lockDir);
        $this->assertTrue($lock->acquire(0));

        $lock2 = new Lock('timeout-lock', $this->lockDir);
        // timeoutSec=0 なので即座に false
        $this->assertFalse($lock2->acquire(0));
        $lock->release();
    }
}
