<?php

namespace Logwise\Console;

use Illuminate\Console\Command;
use Logwise\Mcp\Server;
use Logwise\Support\KeyRing;

class CheckCommand extends Command
{
    protected $signature = 'logwise:check {tool=summarize_errors : Tool to run locally} {--args= : JSON arguments for the tool}';

    protected $description = 'Check the Logwise setup and run one tool locally, exactly as Claude would see it';

    public function handle(Server $server): int
    {
        $enabled = (bool) config('logwise.enabled');
        $keys = count((new KeyRing((string) config('logwise.keys', '')))->all());

        $this->line('Endpoint:  '.url(trim((string) config('logwise.path'), '/')).($enabled ? '' : '  <fg=yellow>(disabled: set LOGWISE_ENABLED=true)</>'));
        $this->line('Keys:      '.$keys.($keys === 0 ? '  <fg=yellow>(run php artisan logwise:key)</>' : ''));
        $this->line('Redaction: '.(config('logwise.redaction.enabled') ? 'on' : '<fg=red>off</>'));
        $this->line('Alerts:    '.(config('logwise.alerts.enabled') && config('logwise.alerts.webhook_url') ? 'on ('.config('logwise.alerts.cron').')' : 'off'));
        $this->newLine();

        $args = json_decode((string) ($this->option('args') ?: '{}'), true);
        $response = $server->handle([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $this->argument('tool'), 'arguments' => is_array($args) ? $args : []],
        ]);

        if (isset($response['error'])) {
            $this->error($response['error']['message']);
            $this->line('Tools: '.implode(', ', array_keys($server->tools())));

            return self::FAILURE;
        }

        $this->line($response['result']['content'][0]['text']);

        return ($response['result']['isError'] ?? false) ? self::FAILURE : self::SUCCESS;
    }
}
