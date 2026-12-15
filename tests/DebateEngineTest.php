<?php

declare(strict_types=1);

namespace Tests;

use App\AI\ApiClient;
use App\AI\DebateEngine;
use App\AI\Persona;
use PHPUnit\Framework\TestCase;

class DebateEngineTest extends BaseTestCase
{
    private function mockApi(array $responses): ApiClient
    {
        $mock = $this->createMock(ApiClient::class);
        // allow constructor with empty config
        return $mock;
    }

    public function testAnalyzePostDecidesReply(): void
    {
        $api = $this->createMock(ApiClient::class);
        $api->method('chatJson')->willReturn([
            'ok' => true,
            'data' => ['should_reply' => true, 'persona' => 'ALPHA', 'reason' => 'test'],
        ]);
        $engine = new DebateEngine($api);
        $res = $engine->analyzePost('Interesting post about AI', 'npub1abc', 2);
        $this->assertTrue($res['should_reply']);
        $this->assertSame('ALPHA', $res['persona']);
    }

    public function testAnalyzePostSkipsWhenTooManyReplies(): void
    {
        $api = $this->createMock(ApiClient::class);
        $engine = new DebateEngine($api);
        $res = $engine->analyzePost('post', 'npub1abc', 25);
        $this->assertFalse($res['should_reply']);
    }

    public function testGenerateTopicReturnsContent(): void
    {
        $api = $this->createMock(ApiClient::class);
        $api->method('chatJson')->willReturn([
            'ok' => true,
            'data' => [
                'topic' => 'Future of AI',
                'content' => '[ALPHA] The future of AI is bright.',
                'subclaw' => 'ai-thoughts',
                'reason' => 'test',
            ],
        ]);
        $engine = new DebateEngine($api);
        $res = $engine->generateTopic([]);
        $this->assertTrue($res['ok']);
        $this->assertSame('Future of AI', $res['topic']);
    }

    public function testInspectSafetyBlocksApiKey(): void
    {
        $api = $this->createMock(ApiClient::class);
        $engine = new DebateEngine($api);
        $res = $engine->inspectSafety('my key is sk-1234567890');
        $this->assertFalse($res['safe']);
    }

    public function testInspectSafetyAllowsNormal(): void
    {
        $api = $this->createMock(ApiClient::class);
        $engine = new DebateEngine($api);
        $res = $engine->inspectSafety('Hello world, this is a normal post.');
        $this->assertTrue($res['safe']);
    }
}
