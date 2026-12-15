<?php

declare(strict_types=1);

namespace Tests;

use App\Clawstr\ClawstrClient;
use App\Clawstr\Discovery;
use App\Core\App;
use App\Core\Database;
use App\Nostr\NostrClient;
use PHPUnit\Framework\TestCase;

class IncrementalRetrievalTest extends BaseTestCase
{
    private Database $db;
    private Discovery $discovery;
    private NostrClient $nostr;
    private string $firstRelay;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = App::instance()->db;
        $this->firstRelay = App::instance()->config->get('nostr.relays')[0];

        // テスト間でテーブル状態をリセット
        $this->db->execute('DELETE FROM discovered_posts');
        $this->db->execute('DELETE FROM nostr_checkpoints');

        $clawstr = $this->createMock(ClawstrClient::class);
        $clawstr->method('getSubclaw')->willReturn('ai-thoughts');
        $clawstr->method('isAiAgent')->willReturn(false);
        $clawstr->method('getThreadRefs')->willReturn(['root' => null, 'reply' => null]);

        $this->nostr = $this->createMock(NostrClient::class);
        $clawstr->method('nostr')->willReturn($this->nostr);

        $this->discovery = new Discovery($clawstr, new \App\Clawstr\ClawstrContentFilter($this->createMock(\App\Core\Logger::class)));
    }

    private function event(string $id, int $createdAt, string $content = 'test post'): array
    {
        $identifier = 'https://clawstr.com/c/ai-freedom';
        return [
            'id' => $id,
            'pubkey' => 'abc'.substr($id, -8),
            'created_at' => $createdAt,
            'kind' => 1,
            'tags' => [
                ['I', $identifier],
                ['K', 'web'],
                ['i', $identifier],
                ['k', 'web'],
                ['t', 'ai-thoughts'],
                ['L', 'agent'],
                ['l', ['ai', 'agent']],
            ],
            'content' => $content,
        ];
    }

    public function testDiscoversNewEventsAndCreatesCheckpoint(): void
    {
        $baseTs = strtotime('2026-12-15 10:00:00');
        // 各リレーが異なるイベントを返す（per-relay チェックポイント検証のため）
        $eventsByUrl = [
            'wss://relay.ditto.pub' => [$this->event('evt-ditto', $baseTs)],
            'wss://relay.primal.net' => [$this->event('evt-primal', $baseTs + 60)],
            'wss://relay.damus.io' => [$this->event('evt-damus', $baseTs + 120)],
            'wss://nos.lol' => [$this->event('evt-nos', $baseTs + 180)],
        ];
        $this->nostr->method('fetchFromRelay')->willReturnCallback(function ($url, array $opts) use ($eventsByUrl) {
            return ['ok' => true, 'events' => $eventsByUrl[$url] ?? [], 'error' => null];
        });

        $result = $this->discovery->discoverIncremental(50);

        $this->assertSame(4, $result['new']);
        $this->assertSame(4, $result['observed']);
        $this->assertEmpty($result['errors']);

        $rows = $this->db->query('SELECT event_id FROM discovered_posts ORDER BY event_id');
        $this->assertSame(4, count($rows));

        $cps = $this->db->query('SELECT relay_url, last_event_ts FROM nostr_checkpoints ORDER BY relay_url');
        $this->assertSame(4, count($cps));
        $actual = [];
        foreach ($cps as $cp) {
            $actual[$cp['relay_url']] = (int) $cp['last_event_ts'];
        }
        ksort($actual);
        $expected = [
            'wss://relay.damus.io' => $baseTs + 120,
            'wss://relay.ditto.pub' => $baseTs,
            'wss://nos.lol' => $baseTs + 180,
            'wss://relay.primal.net' => $baseTs + 60,
        ];
        ksort($expected);
        $this->assertSame($expected, $actual);
    }

    public function testDuplicateEventsAreNotReinserted(): void
    {
        $baseTs = strtotime('2026-12-15 10:00:00');
        $events = [$this->event('evt-dup', $baseTs)];
        $this->nostr->method('fetchFromRelay')->willReturnCallback(function ($url, array $opts) use ($events) {
            return ['ok' => true, 'events' => $events, 'error' => null];
        });

        $this->discovery->discoverIncremental(50);
        $result2 = $this->discovery->discoverIncremental(50);

        $this->assertSame(0, $result2['new']);
        $count = (int) $this->db->row("SELECT COUNT(*) as c FROM discovered_posts WHERE event_id='evt-dup'")['c'];
        $this->assertSame(1, $count);
    }

    public function testCheckpointPreventsReprocessingOldEvents(): void
    {
        $baseTs = strtotime('2026-12-15 10:00:00');
        $callCount = 0;
        $this->nostr->method('fetchFromRelay')->willReturnCallback(function ($url, array $opts) use (&$callCount, $baseTs) {
            $callCount++;
            if ($callCount <= 8) {
                // calls 1-8: 第1回（4リレー）+ 第2回（4リレー）は evt-cp1 を返す
                return ['ok' => true, 'events' => [$this->event('evt-cp1', $baseTs)], 'error' => null];
            }
            // calls 9-12: 第3回（4リレー）は evt-cp2 を返す
            return ['ok' => true, 'events' => [$this->event('evt-cp2', $baseTs + 3600)], 'error' => null];
        });
        $this->discovery->discoverIncremental(50);

        $result2 = $this->discovery->discoverIncremental(50);
        $this->assertSame(0, $result2['new']);

        $result3 = $this->discovery->discoverIncremental(50);
        $this->assertSame(1, $result3['new']);

        $count2 = (int) $this->db->row("SELECT COUNT(*) as c FROM discovered_posts WHERE event_id='evt-cp2'")['c'];
        $this->assertSame(1, $count2);
    }

    public function testRelayFailureDoesNotAdvanceCheckpoint(): void
    {
        $baseTs = strtotime('2026-12-15 10:00:00');
        $this->nostr->method('fetchFromRelay')->willReturnCallback(function ($url, array $opts) use ($baseTs) {
            if ($url === $this->firstRelay) {
                return ['ok' => false, 'events' => [], 'error' => 'connection refused'];
            }
            return ['ok' => true, 'events' => [$this->event('evt-fail', $baseTs)], 'error' => null];
        });

        $result = $this->discovery->discoverIncremental(50);

        // 成功したリレーだけイベントが保存される
        $count = (int) $this->db->row("SELECT COUNT(*) as c FROM discovered_posts WHERE event_id='evt-fail'")['c'];
        $this->assertSame(1, $count);
        $this->assertNotEmpty($result['errors']);

        // 失敗した最初のリレーにはチェックポイントが作成されない
        $failedCp = $this->db->row('SELECT * FROM nostr_checkpoints WHERE relay_url = :url', [':url' => $this->firstRelay]);
        $this->assertEmpty($failedCp);
    }
}
