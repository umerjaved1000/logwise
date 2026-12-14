<?php

namespace Logwise\Logs;

use DateTimeZone;
use Generator;
use InvalidArgumentException;

/**
 * Finds the configured log files and reads them newest-first within limits.
 */
final class LogRepository
{
    private const CHUNK = 1048576;

    private const HEADER_START = '/\n(?=\[\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}|\{")/';

    private LogParser $parser;

    /** Stats of the last scan. */
    public array $stats = [];

    public function __construct(
        private readonly array $paths,
        private readonly array $patterns,
        private readonly array $limits,
        string $timezone = 'UTC',
    ) {
        $this->parser = new LogParser(new DateTimeZone($timezone ?: 'UTC'));
    }

    /**
     * @return array<string, array{name:string,path:string,size:int,modified:int}> keyed by name, newest first
     */
    public function files(): array
    {
        $found = [];

        foreach ($this->paths as $dir) {
            $realDir = realpath((string) $dir);
            if ($realDir === false || ! is_dir($realDir)) {
                continue;
            }

            foreach ($this->patterns as $pattern) {
                foreach (glob($realDir.DIRECTORY_SEPARATOR.$pattern) ?: [] as $path) {
                    $real = realpath($path);
                    if ($real === false || ! is_file($real) || ! is_readable($real)) {
                        continue;
                    }
                    if (! str_starts_with($real, $realDir.DIRECTORY_SEPARATOR)) {
                        continue; // symlink pointing outside the log directory
                    }

                    $name = basename($real);
                    if (isset($found[$name]) && $found[$name]['path'] !== $real) {
                        $name = basename($realDir).'/'.$name;
                    }

                    $found[$name] = [
                        'name' => $name,
                        'path' => $real,
                        'size' => (int) filesize($real),
                        'modified' => (int) filemtime($real),
                    ];
                }
            }
        }

        uasort($found, fn ($a, $b) => $b['modified'] <=> $a['modified']);

        return $found;
    }

    public function resolve(string $name): array
    {
        $files = $this->files();
        if (! isset($files[$name])) {
            throw new InvalidArgumentException("Unknown log file \"{$name}\". Use list_log_files to see available files.");
        }

        return $files[$name];
    }

    /**
     * Newest-first matching entries, at most $limit across all files.
     *
     * @return LogEntry[]
     */
    public function latest(LogQuery $query, int $limit): array
    {
        $all = [];

        $this->scan($query, function (LogEntry $entry, string $file) use (&$all, $limit) {
            $all[$file] ??= [];
            $all[$file][] = $entry;

            // Stop reading this file once it has $limit matches (newer files already read).
            return count($all[$file]) < $limit;
        });

        $merged = array_merge(...array_values($all ?: [[]]));
        usort($merged, fn (LogEntry $a, LogEntry $b) => ($b->time?->getTimestamp() ?? 0) <=> ($a->time?->getTimestamp() ?? 0));

        return array_slice($merged, 0, $limit);
    }

    /**
     * Calls $visit(entry, fileName) for every matching entry, newest first per file.
     * Return false from $visit to stop reading the current file.
     */
    public function scan(LogQuery $query, callable $visit): void
    {
        $started = microtime(true);
        $maxSeconds = (float) ($this->limits['max_seconds'] ?? 10);
        $maxFiles = (int) ($this->limits['max_files'] ?? 14);
        $maxFileBytes = (int) ($this->limits['max_file_scan_bytes'] ?? 20971520);
        $maxTotalBytes = (int) ($this->limits['max_total_scan_bytes'] ?? 62914560);

        $files = $query->file !== null ? [$query->file => $this->resolve($query->file)] : $this->files();

        $this->stats = ['files_scanned' => [], 'bytes_scanned' => 0, 'partial' => false, 'notes' => []];
        $totalBytes = 0;
        $count = 0;

        foreach ($files as $name => $file) {
            if ($query->from !== null && $file['modified'] < $query->from->getTimestamp()) {
                continue; // not written since the window started
            }
            if (++$count > $maxFiles) {
                $this->stats['partial'] = true;
                $this->stats['notes'][] = "Stopped after {$maxFiles} files (limits.max_files).";
                break;
            }

            $budget = min($maxFileBytes, $maxTotalBytes - $totalBytes);
            if ($budget <= 0) {
                $this->stats['partial'] = true;
                $this->stats['notes'][] = 'Total scan budget used up (limits.max_total_scan_bytes).';
                break;
            }

            $this->stats['files_scanned'][] = $name;
            $reader = $this->readBackward($file['path'], $name, $budget);

            foreach ($reader as $entry) {
                if ($query->from !== null && $entry->time !== null && $entry->time < $query->from) {
                    break; // older than the window: the rest of this file is older still
                }
                if ($query->matches($entry) && $visit($entry, $name) === false) {
                    break;
                }
                if (microtime(true) - $started > $maxSeconds) {
                    $this->stats['partial'] = true;
                    $this->stats['notes'][] = "Time limit of {$maxSeconds}s reached.";
                    $totalBytes += $this->lastRead;
                    $this->stats['bytes_scanned'] = $totalBytes;
                    break 2;
                }
            }

            $totalBytes += $this->lastRead;
            $this->stats['bytes_scanned'] = $totalBytes;
            if ($this->lastTruncated) {
                $this->stats['partial'] = true;
                $this->stats['notes'][] = "Only the last ".round($budget / 1048576, 1)." MB of {$name} were read.";
            }
        }

        $this->stats['bytes_scanned'] = max($this->stats['bytes_scanned'], $totalBytes);
    }

    private int $lastRead = 0;

    private bool $lastTruncated = false;

    /**
     * Yields entries from the end of the file backwards, reading at most $maxBytes.
     *
     * @return Generator<LogEntry>
     */
    private function readBackward(string $path, string $name, int $maxBytes): Generator
    {
        $this->lastRead = 0;
        $this->lastTruncated = false;

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return 0;
        }

        try {
            $pos = (int) filesize($path);
            $buffer = '';

            while ($pos > 0) {
                if ($this->lastRead >= $maxBytes) {
                    $this->lastTruncated = true;
                    break;
                }

                $size = (int) min(self::CHUNK, $pos, $maxBytes - $this->lastRead);
                $pos -= $size;
                fseek($handle, $pos);
                $buffer = fread($handle, $size).$buffer;
                $this->lastRead += $size;

                $cut = $this->lastHeaderBoundary($buffer, $pos === 0);
                if ($cut === null) {
                    continue;
                }

                $complete = substr($buffer, $cut);
                $buffer = substr($buffer, 0, $cut);

                foreach (array_reverse($this->parser->parse($complete, $name)) as $entry) {
                    yield $entry;
                }
            }

            if ($pos === 0 && $buffer !== '') {
                foreach (array_reverse($this->parser->parse($buffer, $name)) as $entry) {
                    yield $entry;
                }
            }
        } finally {
            fclose($handle);
        }

        return $this->lastRead;
    }

    /**
     * Offset of the first line in $buffer that starts an entry and is known to be complete.
     */
    private function lastHeaderBoundary(string $buffer, bool $atFileStart): ?int
    {
        if ($atFileStart) {
            return 0;
        }

        if (preg_match(self::HEADER_START, $buffer, $m, PREG_OFFSET_CAPTURE)) {
            return $m[0][1] + 1;
        }

        return null;
    }
}
