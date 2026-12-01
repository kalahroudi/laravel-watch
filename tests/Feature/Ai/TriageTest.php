<?php

use Illuminate\Support\Facades\Queue;
use Kalahroudi\Watch\Ai\Agents\TriageAgent;
use Kalahroudi\Watch\Ai\Jobs\TriageIssue;
use Kalahroudi\Watch\Ai\Triage;
use Kalahroudi\Watch\Storage\Models\Issue;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StructuredTextResponse;

function triageResponse(array $structured = ['root_cause' => 'N+1 on comments', 'fix' => 'Use with()', 'confidence' => 0.82]): StructuredTextResponse
{
    return new StructuredTextResponse($structured, json_encode($structured), new TextUsage(300, 120), new Meta('openai', 'gpt-test'));
}

function seedFailingTrace(): array
{
    $trace = '01TRIAGETRACE0000000000000';

    seedEvent(['trace_id' => $trace, 'type' => 'request', 'name' => 'GET /posts', 'status' => '500', 'offset_ms' => 0.0, 'payload' => ['url' => 'http://x/posts']]);
    seedEvent(['trace_id' => $trace, 'type' => 'query', 'name' => 'select * from comments where post_id = ?', 'status' => null, 'offset_ms' => 1.0, 'duration_ms' => 0.4]);
    seedEvent(['trace_id' => $trace, 'type' => 'exception', 'name' => RuntimeException::class, 'status' => 'unhandled', 'offset_ms' => 2.0, 'payload' => [
        'message' => 'Division by zero',
        'file' => '/app/Posts.php',
        'line' => 12,
        'trace' => [['class' => 'App\\Posts', 'function' => 'show', 'file' => '/app/Posts.php', 'line' => 12, 'is_app' => true]],
    ]]);

    return [makeIssue(['last_trace_id' => $trace, 'title' => 'RuntimeException: Division by zero']), $trace];
}

it('stores the structured analysis with model and tokens on the issue', function () {
    TriageAgent::fake([triageResponse()]);
    $issue = makeIssue();

    $analysis = app(Triage::class)->analyse($issue);

    expect($analysis)->toBe([
        'root_cause' => 'N+1 on comments',
        'fix' => 'Use with()',
        'confidence' => 0.82,
        'model' => 'gpt-test',
        'input_tokens' => 300,
        'output_tokens' => 120,
    ]);

    expect($issue->fresh()->ai_analysis)->toBe($analysis);
});

it('works with a plain array fake', function () {
    TriageAgent::fake([['root_cause' => 'rc', 'fix' => 'fx', 'confidence' => 0.5]]);
    $issue = makeIssue();

    app(Triage::class)->analyse($issue);

    expect($issue->fresh()->ai_analysis)->toMatchArray(['root_cause' => 'rc', 'fix' => 'fx', 'confidence' => 0.5]);
});

it('overwrites a previous analysis when regenerated', function () {
    TriageAgent::fake([triageResponse(['root_cause' => 'first', 'fix' => 'a', 'confidence' => 0.1]), triageResponse(['root_cause' => 'second', 'fix' => 'b', 'confidence' => 0.9])]);
    $issue = makeIssue();

    app(Triage::class)->analyse($issue);
    app(Triage::class)->analyse($issue);

    expect($issue->fresh()->ai_analysis['root_cause'])->toBe('second');
});

it('builds a prompt from the issue, its exception frames, queries and root payload', function () {
    TriageAgent::fake([triageResponse()]);
    [$issue] = seedFailingTrace();

    app(Triage::class)->analyse($issue);

    TriageAgent::assertPrompted(function ($prompt): bool {
        $text = $prompt->prompt;

        return str_contains($text, 'WATCH-')
            && str_contains($text, 'RuntimeException: Division by zero')
            && str_contains($text, 'Division by zero at /app/Posts.php:12')
            && str_contains($text, 'App\\Posts:show /app/Posts.php:12 [app]')
            && str_contains($text, 'select * from comments where post_id = ?')
            && str_contains($text, 'GET /posts');
    });
});

it('passes the configured provider and model to the agent', function () {
    config(['watch.ai.provider' => 'anthropic', 'watch.ai.model' => 'claude-test']);
    TriageAgent::fake(fn ($prompt, $attachments, $provider, $model) => triageResponse());

    $seen = null;
    TriageAgent::fake(function ($prompt, $attachments, $provider, $model) use (&$seen) {
        $seen = [$provider->name(), $model];

        return triageResponse();
    });

    app(Triage::class)->analyse(makeIssue());

    expect($seen)->toBe(['anthropic', 'claude-test']);
});

it('returns null and stores nothing when ai is disabled', function () {
    config(['watch.ai.enabled' => false]);
    TriageAgent::fake([triageResponse()]);
    $issue = makeIssue();

    expect(app(Triage::class)->analyse($issue))->toBeNull()
        ->and($issue->fresh()->ai_analysis)->toBeNull();

    TriageAgent::assertNeverPrompted();
});

it('defaults missing structured fields', function () {
    TriageAgent::fake([triageResponse([])]);
    $issue = makeIssue();

    $analysis = app(Triage::class)->analyse($issue);

    expect($analysis['root_cause'])->toBe('')->and($analysis['confidence'])->toBe(0.0);
});

describe('TriageIssue job', function () {
    it('analyses the issue by number', function () {
        TriageAgent::fake([triageResponse()]);
        $issue = makeIssue(['number' => 77]);

        (new TriageIssue(77))->handle(app(Triage::class));

        expect($issue->fresh()->ai_analysis['root_cause'])->toBe('N+1 on comments');
    });

    it('does nothing for an unknown issue', function () {
        TriageAgent::fake([triageResponse()]);

        (new TriageIssue(999))->handle(app(Triage::class));

        TriageAgent::assertNeverPrompted();
    });

    it('is queueable', function () {
        Queue::fake();

        TriageIssue::dispatch(3);

        Queue::assertPushed(TriageIssue::class);
    });
});

describe('watch:triage', function () {
    it('triages by number and prints the analysis', function () {
        TriageAgent::fake([triageResponse()]);
        $issue = makeIssue(['number' => 12, 'title' => 'Slow thing']);

        $this->artisan('watch:triage', ['issue' => '12'])
            ->expectsOutputToContain('WATCH-12: Slow thing')
            ->expectsOutputToContain('Root cause: N+1 on comments')
            ->expectsOutputToContain('Fix: Use with()')
            ->expectsOutputToContain('Confidence: 0.82')
            ->assertSuccessful();

        expect($issue->fresh()->ai_analysis['fix'])->toBe('Use with()');
    });

    it('accepts the prefixed form WATCH-12', function () {
        TriageAgent::fake([triageResponse()]);
        $issue = makeIssue(['number' => 12]);

        $this->artisan('watch:triage', ['issue' => 'WATCH-12'])->assertSuccessful();

        expect($issue->fresh()->ai_analysis)->not->toBeNull();
    });

    it('fails for an unknown issue', function () {
        TriageAgent::fake([triageResponse()]);

        $this->artisan('watch:triage', ['issue' => '404'])->expectsOutputToContain('not found')->assertFailed();
    });

    it('reports when ai is disabled and does not call the agent', function () {
        config(['watch.ai.enabled' => false]);
        TriageAgent::fake([triageResponse()]);
        makeIssue(['number' => 5]);

        $this->artisan('watch:triage', ['issue' => '5'])->expectsOutputToContain('disabled')->assertSuccessful();

        TriageAgent::assertNeverPrompted();
    });
});
