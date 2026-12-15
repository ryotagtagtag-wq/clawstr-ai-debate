<?php

declare(strict_types=1);

namespace App\Core;

/**
 * 設定管理。
 * config/config.php.dist（デフォルト）と config/local.php（ユーザ設定）をマージ。
 * 秘密情報は storage/keys/* に暗号化保存され、local.php には平文で書き込まれない。
 */
class Config
{
    private array $data = [];
    private string $configFile;
    private string $localFile;

    public function __construct(string $configDir)
    {
        $this->configFile = $configDir.'/config.php.dist';
        $this->localFile  = $configDir.'/local.php';
        $this->load();
    }

    private function load(): void
    {
        $defaults = [];
        if (is_file($this->configFile)) {
            $defaults = (require $this->configFile) ?: [];
        }
        $local = [];
        if (is_file($this->localFile)) {
            $local = (require $this->localFile) ?: [];
        }
        $this->data = $this->deepMerge($defaults, $local);
    }

    private function deepMerge(array $a, array $b): array
    {
        $result = $a;
        foreach ($b as $k => $v) {
            if (is_array($v) && isset($result[$k]) && is_array($result[$k])) {
                $result[$k] = $this->deepMerge($result[$k], $v);
            } else {
                $result[$k] = $v;
            }
        }
        return $result;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $keys = explode('.', $key);
        $node = $this->data;
        foreach ($keys as $k) {
            if (!is_array($node) || !array_key_exists($k, $node)) {
                return $default;
            }
            $node = $node[$k];
        }
        return $node;
    }

    public function set(string $key, mixed $value): void
    {
        $keys = explode('.', $key);
        $node = &$this->data;
        foreach ($keys as $k) {
            if (!isset($node[$k]) || !is_array($node[$k])) {
                $node[$k] = [];
            }
            $node = &$node[$k];
        }
        $node = $value;
    }

    public function all(): array
    {
        return $this->data;
    }

    public function saveLocal(array $local): void
    {
        $content = "<?php\nreturn " . var_export($local, true) . ";\n";
        if (file_put_contents($this->localFile, $content, LOCK_EX) === false) {
            throw new \RuntimeException("Failed to write config file: {$this->localFile}");
        }
        @chmod($this->localFile, 0600);
        $this->load();
    }

    public function configFile(): string
    {
        return $this->configFile;
    }

    public function localFile(): string
    {
        return $this->localFile;
    }
}
