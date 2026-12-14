<?php

namespace Logwise;

use DateTimeZone;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Logwise\Console\CheckCommand;
use Logwise\Console\DigestCommand;
use Logwise\Console\KeyCommand;
use Logwise\Http\GuardEndpoint;
use Logwise\Http\McpController;
use Logwise\Logs\LogRepository;
use Logwise\Mcp\Server;
use Logwise\Mcp\Toolkit;
use Logwise\Mcp\Tools;
use Logwise\Support\Redactor;

class LogwiseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/logwise.php', 'logwise');

        $this->app->bind(Redactor::class, fn ($app) => new Redactor(
            (array) $app['config']->get('logwise.redaction', []),
            (array) $app['config']->all(),
            $app->basePath(),
        ));

        $this->app->bind(LogRepository::class, fn ($app) => new LogRepository(
            (array) $app['config']->get('logwise.log_paths', []),
            (array) $app['config']->get('logwise.file_patterns', ['*.log']),
            (array) $app['config']->get('logwise.limits', []),
            (string) ($app['config']->get('app.timezone') ?: 'UTC'),
        ));

        $this->app->bind(Toolkit::class, fn ($app) => new Toolkit(
            $app->make(LogRepository::class),
            $app->make(Redactor::class),
            (array) $app['config']->get('logwise.limits', []),
            new DateTimeZone((string) ($app['config']->get('app.timezone') ?: 'UTC')),
        ));

        $this->app->bind(Server::class, fn ($app) => new Server(
            [
                new Tools\SummarizeErrors(),
                new Tools\TailLogs(),
                new Tools\SearchLogs(),
                new Tools\LogStats(),
                new Tools\ListLogFiles(),
                new Tools\FailedJobs(),
                new Tools\AppHealth(),
            ],
            $app->make(Toolkit::class),
            (string) $app['config']->get('logwise.server_name', 'logwise'),
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/logwise.php' => config_path('logwise.php')], 'logwise-config');
            $this->commands([KeyCommand::class, DigestCommand::class, CheckCommand::class]);
        }

        $this->registerRoutes();
        $this->registerSchedule();
    }

    private function registerRoutes(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        $config = $this->app['config'];
        $route = Route::middleware(array_merge((array) $config->get('logwise.middleware', []), [GuardEndpoint::class]));
        if ($domain = $config->get('logwise.domain')) {
            $route->domain($domain);
        }

        $route->group(function () use ($config) {
            $path = '/'.trim((string) $config->get('logwise.path', 'mcp/logwise'), '/');
            Route::post($path, McpController::class)->name('logwise.mcp');
            Route::match(['GET', 'DELETE'], $path, [McpController::class, 'notAllowed']);
        });
    }

    private function registerSchedule(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $alerts = (array) config('logwise.alerts', []);
            if (($alerts['enabled'] ?? false) && ! empty($alerts['webhook_url'])) {
                $schedule->command('logwise:digest')
                    ->cron((string) ($alerts['cron'] ?? '*/15 * * * *'))
                    ->withoutOverlapping()
                    ->runInBackground();
            }
        });
    }
}
