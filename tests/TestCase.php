<?php

namespace Logwise\Tests;

use Logwise\LogwiseServiceProvider;
use Logwise\Support\KeyRing;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected const KEY = 'lw_TestKeyTestKeyTestKeyTestKeyTestKey1234';

    protected string $logDir;

    protected function getPackageProviders($app): array
    {
        return [LogwiseServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->logDir = sys_get_temp_dir().'/logwise-tests-'.getmypid();
        @mkdir($this->logDir, 0777, true);

        $app['config']->set('app.timezone', 'UTC');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('queue.failed.database', 'testing');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('logwise.enabled', true);
        $app['config']->set('logwise.keys', 'tests:'.KeyRing::hash(self::KEY));
        $app['config']->set('logwise.log_paths', [$this->logDir]);
        $app['config']->set('services.payments.secret', 'sup3r-s3cret-value-xyz');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->logDir.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->logDir);
        parent::tearDown();
    }

    /** Writes a Laravel-style log file; $entries are [minutesAgo, LEVEL, message, extra lines]. */
    protected function writeLog(string $name, array $entries): string
    {
        $text = '';
        foreach ($entries as $e) {
            [$ago, $level, $message] = $e;
            $time = gmdate('Y-m-d H:i:s', time() - $ago * 60);
            $text .= "[{$time}] testing.{$level}: {$message}\n";
            if (! empty($e[3])) {
                $text .= rtrim($e[3])."\n";
            }
        }
        $path = $this->logDir.'/'.$name;
        file_put_contents($path, $text);

        return $path;
    }

    protected static function exceptionEntry(int $ago, string $class, string $message, string $file = '/app/app/Http/Controllers/PayController.php', int $line = 42): array
    {
        $ctx = sprintf('{"userId":7,"exception":"[object] (%s(code: 0): %s at %s:%d)', addslashes($class), $message, $file, $line);
        $trace = "[stacktrace]\n#0 /app/vendor/laravel/framework/src/Illuminate/Routing/Controller.php(54): App\\Http\\Controllers\\PayController->store()\n#1 {main}\n\"}";

        return [$ago, 'ERROR', $message.' '.$ctx, $trace];
    }

    protected function mcp(array $body, array $headers = [])
    {
        return $this->withHeaders(array_merge(['Authorization' => 'Bearer '.self::KEY, 'Accept' => 'application/json, text/event-stream'], $headers))
            ->postJson('/mcp/logwise', $body);
    }

    protected function callTool(string $name, array $args = []): array
    {
        $res = $this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => (object) $args]]);
        $res->assertOk();
        $result = $res->json('result');
        $this->assertIsArray($result, json_encode($res->json()));

        return [$result, json_decode($result['content'][0]['text'], true)];
    }
}
