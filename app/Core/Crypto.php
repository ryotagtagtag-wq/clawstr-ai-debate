<?php

declare(strict_types=1);

namespace App\Core;

/**
 * 秘密情報の暗号化ユーティリティ。
 * マスターキーは storage/keys/master.key (600) に保存。
 * 暗号化データは base64 + IV先頭付与。
 * ログへの秘密情報出力は行わない。
 */
class Crypto
{
    private string $key;
    private string $method = 'aes-256-cbc';

    public function __construct(string $masterKeyPath)
    {
        if (!is_file($masterKeyPath)) {
            throw new \RuntimeException("Master key not found: {$masterKeyPath}");
        }
        $this->key = (string) file_get_contents($masterKeyPath);
        if ($this->key === '') {
            throw new \RuntimeException("Master key is empty: {$masterKeyPath}");
        }
    }

    public static function generateMasterKey(string $path): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $key = bin2hex(random_bytes(32));
        file_put_contents($path, $key, LOCK_EX);
        @chmod($path, 0600);
    }

    public function encrypt(string $plaintext): string
    {
        $iv = random_bytes(openssl_cipher_iv_length($this->method));
        $ciphertext = openssl_encrypt($plaintext, $this->method, $this->key, OPENSSL_RAW_DATA, $iv);
        if ($ciphertext === false) {
            throw new \RuntimeException('Encryption failed');
        }
        return base64_encode($iv . $ciphertext);
    }

    public function decrypt(string $payload): string
    {
        $data = base64_decode($payload, true);
        if ($data === false) {
            throw new \RuntimeException('Invalid encrypted payload');
        }
        $ivLen = openssl_cipher_iv_length($this->method);
        $iv = substr($data, 0, $ivLen);
        $ciphertext = substr($data, $ivLen);
        $plaintext = openssl_decrypt($ciphertext, $this->method, $this->key, OPENSSL_RAW_DATA, $iv);
        if ($plaintext === false) {
            throw new \RuntimeException('Decryption failed');
        }
        return $plaintext;
    }
}
