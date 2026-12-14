<?php

namespace Logwise\Mcp\Tools;

use Logwise\Mcp\Tool;
use Logwise\Mcp\Toolkit;
use Logwise\Support\Output;

final class ListLogFiles extends Tool
{
    public function name(): string
    {
        return 'list_log_files';
    }

    public function title(): string
    {
        return 'List log files';
    }

    public function description(): string
    {
        return 'Lists the application log files this server can read, newest first, with size and last-modified time. Use a returned name as the "file" argument of tail_logs or search_logs.';
    }

    public function run(array $args, Toolkit $kit): array
    {
        $tz = $kit->timezone;
        $files = array_values(array_map(fn ($f) => [
            'name' => $f['name'],
            'size' => Output::bytes($f['size']),
            'size_bytes' => $f['size'],
            'modified' => (new \DateTimeImmutable('@'.$f['modified']))->setTimezone($tz)->format('Y-m-d H:i:s'),
        ], $kit->logs->files()));

        return [[
            'timezone' => $tz->getName(),
            'count' => count($files),
            'files' => $files,
        ], 'files'];
    }
}
