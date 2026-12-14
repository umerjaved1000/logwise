<?php

namespace Logwise\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Logwise\Alerts\Digest;
use Logwise\Mcp\Toolkit;

class DigestCommand extends Command
{
    protected $signature = 'logwise:digest
        {--minutes= : Window to summarise (default: logwise.alerts.window_minutes)}
        {--always : Send even if below the alert threshold or in cooldown}
        {--dry-run : Print the payload instead of sending it}';

    protected $description = 'Post an error digest / spike alert for recent logs to the configured webhook';

    public function handle(Toolkit $kit): int
    {
        $config = (array) config('logwise.alerts', []);
        $minutes = (int) ($this->option('minutes') ?: ($config['window_minutes'] ?? 15));
        $digest = new Digest($kit);
        $data = $digest->build($minutes, (int) ($config['top_groups'] ?? 5));

        $format = ($config['format'] ?? 'slack') === 'json' ? 'json' : 'slack';
        $payload = $format === 'slack' ? ['text' => $digest->slackText($data)] : ['event' => 'logwise.digest'] + $data;

        if ($this->option('dry-run')) {
            $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        if (! $this->option('always')) {
            if (! $digest->shouldAlert($data, (int) ($config['min_errors'] ?? 10))) {
                $this->info("No alert: {$data['errors']} errors in the last {$minutes} min is below the threshold.");

                return self::SUCCESS;
            }

            $cacheKey = 'logwise:alert:'.$digest->signature($data);
            if (Cache::has($cacheKey)) {
                $this->info('No alert: the same errors were already reported recently (cooldown).');

                return self::SUCCESS;
            }
        }

        $url = (string) ($config['webhook_url'] ?? '');
        if ($url === '' || ! str_starts_with($url, 'https://')) {
            $this->error('Set LOGWISE_WEBHOOK_URL to an https:// webhook URL.');

            return self::FAILURE;
        }

        $response = Http::timeout(10)->acceptJson()->post($url, $payload);
        if (! $response->successful()) {
            $this->error('Webhook returned HTTP '.$response->status().'.');

            return self::FAILURE;
        }

        Cache::put('logwise:alert:'.$digest->signature($data), true, now()->addMinutes((int) ($config['cooldown_minutes'] ?? 60)));
        $this->info("Sent digest: {$data['errors']} errors in the last {$minutes} min.");

        return self::SUCCESS;
    }
}
