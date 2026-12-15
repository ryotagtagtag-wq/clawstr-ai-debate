<?php

declare(strict_types=1);

namespace App\Core;

/**
 * シンプルファイルログ。
 * 秘密鍵・APIキー等は一切出力しない。
 */
class Logger
{
    private string $logDir;
    private bool $debug;

    public function __construct(string $logDir, bool $debug = false)
    {
        $this->logDir = $logDir;
        $this->debug = $debug;
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0700, true);
        }
    }

    private function path(string $type): string
    {
        return $this->logDir.'/'.$type.'.log';
    }

    private function write(string $type, string $level, string $message): void
    {
        $ts = date('Y-m-d H:i:s');
        $line = sprintf("[%s] [%s] %s%s", $ts, $level, $message, PHP_EOL);
        file_put_contents($this->path($type), $line, FILE_APPEND | LOCK_EX);
    }

    public function info(string $message, string $type = 'system'): void
    {
        $this->write($type, 'INFO', $message);
    }

    public function warn(string $message, string $type = 'system'): void
    {
        $this->write($type, 'WARN', $message);
    }

    public function error(string $message, string $type = 'system'): void
    {
        $this->write($type, 'ERROR', $message);
    }

    public function debug(string $message, string $type = 'system'): void
    {
        if ($this->debug) {
            $this->write($type, 'DEBUG', $message);
        }
    }

    public function ai(string $message): void
    {
        // AI API呼び出しログ（キーは含まない）
        $this->write('ai', 'INFO', $message);
    }

    public function nostr(string $message): void
    {
        $this->write('nostr', 'INFO', $message);
    }

    public function mail(string $message): void
    {
        $this->write('mail', 'INFO', $message);
    }

    public function tail(string $type = 'system', int $lines = 50): string
    {
        $path = $this->path($type);
        if (!is_file($path)) {
            return '(no log)';
        }
        $content = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $slice = array_slice($content, -$lines);
        return implode(PHP_EOL, $slice);
    }
}
