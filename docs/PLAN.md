# Watch — self-hosted monitoring for Laravel

Watch is a Composer package (`kalahroudi/laravel-watch`, namespace `Kalahroudi\Watch\`) that records everything a Laravel app does, stores it in the app's own database, turns failures and slow paths into issues, and ships a live dashboard built on Livewire + Reverb/Echo, with AI features built on the Laravel AI SDK (`laravel/ai`).

Approved mockup: https://claude.ai/code/artifact/9c071bf4-0bd0-4af8-9298-fe6d542de06f (screens: Dashboard, Issues + AI triage, Request trace, Laravel AI).

## Stack (pinned)

- PHP ^8.3, `illuminate/*` ^13.0, `livewire/livewire` ^4.4, `laravel/ai` ^1.4
- Optional (suggest): `laravel/reverb` ^1.14 for live updates
- Dev: `orchestra/testbench` ^11.0, `orchestra/workbench`, `pestphp/pest` ^5.3, `pestphp/pest-plugin-laravel`
- No front-end build step: the dashboard ships one plain CSS file and one small JS file served by a package route.

## Directory layout

```
composer.json
config/watch.php
database/migrations/            (publishable, also loaded by the provider)
resources/views/                (Blade + Livewire views, namespace "watch")
resources/dist/watch.css, watch.js
routes/web.php
src/
  WatchServiceProvider.php
  Watch.php                     facade root (static config API: Watch::auth, ::redact, ::filter, ::user)
  Facades/Watch.php
  Recorder/
    Recorder.php                singleton; holds current Trace, buffer of Entry objects
    Trace.php                   trace_id (ULID), type (request|job|command|schedule), started_at (hrtime)
    Entry.php                   value object (see Event schema)
    Sampler.php
    Redactor.php
  Listeners/                    one class per source (see Sources)
  Ingest/
    Ingester.php                contract: ingest(array $entries): void
    DirectIngester.php          inserts immediately (sync)
    SpoolIngester.php           appends NDJSON to storage/watch/spool/<pid>-<ulid>.ndjson
    Pipeline.php                persists entries, runs IssueDetector, dispatches EventsIngested
  Storage/
    Models/Event.php, Issue.php, IssueComment.php, Insight.php
    Metrics.php                 aggregation queries for the dashboard
  Issues/
    IssueDetector.php
    Fingerprint.php
    Events/IssueOpened.php, IssueRegressed.php
    Notifications/IssueAlert.php   (mail + slack + database channels)
  Ai/
    Agents/TriageAgent.php      structured output: root_cause, fix, confidence
    Agents/DigestAgent.php      health digest text
    Agents/AskWatchAgent.php    tools below, conversational
    Tools/QueryEvents.php, GetTrace.php, GetIssue.php, GetMetrics.php
    Costs.php                   token → USD price table from config
  Broadcasting/EventsIngested.php  (ShouldBroadcastNow, private channel "watch.dashboard")
  Console/InstallCommand.php, AgentCommand.php, PruneCommand.php, DigestCommand.php, TriageCommand.php
  Http/Middleware/Authorize.php
  Livewire/                     Dashboard, Issues, IssueShow, Events, TraceShow, Ai, AskWatch
workbench/                      testbench workbench app with a demo seeder
tests/
```

## Event schema — table `watch_events`

| column | type | notes |
|---|---|---|
| id | bigIncrements | |
| trace_id | string(26), index | ULID of the execution (request/job/command/scheduled task) |
| type | string(24), index | request, query, job, cache, mail, notification, outgoing_request, command, scheduled_task, log, exception, ai |
| name | string(255) | route `POST /checkout`, job class, normalized SQL (truncated), cache key, command name, agent class, exception class… |
| group_hash | string(40), index | sha1 of (type + normalized name) to group similar events |
| status | string(32), nullable | HTTP status, `processed/failed/released`, `hit/miss/write/forget`, `ok/failed/skipped`, log level, … |
| duration_ms | float, nullable | |
| offset_ms | float, nullable | ms since the trace started (for the timeline) |
| user_id | string(64), nullable, index | |
| server | string(64) | `config('watch.server')` default gethostname() |
| deploy | string(64), nullable | `config('watch.deploy')` (env WATCH_DEPLOY) |
| payload | json | type-specific details (see Sources) |
| occurred_at | unsignedBigInteger, index | epoch **milliseconds** (portable bucketing: `floor(occurred_at / bucket_ms)`) |

Composite index (`type`, `occurred_at`).

## Sources (listeners) → Entry

Every entry is recorded via `Recorder::record(Entry)`; the Recorder stamps trace_id, offset_ms, user_id, server, deploy, occurred_at, then applies the Sampler and Redactor.

- **request**: listen `Illuminate\Foundation\Http\Events\RequestHandled`. name = `METHOD uri-pattern` (route uri, else `unmatched`), status = response status, duration from `LARAVEL_START` / trace start, payload: route name, action, ip, url (no query), peak_memory, query_count. The trace is flushed in the app terminating callback.
- **query**: `Illuminate\Database\Events\QueryExecuted`. name = normalized SQL (bindings removed, `IN (?, ?, ?)` → `IN (...)`), duration = `$event->time`, payload: connection, sql (raw, truncated 2k). Skip queries on the watch connection itself.
- **job**: `JobProcessing` (start a job trace), `JobProcessed` / `JobFailed` / `JobReleasedAfterException` (record + flush). name = display name, status processed/failed/released, payload: queue, connection, attempt, job id. Also record `JobQueued` inside the parent trace as status `queued`.
- **cache**: `CacheHit`, `CacheMissed`, `KeyWritten`, `KeyForgotten` → status hit/miss/write/forget, name = key, payload: store.
- **mail**: `Illuminate\Mail\Events\MessageSent` → name = mailable class (from data `__laravel_mailable` when present) else subject, payload: to count, subject.
- **notification**: `NotificationSent`, `NotificationFailed` → name = notification class, status sent/failed, payload: channel, notifiable type.
- **outgoing_request**: `Illuminate\Http\Client\Events\RequestSending` (remember start time keyed by spl_object_id of the PSR request), `ResponseReceived`, `ConnectionFailed` → name = `METHOD host/path`, status = HTTP status or `failed`, duration.
- **command**: `CommandStarting` (start trace), `CommandFinished` (record + flush) → name = command, status = exit code. Ignore watch's own commands and `config('watch.ignore_commands')`.
- **scheduled_task**: `ScheduledTaskStarting/Finished/Failed/Skipped` → name = task command/description, status ok/failed/skipped, payload: cron expression.
- **log**: `Illuminate\Log\Events\MessageLogged` with level ≥ `config('watch.log_level')` (default `info`) → name = message (truncated 255), status = level, payload: context (redacted).
- **exception**: register `$exceptions->reportable` via `app(ExceptionHandler::class)->reportable(...)` in boot → name = class, status `handled`/`unhandled`, payload: message, file, line, trace (top 30 frames: class, function, file, line, is_app), code. Fingerprint = sha1(class + file + line).
- **ai** (Laravel AI SDK): `Laravel\Ai\Events\PromptingAgent` (remember start by invocationId), `AgentPrompted` → name = agent class, status `ok`, payload: provider + model (`$event->response->meta->provider/model`), input_tokens, output_tokens, cache_read_input_tokens, reasoning_tokens (`$event->response->usage`), cost_usd (Ai\Costs), invocation_id. `AgentFailed` → status `failed`, payload: exception message. `ToolInvoked` → type `ai`, name = `tool:` + tool class, duration = `$event->time`. `EmbeddingsGenerated` → name = `embeddings:` + model. Only register when `class_exists(\Laravel\Ai\Events\AgentPrompted::class)`. Never record Watch's own agents twice.

## Recorder lifecycle

- `Recorder::start(string $type)` opens a Trace (nested traces: a sync job inside a request stays in the request trace).
- `Recorder::flush()` hands buffered entries to the configured Ingester and resets. Hard cap `config('watch.max_entries_per_trace')` (default 500) — further entries dropped, count stored in the root entry payload `dropped`.
- Sampling: `config('watch.sampling')` = `['requests' => 1.0, 'commands' => 1.0, 'jobs' => 1.0]`; decided per trace at start. Exceptions are always recorded even in unsampled traces.
- `Watch::filter(fn (Entry $e): bool)`, `Watch::redact(fn (Entry $e): Entry)`; default redaction masks payload keys matching `config('watch.redact_keys')` (password, token, secret, authorization, cookie, …).
- Never throw: every listener body is wrapped so a recording failure can never break the host app (report to `error_log` only when `watch.debug`).
- `config('watch.enabled')` (env WATCH_ENABLED, default true) short-circuits everything.

## Ingestion

- `config('watch.ingest.driver')`: `direct` (default; chunked inserts of 200 through the Pipeline) or `spool`.
- `spool`: write NDJSON to `storage_path('watch/spool')` with an exclusive-lock append; `php artisan watch:agent` loops: claim files (rename to `.processing`), parse, Pipeline::process in chunks, delete; sleep `--sleep=1`; `--once` for tests; handles SIGTERM gracefully.
- `Pipeline::process(array $entries)`: insert rows on `config('watch.storage.connection')` (null = default), run `IssueDetector::detect($entries)`, then dispatch `EventsIngested` (counts per type) when `config('watch.broadcast')` is true.

## Issues

Table `watch_issues`: id, number (unsignedInteger, unique, human id shown as `{prefix}-{number}`, prefix from config `issue_prefix` default `WATCH`), type (exception|performance|job|query), fingerprint (unique), title, status (open|resolved|ignored), priority (low|medium|high), assignee (string nullable), first_seen_at, last_seen_at (epoch ms), occurrences (unsigned int), users (unsigned int, approximate distinct), last_trace_id, ai_analysis (json nullable: root_cause, fix, confidence, model, tokens), resolved_at, timestamps.
Table `watch_issue_comments`: id, issue_id, author, body, timestamps.
Table `watch_insights`: id, kind (digest|answer), title, body (text), meta json, timestamps.

`IssueDetector` rules:
- exception entry → fingerprint sha1('exception'.class.file.line).
- request whose duration > threshold → performance issue per route. Thresholds: `config('watch.thresholds.routes')` map of `"METHOD uri" => ms`, fallback `thresholds.request` (default 1000 ms). Same idea for `thresholds.job` (default 5000) and `thresholds.query` (default 1000, per query).
- job status failed → job issue per job class.
- N+1: within one trace, the same normalized query group_hash ≥ `thresholds.n_plus_one` (default 10) times → query issue per (group_hash + root name).
- Existing open issue: increment occurrences, bump last_seen_at, last_trace_id. Resolved issue seen again → reopen + fire `IssueRegressed`. Ignored → just count.
- New → fire `IssueOpened`; listener sends `IssueAlert` notification to `config('watch.alerts.notifiable')` routes (mail address, slack webhook via `routes.slack`) honoring `alerts.throttle_minutes` (default 10 per fingerprint, cache lock). If `ai.auto_triage` true, dispatch a queued `TriageIssue` job.

## AI (Laravel AI SDK)

Config `watch.ai`: `enabled` (default true when laravel/ai installed), `provider` (null = app default), `model` (null = default), `auto_triage` (false), `prices` (per-model USD per 1M input/output tokens, map), `daily_budget` (float|null).
- `TriageAgent implements Agent, HasStructuredOutput` (use `Promptable`): instructions describe role; prompt contains issue title, stack frames, recent sample payloads, related queries in the trace. Schema: root_cause (string), fix (string, code allowed), confidence (number 0..1). Result saved to `watch_issues.ai_analysis`.
- `DigestAgent implements Agent` — given Metrics summary for a window (requests, p95 per top routes, changes vs previous window, top issues, failing jobs, deploy markers), returns a short paragraph. `watch:digest` stores it as an Insight (kind digest). Dashboard shows the latest.
- `AskWatchAgent implements Agent, HasTools, Conversational` — tools: `QueryEvents` (type, name contains, status, since minutes, limit ≤ 50, group_by name → count/avg/p95), `GetTrace` (trace_id → ordered entries), `GetIssue` (number), `GetMetrics` (window). Tool schemas via `JsonSchema`. Livewire `AskWatch` component streams/returns the answer and stores it as an Insight (kind answer).
- AI usage page reads `type = ai` events: calls, tokens, cost, p95, error rate per agent/model, daily spend vs budget.
- All AI features are disabled gracefully (UI hint) when `laravel/ai` is not installed or `watch.ai.enabled` is false.

## Dashboard (Livewire 4, `/watch`)

- Route prefix `config('watch.path')` (default `watch`), middleware `config('watch.middleware')` (default `['web', Authorize::class]`). `Authorize` allows local env, else `Gate::check('viewWatch')` (define default gate in provider: denies unless overridden, like Telescope).
- Layout `watch::layout`: dark theme matching the mockup (ground #0B0D12, panels #12151C, borders #232733, text #E6E8EE, muted #9097A6, accent #8B7CF6, red #F87171, amber #F59E0B, green #34D399, Inter + JetBrains Mono from Google Fonts with system fallbacks), left nav listing every event type with counts, app/env label.
- Pages (each a Livewire component, period param 1h/24h/7d/30d in the query string):
  1. **Dashboard**: AI digest card, 5 stat cards (requests, p95, exceptions handled/unhandled, job attempts + fail %, users impacted), stacked bar chart of requests by status class (pure CSS bars, 48 buckets), routes over threshold table, open issues, queues (processed vs failed per queue), scheduled tasks (last run + status).
  2. **Issues**: filterable list (status, type, search) + detail: header actions (assign, priority, resolve/ignore), occurrence sparkline, AI root-cause panel with "Analyse"/"Regenerate" button, stack trace (app frames highlighted), activity + comments.
  3. **Events/{type}**: grouped table per type (name, count, avg, p95, max, failure %), click a group → recent occurrences → trace.
  4. **Trace/{trace_id}**: summary facts + timeline (bars positioned by offset_ms/duration_ms, colored by type), exception card, logs in the trace.
  5. **AI**: Ask Watch chat + AI usage stats, agents table, daily spend vs budget.
- Live updates: `watch.js` checks `window.Echo`; if present, `Echo.private('watch.dashboard').listen('.events.ingested', …)` and calls `Livewire.dispatch('watch-refresh')`; components listen with `#[On('watch-refresh')]`. Fallback: `wire:poll.15s` when Echo is absent (config `watch.poll_seconds`). Channel authorized in the provider via `Broadcast::channel('watch.dashboard', fn ($user) => Gate::check('viewWatch', [$user]))`.

## Commands

- `watch:install` — publish config + migrations, print next steps (gate, Reverb/Echo, agent, scheduler).
- `watch:agent {--once} {--sleep=1}` — spool consumer.
- `watch:prune {--days=}` — delete events older than `retention_days` (default 14) in chunks; schedule daily in provider when `watch.schedule` true.
- `watch:digest {--period=24h}` — AI digest.
- `watch:triage {issue}` — run TriageAgent for issue number.

## Testing

Pest 5 + Testbench 11 with sqlite in-memory. AI tested via `TriageAgent::fake([...])` / `AskWatchAgent::fake()`. Feature tests drive real Laravel events (route hits, `DB::select`, dispatching sync jobs, `Cache::get`, `Http::fake`, `Mail::fake` is NOT used for MessageSent — use the `array` mailer), then assert rows in `watch_events`/`watch_issues`. Livewire tests with `Livewire::test()`.

## Delivery phases

1. Package skeleton, config, migrations, Recorder, listeners, ingesters, Pipeline, prune/agent/install commands.
2. Issues (detector, notifications, events), AI agents + tools + costs, digest/triage commands, broadcasting.
3. Livewire dashboard (all pages), assets, routes, auth gate, workbench demo seeder.
4. Tests (Sonnet), review + fixes (Opus).
