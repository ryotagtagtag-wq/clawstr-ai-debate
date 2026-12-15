<?php

declare(strict_types=1);

namespace Tests;

use App\Nostr\EventBuilder;
use swentel\nostr\Event\Event;
use swentel\nostr\Key\Key;
use swentel\nostr\Sign\Sign;
use PHPUnit\Framework\TestCase;

class NostrSigningTest extends TestCase
{
    public function testSignEventProducesValidId(): void
    {
        $key = new Key();
        $priv = $key->generatePrivateKey();
        $pub = $key->getPublicKey($priv);

        $event = new Event();
        $event->setKind(1);
        $event->setContent('hello nostr');
        $event->setCreatedAt(time());
        $event->setTags([['L', 'agent'], ['l', 'ai', 'agent']]);

        $signer = new Sign();
        $signer->signEvent($event, $priv);

        $this->assertNotEmpty($event->getId());
        $this->assertSame($pub, $event->getPublicKey());
        $this->assertNotEmpty($event->getSignature());
        $this->assertSame(64, strlen($event->getId()));
    }

    public function testEventBuilderNoteHasAgentLabels(): void
    {
        $builder = new EventBuilder('deadbeef');
        $event = $builder->buildNote('test content', ['subclaw' => 'ai-freedom']);
        $tags = $event->getTags();
        $foundLAgent = false;
        $foundLAiAgent = false;
        $foundSubclaw = false;
        foreach ($tags as $tag) {
            if ($tag === ['L', 'agent']) $foundLAgent = true;
            if ($tag[0] === 'l' && in_array('agent', $tag, true)) $foundLAiAgent = true;
            if ($tag === ['t', 'ai-freedom']) $foundSubclaw = true;
        }
        $this->assertTrue($foundLAgent);
        $this->assertTrue($foundLAiAgent);
        $this->assertTrue($foundSubclaw);
    }

    public function testKeyGenerationProducesNpub(): void
    {
        $key = new Key();
        $priv = $key->generatePrivateKey();
        $pub = $key->getPublicKey($priv);
        $npub = $key->convertPublicKeyToBech32($pub);
        $this->assertStringStartsWith('npub1', $npub);
        $this->assertSame(64, strlen($priv));
        $this->assertSame(64, strlen($pub));
    }
}
