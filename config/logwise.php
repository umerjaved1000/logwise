<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Master switch
    |--------------------------------------------------------------------------
    |
    | The MCP endpoint is off until you turn it on AND at least one key exists
    | (run `php artisan logwise:key`). While off, the route answers 404.
    |
    */

    'enabled' => env('LOGWISE_ENABLED', false),

    /*
    | URL path of the MCP endpoint (Streamable HTTP, POST only).
    */

    'path' => env('LOGWISE_PATH', 'mcp/logwise'),

    /*
    | Optional route domain, e.g. "ops.example.com". Null = any domain.
    */

    'domain' => env('LOGWISE_DOMAIN'),

    /*
    | Extra middleware for the route. Do not add "web" (sessions/CSRF).
    */

    'middleware' => [],

    /*
    |--------------------------------------------------------------------------
    | Access keys
    |--------------------------------------------------------------------------
    |
    | Comma-separated list of "label:sha256hex" entries. Only hashes are stored;
    | the plain key is shown once by `php artisan logwise:key`. Clients send
    | the key as "Authorization: Bearer <key>" or "X-Api-Key: <key>".
    |
    */

    'keys' => env('LOGWISE_KEYS', ''),

    /*
    | Optional IP / CIDR allow-list (comma-separated in env). Empty = any IP.
    | claude.ai connectors call from Anthropic's egress range 160.79.104.0/21.
    | Behind a load balancer, configure Laravel's TrustProxies first.
    */

    'allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('LOGWISE_ALLOWED_IPS', ''))))),

    /*
    | Browser Origin values allowed to call the endpoint (DNS-rebinding guard).
    | Requests without an Origin header (CLI and server-side clients) pass.
    */

    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('LOGWISE_ALLOWED_ORIGINS', 'https://claude.ai'))))),

    /*
    | Requests per minute per key, and failed auth attempts per minute per IP.
    */

    'rate_limit' => [
        'per_minute' => (int) env('LOGWISE_RATE_LIMIT', 60),
        'failed_auth_per_minute' => 10,
    ],

    /*
    | Write one line per tool call (tool, key label, IP) to this log channel.
    | Null = no audit. Use a channel that is NOT inside the scanned log paths,
    | or the audit lines will show up in tool results.
    */

    'audit_channel' => env('LOGWISE_AUDIT_CHANNEL'),

    /*
    |--------------------------------------------------------------------------
    | Log sources
    |--------------------------------------------------------------------------
    */

    'log_paths' => [
        storage_path('logs'),
    ],

    'file_patterns' => ['*.log'],

    /*
    |--------------------------------------------------------------------------
    | Limits
    |--------------------------------------------------------------------------
    */

    'limits' => [
        // Max entries / groups a single tool call returns.
        'max_results' => 200,
        // Max size of one tool result (bytes of JSON). Lists are trimmed to fit.
        'max_response_bytes' => 120_000,
        // How far back any query may look.
        'max_lookback_minutes' => 60 * 24 * 7,
        // Bytes read from the end of each log file, and in total per call.
        'max_file_scan_bytes' => 20 * 1024 * 1024,
        'max_total_scan_bytes' => 60 * 1024 * 1024,
        // Max log files read per call (newest first).
        'max_files' => 14,
        // Stop scanning after this many seconds and return what was found.
        'max_seconds' => 10,
        // Characters kept from a message, and stack-trace lines kept.
        'max_message_chars' => 2000,
        'max_trace_lines' => 25,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redaction
    |--------------------------------------------------------------------------
    |
    | Applied to every string before it leaves the app (tool results and
    | webhook alerts). Redaction is a safety net, not a guarantee: review what
    | your app logs.
    |
    */

    'redaction' => [
        'enabled' => true,
        'replacement' => '[REDACTED]',

        // Values next to these keys are hidden ("password=..", "token": "..").
        'sensitive_keys' => [
            'password', 'passwd', 'pwd', 'pass', 'secret', 'token', 'api_key', 'apikey',
            'api-key', 'access_token', 'refresh_token', 'id_token', 'auth', 'authorization',
            'cookie', 'set-cookie', 'session', 'client_secret', 'private_key', 'otp',
            'pin', 'cvv', 'cvc', 'card_number', 'credit_card', 'iban', 'ssn',
        ],

        'emails' => true,
        'phone_numbers' => true,
        'card_numbers' => true,
        'ip_addresses' => false,

        // Show file paths relative to the project root instead of absolute.
        'relative_paths' => true,

        // Hide exact values of secrets found in config (app.key, DB/mail/redis
        // passwords, services.*.secret ...) wherever they appear.
        'config_secrets' => true,

        // Extra regex => replacement pairs, applied last.
        'patterns' => [
            // '/\b[12]\d{9}\b/' => '[NATIONAL-ID]',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Alerts ("auto updates")
    |--------------------------------------------------------------------------
    |
    | `php artisan logwise:digest` posts an error digest to a webhook. When
    | enabled here it is scheduled automatically (needs `schedule:run` cron).
    | Webhook payloads leave your server: they are redacted, but only point
    | this at a destination you are allowed to send log data to.
    |
    */

    'alerts' => [
        'enabled' => env('LOGWISE_ALERTS_ENABLED', false),
        'webhook_url' => env('LOGWISE_WEBHOOK_URL'),
        // "slack" ({"text": ...}) or "json" (structured body).
        'format' => env('LOGWISE_WEBHOOK_FORMAT', 'slack'),
        'cron' => env('LOGWISE_ALERTS_CRON', '*/15 * * * *'),
        'window_minutes' => (int) env('LOGWISE_ALERTS_WINDOW', 15),
        // Alert when the window has at least this many error-or-worse entries,
        // or any critical/alert/emergency entry.
        'min_errors' => (int) env('LOGWISE_ALERTS_MIN_ERRORS', 10),
        // Don't repeat an alert with the same top errors within this time.
        'cooldown_minutes' => 60,
        'top_groups' => 5,
    ],

    /*
    | Name shown to MCP clients.
    */

    'server_name' => env('LOGWISE_SERVER_NAME', 'logwise'),

];
