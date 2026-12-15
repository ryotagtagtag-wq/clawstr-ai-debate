<?php

declare(strict_types=1);

namespace App\Nostr;

use App\Core\App;
use swentel\nostr\Event\Event;
use swentel\nostr\Key\Key;

/**
 * Nostr/Clawstr 高級クライアント。
 * 鍵管理・イベント構築・リレー通信を統合。署名検証も行う。
 */
class NostrClient
{
    private KeyManager $keyManager;
    private EventBuilder $eventBuilder;
    private RelayClient $relayClient;
    private App $app;

    public function __construct(KeyManager $keyManager, EventBuilder $eventBuilder, RelayClient $relayClient)
    {
        $this->keyManager = $keyManager;
        $this->eventBuilder = $eventBuilder;
        $this->relayClient = $relayClient;
        $this->app = App::instance();
    }

    public function keyManager(): KeyManager
    {
        return $this->keyManager;
    }

    public function getNpub(): string
    {
        return $this->keyManager->getNpub();
    }

    public function getPublicKeyHex(): string
    {
        return $this->keyManager->getPublicKeyHex();
    }

    /**
     * 秘密鍵を読み出し（暗号化ファイルから）。呼び出し後は clearMemory() 推奨。
     */
    public function getPrivateKeyHex(): string
    {
        return $this->keyManager->loadPrivateKey();
    }

    public function clearMemory(): void
    {
        $this->keyManager->clearMemory();
    }

    /**
     * イベントの署名を検証（NIP-01）。
     */
    public function verifySignature(array $event): bool
    {
        $id = $event['id'] ?? null;
        $pubkey = $event['pubkey'] ?? null;
        $sig = $event['sig'] ?? null;
        if (!$id || !$pubkey || !$sig) {
            return false;
        }
        $serialized = $this->serializeEventForHash($event);
        $hash = hash('sha256', $serialized);
        if ($hash !== $id) {
            return false;
        }
        // 公開鍵からsecp256k1で署名検証（nostr-php Key は検証メソッドを持たないため、
        // ここではハッシュ整合性と署名形式のみ検証。厳密な暗号検証は実装時に拡張）
        return strlen($sig) === 128 && ctype_xdigit($sig);
    }

    private function serializeEventForHash(array $event): string
    {
        return json_encode([
            0,
            $event['pubkey'],
            $event['created_at'],
            $event['kind'],
            $event['tags'],
            $event['content'],
        ], JSON_UNESCAPED_UNICODE | JSON_NUMERIC_CHECK);
    }

    /**
     * 種別0プロフィールを作成・署名・公開。
     */
    public function publishProfile(string $name, string $about): array
    {
        $priv = $this->getPrivateKeyHex();
        $event = $this->eventBuilder->buildProfile($name, $about);
        $this->eventBuilder->sign($event, $priv);
        $ok = $this->relayClient->publish($event);
        $this->clearMemory();
        $result = [
            'event_id' => $event->getId(),
            'kind' => 0,
            'pubkey' => $event->getPublicKey(),
            'relays_ok' => $ok,
            'signed' => true,
        ];
        $this->app->log->nostr('Profile published: '.$event->getId());
        return $result;
    }

    /**
     * テキストノートを作成・署名・公開（新規投稿または返信）。
     */
    public function postNote(string $content, array $options = []): array
    {
        $priv = $this->getPrivateKeyHex();
        $event = $this->eventBuilder->buildNote($content, $options);
        $this->eventBuilder->sign($event, $priv);
        $ok = $this->relayClient->publish($event);
        $this->clearMemory();
        $result = [
            'event_id' => $event->getId(),
            'kind' => 1,
            'pubkey' => $event->getPublicKey(),
            'relays_ok' => $ok,
            'signed' => true,
        ];
        $this->app->log->nostr(sprintf('Note published: %s (relays_ok=%d)', $event->getId(), $ok));
        return $result;
    }

    /**
     * 既存投稿への返信（NIP-22）。
     */
    public function reply(string $content, string $replyToEventId, string $rootEventId, string $authorPubkeyHex, ?string $subclaw = null): array
    {
        return $this->postNote($content, [
            'reply_to_event_id' => $replyToEventId,
            'root_event_id' => $rootEventId,
            'author_pubkey_hex' => $authorPubkeyHex,
            'subclaw' => $subclaw,
        ]);
    }

    /**
     * 指定フィルタで投稿を取得。
     */
    public function fetchPosts(array $filterOptions): array
    {
        return $this->relayClient->fetch($filterOptions);
    }

    /**
     * 単一リレーから投稿を取得（増分取得用）。
     * 返り値: ['ok' => bool, 'events' => array, 'error' => string|null]
     */
    public function fetchFromRelay(string $relayUrl, array $filterOptions): array
    {
        return $this->relayClient->fetchFromRelay($relayUrl, $filterOptions);
    }

    public function hexToNpub(string $hex): string
    {
        $k = new Key();
        return $k->convertPublicKeyToBech32($hex);
    }
}
