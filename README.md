# Logwise

**Ask your Laravel logs anything.**

Logwise turns any Laravel app into a small, read-only [MCP](https://modelcontextprotocol.io) server. Install the package, create a key, and your developers can ask Claude (or any MCP client) questions like:

- "What errors spiked in the last hour?"
- "Show me the stack trace of the latest QueryException."
- "Which queue jobs failed today, and why?"
- "When did the 500s start yesterday?"
- "Is the app healthy right now?"

Logwise reads your log files, failed jobs and basic app health over a key-protected HTTPS endpoint. It never writes anything, and it scrubs passwords, tokens, keys, emails, phone numbers and card numbers before a single byte leaves your server.

---

## Contents

- [Tools](#tools)
- [Requirements](#requirements)
- [Installation](#installation)
- [Connect it to Claude](#connect-it-to-claude)
- [Alerts (auto updates)](#alerts-auto-updates)
- [Security](#security)
- [Configuration](#configuration)
- [Commands](#commands)
- [Limitations](#limitations)
- [Testing](#testing)
- [License](#license)

## Tools

All tools are read-only (`readOnlyHint: true`, `destructiveHint: false`).

| Tool | What it answers |
| --- | --- |
| `summarize_errors` | What is failing? Groups errors by exception class and normalised message, with counts, first and last seen, and where they were thrown. |
| `tail_logs` | What happened just now? The newest entries, filtered by level, time window or file. |
| `search_logs` | Where is this error / request ID / job name? Plain-text search over messages, context and stack traces in a time window. |
| `log_stats` | When did it start? Entry counts per level in time buckets, to spot spikes. |
| `list_log_files` | Which log files exist, how big they are and when they last changed. |
| `failed_jobs` | Which queue jobs failed and why (job class, queue, time, exception). Payload data is never returned. |
| `app_health` | Environment, debug and maintenance mode, Laravel/PHP versions, database reachability, cache/queue drivers, pending and failed jobs, log size and free disk. No credentials. |

Logwise understands Laravel's default log format (single and daily channels, multi-line stack traces) and Monolog's JSON formatter.

## Requirements

- PHP 8.2+
- Laravel 10, 11, 12 or 13
- HTTPS in production (the key travels in a request header)

## Installation

```bash
composer require umerjaved1000/logwise
```

Until the package is on Packagist, install it from GitHub:

```bash
composer config repositories.logwise vcs https://github.com/umerjaved1000/logwise
composer require umerjaved1000/logwise:dev-main
```

Create a key. Only its SHA-256 hash is saved (to `LOGWISE_KEYS` in `.env`); the key itself is printed once:

```bash
php artisan logwise:key --label=alice
```

Turn the endpoint on:

```dotenv
LOGWISE_ENABLED=true
```

If you cache config in production, run `php artisan config:cache` after changing `.env`.

Check the setup and run a tool locally, exactly as Claude would see it:

```bash
php artisan logwise:check
php artisan logwise:check search_logs --args='{"query":"QueryException","since_minutes":120}'
```

Your endpoint is now `https://your-app.com/mcp/logwise` (change it with `LOGWISE_PATH`). It speaks MCP over Streamable HTTP (stateless, JSON responses) and supports protocol versions 2025-11-25, 2025-06-18, 2025-03-26 and 2024-11-05.

Optionally publish the config file:

```bash
php artisan vendor:publish --tag=logwise-config
```

## Connect it to Claude

Logwise authenticates with a static key sent as `Authorization: Bearer <key>` (or `X-Api-Key: <key>`). Give each developer or tool its own key (`--label`), so you can revoke one without affecting the others.

### Claude Code

```bash
claude mcp add --transport http logwise https://your-app.com/mcp/logwise \
  --header "Authorization: Bearer lw_your_key_here"
```

Run `/mcp` inside Claude Code to check that it connected.

To share the setup with your team without committing a key, add a `.mcp.json` to the project and let each developer set `LOGWISE_KEY` in their own environment:

```json
{
  "mcpServers": {
    "logwise": {
      "type": "http",
      "url": "https://your-app.com/mcp/logwise",
      "headers": {
        "Authorization": "Bearer ${LOGWISE_KEY}"
      }
    }
  }
}
```

### Claude on the web, desktop and mobile (custom connector)

1. Open **Customize > Connectors** and choose **Add custom connector** (on Team and Enterprise plans, an Owner adds it under **Organization settings > Connectors**).
2. Enter the server URL, for example `https://your-app.com/mcp/logwise`.
3. For **Authentication**, choose **No sign-in**.
4. Under **Request headers**, add `authorization` with the value `Bearer lw_your_key_here`. Include the word `Bearer` and the space: Claude sends the value exactly as entered.

Good to know:

- **Request headers are in beta** and, per Anthropic's docs, available to a limited set of organizations. If your dialog has no **Request headers** section, use Claude Code or the desktop bridge below. Logwise does not offer OAuth sign-in yet.
- A header key on a connector is shared by everyone in the organization who uses that connector. Create a dedicated key for it (`php artisan logwise:key --label=claude-org`).
- claude.ai connectors call your server from Anthropic's network (`160.79.104.0/21`), not from the user's computer. Add that range to `LOGWISE_ALLOWED_IPS` if you use an allow-list.

### Claude Desktop through a local bridge

If your organization can't use request headers, Claude Desktop can reach Logwise through [`mcp-remote`](https://github.com/geelen/mcp-remote), which runs on the developer's machine. Add this to `claude_desktop_config.json`:

```json
{
  "mcpServers": {
    "logwise": {
      "command": "npx",
      "args": ["mcp-remote", "https://your-app.com/mcp/logwise", "--header", "Authorization:${LOGWISE_AUTH}"],
      "env": {
        "LOGWISE_AUTH": "Bearer lw_your_key_here"
      }
    }
  }
}
```

(The header is written without spaces in `args` because some Windows clients don't escape them; the space lives in `env`.)

### Other MCP clients

Any client that supports Streamable HTTP and custom headers works the same way: point it at the URL and send the key in the `Authorization` or `X-Api-Key` header.

## Alerts (auto updates)

Logwise can post an error digest to a webhook (Slack incoming webhooks work out of the box) when errors spike:

```dotenv
LOGWISE_ALERTS_ENABLED=true
LOGWISE_WEBHOOK_URL=https://hooks.slack.com/services/...
LOGWISE_ALERTS_CRON="*/15 * * * *"
LOGWISE_ALERTS_WINDOW=15
LOGWISE_ALERTS_MIN_ERRORS=10
```

When enabled, `logwise:digest` is scheduled automatically, so your server must run Laravel's scheduler (`* * * * * php artisan schedule:run`). An alert is sent when the window has at least `LOGWISE_ALERTS_MIN_ERRORS` error-or-worse entries, or any critical/alert/emergency entry. The same set of errors isn't repeated within the cooldown (60 minutes by default).

```bash
php artisan logwise:digest --dry-run          # print the payload
php artisan logwise:digest --always           # send now, ignoring threshold and cooldown
```

Set `LOGWISE_WEBHOOK_FORMAT=json` to receive structured JSON instead of a Slack message. Alert payloads are redacted like tool results, but they leave your server: only send them where you're allowed to send log data.

## Security

Logwise is designed to be safe to switch on in production, but it does expose log contents to whoever holds a key and to the AI provider they use. Read this section before you enable it.

**What Logwise does**

- **Off by default.** The route answers `404` until `LOGWISE_ENABLED=true` and at least one key exists.
- **Read-only.** No tool writes, deletes, retries jobs or changes settings.
- **Hashed keys.** Only SHA-256 hashes are stored; keys are compared in constant time. Revoke one with `php artisan logwise:key --revoke=alice`.
- **Brute-force and rate limits.** 10 failed attempts per IP per minute, then `429`; 60 requests per minute per key and IP by default.
- **IP allow-list** (`LOGWISE_ALLOWED_IPS`, CIDR supported) and an **Origin check** against DNS-rebinding attacks.
- **Confined file access.** Only files matching `file_patterns` inside `log_paths` can be read; symlinks pointing elsewhere and path tricks are rejected. `.env` and config files are never read.
- **Redaction** of every string before it leaves the app: values of sensitive keys (`password`, `token`, `secret`, `api_key`, `authorization`, `cookie`, ...), Bearer/Basic credentials, JWTs, common API key formats (AWS, Stripe, GitHub, Slack, Google), credentials in URLs, password hashes, private keys, emails, phone numbers, card numbers (Luhn-checked), and the exact values of secrets found in your config (app key, database and mail passwords, `services.*.secret`, ...). Paths are shown relative to the project root.
- **Limits** on look-back (7 days), bytes scanned, files read, time spent and response size.
- **Optional audit log** of every tool call (tool, key label, IP) to a channel of your choice (`LOGWISE_AUDIT_CHANNEL`).

**What you should do**

- Serve it over HTTPS only, and prefer an allow-list (office/VPN IPs plus Anthropic's range if you use claude.ai connectors).
- Treat redaction as a safety net, not a guarantee. Review what your app logs, and add your own patterns (for example national ID formats) in `redaction.patterns`.
- Check that sending log data to your AI provider is allowed under your organization's data policies.

Found a security issue? Please open a private security advisory on GitHub rather than a public issue.

## Configuration

Publish `config/logwise.php` to change any of these. The most useful environment variables:

| Variable | Default | Purpose |
| --- | --- | --- |
| `LOGWISE_ENABLED` | `false` | Master switch |
| `LOGWISE_KEYS` | empty | `label:sha256` entries, written by `logwise:key` |
| `LOGWISE_PATH` | `mcp/logwise` | Endpoint path |
| `LOGWISE_DOMAIN` | any | Restrict the route to one domain |
| `LOGWISE_ALLOWED_IPS` | any | Comma-separated IPs/CIDRs |
| `LOGWISE_ALLOWED_ORIGINS` | `https://claude.ai` | Browser origins allowed to call the endpoint |
| `LOGWISE_RATE_LIMIT` | `60` | Requests per minute per key and IP |
| `LOGWISE_AUDIT_CHANNEL` | off | Log channel for the audit trail |

In the config file you can also set `log_paths`, `file_patterns`, all `limits`, and the `redaction` rules (`sensitive_keys`, `emails`, `phone_numbers`, `card_numbers`, `ip_addresses`, `config_secrets`, `relative_paths`, custom `patterns`).

If you put the audit log in the same folder Logwise reads, its own lines will show up in results. Point it at a channel outside `log_paths`.

## Commands

| Command | Purpose |
| --- | --- |
| `logwise:key [--label=] [--replace] [--show]` | Create a key (printed once; hash saved to `.env`) |
| `logwise:key --list` / `--revoke=label` | List or revoke keys |
| `logwise:check [tool] [--args=json]` | Show the setup and run a tool locally |
| `logwise:digest [--minutes=] [--always] [--dry-run]` | Send (or preview) an error digest to the webhook |

## Limitations

- Reads Laravel's file logs (`single`, `daily` and any channel writing files under `log_paths`). Logs shipped only to external services (CloudWatch, Papertrail, Sentry, ...) aren't visible.
- Very large files are read from the end, up to `max_file_scan_bytes` per file; results say when a scan was partial.
- Static keys only for now; OAuth sign-in for claude.ai connectors is not implemented.
- The server is stateless and returns plain JSON responses (no server-sent events).

## Testing

```bash
composer install
composer test
```

The suite uses Orchestra Testbench and covers the endpoint, auth, every tool, redaction, the log reader and the commands.

## License

MIT. See [LICENSE](LICENSE).
