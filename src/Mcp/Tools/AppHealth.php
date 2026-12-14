<?php

namespace Logwise\Mcp\Tools;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Logwise\Mcp\Tool;
use Logwise\Mcp\Toolkit;
use Logwise\Support\Output;

final class AppHealth extends Tool
{
    public function name(): string
    {
        return 'app_health';
    }

    public function title(): string
    {
        return 'App health overview';
    }

    public function description(): string
    {
        return 'Basic health facts about the Laravel app: environment, debug mode, maintenance mode, Laravel and PHP versions, whether the database answers, cache and queue drivers, pending and failed job counts, log folder size and free disk space. Never returns credentials or .env values.';
    }

    public function run(array $args, Toolkit $kit): array
    {
        $app = app();
        $warnings = [];

        $health = [
            'app' => [
                'name' => config('app.name'),
                'environment' => $app->environment(),
                'debug' => (bool) config('app.debug'),
                'maintenance_mode' => $app->isDownForMaintenance(),
                'laravel' => $app->version(),
                'php' => PHP_VERSION,
                'timezone' => config('app.timezone'),
                'config_cached' => $app->configurationIsCached(),
                'routes_cached' => $app->routesAreCached(),
            ],
        ];

        if ($health['app']['debug'] && $app->environment('production')) {
            $warnings[] = 'APP_DEBUG is on in production.';
        }

        // Database
        $dbName = config('database.default');
        $db = ['connection' => $dbName, 'driver' => config("database.connections.{$dbName}.driver")];
        try {
            $t = microtime(true);
            DB::connection()->select('select 1');
            $db['reachable'] = true;
            $db['ping_ms'] = round((microtime(true) - $t) * 1000, 1);
        } catch (\Throwable $e) {
            $db['reachable'] = false;
            $db['error'] = class_basename($e).': '.mb_strimwidth($e->getMessage(), 0, 300, '…');
            $warnings[] = 'The default database connection failed.';
        }
        $health['database'] = $db;

        // Cache
        $store = config('cache.default');
        $health['cache'] = ['store' => $store, 'driver' => config("cache.stores.{$store}.driver")];

        // Queue
        $qConn = config('queue.default');
        $queue = ['connection' => $qConn, 'driver' => config("queue.connections.{$qConn}.driver")];
        if ($queue['driver'] === 'database' && ($db['reachable'] ?? false)) {
            try {
                $jobsTable = config("queue.connections.{$qConn}.table", 'jobs');
                $jobsConn = config("queue.connections.{$qConn}.connection");
                if (Schema::connection($jobsConn)->hasTable($jobsTable)) {
                    $queue['pending_jobs'] = DB::connection($jobsConn)->table($jobsTable)->count();
                    $queue['oldest_pending_minutes'] = ($oldest = DB::connection($jobsConn)->table($jobsTable)->min('created_at'))
                        ? (int) round((time() - (int) $oldest) / 60) : null;
                }
            } catch (\Throwable) {
                // ignore
            }
        }
        try {
            $failed = (array) config('queue.failed', []);
            if (in_array($failed['driver'] ?? 'database', ['database', 'database-uuids'], true)) {
                $fConn = $failed['database'] ?? null;
                $fTable = $failed['table'] ?? 'failed_jobs';
                if (Schema::connection($fConn)->hasTable($fTable)) {
                    $queue['failed_jobs_total'] = DB::connection($fConn)->table($fTable)->count();
                    $queue['failed_jobs_last_24h'] = DB::connection($fConn)->table($fTable)->where('failed_at', '>=', now()->subDay())->count();
                }
            }
        } catch (\Throwable) {
            // ignore
        }
        $health['queue'] = $queue;

        // Logs & disk
        $files = $kit->logs->files();
        $size = array_sum(array_column($files, 'size'));
        $health['logs'] = [
            'files' => count($files),
            'total_size' => Output::bytes($size),
            'newest_file' => array_key_first($files),
            'log_channel' => config('logging.default'),
            'log_level' => config('logging.channels.'.config('logging.default').'.level'),
        ];
        $free = @disk_free_space(storage_path());
        $totalDisk = @disk_total_space(storage_path());
        if ($free !== false && $totalDisk) {
            $health['disk'] = ['free' => Output::bytes((int) $free), 'used_percent' => round(100 - $free / $totalDisk * 100, 1)];
            if ($free / $totalDisk < 0.1) {
                $warnings[] = 'Less than 10% disk space left on the storage volume.';
            }
        }

        $health['warnings'] = $warnings;
        $health['checked_at'] = $kit->now()->format('Y-m-d H:i:s T');

        return [$health, null];
    }
}
