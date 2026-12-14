<?php

namespace Logwise\Mcp\Tools;

use Logwise\Logs\LogQuery;
use Logwise\Mcp\Tool;
use Logwise\Mcp\Toolkit;

final class SearchLogs extends Tool
{
    public function name(): string
    {
        return 'search_logs';
    }

    public function title(): string
    {
        return 'Search logs';
    }

    public function description(): string
    {
        return 'Finds log entries whose message, context or stack trace contains the given text (case-insensitive, plain text, not regex), within a time window. Returns matches newest first. Good for an exception class, an error message, a route, a job name or a request ID. For counts and grouping use summarize_errors.';
    }

    public function properties(Toolkit $kit): array
    {
        return [
            'query' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 200, 'description' => 'Text to look for, e.g. "QueryException" or "payment timeout".'],
            'since_minutes' => $this->sinceProp($kit, 1440),
            'from' => ['type' => 'string', 'description' => 'Window start as ISO 8601 date-time (overrides since_minutes). Without an offset it is read in the app timezone.'],
            'to' => ['type' => 'string', 'description' => 'Window end as ISO 8601 date-time. Default: now.'],
            'min_level' => $this->levelProp('debug'),
            'file' => $this->fileProp(),
            'limit' => $this->limitProp($kit, 30),
            'include_trace' => $this->traceProp(),
        ];
    }

    public function required(): array
    {
        return ['query'];
    }

    public function run(array $args, Toolkit $kit): array
    {
        [$from, $to] = $kit->window($args, 1440);
        $limit = (int) ($args['limit'] ?? 30);
        $query = new LogQuery($from, $to, $args['min_level'] ?? null, (string) $args['query'], $args['file'] ?? null);

        $entries = array_map(
            fn ($e) => $kit->present($e, (bool) ($args['include_trace'] ?? false)),
            $kit->logs->latest($query, $limit)
        );

        return [[
            'query' => $args['query'],
            'window' => ['from' => $from?->format('Y-m-d H:i:s'), 'to' => $to?->format('Y-m-d H:i:s') ?? 'now', 'timezone' => $kit->timezone->getName()],
            'returned' => count($entries),
            'scan' => $kit->scanInfo(),
            'entries' => $entries,
        ], 'entries'];
    }
}
