<?php

namespace Logwise\Logs;

/**
 * Groups similar log entries (same exception class and normalised message).
 */
final class ErrorGroups
{
    private array $groups = [];

    private int $total = 0;

    private array $byLevel = [];

    public function add(LogEntry $entry): void
    {
        $this->total++;
        $this->byLevel[$entry->level] = ($this->byLevel[$entry->level] ?? 0) + 1;

        $ex = $entry->exception();
        $message = $ex['message'] ?? $entry->headline();
        $class = $ex['class'] ?? null;
        $key = sha1(($class ?? '-').'|'.self::normalize($message).'|'.($ex['location'] ?? ''));

        if (! isset($this->groups[$key])) {
            $this->groups[$key] = [
                'count' => 0,
                'level' => $entry->level,
                'exception' => $class,
                'message' => $message,
                'location' => $ex['location'] ?? null,
                'first_seen' => null,
                'last_seen' => null,
                'files' => [],
            ];
        }

        $g = &$this->groups[$key];
        $g['count']++;
        if (Level::value($entry->level) > Level::value($g['level'])) {
            $g['level'] = $entry->level;
        }
        $t = $entry->time?->format('Y-m-d H:i:s');
        if ($t !== null) {
            if ($g['first_seen'] === null || $t < $g['first_seen']) {
                $g['first_seen'] = $t;
            }
            if ($g['last_seen'] === null || $t > $g['last_seen']) {
                $g['last_seen'] = $t;
                $g['message'] = $message; // keep the newest sample
            }
        }
        $g['files'][$entry->file] = true;
        unset($g);
    }

    public function total(): int
    {
        return $this->total;
    }

    public function byLevel(): array
    {
        $out = [];
        foreach (array_reverse(Level::names()) as $name) {
            if (isset($this->byLevel[$name])) {
                $out[$name] = $this->byLevel[$name];
            }
        }

        return $out;
    }

    /** Groups sorted by count desc, then most recent. */
    public function top(int $n): array
    {
        $groups = array_values($this->groups);
        usort($groups, fn ($a, $b) => [$b['count'], $b['last_seen']] <=> [$a['count'], $a['last_seen']]);

        return array_map(function ($g) {
            $g['files'] = array_keys($g['files']);

            return $g;
        }, array_slice($groups, 0, $n));
    }

    public function count(): int
    {
        return count($this->groups);
    }

    public static function normalize(string $message): string
    {
        $m = mb_substr($message, 0, 500);
        $m = preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '<uuid>', $m);
        $m = preg_replace('/\b0x[0-9a-f]+\b|\b[0-9a-f]{12,}\b/i', '<hex>', $m);
        $m = preg_replace('/"[^"]*"|\'[^\']*\'/', '<str>', $m);
        $m = preg_replace('/\d+(\.\d+)?/', '<n>', $m);

        return strtolower(trim(preg_replace('/\s+/', ' ', $m)));
    }
}
