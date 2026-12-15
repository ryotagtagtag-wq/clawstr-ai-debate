<?php

declare(strict_types=1);

namespace App\Core;

/**
 * 実行ロック（二重実行防止）。
 * flock 排他ロックをファイルで実装。プロセス終了で自動解放。
 */
class Lock
{
    private $fp;
    private string $lockFile;

    public function __construct(string $name, string $lockDir)
    {
        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0700, true);
        }
        $this->lockFile = $lockDir.'/'.$name.'.lock';
        $this->fp = fopen($this->lockFile, 'c+');
        if ($this->fp === false) {
            throw new \RuntimeException("Cannot open lock file: {$this->lockFile}");
        }
    }

    public function acquire(int $timeoutSec = 0): bool
    {
        $start = microtime(true);
        while (true) {
            $locked = flock($this->fp, LOCK_EX | LOCK_NB);
            if ($locked) {
                return true;
            }
            if ($timeoutSec <= 0) {
                return false;
            }
            if ((microtime(true) - $start) >= $timeoutSec) {
                return false;
            }
            usleep(200000); // 0.2s
        }
    }

    public function release(): void
    {
        flock($this->fp, LOCK_UN);
        fclose($this->fp);
        @unlink($this->lockFile);
    }

    public function __destruct()
    {
        if (is_resource($this->fp)) {
            $this->release();
        }
    }
}
