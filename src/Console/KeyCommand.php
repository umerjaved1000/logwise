<?php

namespace Logwise\Console;

use Illuminate\Console\Command;
use Logwise\Support\KeyRing;

class KeyCommand extends Command
{
    protected $signature = 'logwise:key
        {--label=default : Name for this key, e.g. the developer or tool using it}
        {--replace : Remove all existing keys and keep only the new one}
        {--show : Only print a new key and its hash line; do not write .env}
        {--list : List existing key labels and fingerprints}
        {--revoke= : Remove the key with this label}';

    protected $description = 'Create, list or revoke Logwise MCP access keys (only hashes are stored)';

    public function handle(): int
    {
        $ring = new KeyRing((string) config('logwise.keys', ''));
        $keys = $ring->all();

        if ($this->option('list')) {
            if ($keys === []) {
                $this->warn('No keys configured. Run `php artisan logwise:key` to create one.');

                return self::SUCCESS;
            }
            $this->table(['Label', 'Fingerprint'], array_map(fn ($h, $l) => [$l, substr($h, 0, 12).'…'], array_keys($keys), $keys));

            return self::SUCCESS;
        }

        if ($label = $this->option('revoke')) {
            $remaining = array_filter($keys, fn ($l) => $l !== $label);
            if (count($remaining) === count($keys)) {
                $this->error("No key labelled \"{$label}\".");

                return self::FAILURE;
            }
            $this->writeEnv(KeyRing::serialize($remaining));
            $this->info("Revoked \"{$label}\".");
            $this->cacheHint();

            return self::SUCCESS;
        }

        $label = preg_replace('/[^A-Za-z0-9_.\-]/', '-', (string) $this->option('label')) ?: 'default';
        if (in_array($label, $keys, true) && ! $this->option('replace')) {
            $this->error("A key labelled \"{$label}\" already exists. Use another --label, or --revoke={$label} first.");

            return self::FAILURE;
        }

        $key = KeyRing::generate();
        $hash = KeyRing::hash($key);
        $entries = $this->option('replace') ? [] : $keys;
        $entries[$hash] = $label;

        $this->newLine();
        $this->line('  <options=bold>Your Logwise key</> (shown once, store it in a password manager):');
        $this->newLine();
        $this->line('  '.$key);
        $this->newLine();

        if ($this->option('show')) {
            $this->line('Add this to your environment:');
            $this->line('LOGWISE_KEYS='.KeyRing::serialize($entries));

            return self::SUCCESS;
        }

        if (! $this->writeEnv(KeyRing::serialize($entries))) {
            $this->warn('Could not write .env. Set this yourself:');
            $this->line('LOGWISE_KEYS='.KeyRing::serialize($entries));

            return self::SUCCESS;
        }

        $this->info('Saved the key hash to LOGWISE_KEYS in .env.');
        if (! config('logwise.enabled')) {
            $this->line('Set LOGWISE_ENABLED=true to switch the endpoint on.');
        }
        $this->line('Endpoint: '.url(trim((string) config('logwise.path'), '/')));
        $this->cacheHint();

        return self::SUCCESS;
    }

    private function writeEnv(string $value): bool
    {
        $path = $this->laravel->environmentFilePath();
        if (! is_file($path) || ! is_writable($path)) {
            return false;
        }

        $contents = (string) file_get_contents($path);
        $line = 'LOGWISE_KEYS='.$value;

        if (preg_match('/^LOGWISE_KEYS=.*$/m', $contents)) {
            $contents = preg_replace('/^LOGWISE_KEYS=.*$/m', $line, $contents);
        } else {
            $contents = rtrim($contents)."\n\n".$line."\n";
        }

        return file_put_contents($path, $contents) !== false;
    }

    private function cacheHint(): void
    {
        if ($this->laravel->configurationIsCached()) {
            $this->warn('Config is cached: run `php artisan config:cache` for the change to take effect.');
        }
    }
}
