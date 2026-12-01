<?php

namespace Kalahroudi\Watch\Tests\Support;

use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Kalahroudi\Watch\Ingest\Pipeline;
use Kalahroudi\Watch\Recorder\Entry;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StructuredTextResponse;
use Laravel\Ai\Responses\TextResponse;

final class DashboardFixture
{
    public const REQUEST_TRACE = '01DASHREQUESTTRACE00000000';

    public const JOB_TRACE = '01DASHJOBTRACE000000000000';

    public const COMMAND_TRACE = '01DASHCOMMANDTRACE0000000';

    /**
     * Event types and the name of the entry seeded for each of them.
     *
     * @var array<string, string>
     */
    public const NAMES = [
        'request' => 'GET /posts',
        'query' => 'select * from posts',
        'job' => 'App\\Jobs\\SendInvoice',
        'cache' => 'posts-cache-key',
        'mail' => 'Welcome mail',
        'notification' => 'InvoicePaid notification',
        'outgoing_request' => 'GET https://api.example.com/rates',
        'command' => 'app:sync',
        'scheduled_task' => 'report:daily',
        'log' => 'Something happened',
        'exception' => 'App\\Exceptions\\PostBoom',
        'ai' => 'App\\Ai\\SupportAgent',
    ];

    /**
     * One request trace (2000ms) with a child of every kind, one failed job
     * trace and one command trace with a scheduled task. Pushed through the
     * real ingest pipeline so issues are detected like in production.
     *
     * @return list<Entry>
     */
    public static function entries(): array
    {
        $server = 'test-server';

        return [
            new Entry(type: 'request', name: self::NAMES['request'], status: '500', durationMs: 2000.0, payload: ['url' => 'http://localhost/posts', 'peak_memory' => 20971520], traceId: self::REQUEST_TRACE, offsetMs: 0.0, userId: '7', server: $server),
            new Entry(type: 'query', name: self::NAMES['query'], durationMs: 200.0, traceId: self::REQUEST_TRACE, offsetMs: 500.0, server: $server),
            new Entry(type: 'cache', name: self::NAMES['cache'], status: 'hit', traceId: self::REQUEST_TRACE, offsetMs: 1000.0, server: $server),
            new Entry(type: 'exception', name: self::NAMES['exception'], status: 'unhandled', payload: [
                'message' => 'Boom while rendering posts',
                'code' => 0,
                'file' => '/app/Posts.php',
                'line' => 12,
                'trace' => [
                    ['class' => 'App\\Posts', 'function' => 'show', 'file' => '/app/Posts.php', 'line' => 12, 'is_app' => true],
                    ['class' => 'Illuminate\\Routing\\Router', 'function' => 'dispatch', 'file' => '/x/vendor/laravel/Router.php', 'line' => 3, 'is_app' => false],
                ],
            ], traceId: self::REQUEST_TRACE, offsetMs: 1500.0, userId: '7', server: $server),
            new Entry(type: 'ai', name: self::NAMES['ai'], status: 'ok', durationMs: 300.0, payload: ['model' => 'gpt-test', 'input_tokens' => 1000, 'output_tokens' => 500, 'cost_usd' => 0.5], traceId: self::REQUEST_TRACE, offsetMs: 1600.0, server: $server),
            new Entry(type: 'log', name: self::NAMES['log'], status: 'error', traceId: self::REQUEST_TRACE, offsetMs: 1800.0, server: $server),
            new Entry(type: 'outgoing_request', name: self::NAMES['outgoing_request'], status: '200', durationMs: 50.0, traceId: self::REQUEST_TRACE, offsetMs: 1850.0, server: $server),
            new Entry(type: 'mail', name: self::NAMES['mail'], status: 'sent', traceId: self::REQUEST_TRACE, offsetMs: 1900.0, server: $server),
            new Entry(type: 'notification', name: self::NAMES['notification'], status: 'sent', traceId: self::REQUEST_TRACE, offsetMs: 1950.0, server: $server),

            new Entry(type: 'job', name: self::NAMES['job'], status: 'failed', durationMs: 40.0, payload: ['queue' => 'emails', 'message' => 'SMTP down'], traceId: self::JOB_TRACE, offsetMs: 0.0, server: $server),

            new Entry(type: 'command', name: self::NAMES['command'], status: '0', durationMs: 300.0, traceId: self::COMMAND_TRACE, offsetMs: 0.0, server: $server),
            new Entry(type: 'scheduled_task', name: self::NAMES['scheduled_task'], status: 'ok', durationMs: 120.0, traceId: self::COMMAND_TRACE, offsetMs: 10.0, server: $server),
        ];
    }

    public static function seed(): void
    {
        app(Pipeline::class)->process(self::entries());
    }

    /**
     * Lets everybody through the Authorize middleware whatever the environment.
     */
    public static function allowEveryone(): void
    {
        Gate::define('viewWatch', fn ($user = null) => true);
    }

    /**
     * Re-register the dashboard routes after config('watch.middleware' / 'watch.path')
     * was changed in a test (routes are normally registered once at boot).
     */
    public static function reloadRoutes(): void
    {
        $routes = new RouteCollection;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with((string) $route->getName(), 'watch.')) {
                $routes->add($route);
            }
        }

        app('router')->setRoutes($routes);

        require dirname(__DIR__, 2).'/routes/web.php';

        app('router')->getRoutes()->refreshNameLookups();
        app('router')->getRoutes()->refreshActionLookups();
    }

    /**
     * Pull the snapshot of the first Livewire component out of a rendered page.
     */
    public static function snapshot(string $html): string
    {
        preg_match('/wire:snapshot="([^"]*)"/', $html, $matches);

        return html_entity_decode($matches[1] ?? '', ENT_QUOTES);
    }

    public static function triageResponse(array $structured = ['root_cause' => 'Missing eager load on comments', 'fix' => 'Post::with("comments")', 'confidence' => 0.82]): StructuredTextResponse
    {
        return new StructuredTextResponse($structured, json_encode($structured), new TextUsage(300, 120), new Meta('openai', 'gpt-test'));
    }

    public static function answer(string $text, int $in = 40, int $out = 12): TextResponse
    {
        return new TextResponse($text, new TextUsage($in, $out), new Meta('openai', 'gpt-test'));
    }
}
