<?php

namespace Logwise\Mcp\Tools;

use Logwise\Logs\ErrorGroups;
use Logwise\Logs\LogQuery;
use Logwise\Mcp\Tool;
use Logwise\Mcp\Toolkit;

final class SummarizeErrors extends Tool
{
    public function name(): string
    {
        return 'summarize_errors';
    }

    public function title(): string
    {
        return 'Summarize errors';
    }

    public function description(): string
    {
        return 'Groups errors in a time window by exception class and normalised message, with counts, first and last seen, and where they were thrown. Use it to answer "what is failing?" or "what spiked?". To see individual occurrences, pass a group\'s exception or message to search_logs.';
    }

    public function properties(Toolkit $kit): array
    {
        return [
            'since_minutes' => $this->sinceProp($kit, 60),
            'from' => ['type' => 'string', 'description' => 'Window start as ISO 8601 date-time (overrides since_minutes).'],
            'to' => ['type' => 'string', 'description' => 'Window end as ISO 8601 date-time. Default: now.'],
            'min_level' => $this->levelProp('error'),
            'top' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 10, 'description' => 'How many groups to return, most frequent first.'],
        ];
    }

    public function run(array $args, Toolkit $kit): array
    {
        [$from, $to] = $kit->window($args, 60);
        $groups = new ErrorGroups();
        $kit->logs->scan(new LogQuery($from, $to, $args['min_level'] ?? 'error'), fn ($e) => $groups->add($e));

        return [[
            'window' => ['from' => $from?->format('Y-m-d H:i:s'), 'to' => $to?->format('Y-m-d H:i:s') ?? 'now', 'timezone' => $kit->timezone->getName()],
            'min_level' => $args['min_level'] ?? 'error',
            'total_entries' => $groups->total(),
            'by_level' => (object) $groups->byLevel(),
            'distinct_groups' => $groups->count(),
            'scan' => $kit->scanInfo(),
            'groups' => $groups->top((int) ($args['top'] ?? 10)),
        ], 'groups'];
    }
}
