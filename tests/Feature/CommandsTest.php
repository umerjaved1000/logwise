<?php

namespace Logwise\Tests\Feature;

use Illuminate\Support\Facades\Http;
use Logwise\Support\KeyRing;
use Logwise\Tests\TestCase;

class CommandsTest extends TestCase
{
    public function test_key_command_writes_only_the_hash(): void
    {
        $env = $this->app->environmentFilePath();
        $backup = is_file($env) ? file_get_contents($env) : null;
        file_put_contents($env, "APP_NAME=Test\n");
        config(['logwise.keys' => '']);

        try {
            $this->artisan('logwise:key', ['--label' => 'alice'])->assertSuccessful();
            $contents = file_get_contents($env);
            $this->assertMatchesRegularExpression('/^LOGWISE_KEYS=alice:[a-f0-9]{64}$/m', $contents);
            $this->assertStringNotContainsString(KeyRing::PREFIX, $contents);

            preg_match('/LOGWISE_KEYS=(.*)/', $contents, $m);
            config(['logwise.keys' => $m[1]]);
            $this->artisan('logwise:key', ['--label' => 'bob'])->assertSuccessful();
            preg_match('/LOGWISE_KEYS=(.*)/', file_get_contents($env), $m);
            $this->assertSame(['alice', 'bob'], array_values((new KeyRing($m[1]))->all()));

            config(['logwise.keys' => $m[1]]);
            $this->artisan('logwise:key', ['--revoke' => 'alice'])->assertSuccessful();
            preg_match('/LOGWISE_KEYS=(.*)/', file_get_contents($env), $m);
            $this->assertSame(['bob'], array_values((new KeyRing($m[1]))->all()));
        } finally {
            $backup === null ? @unlink($env) : file_put_contents($env, $backup);
        }
    }

    public function test_digest_alerts_on_spike_and_respects_cooldown(): void
    {
        $entries = [];
        for ($i = 1; $i <= 12; $i++) {
            $entries[] = self::exceptionEntry($i, 'RuntimeException', 'Upstream timeout for user bob@example.com');
        }
        $this->writeLog('laravel.log', $entries);

        config(['logwise.alerts.webhook_url' => 'https://hooks.example.test/x', 'logwise.alerts.min_errors' => 10]);
        Http::fake(['hooks.example.test/*' => Http::response('ok', 200)]);

        $this->artisan('logwise:digest')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $text = $request['text'];

            return str_contains($text, '12 errors') && str_contains($text, 'RuntimeException') && ! str_contains($text, 'bob@example.com');
        });

        // Same errors again: cooldown, no second post
        $this->artisan('logwise:digest')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_digest_below_threshold_sends_nothing(): void
    {
        $this->writeLog('laravel.log', [[2, 'ERROR', 'One small error']]);
        config(['logwise.alerts.webhook_url' => 'https://hooks.example.test/x']);
        Http::fake();

        $this->artisan('logwise:digest')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_check_command_runs_a_tool_locally(): void
    {
        $this->writeLog('laravel.log', [[2, 'ERROR', 'Local check error']]);
        $this->artisan('logwise:check', ['tool' => 'tail_logs', '--args' => '{"limit":1}'])
            ->expectsOutputToContain('Local check error')
            ->assertSuccessful();
    }
}
