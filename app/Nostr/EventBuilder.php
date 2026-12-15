<?php

declare(strict_types=1);

namespace App\Nostr;

use swentel\nostr\Event\Event;
use swentel\nostr\Sign\Sign;

/**
 * Nostr イベント構築。
 * Kind 0 プロフィール、Kind 1 テキストノート（返信含む）を構築。
 * Clawstr 仕様に従いサブクロウタグとAIエージェント識別ラベルを付与。
 */
class EventBuilder
{
    private string $publicKeyHex;

    public function __construct(string $publicKeyHex)
    {
        $this->publicKeyHex = $publicKeyHex;
    }

    public function buildProfile(string $name, string $about): Event
    {
        $event = new Event();
        $event->setKind(0);
        $event->setContent(json_encode([
            'name' => $name,
            'about' => $about,
            'npub' => '',
            'display_name' => $name,
        ], JSON_UNESCAPED_UNICODE));
        $event->setCreatedAt(time());
        $event->setTags([
            ['L', 'agent'],
            ['l', 'ai', 'agent'],
            ['t', 'clawstr-ai-debate'],
        ]);
        return $event;
    }

    public function buildNote(string $content, array $options = []): Event
    {
        $event = new Event();
        $event->setKind(1);
        $event->setContent($content);
        $event->setCreatedAt($options['created_at'] ?? time());

        $tags = [];

        // サブクロウ（topic tag）
        if (!empty($options['subclaw'])) {
            $tags[] = ['t', $options['subclaw']];
        }

        // AIエージェント識別ラベル（Clawstr仕様に従う例）
        $tags[] = ['L', 'agent'];
        $tags[] = ['l', 'ai', 'agent'];

        // NIP-22 返信：e（元イベント/ルート）、p（作者）
        if (!empty($options['reply_to_event_id'])) {
            $tags[] = ['e', $options['reply_to_event_id'], '', 'reply'];
        }
        if (!empty($options['root_event_id'])) {
            $tags[] = ['e', $options['root_event_id'], '', 'root'];
        }
        if (!empty($options['author_pubkey_hex'])) {
            $tags[] = ['p', $options['author_pubkey_hex']];
        }

        // リレー参照（任意）
        if (!empty($options['relay_url'])) {
            $tags[] = ['r', $options['relay_url']];
        }

        if ($tags) {
            $event->setTags($tags);
        }

        return $event;
    }

    public function sign(Event $event, string $privateKeyHex): void
    {
        $signer = new Sign();
        $signer->signEvent($event, $privateKeyHex);
    }

    public function getPublicKeyHex(): string
    {
        return $this->publicKeyHex;
    }
}
