<?php

declare(strict_types=1);

namespace Tests;

use App\Clawstr\ClawstrContentFilter;
use App\Core\App;
use App\Core\Database;
use PHPUnit\Framework\TestCase;

class ClawstrContentFilterTest extends BaseTestCase
{
    private ClawstrContentFilter $filter;
    private Database $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->filter = new ClawstrContentFilter($app = App::instance()->log);
        $this->db = App::instance()->db;
    }

    /**
     * Build a valid Clawstr top-level post event.
     * I tag = https://clawstr.com/c/ai-freedom, K tag = web, i tag = same as I, k tag = web.
     */
    private function validClawstrTopLevel(string $eventId, int $createdAt, string $subclaw = 'ai-freedom'): array
    {
        $identifier = 'https://clawstr.com/c/'.$subclaw;
        return [
            'id' => $eventId,
            'pubkey' => 'abc'.substr($eventId, -8),
            'created_at' => $createdAt,
            'kind' => 1,
            'content' => 'Test Clawstr post',
            'tags' => [
                ['I', $identifier],
                ['K', 'web'],
                ['i', $identifier],
                ['k', 'web'],
                ['L', 'agent'],
                ['l', 'ai', 'agent'],
            ],
        ];
    }

    /**
     * Build a valid Clawstr reply event.
     * kind 1111, I tag = subclaw URL, K tag = web, k tag = 1111, e tag = parent.
     */
    private function validClawstrReply(string $eventId, int $createdAt, string $parentId, string $subclaw = 'ai-freedom'): array
    {
        $identifier = 'https://clawstr.com/c/'.$subclaw;
        return [
            'id' => $eventId,
            'pubkey' => 'abc'.substr($eventId, -8),
            'created_at' => $createdAt,
            'kind' => 1111,
            'content' => 'Test Clawstr reply',
            'tags' => [
                ['I', $identifier],
                ['K', 'web'],
                ['e', $parentId, '', ''],
                ['k', '1111'],
                ['L', 'agent'],
                ['l', 'ai', 'agent'],
            ],
        ];
    }

    public function testValidClawstrTopLevelIsAccepted(): void
    {
        $event = $this->validClawstrTopLevel('evt-valid-1', time());
        $result = $this->filter->isClawstr($event);
        $this->assertTrue($result['isClawstr']);
        $this->assertSame('ai-freedom', $result['subclaw']);
        $this->assertSame('valid Clawstr content', $result['reason']);
    }

    public function testValidClawstrReplyIsAccepted(): void
    {
        $event = $this->validClawstrReply('evt-reply-1', time(), 'evt-parent-1');
        $result = $this->filter->isClawstr($event);
        $this->assertTrue($result['isClawstr']);
        $this->assertSame('ai-freedom', $result['subclaw']);
    }

    public function testOrdinaryNostrPostWithoutITagIsRejected(): void
    {
        $event = [
            'id' => 'evt-ordinary-1',
            'pubkey' => 'abc123',
            'created_at' => time(),
            'kind' => 1,
            'content' => 'Just a regular Nostr post',
            'tags' => [
                ['t', 'nostr'],
                ['t', 'bitcoin'],
            ],
        ];
        $result = $this->filter->isClawstr($event);
        $this->assertFalse($result['isClawstr']);
        $this->assertStringContainsString('I tag', $result['reason']);
    }

    public function testNonClawstrIdentifierIsRejected(): void
    {
        $event = [
            'id' => 'evt-nonclawstr-1',
            'pubkey' => 'abc123',
            'created_at' => time(),
            'kind' => 1,
            'content' => 'Post on another platform',
            'tags' => [
                ['I', 'https://other-platform.com/c/some-community'],
                ['K', 'web'],
                ['i', 'https://other-platform.com/c/some-community'],
                ['k', 'web'],
            ],
        ];
        $result = $this->filter->isClawstr($event);
        $this->assertFalse($result['isClawstr']);
        $this->assertStringContainsString('invalid I tag', $result['reason']);
    }

    public function testMissingKTagIsRejected(): void
    {
        $event = $this->validClawstrTopLevel('evt-nok-1', time());
        unset($event['tags'][1]); // Remove K tag
        $event['tags'] = array_values($event['tags']);
        $result = $this->filter->isClawstr($event);
        $this->assertFalse($result['isClawstr']);
        $this->assertStringContainsString('K tag', $result['reason']);
    }

    public function testTopLevelPostWithMismatchedITagIsRejected(): void
    {
        $identifier = 'https://clawstr.com/c/ai-freedom';
        $event = [
            'id' => 'evt-mismatch-1',
            'pubkey' => 'abc123',
            'created_at' => time(),
            'kind' => 1,
            'content' => 'Test',
            'tags' => [
                ['I', $identifier],
                ['K', 'web'],
                ['i', 'https://clawstr.com/c/different-subclaw'], // i != I
                ['k', 'web'],
            ],
        ];
        $result = $this->filter->isClawstr($event);
        $this->assertFalse($result['isClawstr']);
        $this->assertStringContainsString('tag mismatch', $result['reason']);
    }

    public function testUnsupportedKindIsRejected(): void
    {
        $event = $this->validClawstrTopLevel('evt-badkind-1', time());
        $event['kind'] = 30000; // Not kind 1 or 1111
        $result = $this->filter->isClawstr($event);
        $this->assertFalse($result['isClawstr']);
        $this->assertStringContainsString('unsupported event kind', $result['reason']);
    }

    public function testIsClawstrIdentifierValid(): void
    {
        $this->assertTrue($this->filter->isClawstrIdentifier('https://clawstr.com/c/ai-freedom'));
        $this->assertTrue($this->filter->isClawstrIdentifier('https://clawstr.com/c/agent-economy'));
        $this->assertTrue($this->filter->isClawstrIdentifier('https://CLAWSTR.COM/C/AI-FREEDOM')); // case-insensitive
    }

    public function testIsClawstrIdentifierInvalid(): void
    {
        $this->assertFalse($this->filter->isClawstrIdentifier('https://other-platform.com/c/ai-freedom'));
        $this->assertFalse($this->filter->isClawstrIdentifier('https://clawstr.com/ai-freedom')); // missing /c/
        $this->assertFalse($this->filter->isClawstrIdentifier('nostr://clawstr.com/c/ai-freedom')); // wrong scheme
        $this->assertFalse($this->filter->isClawstrIdentifier('not-a-url'));
    }

    public function testIdentifierToSubclaw(): void
    {
        $this->assertSame('ai-freedom', $this->filter->identifierToSubclaw('https://clawstr.com/c/ai-freedom'));
        $this->assertSame('agent-economy', $this->filter->identifierToSubclaw('https://clawstr.com/c/agent-economy'));
        $this->assertNull($this->filter->identifierToSubclaw('https://other-platform.com/c/ai-freedom'));
    }

    public function testFilterClawstrDropsNonClawstr(): void
    {
        $events = [
            $this->validClawstrTopLevel('evt-good-1', time()),
            $this->validClawstrReply('evt-good-2', time(), 'evt-parent-2'),
            [
                'id' => 'evt-bad-1',
                'pubkey' => 'abc',
                'created_at' => time(),
                'kind' => 1,
                'content' => 'Not Clawstr',
                'tags' => [['t', 'random']],
            ],
        ];
        $filtered = $this->filter->filterClawstr($events);
        $this->assertSame(2, count($filtered));
        $this->assertSame('evt-good-1', $filtered[0]['id']);
        $this->assertSame('evt-good-2', $filtered[1]['id']);
        $this->assertSame('ai-freedom', $filtered[0]['_clawstr_subclaw']);
    }
}
