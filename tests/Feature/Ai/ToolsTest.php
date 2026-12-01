<?php

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Validation\ValidationException;
use Kalahroudi\Watch\Ai\Agents\AskWatchAgent;
use Kalahroudi\Watch\Ai\Tools\GetIssue;
use Kalahroudi\Watch\Ai\Tools\GetMetrics;
use Kalahroudi\Watch\Ai\Tools\GetTrace;
use Kalahroudi\Watch\Ai\Tools\QueryEvents;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request;

function toolJson(object $tool, array $arguments = []): array
{
    $output = $tool->handle(new Request($arguments));

    expect($output)->toBeString();

    $decoded = json_decode($output, true);

    expect(json_last_error())->toBe(JSON_ERROR_NONE, 'tool output must be valid JSON: '.$output);

    return $decoded;
}

describe('QueryEvents', function () {
    it('returns recent events as JSON, newest first', function () {
        seedEvent(['name' => 'GET /old', 'occurred_at' => nowMs() - 5000]);
        seedEvent(['name' => 'GET /new', 'occurred_at' => nowMs()]);

        $rows = toolJson(new QueryEvents);

        expect($rows)->toHaveCount(2)
            ->and($rows[0]['name'])->toBe('GET /new')
            ->and($rows[0])->toHaveKeys(['id', 'trace_id', 'type', 'name', 'status', 'duration_ms', 'occurred_at'])
            ->and($rows[0])->not->toHaveKey('payload');
    });

    it('filters by type, status, name substring and since_minutes', function () {
        seedEvent(['type' => 'request', 'name' => 'GET /orders', 'status' => '500']);
        seedEvent(['type' => 'request', 'name' => 'GET /orders', 'status' => '200']);
        seedEvent(['type' => 'request', 'name' => 'GET /users', 'status' => '500']);
        seedEvent(['type' => 'job', 'name' => 'App\\Jobs\\Orders', 'status' => 'failed']);
        seedEvent(['type' => 'request', 'name' => 'GET /orders', 'status' => '500', 'occurred_at' => nowMs() - 3 * 3_600_000]);

        expect(toolJson(new QueryEvents, ['type' => 'job']))->toHaveCount(1)
            ->and(toolJson(new QueryEvents, ['status' => '500']))->toHaveCount(3)
            ->and(toolJson(new QueryEvents, ['name' => 'orders', 'type' => 'request']))->toHaveCount(3)
            ->and(toolJson(new QueryEvents, ['type' => 'request', 'name' => 'orders', 'status' => '500', 'since_minutes' => 60]))->toHaveCount(1);
    });

    it('caps rows at 50 by default and honours limit', function () {
        seedEvents(80);

        expect(toolJson(new QueryEvents))->toHaveCount(50)
            ->and(toolJson(new QueryEvents, ['limit' => 5]))->toHaveCount(5);
    });

    it('rejects a limit above 50 and an unknown type', function () {
        (new QueryEvents)->handle(new Request(['limit' => 500]));
    })->throws(ValidationException::class);

    it('rejects an unknown type', function () {
        (new QueryEvents)->handle(new Request(['type' => 'nonsense']));
    })->throws(ValidationException::class);

    it('BUG: treats LIKE wildcards in the name filter literally (escape char needs an ESCAPE clause, at least on sqlite)', function () {
        seedEvent(['name' => 'my_job']);
        seedEvent(['name' => 'myXjob']);
        seedEvent(['name' => '100% done']);

        expect(collect(toolJson(new QueryEvents, ['name' => 'my_job']))->pluck('name')->all())->toBe(['my_job'])
            ->and(collect(toolJson(new QueryEvents, ['name' => '100%']))->pluck('name')->all())->toBe(['100% done']);
    });

    it('returns an empty JSON array when nothing matches', function () {
        expect(toolJson(new QueryEvents, ['type' => 'job']))->toBe([]);
    });

    it('group_by name aggregates count, avg, p95 and failures sorted by count', function () {
        foreach ([10, 20, 30, 40] as $ms) {
            seedEvent(['type' => 'request', 'name' => 'GET /a', 'status' => '200', 'duration_ms' => (float) $ms]);
        }

        seedEvent(['type' => 'request', 'name' => 'GET /a', 'status' => '500', 'duration_ms' => 100.0]);
        seedEvent(['type' => 'request', 'name' => 'GET /b', 'status' => '200', 'duration_ms' => 5.0]);

        $groups = toolJson(new QueryEvents, ['group_by' => 'name', 'type' => 'request']);

        expect($groups)->toHaveCount(2)
            ->and($groups[0])->toEqual(['name' => 'GET /a', 'count' => 5, 'avg_ms' => 40.0, 'p95_ms' => 100.0, 'failures' => 1])
            ->and($groups[1])->toEqual(['name' => 'GET /b', 'count' => 1, 'avg_ms' => 5.0, 'p95_ms' => 5.0, 'failures' => 0]);
    });

    it('group_by counts type-specific failures', function () {
        seedEvent(['type' => 'job', 'name' => 'J', 'status' => 'failed']);
        seedEvent(['type' => 'job', 'name' => 'J', 'status' => 'released']);
        seedEvent(['type' => 'job', 'name' => 'J', 'status' => 'processed']);

        $groups = toolJson(new QueryEvents, ['group_by' => 'name', 'type' => 'job']);

        expect($groups[0]['failures'])->toBe(2);
    });

    it('group_by caps the number of groups at 50', function () {
        foreach (range(1, 70) as $i) {
            seedEvent(['name' => "GET /g{$i}"]);
        }

        expect(toolJson(new QueryEvents, ['group_by' => 'name']))->toHaveCount(50);
    });

    it('describes a valid schema', function () {
        $schema = (new QueryEvents)->schema(new JsonSchemaTypeFactory);

        expect($schema)->toHaveKeys(['type', 'name', 'status', 'since_minutes', 'limit', 'group_by'])
            ->and((new QueryEvents)->description())->toBeString()->not->toBeEmpty();
    });
});

describe('GetTrace', function () {
    it('returns the ordered entries of a trace with a summary', function () {
        seedEvent(['trace_id' => 'T1', 'type' => 'query', 'name' => 'select 1', 'status' => null, 'offset_ms' => 5.0, 'duration_ms' => 1.0]);
        seedEvent(['trace_id' => 'T1', 'type' => 'request', 'name' => 'GET /x', 'status' => '500', 'offset_ms' => 0.0, 'duration_ms' => 50.0]);
        seedEvent(['trace_id' => 'T1', 'type' => 'exception', 'name' => 'RuntimeException', 'status' => 'unhandled', 'offset_ms' => 9.0, 'payload' => ['message' => 'bad']]);
        seedEvent(['trace_id' => 'OTHER', 'type' => 'query', 'name' => 'select 2']);

        $trace = toolJson(new GetTrace, ['trace_id' => 'T1']);

        expect($trace['trace_id'])->toBe('T1')
            ->and($trace['total_entries'])->toBe(3)
            ->and($trace['summary'])->toEqual(['name' => 'GET /x', 'status' => '500', 'duration_ms' => 50.0])
            ->and(collect($trace['entries'])->pluck('type')->all())->toBe(['request', 'query', 'exception'])
            ->and($trace['entries'][2]['payload'])->toBe(['message' => 'bad'])
            ->and($trace['entries'][1]['payload'])->toBeNull();
    });

    it('caps entries at 50 but reports the real total', function () {
        seedEvents(120, ['trace_id' => 'BIG', 'type' => 'query', 'name' => 'select 1']);

        $trace = toolJson(new GetTrace, ['trace_id' => 'BIG']);

        expect($trace['total_entries'])->toBe(120)->and($trace['entries'])->toHaveCount(50);
    });

    it('returns an empty trace for an unknown id', function () {
        $trace = toolJson(new GetTrace, ['trace_id' => 'NOPE']);

        expect($trace['total_entries'])->toBe(0)->and($trace['summary'])->toBeNull()->and($trace['entries'])->toBe([]);
    });

    it('requires a trace_id', function () {
        (new GetTrace)->handle(new Request([]));
    })->throws(ValidationException::class);

    it('describes a valid schema', function () {
        expect((new GetTrace)->schema(new JsonSchemaTypeFactory))->toHaveKey('trace_id');
    });
});

describe('GetIssue', function () {
    it('returns the issue as JSON including its ai analysis', function () {
        makeIssue([
            'number' => 7, 'title' => 'Boom', 'occurrences' => 12, 'users' => 3, 'last_trace_id' => 'T9',
            'ai_analysis' => ['root_cause' => 'rc', 'fix' => 'fx', 'confidence' => 0.9],
        ]);

        $issue = toolJson(new GetIssue, ['number' => 7]);

        expect($issue)->toMatchArray(['number' => 7, 'title' => 'Boom', 'occurrences' => 12, 'users' => 3, 'last_trace_id' => 'T9', 'status' => 'open'])
            ->and($issue['ai_analysis'])->toBe(['root_cause' => 'rc', 'fix' => 'fx', 'confidence' => 0.9]);
    });

    it('returns an error object for an unknown issue', function () {
        expect(toolJson(new GetIssue, ['number' => 99]))->toBe(['error' => 'Issue not found.']);
    });

    it('validates the number', function () {
        (new GetIssue)->handle(new Request(['number' => 0]));
    })->throws(ValidationException::class);

    it('describes a valid schema', function () {
        expect((new GetIssue)->schema(new JsonSchemaTypeFactory))->toHaveKey('number');
    });
});

describe('GetMetrics', function () {
    it('returns the 24h summary by default', function () {
        seedEvents(3, ['type' => 'request', 'duration_ms' => 10.0, 'occurred_at' => nowMs() - 60_000]);

        $metrics = toolJson(new GetMetrics);

        expect($metrics['window'])->toBe('24h')
            ->and($metrics['requests'])->toMatchArray(['value' => 3, 'previous' => 0, 'delta' => 3])
            ->and($metrics)->toHaveKeys(['request_p95_ms', 'exceptions_handled', 'exceptions_unhandled', 'job_attempts', 'job_failure_pct', 'users_impacted']);
    });

    it('honours the window argument', function () {
        seedEvent(['occurred_at' => nowMs() - 2 * 3_600_000]);

        expect(toolJson(new GetMetrics, ['window' => '1h'])['requests']['value'])->toBe(0)
            ->and(toolJson(new GetMetrics, ['window' => '7d'])['requests']['value'])->toBe(1);
    });

    it('rejects an unknown window', function () {
        (new GetMetrics)->handle(new Request(['window' => '5y']));
    })->throws(ValidationException::class);

    it('describes a valid schema', function () {
        expect((new GetMetrics)->schema(new JsonSchemaTypeFactory))->toHaveKey('window');
    });
});

describe('AskWatchAgent', function () {
    it('exposes the four tools', function () {
        $tools = collect((new AskWatchAgent)->tools())->map(fn ($tool) => $tool::class)->all();

        expect($tools)->toBe([QueryEvents::class, GetTrace::class, GetIssue::class, GetMetrics::class])
            ->and((new AskWatchAgent)->instructions())->toBeString()->not->toBeEmpty();
    });

    it('runs a faked tool call end to end and records the tool invocation', function () {
        seedEvent(['type' => 'request', 'name' => 'GET /x']);
        AskWatchAgent::fake([new ToolCall('c1', 'QueryEvents', ['type' => 'request']), 'There was 1 request.']);

        trace();
        $response = (new AskWatchAgent)->prompt('how many requests?');
        terminateWatch();

        expect((string) $response)->toBe('There was 1 request.')
            ->and(watchEvents('ai')->pluck('name')->all())->toContain('tool:'.QueryEvents::class, AskWatchAgent::class);
    });
});
