<?php

declare(strict_types=1);

namespace App\Core;

use App\Database\Schema;

/**
 * アプリケーションコンテナ。設定・DB・ログ・各サブシステムを保持。
 */
class App
{
    private static ?self $instance = null;

    public Config $config;
    public Database $db;
    public Logger $log;
    public Crypto $crypto;
    public Lock $lock;
    public JobQueue $jobs;
    public Limits $limits;
    public Schema $schema;

    private function __construct(string $baseDir)
    {
        $configDir = $baseDir.'/config';
        $storageDir = $baseDir.'/storage';
        $keysDir = $storageDir.'/keys';
        $logsDir = $storageDir.'/logs';

        $this->config = new Config($configDir);

        $debug = (bool) $this->config->get('system.debug', false);
        $this->log = new Logger($logsDir, $debug);

        $dbPath = $storageDir.'/database.sqlite';
        $this->db = new Database($dbPath);

        $masterKeyPath = $keysDir.'/master.key';
        if (!is_file($masterKeyPath)) {
            Crypto::generateMasterKey($masterKeyPath);
        }
        $this->crypto = new Crypto($masterKeyPath);

        $apiKeyEncPath = $keysDir.'/api_key.enc';
        if (is_file($apiKeyEncPath) && (string) $this->config->get('ai.api_key', '') === '') {
            try {
                $this->config->set('ai.api_key', trim($this->crypto->decrypt((string) file_get_contents($apiKeyEncPath))));
            } catch (\Throwable $e) {
                $this->log->error('Failed to decrypt api_key.enc: ' . $e->getMessage());
            }
        }

        $this->lock = new Lock('clawstr-ai-debate', $keysDir);
        $this->schema = new Schema($this->db);
        $this->schema->init();

        $this->jobs = new JobQueue($this->db);
        $this->limits = new Limits($this->db, $this->config->all());
    }

    public static function init(string $baseDir): self
    {
        if (self::$instance === null) {
            self::$instance = new self($baseDir);
        }
        return self::$instance;
    }

    public static function instance(): self
    {
        if (self::$instance === null) {
            throw new \RuntimeException('App not initialized. Call App::init() first.');
        }
        return self::$instance;
    }
}
