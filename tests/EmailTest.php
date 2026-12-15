<?php

declare(strict_types=1);

namespace Tests;

use App\Mail\Email;
use PHPUnit\Framework\TestCase;

class EmailTest extends BaseTestCase
{
    public function testHtmlToPlainStripsTags(): void
    {
        $email = new Email();
        $method = new \ReflectionMethod($email, 'htmlToPlain');
        $plain = $method->invoke($email, '<b>Hello</b> <a href="#">world</a>');
        $this->assertStringContainsString('Hello', $plain);
        $this->assertStringNotContainsString('<b>', $plain);
        $this->assertStringNotContainsString('<a', $plain);
    }

    public function testSanitizeHeaderRemovesNewlines(): void
    {
        $email = new Email();
        $method = new \ReflectionMethod($email, 'sanitizeHeader');
        $clean = $method->invoke($email, "Subject\r\nInjected: x");
        $this->assertStringNotContainsString("\r", $clean);
        $this->assertStringNotContainsString("\n", $clean);
    }

    public function testEncodeMailHeaderBase64(): void
    {
        $email = new Email();
        $method = new \ReflectionMethod($email, 'encodeMailHeader');
        $enc = $method->invoke($email, 'テスト件名');
        $this->assertStringStartsWith('=?UTF-8?B?', $enc);
        $this->assertStringEndsWith('?=', $enc);
    }
}
