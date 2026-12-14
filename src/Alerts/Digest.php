<?php

namespace Logwise\Alerts;

use DateInterval;
use Logwise\Logs\ErrorGroups;
use Logwise\Logs\Level;
use Logwise\Logs\LogQuery;
use Logwise\Mcp\Toolkit;

/**
 * Builds an error digest for a recent window and decides whether it is alert-worthy.
 */
final class Digest
{
    public function __construct(private readonly Toolkit $kit)
    {
    }

    public function build(int $minutes, int $top): array
    {
        $now = $this->kit->now();
        $from = $now->sub(new DateInterval('PT'.max(1, $minutes).'M'));
        $groups = new ErrorGroups();
        $this->kit->logs->scan(new LogQuery($from, null, 'error'), fn ($e) => $groups->add($e));

        $byLevel = $groups->byLevel();
        $severe = 0;
        foreach ($byLevel as $level => $n) {
            if (Level::value($level) >= Level::value('critical')) {
                $severe += $n;
            }
        }

        return $this->kit->redactor->deep([
            'app' => (string) config('app.name'),
            'environment' => app()->environment(),
            'from' => $from->format('Y-m-d H:i'),
            'to' => $now->format('Y-m-d H:i'),
            'timezone' => $this->kit->timezone->getName(),
            'minutes' => $minutes,
            'errors' => $groups->total(),
            'severe' => $severe,
            'by_level' => $byLevel,
            'groups' => array_map(fn ($g) => [
                'count' => $g['count'],
                'level' => $g['level'],
                'exception' => $g['exception'],
                'message' => mb_strimwidth((string) $g['message'], 0, 300, '…'),
                'location' => $g['location'],
                'last_seen' => $g['last_seen'],
            ], $groups->top($top)),
        ]);
    }

    public function shouldAlert(array $digest, int $minErrors): bool
    {
        return $digest['severe'] > 0 || ($minErrors > 0 && $digest['errors'] >= $minErrors);
    }

    /** Signature of the top groups, to avoid repeating the same alert. */
    public function signature(array $digest): string
    {
        return sha1(json_encode(array_map(fn ($g) => [$g['exception'], ErrorGroups::normalize((string) $g['message'])], $digest['groups'])));
    }

    public function slackText(array $digest): string
    {
        $lines = [];
        $lines[] = sprintf('*%s* (%s): %d error%s in the last %d min (%s to %s %s)',
            $digest['app'], $digest['environment'], $digest['errors'], $digest['errors'] === 1 ? '' : 's',
            $digest['minutes'], $digest['from'], $digest['to'], $digest['timezone']);

        if ($digest['by_level'] !== []) {
            $lines[] = implode(', ', array_map(fn ($l, $n) => "{$l}: {$n}", array_keys($digest['by_level']), $digest['by_level']));
        }

        foreach ($digest['groups'] as $g) {
            $what = $g['exception'] ? class_basename($g['exception']).': '.$g['message'] : $g['message'];
            $lines[] = sprintf('• %d× [%s] %s%s', $g['count'], $g['level'], $what, $g['location'] ? ' ('.basename((string) $g['location']).')' : '');
        }

        if ($digest['errors'] === 0) {
            $lines[] = 'No errors. :white_check_mark:';
        }

        return implode("\n", $lines);
    }
}
