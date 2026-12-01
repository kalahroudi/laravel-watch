<?php

namespace Kalahroudi\Watch\Tests;

use Illuminate\Support\Facades\File;
use Kalahroudi\Watch\Listeners\RecordAi;
use Kalahroudi\Watch\Listeners\RecordOutgoingRequest;
use Kalahroudi\Watch\Listeners\RecordQuery;
use Kalahroudi\Watch\Watch;
use Kalahroudi\Watch\WatchServiceProvider;
use Laravel\Ai\AiServiceProvider;
use Livewire\LivewireServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            LivewireServiceProvider::class,
            AiServiceProvider::class,
            WatchServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);

        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('mail.default', 'array');
        $app['config']->set('broadcasting.default', 'null');
        $app['config']->set('logging.default', 'null');

        $app['config']->set('watch.enabled', true);
        $app['config']->set('watch.ingest.driver', 'direct');
        $app['config']->set('watch.server', 'test-server');
        $app['config']->set('watch.log_level', 'critical');
        $app['config']->set('watch.storage.connection', null);
        $app['config']->set('watch.alerts.notifiable', null);
        $app['config']->set('watch.alerts.routes', ['slack' => null]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__).'/database/migrations');
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The migrations above ran queries through the real listeners; start every test with a clean recorder.
        rebuildWatch();

        RecordQuery::$count = 0;
        $this->resetStatic(RecordOutgoingRequest::class, 'started');
        $this->resetStatic(RecordAi::class, 'started');
        $this->resetStatic(Watch::class, 'authCallback', null);

        File::deleteDirectory(storage_path('watch'));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('watch'));

        $this->resetStatic(Watch::class, 'authCallback', null);

        parent::tearDown();
    }

    private function resetStatic(string $class, string $property, mixed $value = []): void
    {
        (function () use ($property, $value): void {
            static::${$property} = $value;
        })->bindTo(null, $class)();
    }
}
