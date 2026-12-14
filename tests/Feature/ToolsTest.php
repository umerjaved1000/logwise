<?php

namespace Logwise\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Logwise\Tests\TestCase;

class ToolsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->writeLog('laravel.log', [
            [600, 'ERROR', 'Old failure outside the default window'],
            [50, 'INFO', 'User logged in {"email":"ali@example.com","ip":"10.1.2.3"}'],
            self::exceptionEntry(40, 'Illuminate\\Database\\QueryException', 'SQLSTATE[HY000] [2002] Connection refused (Connection: mysql, SQL: select * from users where id = 17)', '/app/vendor/Connection.php', 825),
            self::exceptionEntry(30, 'Illuminate\\Database\\QueryException', 'SQLSTATE[HY000] [2002] Connection refused (Connection: mysql, SQL: select * from users where id = 99)', '/app/vendor/Connection.php', 825),
            self::exceptionEntry(20, 'Illuminate\\Database\\QueryException', 'SQLSTATE[HY000] [2002] Connection refused (Connection: mysql, SQL: select * from users where id = 4)', '/app/vendor/Connection.php', 825),
            [15, 'WARNING', 'Slow request /api/readings took 3200ms'],
            self::exceptionEntry(10, 'RuntimeException', 'Payment gateway timeout', '/app/app/Services/Gateway.php', 77),
            [5, 'ERROR', 'Login failed password=hunter2 token=abc123secretXYZ'],
            [1, 'CRITICAL', 'Queue worker died {"secret":"sup3r-s3cret-value-xyz"}'],
        ]);
        $this->writeLog('worker.log', [
            [3, 'INFO', 'Processed job ImportReadings'],
        ]);
    }

    public function test_list_log_files(): void
    {
        [, $data] = $this->callTool('list_log_files');
        $this->assertSame(2, $data['count']);
        $this->assertEqualsCanonicalizing(['laravel.log', 'worker.log'], array_column($data['files'], 'name'));
        $this->assertArrayNotHasKey('path', $data['files'][0]);
    }

    public function test_summarize_errors_groups_and_counts(): void
    {
        [$result, $data] = $this->callTool('summarize_errors', ['since_minutes' => 60]);
        $this->assertFalse($result['isError']);
        $this->assertSame(6, $data['total_entries']);
        $this->assertSame(['critical' => 1, 'error' => 5], $data['by_level']);

        $top = $data['groups'][0];
        $this->assertSame(3, $top['count']);
        $this->assertSame('Illuminate\\Database\\QueryException', $top['exception']);
        $this->assertSame('/app/vendor/Connection.php:825', $top['location']);
        $this->assertNotContains('Old failure outside the default window', array_column($data['groups'], 'message'));
    }

    public function test_tail_and_search_with_redaction(): void
    {
        [$result, $data] = $this->callTool('tail_logs', ['limit' => 3]);
        $this->assertSame(3, $data['returned']);
        $this->assertSame('critical', $data['entries'][0]['level']);
        $this->assertSame('Processed job ImportReadings', $data['entries'][1]['message']);

        $raw = $result['content'][0]['text'];
        $this->assertStringNotContainsString('sup3r-s3cret-value-xyz', $raw);
        $this->assertStringNotContainsString('hunter2', $raw);
        $this->assertStringNotContainsString('abc123secretXYZ', $raw);

        [$result, $data] = $this->callTool('search_logs', ['query' => 'gateway timeout', 'include_trace' => true]);
        $this->assertSame(1, $data['returned']);
        $this->assertSame('RuntimeException', $data['entries'][0]['exception']['class']);
        $this->assertNotEmpty($data['entries'][0]['trace']);

        [$result, $data] = $this->callTool('search_logs', ['query' => 'logged in', 'since_minutes' => 120]);
        $this->assertStringNotContainsString('ali@example.com', $result['content'][0]['text']);

        [, $data] = $this->callTool('tail_logs', ['min_level' => 'error', 'file' => 'laravel.log', 'since_minutes' => 60, 'limit' => 50]);
        $this->assertSame(6, $data['returned']);
    }

    public function test_log_stats(): void
    {
        [, $data] = $this->callTool('log_stats', ['since_minutes' => 120, 'bucket_minutes' => 30, 'min_level' => 'debug']);
        $this->assertSame(9, array_sum((array) $data['totals']));
        $this->assertSame(9, array_sum(array_column($data['buckets'], 'total')));
    }

    public function test_response_size_limit_trims_lists(): void
    {
        config(['logwise.limits.max_response_bytes' => 1500]);
        [$result, $data] = $this->callTool('tail_logs', ['limit' => 50, 'include_trace' => true]);
        $this->assertLessThanOrEqual(1500, strlen($result['content'][0]['text']));
        $this->assertArrayHasKey('truncated', $data);
    }

    public function test_failed_jobs_and_health(): void
    {
        Schema::create('failed_jobs', function ($t) {
            $t->id();
            $t->string('uuid')->unique();
            $t->text('connection');
            $t->text('queue');
            $t->longText('payload');
            $t->longText('exception');
            $t->timestamp('failed_at')->useCurrent();
        });
        DB::table('failed_jobs')->insert([
            'uuid' => 'a1', 'connection' => 'database', 'queue' => 'imports',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\ImportReadings', 'attempts' => 3, 'data' => ['command' => 'secret-serialized']]),
            'exception' => "RuntimeException: Sensor API returned 500 for api_key=k-123456789 in /app/app/Jobs/ImportReadings.php:51\nStack trace:\n#0 /app/x.php(1): y()\n#1 {main}",
            'failed_at' => now()->subMinutes(5),
        ]);

        [$result, $data] = $this->callTool('failed_jobs', ['search' => 'Sensor', 'include_trace' => true]);
        $this->assertSame(1, $data['total_matching']);
        $this->assertSame('App\\Jobs\\ImportReadings', $data['jobs'][0]['job']);
        $this->assertSame(3, $data['jobs'][0]['attempts']);
        $this->assertSame(['#0 /app/x.php(1): y()', '#1 {main}'], $data['jobs'][0]['trace']);
        $this->assertStringNotContainsString('k-123456789', $result['content'][0]['text']);
        $this->assertStringNotContainsString('secret-serialized', $result['content'][0]['text']);

        [, $data] = $this->callTool('failed_jobs', ['queue' => 'other']);
        $this->assertSame(0, $data['total_matching']);

        [$result, $health] = $this->callTool('app_health');
        $this->assertFalse($result['isError']);
        $this->assertTrue($health['database']['reachable']);
        $this->assertSame(1, $health['queue']['failed_jobs_total']);
        $this->assertSame(2, $health['logs']['files']);
        $this->assertStringNotContainsString(base64_encode(str_repeat('k', 32)), $result['content'][0]['text']);
    }
}
