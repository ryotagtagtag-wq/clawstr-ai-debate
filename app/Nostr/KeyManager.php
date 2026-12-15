<?php

declare(strict_types=1);

namespace App\Nostr;

use App\Core\App;
use App\Core\Crypto;
use swentel\nostr\Key\Key;

/**
 * Nostr 鍵管理。
 * 秘密鍵は平文で保存せず、マスターキーで暗号化して storage/keys/secret.enc に保存。
 * npub/公開鍵は再利用可能。
 */
class KeyManager
{
    private string $keysDir;
    private string $secretEncPath;
    private ?Crypto $crypto = null;
    private ?string $privateKeyHex = null;
    private ?string $publicKeyHex = null;
    private ?string $npub = null;

    public function __construct(string $keysDir)
    {
        $this->keysDir = $keysDir;
        $this->secretEncPath = $keysDir.'/secret.enc';
    }

    public function setCrypto(Crypto $crypto): void
    {
        $this->crypto = $crypto;
    }

    public function keysExist(): bool
    {
        return is_file($this->secretEncPath) && $this->crypto !== null;
    }

    public function generate(): array
    {
        $key = new Key();
        $priv = $key->generatePrivateKey();
        $pub = $key->getPublicKey($priv);
        $npub = $key->convertPublicKeyToBech32($pub);
        $this->privateKeyHex = $priv;
        $this->publicKeyHex = $pub;
        $this->npub = $npub;
        return ['private_key_hex' => $priv, 'public_key_hex' => $pub, 'npub' => $npub];
    }

    public function saveEncrypted(string $privateKeyHex): void
    {
        if ($this->crypto === null) {
            throw new \RuntimeException('Crypto not initialized');
        }
        $enc = $this->crypto->encrypt($privateKeyHex);
        file_put_contents($this->secretEncPath, $enc, LOCK_EX);
        @chmod($this->secretEncPath, 0600);
        $this->privateKeyHex = $privateKeyHex;
        $k = new Key();
        $this->publicKeyHex = $k->getPublicKey($privateKeyHex);
        $this->npub = $k->convertPublicKeyToBech32($this->publicKeyHex);
    }

    public function loadPrivateKey(): string
    {
        if ($this->privateKeyHex !== null) {
            return $this->privateKeyHex;
        }
        if ($this->crypto === null || !is_file($this->secretEncPath)) {
            throw new \RuntimeException('Secret key not available. Run setup first.');
        }
        $enc = (string) file_get_contents($this->secretEncPath);
        $this->privateKeyHex = $this->crypto->decrypt($enc);
        $k = new Key();
        $this->publicKeyHex = $k->getPublicKey($this->privateKeyHex);
        $this->npub = $k->convertPublicKeyToBech32($this->publicKeyHex);
        return $this->privateKeyHex;
    }

    public function getPublicKeyHex(): string
    {
        if ($this->publicKeyHex !== null) {
            return $this->publicKeyHex;
        }
        $this->loadPrivateKey();
        return $this->publicKeyHex;
    }

    public function getNpub(): string
    {
        if ($this->npub !== null) {
            return $this->npub;
        }
        $this->loadPrivateKey();
        return $this->npub;
    }

    public function clearMemory(): void
    {
        $this->privateKeyHex = null;
    }
}
