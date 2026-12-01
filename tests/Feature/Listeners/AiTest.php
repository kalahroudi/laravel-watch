<?php

use Illuminate\Support\Facades\DB;
use Kalahroudi\Watch\Ai\Agents\TriageAgent;
use Kalahroudi\Watch\Tests\Support\PlainAgent;
use Kalahroudi\Watch\Tests\Support\ToolAgent;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\TextResponse;

function fakeResponse(string $text = 'hi', int $input = 1000, int $output = 500, string $model = 'gpt-test'): TextResponse
{
    return new TextResponse($text, new TextUsage($input, $output, 200, null, 50), new Meta('openai', $model));
}

beforeEach(function () {
    config(['watch.ai.prices' => [
        'gpt-test' => ['input' => 2.0, 'output' => 10.0],
        '*' => ['input' => 1.0, 'output' => 1.0],
    ]]);
});

it('records a prompted agent as an ai event with provider, model and cost from the configured prices', function () {
    PlainAgent::fake([fakeResponse()]);

    $traceId = trace();
    (new PlainAgent)->prompt('hello');
    terminateWatch();

    $row = watchEvents('ai')->first();

    expect($row)->not->toBeNull()
        ->and($row->name)->toBe(PlainAgent::class)
        ->and($row->status)->toBe('ok')
        ->and($row->trace_id)->toBe($traceId)
        ->and($row->duration_ms)->toBeFloat()->toBeGreaterThanOrEqual(0.0)
        ->and($row->payload['provider'])->toBe('openai')
        ->and($row->payload['model'])->toBe('gpt-test')
        ->and($row->payload['cost_usd'])->toBe(0.007)
        ->and($row->payload['invocation_id'])->not->toBeEmpty();
});

it('BUG: stores token counts as numbers (the "token" redact key must not mask input_tokens/output_tokens)', function () {
    PlainAgent::fake([fakeResponse()]);

    trace();
    (new PlainAgent)->prompt('hello');
    terminateWatch();

    $payload = watchEvents('ai')->first()->payload;

    expect($payload['input_tokens'])->toBe(1000)
        ->and($payload['output_tokens'])->toBe(500)
        ->and($payload['cache_read_input_tokens'])->toBe(200)
        ->and($payload['reasoning_tokens'])->toBe(50);
});

it("prices unknown models with the '*' fallback", function () {
    PlainAgent::fake([fakeResponse(model: 'unpriced-model')]);

    trace();
    (new PlainAgent)->prompt('hello');
    terminateWatch();

    expect(watchEvents('ai')->first()->payload['cost_usd'])->toBe(0.0015);
});

it('records exactly one ai event per prompt (watch\'s own agents are not recorded twice)', function () {
    TriageAgent::fake([['root_cause' => 'a', 'fix' => 'b', 'confidence' => 0.5]]);

    trace();
    (new TriageAgent)->prompt('triage this');
    terminateWatch();

    expect(watchEvents('ai')->where('name', TriageAgent::class))->toHaveCount(1);
});

it('records a failed agent with the exception class and message', function () {
    PlainAgent::fake(fn () => throw new RuntimeException('provider down'));

    trace();

    try {
        (new PlainAgent)->prompt('hello');
    } catch (RuntimeException) {
    }

    terminateWatch();

    $row = watchEvents('ai')->first();

    expect($row->status)->toBe('failed')
        ->and($row->name)->toBe(PlainAgent::class)
        ->and($row->payload['exception'])->toBe(RuntimeException::class)
        ->and($row->payload['message'])->toBe('provider down');
});

it('records an invoked tool as ai event named tool:<class> with its handler time', function () {
    ToolAgent::fake([new ToolCall('call-1', 'EchoTool', []), 'all done']);

    $traceId = trace();
    (new ToolAgent)->prompt('use the tool');
    terminateWatch();

    $tool = watchEvents('ai')->firstWhere('name', 'tool:'.\Kalahroudi\Watch\Tests\Support\EchoTool::class);

    expect($tool)->not->toBeNull()
        ->and($tool->status)->toBe('ok')
        ->and($tool->trace_id)->toBe($traceId)
        ->and($tool->duration_ms)->toBeFloat()->toBeGreaterThanOrEqual(0.0)
        ->and($tool->payload['tool_invocation_id'])->not->toBeEmpty()
        ->and(watchEvents('ai')->firstWhere('name', ToolAgent::class)->payload['invocation_id'])->toBe($tool->payload['invocation_id']);
});

it('records generated embeddings as embeddings:<model>', function () {
    Embeddings::fake();

    trace();
    Embeddings::for(['hello world'])->generate();
    terminateWatch();

    $row = watchEvents('ai')->first(fn ($row) => str_starts_with($row->name, 'embeddings:'));

    expect($row)->not->toBeNull()
        ->and($row->name)->toBe('embeddings:'.$row->payload['model'])
        ->and($row->status)->toBe('ok');
});

it('does not break the agent call when recording fails', function () {
    PlainAgent::fake([fakeResponse('still works')]);
    config(['watch.enabled' => true]);
    DB::statement('select 1');

    app()->instance(\Kalahroudi\Watch\Recorder\Recorder::class, new class
    {
        public function __call(string $name, array $arguments): never
        {
            throw new Error('recorder is broken');
        }
    });

    $response = (new PlainAgent)->prompt('hello');

    expect($response->text)->toBe('still works');
});
