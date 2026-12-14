<?php

namespace Logwise\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Logwise\Support\KeyRing;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Off-switch, origin check, IP allow-list, key auth and rate limits for the MCP route.
 */
final class GuardEndpoint
{
    public function handle(Request $request, Closure $next): Response
    {
        $config = config('logwise');
        $keys = new KeyRing($config['keys'] ?? '');

        // Invisible unless explicitly enabled and a key exists.
        if (! ($config['enabled'] ?? false) || $keys->isEmpty()) {
            abort(404);
        }

        $origin = $request->headers->get('Origin');
        if ($origin !== null && $origin !== '' && ! in_array(rtrim($origin, '/'), array_map(fn ($o) => rtrim($o, '/'), $config['allowed_origins'] ?? []), true)) {
            return $this->deny(403, 'Origin not allowed.');
        }

        $ip = (string) $request->ip();
        $allowed = $config['allowed_ips'] ?? [];
        if ($allowed !== [] && ! IpUtils::checkIp($ip, $allowed)) {
            return $this->deny(403, 'IP address not allowed.');
        }

        $failKey = 'logwise:fail:'.sha1($ip);
        $maxFails = (int) ($config['rate_limit']['failed_auth_per_minute'] ?? 10);
        if (RateLimiter::tooManyAttempts($failKey, $maxFails)) {
            return $this->deny(429, 'Too many failed attempts.', ['Retry-After' => (string) RateLimiter::availableIn($failKey)]);
        }

        $label = $keys->verify($this->token($request));
        if ($label === null) {
            RateLimiter::hit($failKey, 60);

            return $this->deny(401, 'Missing or invalid Logwise key.', ['WWW-Authenticate' => 'Bearer realm="logwise"']);
        }

        $rateKey = 'logwise:rate:'.sha1($label.'|'.$ip);
        $perMinute = (int) ($config['rate_limit']['per_minute'] ?? 60);
        if ($perMinute > 0 && RateLimiter::tooManyAttempts($rateKey, $perMinute)) {
            return $this->deny(429, 'Rate limit exceeded.', ['Retry-After' => (string) RateLimiter::availableIn($rateKey)]);
        }
        RateLimiter::hit($rateKey, 60);

        $request->attributes->set('logwise_key', $label);

        return $next($request);
    }

    private function token(Request $request): ?string
    {
        $bearer = $request->bearerToken();
        if ($bearer !== null && $bearer !== '') {
            return trim($bearer);
        }

        $header = $request->headers->get('X-Api-Key');

        return $header !== null ? trim($header) : null;
    }

    private function deny(int $status, string $message, array $headers = []): Response
    {
        return response()->json(['error' => $message], $status, $headers);
    }
}
