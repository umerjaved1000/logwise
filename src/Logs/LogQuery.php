<?php

namespace Logwise\Logs;

use DateTimeImmutable;

final class LogQuery
{
    public function __construct(
        public ?DateTimeImmutable $from = null,
        public ?DateTimeImmutable $to = null,
        public ?string $minLevel = null,
        public ?string $contains = null,
        public ?string $file = null,
    ) {
    }

    public function matches(LogEntry $entry): bool
    {
        if ($this->minLevel !== null && ! Level::atLeast($entry->level, $this->minLevel)) {
            return false;
        }

        if ($entry->time !== null) {
            if ($this->from !== null && $entry->time < $this->from) {
                return false;
            }
            if ($this->to !== null && $entry->time > $this->to) {
                return false;
            }
        } elseif ($this->from !== null || $this->to !== null) {
            return false;
        }

        if ($this->contains !== null && $this->contains !== '' && stripos($entry->fullText(), $this->contains) === false) {
            return false;
        }

        return true;
    }
}
