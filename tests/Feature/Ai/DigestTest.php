<?php

use Kalahroudi\Watch\Ai\Agents\DigestAgent;
use Kalahroudi\Watch\Storage\Models\Insight;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\TextResponse;

it('stores the generated digest as an Insight of kind digest', function () {
    DigestAgent::fake([new TextResponse("  All quiet. Requests are steady.\n", new TextUsage(400, 60), new Meta('openai', 'gpt-test'))]);

    seedEvent(['type' => 'request', 'name' => 'GET /a', 'duration_ms' => 20.0]);
    makeIssue(['title' => 'An open issue']);

    $this->artisan('watch:digest', ['--period' => '7d'])
        ->expectsOutputToContain('All quiet. Requests are steady.')
        ->assertSuccessful();

    $insight = Insight::query()->first();

    expect(Insight::query()->count())->toBe(1)
        ->and($insight->kind)->toBe('digest')
        ->and($insight->title)->toBe('Health digest (7d)')
        ->and($insight->body)->toBe('All quiet. Requests are steady.')
        ->and($insight->meta)->toBe(['window' => '7d', 'model' => 'gpt-test', 'input_tokens' => 400, 'output_tokens' => 60]);
});

it('defaults to the 24h window', function () {
    DigestAgent::fake(['fine']);

    $this->artisan('watch:digest')->assertSuccessful();

    expect(Insight::query()->first()->title)->toBe('Health digest (24h)');
});

it('sends the metrics summary, open issues and ai usage to the agent', function () {
    DigestAgent::fake(['fine']);

    seedEvent(['type' => 'request', 'name' => 'GET /a', 'duration_ms' => 20.0, 'occurred_at' => nowMs() - 60_000]);
    makeIssue(['title' => 'Unique open issue title']);
    makeIssue(['title' => 'Resolved one', 'status' => 'resolved']);

    $this->artisan('watch:digest')->assertSuccessful();

    DigestAgent::assertPrompted(function ($prompt): bool {
        $payload = json_decode($prompt->prompt, true);

        return is_array($payload)
            && $payload['summary']['window'] === '24h'
            && $payload['summary']['requests']['value'] === 1
            && collect($payload['top_issues'])->pluck('title')->all() === ['Unique open issue title']
            && array_key_exists('ai_usage', $payload)
            && array_key_exists('failing_jobs', $payload)
            && array_key_exists('routes_over_threshold', $payload);
    });
});

it('does nothing when ai is disabled', function () {
    config(['watch.ai.enabled' => false]);
    DigestAgent::fake(['fine']);

    $this->artisan('watch:digest')->expectsOutputToContain('disabled')->assertSuccessful();

    expect(Insight::query()->count())->toBe(0);

    DigestAgent::assertNeverPrompted();
});

it('records the digest call itself as an ai event', function () {
    DigestAgent::fake(['fine']);

    trace();
    $this->artisan('watch:digest')->assertSuccessful();
    terminateWatch();

    expect(watchEvents('ai')->where('name', DigestAgent::class))->toHaveCount(1);
});
