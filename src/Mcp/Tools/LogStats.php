<?php

namespace Logwise\Mcp\Tools;

use Logwise\Logs\Level;
use Logwise\Logs\LogQuery;
use Logwise\Mcp\Tool;
use Logwise\Mcp\Toolkit;

final class LogStats extends Tool
{
    public function name(): string
    {
        return 'log_stats';
    }

    public function title(): string
    {
        return 'Log volume over time';
    }

    public function description(): string
    {
        return 'Counts log entries per level in fixed time buckets (for example per hour over the last day), to spot spikes and when they started. Returns at most 200 buckets.';
    }

    public function properties(Toolkit $kit): array
    {
        return [
            'since_minutes' => $this->sinceProp($kit, 1440),
            'bucket_minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1440, 'default' => 60, 'description' => 'Bucket size in minutes.'],
            'min_level' => $this->levelProp('info', 'Minimum level to count'),
        ];
    }

    public function run(array $args, Toolkit $kit): array
    {
        [$from, $to] = $kit->window($args, 1440);
        $end = $to ?? $kit->now();
        $span = max(60, $end->getTimestamp() - $from->getTimestamp());
        $bucket = max((int) ($args['bucket_minutes'] ?? 60) * 60, (int) ceil($span / 200 / 60) * 60);

        $start = intdiv($from->getTimestamp(), $bucket) * $bucket;
        $buckets = [];
        $totals = [];

        $kit->logs->scan(new LogQuery($from, $to, $args['min_level'] ?? 'info'), function ($e) use (&$buckets, &$totals, $start, $bucket) {
            if ($e->time === null) {
                return true;
            }
            $b = $start + intdiv($e->time->getTimestamp() - $start, $bucket) * $bucket;
            $buckets[$b][$e->level] = ($buckets[$b][$e->level] ?? 0) + 1;
            $totals[$e->level] = ($totals[$e->level] ?? 0) + 1;

            return true;
        });

        ksort($buckets);
        $rows = [];
        foreach ($buckets as $ts => $levels) {
            uksort($levels, fn ($a, $b) => Level::value($b) <=> Level::value($a));
            $rows[] = ['start' => (new \DateTimeImmutable('@'.$ts))->setTimezone($kit->timezone)->format('Y-m-d H:i'), 'total' => array_sum($levels)] + $levels;
        }
        uksort($totals, fn ($a, $b) => Level::value($b) <=> Level::value($a));

        return [[
            'window' => ['from' => $from->format('Y-m-d H:i:s'), 'to' => $to?->format('Y-m-d H:i:s') ?? 'now', 'timezone' => $kit->timezone->getName()],
            'bucket_minutes' => intdiv($bucket, 60),
            'totals' => (object) $totals,
            'note' => 'Buckets with no entries are omitted.',
            'scan' => $kit->scanInfo(),
            'buckets' => $rows,
        ], 'buckets'];
    }
}
