<?php

declare(strict_types=1);

namespace App\Mail;

use App\Core\App;

/**
 * メール送信ユーティリティ。
 * PHP mail() を使用。ヘッダーインジェクション対策、MIME形式、UTF-8、
 * プレーンテキスト版の同時生成、送信履歴保存を行う。
 */
class Email
{
    private App $app;

    public function __construct()
    {
        $this->app = App::instance();
    }

    /**
     * HTMLメールを送信。
     * 返り値: ['ok' => bool, 'error' => string|null]
     */
    public function send(string $to, string $subject, string $html, ?string $plain = null, array $extraHeaders = []): array
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'Invalid recipient email: '.$to];
        }
        // ヘッダーインジェクション対策：改行を含む値を拒否
        $safeSubject = $this->sanitizeHeader($subject);
        foreach ($extraHeaders as $k => $v) {
            if ($this->hasNewline($k) || $this->hasNewline($v)) {
                return ['ok' => false, 'error' => 'Invalid header: '.$k];
            }
        }

        $plain = $plain ?? $this->htmlToPlain($html);
        $boundary = md5(uniqid((string) microtime(true), true));

        $headers = [];
        $headers[] = 'MIME-Version: 1.0';
        $headers[] = 'Content-Type: multipart/alternative; boundary="'.$boundary.'"';
        $headers[] = 'From: '.$this->app->config->get('mail.admin_email', 'noreply@example.com');
        $headers[] = 'X-Mailer: Clawstr AI Debate';
        foreach ($extraHeaders as $k => $v) {
            $headers[] = $k.': '.$v;
        }

        $body = "--{$boundary}\n";
        $body .= "Content-Type: text/plain; charset=UTF-8\n";
        $body .= "Content-Transfer-Encoding: 7bit\n\n";
        $body .= $plain."\n\n";
        $body = "--{$boundary}\n";
        $body .= "Content-Type: text/html; charset=UTF-8\n";
        $body .= "Content-Transfer-Encoding: 7bit\n\n";
        $body .= $html."\n\n";
        $body .= "--{$boundary}--";

        $toHeader = $this->encodeMailHeader($to);
        $subjectHeader = $this->encodeMailHeader($safeSubject);

        $ok = @mail($toHeader, $subjectHeader, $body, implode("\r\n", $headers));

        $this->app->db->execute(
            'INSERT INTO mail_logs (type, to_email, subject, status, error, sent_at)
             VALUES (:type, :to, :subject, :status, :error, :now)',
            [':type' => 'manual', ':to' => $to, ':subject' => $safeSubject, ':status' => $ok ? 'sent' : 'failed', ':error' => $ok ? '' : 'mail() returned false', ':now' => date('Y-m-d H:i:s')]
        );

        if (!$ok) {
            $this->app->log->mail('Mail send failed to '.$to);
            return ['ok' => false, 'error' => 'mail() returned false'];
        }
        $this->app->log->mail('Mail sent to '.$to);
        return ['ok' => true, 'error' => null];
    }

    /**
     * アラートメールを送信。
     */
    public function sendAlert(string $subject, string $html, ?string $plain = null): array
    {
        $to = $this->app->config->get('mail.admin_email', '');
        if ($to === '') {
            return ['ok' => false, 'error' => 'Admin email not configured'];
        }
        return $this->send($to, '[Clawstr AI Debate] ALERT: '.$subject, $html, $plain);
    }

    /**
     * システム通知メールを送信。
     */
    public function sendSystemNotice(string $subject, string $html, ?string $plain = null): array
    {
        $to = $this->app->config->get('mail.admin_email', '');
        if ($to === '') {
            return ['ok' => false, 'error' => 'Admin email not configured'];
        }
        return $this->send($to, '[Clawstr AI Debate] '.$subject, $html, $plain);
    }

    private function sanitizeHeader(string $value): string
    {
        return str_replace(["\r", "\n", "%0a", "%0d"], '', $value);
    }

    private function hasNewline(string $value): bool
    {
        return preg_match('/[\r\n]/', $value) === 1;
    }

    private function encodeMailHeader(string $value): string
    {
        // UTF-8 ヘッダーを Base64 エンコード
        return '=?UTF-8?B?'.base64_encode($value).'?=';
    }

    private function htmlToPlain(string $html): string
    {
        $text = strip_tags($html);
        $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text);
        return trim($text);
    }
}
