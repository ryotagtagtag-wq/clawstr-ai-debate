<?php

declare(strict_types=1);

namespace Tests;

use App\Core\App;
use App\Mail\Email;
use PHPUnit\Framework\TestCase;

class EmailFailureTest extends BaseTestCase
{
    private Email $email;

    protected function setUp(): void
    {
        parent::setUp();
        $this->email = new Email();
    }

    public function testInvalidEmailReturnsFailure(): void
    {
        $result = $this->email->send('not-an-email', 'Subject', '<b>body</b>');
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Invalid recipient', $result['error']);
    }

    public function testHeaderInjectionSubjectIsSanitized(): void
    {
        // 改行文字を含む件名を送信しても、ログに記録される件名から改行が除去されていること
        $this->email->send('admin@example.com', "Subject\r\nCC: attacker@example.com", '<b>body</b>');
        $log = App::instance()->db->row(
            'SELECT subject FROM mail_logs WHERE to_email = :to ORDER BY sent_at DESC LIMIT 1',
            [':to' => 'admin@example.com']
        );
        $this->assertNotNull($log);
        $this->assertStringNotContainsString("\r", $log['subject']);
        $this->assertStringNotContainsString("\n", $log['subject']);
    }

    public function testHeaderInjectionToIsRejected(): void
    {
        $result = $this->email->send("victim@example.com\r\nCC: attacker@example.com", 'Subject', '<b>body</b>');
        $this->assertFalse($result['ok']);
    }

    public function testSendAttemptIsLogged(): void
    {
        // 送信成否にかかわらず、送信試行が mail_logs に記録されること
        $this->email->send('admin@example.com', 'テスト件名', '<b>テスト本文</b>');
        $log = App::instance()->db->row(
            'SELECT * FROM mail_logs WHERE to_email = :to ORDER BY sent_at DESC LIMIT 1',
            [':to' => 'admin@example.com']
        );
        $this->assertNotNull($log);
        $this->assertContains($log['status'], ['sent', 'failed']);
    }
}
