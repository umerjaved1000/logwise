<?php

namespace Logwise\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use Logwise\Logs\LogParser;
use Logwise\Logs\LogQuery;
use Logwise\Logs\LogRepository;
use PHPUnit\Framework\TestCase;

class LogRepositoryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/logwise-unit-'.uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*'));
        rmdir($this->dir);
    }

    private function repo(array $limits = []): LogRepository
    {
        return new LogRepository([$this->dir], ['*.log'], $limits + ['max_seconds' => 30], 'UTC');
    }

    public function test_parser_handles_multiline_entries_and_exceptions(): void
    {
        $text = "[2025-01-31 10:00:00] production.INFO: Started\n"
            ."[2025-01-31 10:00:05] production.ERROR: Boom {\"exception\":\"[object] (Illuminate\\\\Database\\\\QueryException(code: 2002): SQLSTATE[HY000] [2002] Connection refused at /app/vendor/Connection.php:825)\n"
            ."[stacktrace]\n#0 /app/x.php(1): y()\n#1 {main}\n\"} \n"
            ."{\"message\":\"Json line\",\"context\":{},\"level\":400,\"level_name\":\"ERROR\",\"channel\":\"production\",\"datetime\":\"2025-01-31T10:00:06+00:00\",\"extra\":{}}\n";

        $entries = (new LogParser(new DateTimeZone('UTC')))->parse($text, 'laravel.log');

        $this->assertCount(3, $entries);
        $this->assertSame('info', $entries[0]->level);
        $this->assertSame('error', $entries[1]->level);
        $ex = $entries[1]->exception();
        $this->assertSame('Illuminate\\Database\\QueryException', $ex['class']);
        $this->assertSame('/app/vendor/Connection.php:825', $ex['location']);
        $this->assertSame(['#0 /app/x.php(1): y()', '#1 {main}'], $entries[1]->trace(10));
        $this->assertSame('Boom', $entries[1]->headline());
        $this->assertSame('Json line', $entries[2]->message);
        $this->assertSame('error', $entries[2]->level);
    }

    public function test_backward_reading_across_chunk_boundaries_matches_full_parse(): void
    {
        $lines = '';
        $t = strtotime('2025-01-01 00:00:00');
        for ($i = 0; $i < 30000; $i++) {
            $lvl = $i % 10 === 0 ? 'ERROR' : 'INFO';
            $lines .= '['.gmdate('Y-m-d H:i:s', $t + $i)."] production.{$lvl}: Entry {$i} ".str_repeat('x', $i % 37)."\n";
            if ($i % 10 === 0) {
                $lines .= "[stacktrace]\n#0 /app/file.php(12): fn()\n#1 {main}\n";
            }
        }
        file_put_contents($this->dir.'/laravel.log', $lines); // ~2.5 MB, spans several 1 MB chunks

        $repo = $this->repo();
        $seen = [];
        $repo->scan(new LogQuery(), function ($e) use (&$seen) {
            $seen[] = $e;

            return true;
        });

        $this->assertCount(30000, $seen);
        $this->assertStringStartsWith('Entry 29999', $seen[0]->message);
        $this->assertStringStartsWith('Entry 0 ', $seen[29999]->message);
        $this->assertSame(['#0 /app/file.php(12): fn()', '#1 {main}'], $seen[9]->trace(5));
    }

    public function test_latest_filters_by_level_time_and_text_and_respects_scan_budget(): void
    {
        $now = time();
        $text = '';
        foreach ([300, 120, 50, 20, 5, 1] as $i => $ago) {
            $lvl = $i % 2 ? 'ERROR' : 'WARNING';
            $text .= '['.gmdate('Y-m-d H:i:s', $now - $ago * 60)."] production.{$lvl}: Item {$i} payment\n";
        }
        file_put_contents($this->dir.'/laravel.log', $text);

        $repo = $this->repo();
        $from = new DateTimeImmutable('-60 minutes', new DateTimeZone('UTC'));

        $errors = $repo->latest(new LogQuery($from, null, 'error'), 10);
        $this->assertSame(['Item 5 payment', 'Item 3 payment'], array_map(fn ($e) => $e->message, $errors));

        $search = $repo->latest(new LogQuery(null, null, null, 'ITEM 1'), 10);
        $this->assertCount(1, $search);

        $small = $this->repo(['max_file_scan_bytes' => 60]);
        $small->latest(new LogQuery(), 10);
        $this->assertTrue($small->stats['partial']);
    }

    public function test_files_cannot_escape_the_log_directory(): void
    {
        file_put_contents($this->dir.'/laravel.log', "[2025-01-01 00:00:00] x.INFO: hi\n");
        @symlink('/etc/hostname', $this->dir.'/evil.log');

        $repo = $this->repo();
        $this->assertSame(['laravel.log'], array_keys($repo->files()));

        $this->expectException(\InvalidArgumentException::class);
        $repo->resolve('../../etc/passwd');
    }
}
