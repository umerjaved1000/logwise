<?php

namespace Logwise\Logs;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Parses Laravel/Monolog log text (LineFormatter and JsonFormatter) into entries.
 */
final class LogParser
{
    private const LINE = '/^\[(?<dt>\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:[+-]\d{2}:?\d{2}|Z)?)\]\s+(?<ch>[\w-]+)\.(?<lvl>[A-Za-z]+):\s?(?<msg>.*)$/';

    public function __construct(private readonly DateTimeZone $timezone)
    {
    }

    /** @return LogEntry[] chronological as in the text */
    public function parse(string $text, string $file): array
    {
        $entries = [];
        $current = null;

        foreach (preg_split('/\r\n|\n|\r/', $text) as $line) {
            if ($line === '' && $current === null) {
                continue;
            }

            $entry = $this->parseHeader($line, $file);

            if ($entry !== null) {
                if ($current !== null) {
                    $entries[] = $current;
                }
                $current = $entry;
                continue;
            }

            // Continuation line (stack trace etc.). Lines before the first header are skipped.
            $current?->appendLine($line);
        }

        if ($current !== null) {
            $entries[] = $current;
        }

        foreach ($entries as $e) {
            $e->details = rtrim($e->details);
        }

        return $entries;
    }

    private function parseHeader(string $line, string $file): ?LogEntry
    {
        if (isset($line[0]) && $line[0] === '[' && preg_match(self::LINE, $line, $m)) {
            return new LogEntry(
                $this->date($m['dt']),
                Level::normalize($m['lvl']),
                $m['ch'],
                $m['msg'],
                '',
                $file,
            );
        }

        if (isset($line[0]) && $line[0] === '{' && str_ends_with(rtrim($line), '}')) {
            $data = json_decode($line, true);
            if (is_array($data) && isset($data['message']) && (isset($data['level_name']) || isset($data['level']))) {
                $level = $data['level_name'] ?? $data['level'];
                $details = '';
                if (! empty($data['context'])) {
                    $details = json_encode($data['context'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
                    $trace = $data['context']['exception']['trace'] ?? null;
                    if (is_array($trace)) {
                        $details .= "\n[stacktrace]\n".implode("\n", array_map(fn ($t) => is_string($t) ? $t : json_encode($t), $trace));
                    }
                }

                return new LogEntry(
                    isset($data['datetime']) ? $this->date((string) $data['datetime']) : null,
                    Level::normalize(is_numeric($level) ? $this->levelFromNumber((int) $level) : (string) $level),
                    (string) ($data['channel'] ?? 'app'),
                    (string) $data['message'],
                    $details,
                    $file,
                );
            }
        }

        return null;
    }

    private function levelFromNumber(int $n): string
    {
        $name = 'debug';
        foreach (Level::MAP as $k => $v) {
            if ($n >= $v) {
                $name = $k;
            }
        }

        return $name;
    }

    private function date(string $value): ?DateTimeImmutable
    {
        try {
            $hasZone = (bool) preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $value);

            return new DateTimeImmutable($value, $hasZone ? null : $this->timezone);
        } catch (\Throwable) {
            return null;
        }
    }
}
