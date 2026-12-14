<?php

namespace Logwise\Support;

/**
 * Access keys stored as "label:sha256hex" entries (comma-separated).
 */
final class KeyRing
{
    public const PREFIX = 'lw_';

    /** @var array<string,string> hash => label */
    private array $hashes = [];

    public function __construct(string|array|null $entries)
    {
        $list = is_array($entries) ? $entries : explode(',', (string) $entries);

        foreach ($list as $entry) {
            $entry = trim((string) $entry);
            if ($entry === '') {
                continue;
            }
            $pos = strrpos($entry, ':');
            $label = $pos === false ? 'key' : substr($entry, 0, $pos);
            $hash = strtolower($pos === false ? $entry : substr($entry, $pos + 1));
            if (preg_match('/^[a-f0-9]{64}$/', $hash)) {
                $this->hashes[$hash] = $label !== '' ? $label : 'key';
            }
        }
    }

    public static function generate(): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        $key = '';
        for ($i = 0; $i < 40; $i++) {
            $key .= $alphabet[random_int(0, 61)];
        }

        return self::PREFIX.$key;
    }

    public static function hash(string $key): string
    {
        return hash('sha256', $key);
    }

    public function isEmpty(): bool
    {
        return $this->hashes === [];
    }

    /** Label of the matching key, or null. Constant-time per stored hash. */
    public function verify(?string $key): ?string
    {
        if ($key === null || $key === '' || strlen($key) > 256) {
            return null;
        }

        $given = self::hash($key);
        $found = null;
        foreach ($this->hashes as $hash => $label) {
            if (hash_equals($hash, $given)) {
                $found = $label;
            }
        }

        return $found;
    }

    /** @return array<string,string> hash => label */
    public function all(): array
    {
        return $this->hashes;
    }

    public static function serialize(array $hashToLabel): string
    {
        $parts = [];
        foreach ($hashToLabel as $hash => $label) {
            $parts[] = $label.':'.$hash;
        }

        return implode(',', $parts);
    }
}
