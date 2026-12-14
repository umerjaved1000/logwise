<?php

namespace Logwise\Tests\Unit;

use Logwise\Support\Redactor;
use Logwise\Tests\TestCase;

class RedactorTest extends TestCase
{
    private function redactor(array $overrides = [], array $appConfig = []): Redactor
    {
        return new Redactor(array_merge(config('logwise.redaction'), $overrides), $appConfig);
    }

    public function test_it_redacts_secrets_and_personal_data(): void
    {
        $r = $this->redactor();
        $in = implode("\n", [
            'Login failed {"email":"jane.doe@example.com","password":"hunter2!","remember":true}',
            'Headers: Authorization: Bearer abcdefghijklmnop.qrstuv',
            'GET /callback?code=1&access_token=XyZ123secret&state=ok',
            'db: mysql://app_user:Pa55word@10.0.0.5:3306/app',
            'Call me on +44 20 7946 0958 or 0791234567',
            'Card 4111 1111 1111 1111 charged',
            "'api_key' => 'sk_live_abcdefghijklmnopqrstuv'",
            'hash $2y$10$abcdefghijklmnopqrstuuJ0r5u4x2Rk8cE1i9e6f8g7h6j5k4l3m2',
            'jwt eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NSJ9.SflKxwRJSMeKKF2QT4fwpMeJf36POk6yJV_adQssw5c',
        ]);
        $out = $r->text($in);

        foreach (['jane.doe@example.com', 'hunter2!', 'abcdefghijklmnop', 'XyZ123secret', 'Pa55word', '7946 0958', '0791234567', '4111 1111', 'sk_live_', '$2y$10$', 'eyJhbGci'] as $secret) {
            $this->assertStringNotContainsString($secret, $out, "Leaked: {$secret}\n{$out}");
        }

        // Useful context survives
        $this->assertStringContainsString('Login failed', $out);
        $this->assertStringContainsString('"remember":true', $out);
        $this->assertStringContainsString('state=ok', $out);
        $this->assertStringContainsString('10.0.0.5:3306/app', $out);
    }

    public function test_it_keeps_timestamps_line_numbers_and_ids(): void
    {
        $r = $this->redactor();
        $in = '[2025-01-31 14:02:11] production.ERROR: Order 123456 failed at /app/Foo.php:210 (job 98765, took 1530ms) user_id=42';
        $this->assertSame($in, $r->text($in));
    }

    public function test_it_redacts_secret_values_found_in_config(): void
    {
        $r = $this->redactor([], ['services' => ['stripe' => ['secret' => 'whsec_plainvalue123']], 'app' => ['key' => 'base64:QUJDREVGR0hJSktMTU5PUFFSU1RVVldYWVoxMjM0NTY=']]);
        $out = $r->text('webhook signed with whsec_plainvalue123 using QUJDREVGR0hJSktMTU5PUFFSU1RVVldYWVoxMjM0NTY=');
        $this->assertStringNotContainsString('whsec_plainvalue123', $out);
        $this->assertStringNotContainsString('QUJDREVGR0hJSktMTU5PUFFSU1RVVldYWVoxMjM0NTY', $out);
    }

    public function test_deep_redacts_sensitive_array_keys(): void
    {
        $r = $this->redactor();
        $out = $r->deep(['user' => ['password' => 'x', 'name' => 'ok'], 'list' => ['a@b.co']]);
        $this->assertSame('[REDACTED]', $out['user']['password']);
        $this->assertSame('ok', $out['user']['name']);
        $this->assertSame('[EMAIL]', $out['list'][0]);
    }

    public function test_custom_patterns_and_disable(): void
    {
        $r = $this->redactor(['patterns' => ['/\bORD-\d+\b/' => '[ORDER]']]);
        $this->assertSame('see [ORDER]', $r->text('see ORD-991'));

        $off = $this->redactor(['enabled' => false]);
        $this->assertSame('password=abc', $off->text('password=abc'));
    }
}
