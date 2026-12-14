<?php

namespace Logwise\Mcp\Tools;

use Logwise\Logs\LogQuery;
use Logwise\Mcp\Tool;
use Logwise\Mcp\Toolkit;

final class TailLogs extends Tool
{
    public function name(): string
    {
        return 'tail_logs';
    }

    public function title(): string
    {
        return 'Tail recent log entries';
    }

    public function description(): string
    {
        return 'Returns the most recent log entries (newest first), optionally filtered by minimum level, time window or file. Multi-line entries such as stack traces count as one entry. To find entries containing specific text, use search_logs instead.';
    }

    public function properties(Toolkit $kit): array
    {
        return [
            'limit' => $this->limitProp($kit, 30),
            'min_level' => $this->levelProp('debug'),
            'since_minutes' => $this->sinceProp($kit, null),
            'file' => $this->fileProp(),
            'include_trace' => $this->traceProp(),
        ];
    }

    public function run(array $args, Toolkit $kit): array
    {
        [$from, $to] = $kit->window($args, null);
        $limit = (int) ($args['limit'] ?? 30);
        $query = new LogQuery($from, $to, $args['min_level'] ?? null, null, $args['file'] ?? null);

        $entries = array_map(
            fn ($e) => $kit->present($e, (bool) ($args['include_trace'] ?? false)),
            $kit->logs->latest($query, $limit)
        );

        return [[
            'timezone' => $kit->timezone->getName(),
            'returned' => count($entries),
            'scan' => $kit->scanInfo(),
            'entries' => $entries,
        ], 'entries'];
    }
}
