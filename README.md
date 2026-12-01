# Watch

Self-hosted monitoring for Laravel. Watch records requests, queries, jobs, cache, mail, notifications, outgoing HTTP, commands, scheduled tasks, logs, exceptions and Laravel AI SDK calls. It stores them in your own database, turns failures and slow paths into issues, and serves a live dashboard built with Livewire, Reverb and Echo. AI triage, digests and "Ask Watch" run on `laravel/ai`.

Requires PHP 8.3+, Laravel 13, Livewire 4 and `laravel/ai` 1.4.

## Install

```bash
composer require kalahroudi/laravel-watch
php artisan watch:install
php artisan migrate
```

Open `/watch`. Outside the `local` environment, grant access in `AppServiceProvider::boot()`:

```php
Gate::define('viewWatch', fn ($user) => $user->isAdmin());
```

## Ingestion

- `WATCH_INGEST_DRIVER=direct` (default): events are written at the end of each request, job or command.
- `WATCH_INGEST_DRIVER=spool`: events go to `storage/watch/spool` and `php artisan watch:agent` batches them into the database. Run it under Supervisor.

## Live updates

With Reverb and Echo installed (`php artisan install:broadcasting`), the dashboard refreshes on the private `watch.dashboard` channel. Without them, set `watch.broadcast` to `false` and the dashboard polls instead.

## AI

Configure a provider in `config/ai.php`. Then:

- `php artisan watch:triage {issue}` runs root-cause analysis on one issue.
- `watch.ai.auto_triage=true` triages every new issue automatically.
- `php artisan watch:digest` writes the dashboard health digest.
- Ask Watch on the AI page answers questions using tools that read your events.
- Set model prices in `watch.ai.prices` to see costs and the daily budget.

## Commands

| Command | Purpose |
|---|---|
| `watch:install` | Publish config and migrations |
| `watch:agent` | Consume the spool (`--once`, `--sleep=1`) |
| `watch:prune` | Delete events older than `retention_days` (scheduled daily) |
| `watch:digest` | Generate the AI health digest |
| `watch:triage {issue}` | Run AI triage for an issue |

## Development

```bash
composer install
composer test     # Pest suite
composer serve    # workbench demo with seeded data at http://localhost:8000/watch
```

See [docs/PLAN.md](docs/PLAN.md) for the architecture.
