<?php

use Illuminate\Support\Facades\File;
use Kalahroudi\Watch\Storage\Models\Event;

const DAY_MS = 86_400_000;

describe('watch:prune', function () {
    it('deletes events older than the retention window and keeps newer ones', function () {
        config(['watch.retention_days' => 14]);

        seedEvent(['name' => 'old-1', 'occurred_at' => nowMs() - 15 * DAY_MS]);
        seedEvent(['name' => 'old-2', 'occurred_at' => nowMs() - 100 * DAY_MS]);
        seedEvent(['name' => 'edge-keep', 'occurred_at' => nowMs() - 13 * DAY_MS]);
        seedEvent(['name' => 'new', 'occurred_at' => nowMs()]);

        $this->artisan('watch:prune')->expectsOutputToContain('Deleted 2 watch events older than 14 days')->assertSuccessful();

        expect(Event::query()->orderBy('id')->pluck('name')->all())->toBe(['edge-keep', 'new']);
    });

    it('honours --days', function () {
        seedEvent(['name' => 'three-days', 'occurred_at' => nowMs() - 3 * DAY_MS]);
        seedEvent(['name' => 'half-day', 'occurred_at' => nowMs() - DAY_MS / 2]);

        $this->artisan('watch:prune', ['--days' => 1])->assertSuccessful();

        expect(Event::query()->pluck('name')->all())->toBe(['half-day']);
    });

    it('prunes in chunks, deleting more than one batch', function () {
        seedEvents(2500, ['occurred_at' => nowMs() - 30 * DAY_MS]);
        seedEvent(['name' => 'recent']);

        $this->artisan('watch:prune')->expectsOutputToContain('Deleted 2500')->assertSuccessful();

        expect(Event::query()->pluck('name')->all())->toBe(['recent']);
    });

    it('does not touch issues, comments or insights', function () {
        makeIssue(['first_seen_at' => nowMs() - 90 * DAY_MS, 'last_seen_at' => nowMs() - 90 * DAY_MS]);

        $this->artisan('watch:prune')->assertSuccessful();

        expect(\Kalahroudi\Watch\Storage\Models\Issue::query()->count())->toBe(1);
    });

    it('rejects a negative retention window', function () {
        seedEvent(['occurred_at' => nowMs() - 100 * DAY_MS]);

        $this->artisan('watch:prune', ['--days' => -3])->assertFailed();

        expect(Event::query()->count())->toBe(1);
    });

    it('is a no-op on an empty table', function () {
        $this->artisan('watch:prune')->expectsOutputToContain('Deleted 0')->assertSuccessful();
    });

    it('is scheduled daily by the provider', function () {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn ($event) => str_contains($event->command, 'watch:prune'));

        expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('0 0 * * *');
    });
});

describe('watch:install', function () {
    afterEach(function () {
        File::delete(config_path('watch.php'));

        foreach (glob(database_path('migrations/*watch*')) ?: [] as $file) {
            File::delete($file);
        }
    });

    it('publishes the config and the migrations', function () {
        File::delete(config_path('watch.php'));

        $this->artisan('watch:install')
            ->expectsOutputToContain('Watch installed')
            ->assertSuccessful();

        $migrations = glob(database_path('migrations/*watch*')) ?: [];

        expect(file_exists(config_path('watch.php')))->toBeTrue()
            ->and(file_get_contents(config_path('watch.php')))->toContain("'ingest'")
            ->and(collect($migrations)->map(fn ($path) => basename($path))->implode(','))
            ->toContain('create_watch_events_table', 'create_watch_issues_table', 'create_watch_issue_comments_table', 'create_watch_insights_table');
    });

    it('prints the next steps', function () {
        $this->artisan('watch:install')
            ->expectsOutputToContain('php artisan migrate')
            ->expectsOutputToContain('viewWatch')
            ->expectsOutputToContain('watch:agent')
            ->assertSuccessful();
    });

    it('registers the publish tags', function () {
        $paths = \Illuminate\Support\ServiceProvider::pathsToPublish(\Kalahroudi\Watch\WatchServiceProvider::class, 'watch-config');

        expect(array_values($paths))->toBe([config_path('watch.php')]);
    });
});

describe('registered commands', function () {
    it('registers every watch command', function () {
        $names = array_keys(\Illuminate\Support\Facades\Artisan::all());

        expect($names)->toContain('watch:install', 'watch:agent', 'watch:prune', 'watch:digest', 'watch:triage');
    });
});
