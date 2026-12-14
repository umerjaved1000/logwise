<?php

namespace Logwise\Support;

/**
 * Encodes tool payloads as JSON and trims the main list to fit the size cap.
 */
final class Output
{
    public static function encode(array $payload, int $maxBytes, ?string $listKey = null): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;
        $json = json_encode($payload, $flags);

        if ($listKey === null || strlen($json) <= $maxBytes || ! is_array($payload[$listKey] ?? null)) {
            return strlen($json) <= $maxBytes ? $json : substr($json, 0, $maxBytes)."\n…[truncated]";
        }

        $items = $payload[$listKey];
        $total = count($items);
        $lo = 0;
        $hi = $total;
        // Binary search the largest prefix that fits.
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            $try = $payload;
            $try[$listKey] = array_slice($items, 0, $mid);
            $try['truncated'] = "Showing {$mid} of {$total} {$listKey} to stay under the response size limit. Narrow the query to see more.";
            if (strlen(json_encode($try, $flags)) <= $maxBytes) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }

        $payload[$listKey] = array_slice($items, 0, $lo);
        $payload['truncated'] = "Showing {$lo} of {$total} {$listKey} to stay under the response size limit. Narrow the query to see more.";

        return json_encode($payload, $flags);
    }

    public static function bytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $n = (float) $bytes;
        while ($n >= 1024 && $i < count($units) - 1) {
            $n /= 1024;
            $i++;
        }

        return round($n, 1).' '.$units[$i];
    }
}
