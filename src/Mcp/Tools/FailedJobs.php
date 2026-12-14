<?php

namespace Logwise\Mcp\Tools;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Logwise\Mcp\Tool;
use Logwise\Mcp\Toolkit;

final class FailedJobs extends Tool
{
    public function name(): string
    {
        return 'failed_jobs';
    }

    public function title(): string
    {
        return 'Failed queue jobs';
    }

    public function description(): string
    {
        return 'Lists recently failed queue jobs (newest first) with job class, queue, failure time and the exception message, read from Laravel\'s failed-jobs store. Job payload data is not returned.';
    }

    public function properties(Toolkit $kit): array
    {
        return [
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 10, 'description' => 'Maximum jobs to return.'],
            'since_minutes' => $this->sinceProp($kit, null),
            'queue' => ['type' => 'string', 'description' => 'Only jobs from this queue name.'],
            'search' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Only jobs whose exception or job class contains this text (case-insensitive).'],
            'include_trace' => $this->traceProp(),
        ];
    }

    public function run(array $args, Toolkit $kit): array
    {
        $limit = (int) ($args['limit'] ?? 10);
        $from = isset($args['since_minutes']) ? $kit->window($args, null)[0] : null;
        $search = isset($args['search']) && $args['search'] !== '' ? (string) $args['search'] : null;
        $queue = isset($args['queue']) && $args['queue'] !== '' ? (string) $args['queue'] : null;

        $config = (array) config('queue.failed', []);
        $driver = $config['driver'] ?? 'database';
        $rows = [];
        $total = null;

        if ($driver === 'null') {
            return [['store' => 'null', 'note' => 'Failed jobs are not stored (queue.failed.driver is "null").', 'jobs' => []], 'jobs'];
        }

        if (in_array($driver, ['database', 'database-uuids'], true)) {
            $connection = $config['database'] ?? config('database.default');
            $table = $config['table'] ?? 'failed_jobs';

            if (! Schema::connection($connection)->hasTable($table)) {
                return [['store' => $driver, 'note' => "The {$table} table does not exist.", 'jobs' => []], 'jobs'];
            }

            $q = DB::connection($connection)->table($table)
                ->when($from, fn ($q) => $q->where('failed_at', '>=', $from->format('Y-m-d H:i:s')))
                ->when($queue, fn ($q) => $q->where('queue', $queue))
                ->when($search, function ($q) use ($search) {
                    $like = '%'.addcslashes($search, '%_\\').'%';
                    $payloadLike = '%'.addcslashes(str_replace('\\', '\\\\', $search), '%_\\').'%';
                    $q->where(fn ($w) => $w->where('exception', 'like', $like)->orWhere('payload', 'like', $payloadLike));
                });

            $total = (clone $q)->count();
            $rows = $q->orderByDesc('failed_at')->limit($limit)->get()->map(fn ($r) => (array) $r)->all();
        } elseif (app()->bound('queue.failer')) {
            $rows = collect(app('queue.failer')->all())->map(fn ($r) => (array) $r)
                ->filter(fn ($r) => ! $from || strtotime((string) ($r['failed_at'] ?? '')) >= $from->getTimestamp())
                ->filter(fn ($r) => ! $queue || ($r['queue'] ?? null) === $queue)
                ->filter(fn ($r) => ! $search || stripos((string) ($r['exception'] ?? '').' '.(string) ($r['payload'] ?? ''), $search) !== false)
                ->sortByDesc('failed_at')->values();
            $total = $rows->count();
            $rows = $rows->take($limit)->all();
        }

        $withTrace = (bool) ($args['include_trace'] ?? false);
        $traceLines = (int) ($kit->limits['max_trace_lines'] ?? 25);
        $maxChars = (int) ($kit->limits['max_message_chars'] ?? 2000);

        $jobs = array_map(function (array $r) use ($withTrace, $traceLines, $maxChars) {
            $payload = json_decode((string) ($r['payload'] ?? ''), true) ?: [];
            $lines = preg_split('/\R/', trim((string) ($r['exception'] ?? '')));
            $job = [
                'id' => $r['uuid'] ?? $r['id'] ?? null,
                'job' => $payload['displayName'] ?? ($payload['job'] ?? null),
                'connection' => $r['connection'] ?? null,
                'queue' => $r['queue'] ?? null,
                'attempts' => $payload['attempts'] ?? null,
                'failed_at' => isset($r['failed_at']) ? (string) $r['failed_at'] : null,
                'exception' => mb_strimwidth($lines[0] ?? '', 0, $maxChars, '…'),
            ];
            $job = array_filter($job, fn ($v) => $v !== null);
            if ($withTrace) {
                $start = array_search('Stack trace:', $lines, true);
                $job['trace'] = array_slice($lines, $start === false ? 1 : $start + 1, $traceLines);
            }

            return $job;
        }, $rows);

        return [[
            'store' => $driver,
            'total_matching' => $total,
            'returned' => count($jobs),
            'jobs' => $jobs,
        ], 'jobs'];
    }
}
