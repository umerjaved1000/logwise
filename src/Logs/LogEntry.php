<?php

namespace Logwise\Logs;

use DateTimeImmutable;

final class LogEntry
{
    /** @var array{class:string,code:?string,message:string,location:?string}|null|false */
    private array|null|false $exception = false;

    public function __construct(
        public readonly ?DateTimeImmutable $time,
        public readonly string $level,
        public readonly string $channel,
        public string $message,
        public string $details,
        public readonly string $file,
    ) {
    }

    public function appendLine(string $line): void
    {
        $this->details .= ($this->details === '' ? '' : "\n").$line;
        $this->exception = false;
    }

    public function fullText(): string
    {
        return $this->details === '' ? $this->message : $this->message."\n".$this->details;
    }

    /**
     * Exception summary parsed from Laravel's "[object] (Class(code: X): msg at file:line)" context.
     */
    public function exception(): ?array
    {
        if ($this->exception !== false) {
            return $this->exception;
        }

        $text = $this->fullText();

        if (preg_match('/\[object\] \(([A-Za-z0-9_\\\\]+)\(code: ([^)]*)\): (.*?) at (\S+?):(\d+)\)/s', $text, $m)) {
            return $this->exception = [
                'class' => self::unescape($m[1]),
                'code' => $m[2],
                'message' => self::unescape(trim($m[3])),
                'location' => self::unescape($m[4]).':'.$m[5],
            ];
        }

        // JSON formatter: context.exception may be a string or array
        if (preg_match('/"class"\s*:\s*"([A-Za-z0-9_\\\\]+)".*?"message"\s*:\s*"((?:[^"\\\\]|\\\\.)*)".*?"file"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/s', $text, $m)) {
            return $this->exception = [
                'class' => stripslashes($m[1]),
                'code' => null,
                'message' => stripcslashes($m[2]),
                'location' => stripslashes($m[3]),
            ];
        }

        return $this->exception = null;
    }

    /** Undo JSON string escaping inside Laravel's "[object] (...)" context. */
    private static function unescape(string $s): string
    {
        return strtr($s, ['\\\\' => '\\', '\\"' => '"', '\\/' => '/']);
    }

    /** First lines of the stack trace, if any. */
    public function trace(int $maxLines): array
    {
        $text = $this->fullText();
        $pos = strpos($text, '[stacktrace]');
        if ($pos === false) {
            return [];
        }

        $lines = preg_split('/\R/', substr($text, $pos + strlen('[stacktrace]')));
        $lines = array_values(array_filter(array_map('trim', $lines), fn ($l) => $l !== '' && $l !== '"}' && $l !== '[]'));

        return array_slice($lines, 0, $maxLines);
    }

    /** Message without the appended JSON context, for display and grouping. */
    public function headline(): string
    {
        $msg = $this->message;
        // Strip trailing Monolog context/extra blocks: {"..."} [] or {...}
        $msg = preg_replace('/\s+\{".*$/s', '', $msg) ?? $msg;
        $msg = preg_replace('/\s+(\[\]|\{\})(\s+(\[\]|\{\}))*\s*$/', '', $msg) ?? $msg;

        return trim($msg) !== '' ? trim($msg) : trim($this->message);
    }
}
