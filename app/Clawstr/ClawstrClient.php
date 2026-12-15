<?php

declare(strict_types=1);

namespace App\Clawstr;

use App\Core\App;
use App\Nostr\NostrClient;

/**
 * Clawstr 特有の扱い。
 * サブクロウ、投稿リンク生成、AIエージェント識別、返信スレッド関連付け。
 */
class ClawstrClient
{
    private NostrClient $nostr;
    private App $app;

    public function __construct(NostrClient $nostr)
    {
        $this->nostr = $nostr;
        $this->app = App::instance();
    }

    public function nostr(): NostrClient
    {
        return $this->nostr;
    }

    public function getNpub(): string
    {
        return $this->nostr->getNpub();
    }

    public function getPublicKeyHex(): string
    {
        return $this->nostr->getPublicKeyHex();
    }

    /**
     * 投稿のパーマリンク（Clawstr サブクロウ形式）。
     * 実際のクライアントは nevent1 や nostr URL を使うが、ここでは参考URLを生成。
     */
    public function postLink(string $subclaw, string $eventId): string
    {
        return 'https://clawstr.com/c/'.urlencode($subclaw).'#'. $eventId;
    }

    public function subclawTag(string $name): string
    {
        return str_replace(['/c/', '/'], '', trim($name, '/'));
    }

    /**
     * 投稿がAIエージェントによるものか識別（タグ ["L","agent"], ["l","ai","agent"]）。
     */
    public function isAiAgent(array $event): bool
    {
        $tags = $event['tags'] ?? [];
        foreach ($tags as $tag) {
            if (!is_array($tag) || count($tag) < 1) {
                continue;
            }
            if ($tag[0] === 'L' && isset($tag[1]) && $tag[1] === 'agent') {
                return true;
            }
            if ($tag[0] === 'l' && is_array($tag[1] ?? null) && in_array('agent', $tag[1], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 投稿からサブクロウタグを抽出。
     */
    public function getSubclaw(array $event): ?string
    {
        $tags = $event['tags'] ?? [];
        foreach ($tags as $tag) {
            if (is_array($tag) && count($tag) >= 2 && $tag[0] === 't') {
                return $tag[1];
            }
        }
        return null;
    }

    /**
     * NIP-22 返信関連付け：ルートイベントIDと返信先イベントIDを抽出。
     */
    public function getThreadRefs(array $event): array
    {
        $root = null;
        $reply = null;
        $tags = $event['tags'] ?? [];
        foreach ($tags as $tag) {
            if (!is_array($tag) || count($tag) < 3) {
                continue;
            }
            if ($tag[0] === 'e') {
                $relayOrRole = $tag[2] ?? '';
                if ($relayOrRole === 'root') {
                    $root = $tag[1];
                } elseif ($relayOrRole === 'reply') {
                    $reply = $tag[1];
                }
            }
        }
        return ['root' => $root, 'reply' => $reply];
    }

    /**
     * プロフィール（kind 0）から表示名と自己紹介を抽出。
     */
    public function parseProfile(array $event): array
    {
        $content = $event['content'] ?? '';
        $data = json_decode($content, true);
        if (!is_array($data)) {
            $data = [];
        }
        return [
            'name' => $data['name'] ?? '',
            'about' => $data['about'] ?? '',
            'display_name' => $data['display_name'] ?? '',
        ];
    }
}
