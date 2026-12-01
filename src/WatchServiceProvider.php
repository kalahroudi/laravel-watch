<?php

namespace Kalahroudi\Watch;

use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Foundation\Http\Kernel as FoundationHttpKernel;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use Throwable;
use Kalahroudi\Watch\Console\AgentCommand;
use Kalahroudi\Watch\Console\DigestCommand;
use Kalahroudi\Watch\Console\InstallCommand;
use Kalahroudi\Watch\Console\PruneCommand;
use Kalahroudi\Watch\Console\TriageCommand;
use Kalahroudi\Watch\Http\Controllers\AssetController;
use Kalahroudi\Watch\Http\Middleware\SuppressSelfMonitoring;
use Kalahroudi\Watch\Ingest\DirectIngester;
use Kalahroudi\Watch\Ingest\Ingester;
use Kalahroudi\Watch\Ingest\Pipeline;
use Kalahroudi\Watch\Ingest\SpoolIngester;
use Kalahroudi\Watch\Issues\Events\IssueOpened;
use Kalahroudi\Watch\Issues\Events\IssueRegressed;
use Kalahroudi\Watch\Issues\SendIssueAlert;
use Kalahroudi\Watch\Livewire\Ai;
use Kalahroudi\Watch\Livewire\AskWatch;
use Kalahroudi\Watch\Livewire\Dashboard;
use Kalahroudi\Watch\Livewire\Events;
use Kalahroudi\Watch\Livewire\IssueShow;
use Kalahroudi\Watch\Livewire\Issues;
use Kalahroudi\Watch\Livewire\TraceShow;
use Kalahroudi\Watch\Listeners\RecordAi;
use Kalahroudi\Watch\Listeners\RecordCache;
use Kalahroudi\Watch\Listeners\RecordCommand;
use Kalahroudi\Watch\Listeners\RecordException;
use Kalahroudi\Watch\Listeners\RecordJob;
use Kalahroudi\Watch\Listeners\RecordLog;
use Kalahroudi\Watch\Listeners\RecordMail;
use Kalahroudi\Watch\Listeners\RecordNotification;
use Kalahroudi\Watch\Listeners\RecordOutgoingRequest;
use Kalahroudi\Watch\Listeners\RecordQuery;
use Kalahroudi\Watch\Listeners\RecordRequest;
use Kalahroudi\Watch\Listeners\RecordScheduledTask;
use Kalahroudi\Watch\Recorder\Recorder;
use Kalahroudi\Watch\Recorder\Redactor;
use Kalahroudi\Watch\Recorder\Sampler;

final class WatchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/watch.php', 'watch');

        $this->app->singleton(Sampler::class, fn () => new Sampler((array) config('watch.sampling', [])));

        $this->app->singleton(Redactor::class, fn () => new Redactor((array) config('watch.redact_keys', [])));

        $this->app->singleton(Pipeline::class);

        $this->app->singleton(DirectIngester::class);

        $this->app->singleton(SpoolIngester::class);

        $this->app->singleton(Ingester::class, function ($app) {
            return match ((string) config('watch.ingest.driver', 'direct')) {
                'spool' => $app->make(SpoolIngester::class),
                default => $app->make(DirectIngester::class),
            };
        });

        $this->app->singleton(Recorder::class, function ($app) {
            return new Recorder(
                sampler: $app->make(Sampler::class),
                redactor: $app->make(Redactor::class),
                ingester: $app->make(Ingester::class),
                maxEntries: (int) config('watch.max_entries_per_trace', 500),
            );
        });

        $this->app->singleton(Watch::class);
        $this->app->alias(Watch::class, 'watch');

        if ($this->app->runningInConsole()) {
            $this->commands([
                InstallCommand::class,
                AgentCommand::class,
                PruneCommand::class,
                DigestCommand::class,
                TriageCommand::class,
            ]);
        }
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/watch.php' => config_path('watch.php'),
        ], ['watch-config', 'watch']);

        $this->publishes([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], ['watch-migrations', 'watch']);

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $this->loadViewsFrom(__DIR__.'/../resources/views', 'watch');

        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');

        $this->registerBladeComponents();

        $this->registerLivewireComponents();

        $this->registerListeners();
        $this->registerExceptionHandler();
        $this->registerLifecycle();
        $this->registerGate();
        $this->registerBroadcastChannel();
        $this->registerSchedule();
    }

    private function registerBladeComponents(): void
    {
        Recorder::quiet(function (): void {
            Blade::anonymousComponentNamespace('watch::components', 'watch');
        });
    }

    private function registerLivewireComponents(): void
    {
        Recorder::quiet(function (): void {
            Livewire::component('watch.dashboard', Dashboard::class);
            Livewire::component('watch.issues', Issues::class);
            Livewire::component('watch.issue-show', IssueShow::class);
            Livewire::component('watch.events', Events::class);
            Livewire::component('watch.trace-show', TraceShow::class);
            Livewire::component('watch.ai', Ai::class);
            Livewire::component('watch.ask-watch', AskWatch::class);
        });
    }

    private function registerListeners(): void
    {
        $map = [
            \Illuminate\Foundation\Http\Events\RequestHandled::class => RecordRequest::class,
            \Illuminate\Database\Events\QueryExecuted::class => RecordQuery::class,
            \Illuminate\Queue\Events\JobQueued::class => RecordJob::class,
            \Illuminate\Queue\Events\JobProcessing::class => RecordJob::class,
            \Illuminate\Queue\Events\JobProcessed::class => RecordJob::class,
            \Illuminate\Queue\Events\JobFailed::class => RecordJob::class,
            \Illuminate\Queue\Events\JobReleasedAfterException::class => RecordJob::class,
            \Illuminate\Cache\Events\CacheHit::class => RecordCache::class,
            \Illuminate\Cache\Events\CacheMissed::class => RecordCache::class,
            \Illuminate\Cache\Events\KeyWritten::class => RecordCache::class,
            \Illuminate\Cache\Events\KeyForgotten::class => RecordCache::class,
            \Illuminate\Mail\Events\MessageSent::class => RecordMail::class,
            \Illuminate\Notifications\Events\NotificationSent::class => RecordNotification::class,
            \Illuminate\Notifications\Events\NotificationFailed::class => RecordNotification::class,
            \Illuminate\Http\Client\Events\RequestSending::class => RecordOutgoingRequest::class,
            \Illuminate\Http\Client\Events\ResponseReceived::class => RecordOutgoingRequest::class,
            \Illuminate\Http\Client\Events\ConnectionFailed::class => RecordOutgoingRequest::class,
            \Illuminate\Console\Events\CommandStarting::class => RecordCommand::class,
            \Illuminate\Console\Events\CommandFinished::class => RecordCommand::class,
            \Illuminate\Console\Events\ScheduledTaskStarting::class => RecordScheduledTask::class,
            \Illuminate\Console\Events\ScheduledTaskFinished::class => RecordScheduledTask::class,
            \Illuminate\Console\Events\ScheduledTaskFailed::class => RecordScheduledTask::class,
            \Illuminate\Console\Events\ScheduledTaskSkipped::class => RecordScheduledTask::class,
            \Illuminate\Log\Events\MessageLogged::class => RecordLog::class,
            \Laravel\Ai\Events\AgentPrompted::class => RecordAi::class,
            \Laravel\Ai\Events\PromptingAgent::class => RecordAi::class,
            \Laravel\Ai\Events\AgentFailed::class => RecordAi::class,
            \Laravel\Ai\Events\ToolInvoked::class => RecordAi::class,
            \Laravel\Ai\Events\EmbeddingsGenerated::class => RecordAi::class,
        ];

        $events = $this->app->make('events');

        foreach ($map as $eventClass => $listener) {
            if (! class_exists($eventClass)) {
                continue;
            }

            $events->listen($eventClass, $listener);
        }

        $events->listen(IssueOpened::class, SendIssueAlert::class);
        $events->listen(IssueRegressed::class, SendIssueAlert::class);
    }

    private function registerExceptionHandler(): void
    {
        if (! interface_exists(ExceptionHandler::class)) {
            return;
        }

        $this->app->booted(function ($app): void {
            Recorder::quiet(function () use ($app): void {
                $app->make(ExceptionHandler::class)->reportable(
                    fn (Throwable $e) => $app->make(RecordException::class)->handle($e)
                );
            });
        });
    }

    private function registerLifecycle(): void
    {
        $this->app->booted(function ($app): void {
            Recorder::quiet(function () use ($app): void {
                if (! $app->runningInConsole()) {
                    $app->make(Recorder::class)->start('request');
                }
            });
        });

        $this->registerSuppressMiddleware();

        $this->app->terminating(function (): void {
            Recorder::quiet(fn () => app(Recorder::class)->terminate());
        });
    }

    /**
     * The self-monitoring suppression must run as the very first global
     * middleware — before sessions, auth or anything else that fires
     * recordable events.
     */
    private function registerSuppressMiddleware(): void
    {
        Recorder::quiet(function (): void {
            $kernel = $this->app->make(HttpKernelContract::class);

            if (! $kernel instanceof FoundationHttpKernel) {
                return;
            }

            $kernel->prependMiddleware(SuppressSelfMonitoring::class);
        });
    }

    private function registerGate(): void
    {
        Recorder::quiet(function (): void {
            Gate::define('viewWatch', fn ($user = null) => app()->environment('local'));
        });
    }

    private function registerBroadcastChannel(): void
    {
        if (! $this->app->bound(BroadcastManager::class)) {
            return;
        }

        Recorder::quiet(function (): void {
            Broadcast::channel('watch.dashboard', fn ($user) => Gate::check('viewWatch', [$user]));
        });
    }

    private function registerSchedule(): void
    {
        if (! config('watch.schedule', true)) {
            return;
        }

        if (! class_exists(Schedule::class)) {
            return;
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('watch:prune')->daily();
        });
    }
}
