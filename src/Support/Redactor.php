<?php

namespace Logwise\Support;

/**
 * Scrubs secrets and personal data from strings before they leave the app.
 */
final class Redactor
{
    private const STRONG = ['password', 'passwd', 'secret', 'token', 'apikey', 'api_key', 'private_key', 'credential', 'authorization'];

    private array $keys;

    private string $r;

    /** @var string[] exact secret values found in config */
    private array $literals = [];

    public function __construct(private readonly array $config, array $appConfig = [], private readonly ?string $basePath = null)
    {
        $this->keys = array_map('strtolower', $config['sensitive_keys'] ?? []);
        $this->r = (string) ($config['replacement'] ?? '[REDACTED]');

        if (($config['config_secrets'] ?? true) && $appConfig !== []) {
            $this->collectSecrets($appConfig, '');
            // Longest first so a secret containing another is replaced whole.
            usort($this->literals, fn ($a, $b) => strlen($b) <=> strlen($a));
        }
    }

    public function enabled(): bool
    {
        return (bool) ($this->config['enabled'] ?? true);
    }

    /** Recursively redact all strings in a value. */
    public function deep(mixed $value): mixed
    {
        if (is_string($value)) {
            return $this->text($value);
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = (is_string($k) && $this->isSensitiveKey($k) && (is_string($v) || is_numeric($v)))
                    ? $this->r
                    : $this->deep($v);
            }

            return $out;
        }

        return $value;
    }

    public function text(string $s): string
    {
        if (! $this->enabled() || $s === '') {
            return $s;
        }

        $r = $this->r;

        // Show app paths relative to the project root (shorter, and hides server layout).
        if ($this->basePath !== null && $this->basePath !== '' && ($this->config['relative_paths'] ?? true)) {
            $s = str_replace(rtrim($this->basePath, '/').'/', '', $s);
        }

        foreach ($this->literals as $secret) {
            $s = str_replace($secret, $r, $s);
        }

        // Private key blocks
        $s = preg_replace('/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?-----END [A-Z ]*PRIVATE KEY-----/s', $r, $s) ?? $s;

        // Authorization schemes and well-known token shapes
        $s = preg_replace('/\b(Bearer|Basic|Digest|Token)\s+[A-Za-z0-9\-._~+\/]{6,}=*/i', '$1 '.$r, $s) ?? $s;
        $s = preg_replace('/\beyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}/', $r, $s) ?? $s;
        $s = preg_replace([
            '/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/',
            '/\b(?:sk|pk|rk)_(?:live|test)_[A-Za-z0-9]{10,}\b/',
            '/\bgh[pousr]_[A-Za-z0-9]{30,}\b/',
            '/\bgithub_pat_[A-Za-z0-9_]{30,}\b/',
            '/\bxox[abposr]-[A-Za-z0-9-]{10,}\b/',
            '/\bAIza[0-9A-Za-z\-_]{35}\b/',
            '/\blw_[A-Za-z0-9]{40}\b/',
            '/\bbase64:[A-Za-z0-9+\/]{40,}={0,2}/',
            // password hashes (bcrypt / argon2)
            '/\$2[aby]?\$\d{2}\$[.\/A-Za-z0-9]{53}/',
            '/\$argon2(?:id|i|d)\$[^\s,)\'"]+/',
        ], $r, $s) ?? $s;

        // Credentials inside URLs: scheme://user:pass@host
        $s = preg_replace('#\b([a-z][a-z0-9+.\-]*://)[^\s:@/]+:[^\s@/]+@#i', '$1'.$r.'@', $s) ?? $s;

        // "key": "value" / 'key' => 'value'
        $s = preg_replace_callback(
            '/(["\'])([A-Za-z0-9_\-. ]{1,60})\1(\s*(?:=>|:|=)\s*)("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|[^\s,}\])]+)/',
            fn ($m) => $this->isSensitiveKey($m[2]) ? $m[1].$m[2].$m[1].$m[3].$this->quoteLike($m[4]) : $m[0],
            $s
        ) ?? $s;

        // key=value, key: value (query strings, headers, plain text)
        $s = preg_replace_callback(
            '/(?<![\w"\'])([A-Za-z][A-Za-z0-9_\-.]{0,59})(\s*[:=]\s*)("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|[^\s&,;}\])"\']+)/',
            fn ($m) => $this->isSensitiveKey($m[1]) ? $m[1].$m[2].$this->quoteLike($m[3]) : $m[0],
            $s
        ) ?? $s;

        if ($this->config['emails'] ?? true) {
            $s = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[EMAIL]', $s) ?? $s;
        }

        if ($this->config['card_numbers'] ?? true) {
            $s = preg_replace_callback('/(?<![\d.])(?:\d[ \-]?){12,18}\d(?![\d.])/', function ($m) {
                $digits = preg_replace('/\D/', '', $m[0]);

                return (strlen($digits) >= 13 && strlen($digits) <= 19 && self::luhn($digits)) ? '[CARD]' : $m[0];
            }, $s) ?? $s;
        }

        if ($this->config['phone_numbers'] ?? true) {
            $s = preg_replace([
                '/(?<![\w+])\+\d{1,3}[\s.\-]?\(?\d{1,4}\)?(?:[\s.\-]?\d{2,4}){2,4}(?![\w])/',
                '/(?<![\w.\/:\-])00\d{9,14}(?![\w.])/',
                '/(?<![\w.\/:\-])0[1-9]\d{8,9}(?![\w.:\/\-])/',
            ], '[PHONE]', $s) ?? $s;
        }

        if ($this->config['ip_addresses'] ?? false) {
            $s = preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[IP]', $s) ?? $s;
            $s = preg_replace('/\b(?:[A-Fa-f0-9]{1,4}:){4,7}[A-Fa-f0-9]{1,4}\b/', '[IP]', $s) ?? $s;
        }

        foreach ($this->config['patterns'] ?? [] as $pattern => $replacement) {
            $s = @preg_replace($pattern, (string) $replacement, $s) ?? $s;
        }

        return $s;
    }

    public function isSensitiveKey(string $key): bool
    {
        $k = strtolower(trim($key));
        if ($k === '') {
            return false;
        }
        if (in_array($k, $this->keys, true)) {
            return true;
        }
        foreach (preg_split('/[\s_\-.]+/', $k) as $part) {
            if ($part !== '' && in_array($part, $this->keys, true)) {
                return true;
            }
        }
        $compact = str_replace(['-', '.', ' '], '_', $k);
        foreach (self::STRONG as $word) {
            if (str_contains($compact, $word)) {
                return true;
            }
        }

        return false;
    }

    private function quoteLike(string $original): string
    {
        $q = $original[0] ?? '';

        return ($q === '"' || $q === "'") ? $q.$this->r.$q : $this->r;
    }

    private function collectSecrets(array $config, string $prefix): void
    {
        foreach ($config as $key => $value) {
            if (count($this->literals) >= 500) {
                return;
            }
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($value)) {
                $this->collectSecrets($value, $path);
            } elseif (is_string($value) && strlen($value) >= 8 && ($path === 'app.key' || (is_string($key) && $this->isSensitiveKey($key)))) {
                $this->literals[] = $value;
                if (str_starts_with($value, 'base64:')) {
                    $this->literals[] = substr($value, 7);
                }
            }
        }
    }

    public static function luhn(string $digits): bool
    {
        $sum = 0;
        $alt = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $n = (int) $digits[$i];
            if ($alt) {
                $n *= 2;
                if ($n > 9) {
                    $n -= 9;
                }
            }
            $sum += $n;
            $alt = ! $alt;
        }

        return $sum % 10 === 0;
    }
}
