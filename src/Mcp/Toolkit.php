<?php

namespace Logwise\Mcp;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Logwise\Logs\LogEntry;
use Logwise\Logs\LogRepository;
use Logwise\Support\Redactor;

/**
 * Shared services handed to every tool.
 */
final class Toolkit
{
    public function __construct(
        public readonly LogRepository $logs,
        public readonly Redactor $redactor,
        public readonly array $limits,
        public readonly DateTimeZone $timezone,
    ) {
    }

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', $this->timezone);
    }

    public function maxResults(): int
    {
        return (int) ($this->limits['max_results'] ?? 200);
    }

    public function maxLookback(): int
    {
        return (int) ($this->limits['max_lookback_minutes'] ?? 10080);
    }

    /**
     * Time window from since_minutes or from/to (ISO 8601), clamped to max_lookback.
     *
     * @return array{0:?DateTimeImmutable,1:?DateTimeImmutable}
     */
    public function window(array $args, ?int $defaultMinutes): array
    {
        $now = $this->now();
        $earliest = $now->sub(new DateInterval('PT'.$this->maxLookback().'M'));

        $to = isset($args['to']) && $args['to'] !== '' ? $this->parseTime((string) $args['to'], 'to') : null;
        $from = null;

        if (isset($args['from']) && $args['from'] !== '') {
            $from = $this->parseTime((string) $args['from'], 'from');
        } elseif (isset($args['since_minutes'])) {
            $from = $now->sub(new DateInterval('PT'.max(1, (int) $args['since_minutes']).'M'));
        } elseif ($defaultMinutes !== null) {
            $from = $now->sub(new DateInterval('PT'.$defaultMinutes.'M'));
        }

        if ($from === null || $from < $earliest) {
            $from = $earliest;
        }
        if ($to !== null && $to < $from) {
            throw new InvalidArgumentException('"to" is before "from".');
        }

        return [$from, $to];
    }

    private function parseTime(string $value, string $field): DateTimeImmutable
    {
        try {
            return new DateTimeImmutable($value, $this->timezone);
        } catch (\Throwable) {
            throw new InvalidArgumentException("\"{$field}\" must be a date-time such as 2025-01-31T14:00:00 (app timezone {$this->timezone->getName()}) or with an offset.");
        }
    }

    public function present(LogEntry $entry, bool $withTrace = false): array
    {
        $maxChars = (int) ($this->limits['max_message_chars'] ?? 2000);
        $out = [
            'time' => $entry->time?->format('Y-m-d H:i:s'),
            'level' => $entry->level,
            'env' => $entry->channel,
            'file' => $entry->file,
            'message' => mb_strimwidth($entry->headline(), 0, $maxChars, '…'),
        ];

        $headline = $entry->headline();
        if (! $entry->exception() && strlen($entry->message) > strlen($headline)) {
            $out['context'] = mb_strimwidth(trim(substr($entry->message, strlen($headline))), 0, min(1000, $maxChars), '…');
        }

        if ($ex = $entry->exception()) {
            $out['exception'] = [
                'class' => $ex['class'],
                'message' => mb_strimwidth($ex['message'], 0, $maxChars, '…'),
                'location' => $ex['location'],
            ];
        }

        if ($withTrace) {
            $trace = $entry->trace((int) ($this->limits['max_trace_lines'] ?? 25));
            if ($trace !== []) {
                $out['trace'] = $trace;
            } elseif ($entry->details !== '') {
                $out['details'] = mb_strimwidth($entry->details, 0, $maxChars, '…');
            }
        }

        return $out;
    }

    public function scanInfo(): array
    {
        $s = $this->logs->stats;
        $info = [
            'files_scanned' => $s['files_scanned'] ?? [],
            'bytes_scanned' => $s['bytes_scanned'] ?? 0,
        ];
        if (! empty($s['partial'])) {
            $info['partial'] = true;
            $info['notes'] = array_values(array_unique($s['notes'] ?? []));
        }

        return $info;
    }
}
