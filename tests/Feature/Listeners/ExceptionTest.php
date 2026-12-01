<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Route;
use Illuminate\Database\MultipleRecordsFoundException;
use Illuminate\Validation\ValidationException;
use Kalahroudi\Watch\Listeners\RecordException;
use Kalahroudi\Watch\Tests\Support\Thrower;

it('records an unhandled exception raised during a request with class, message, file and line', function () {
    Route::get('/boom', fn () => Thrower::boom('kaboom'));

    $traceId = trace();
    $this->get('/boom')->assertStatus(500);

    $row = watchEvents('exception')->first();

    expect($row)->not->toBeNull()
        ->and($row->name)->toBe(LogicException::class)
        ->and($row->status)->toBe('unhandled')
        ->and($row->trace_id)->toBe($traceId)
        ->and($row->payload['message'])->toBe('kaboom')
        ->and($row->payload['file'])->toEndWith('tests/Support/Thrower.php')
        ->and($row->payload['line'])->toBeInt()
        ->and($row->payload['code'])->toBe(0)
        ->and(watchEvents('request')->first()->status)->toBe('500');
});

it('records exceptions the framework converts into a response as handled', function () {
    trace();
    report(new MultipleRecordsFoundException(2));
    terminateWatch();

    expect(watchEvents('exception')->first()?->status)->toBe('handled');
});

it('classifies framework-converted exceptions as handled when passed to the listener', function (Throwable $exception) {
    trace();
    app(RecordException::class)->handle($exception);
    terminateWatch();

    expect(watchEvents('exception')->first()->status)->toBe('handled');
})->with([
    'model not found' => fn () => new ModelNotFoundException('nope'),
    'authentication' => fn () => new AuthenticationException,
    'validation' => fn () => ValidationException::withMessages(['a' => 'required']),
    'multiple records' => fn () => new MultipleRecordsFoundException(3),
]);

it('does not record exceptions on Laravel\'s dontReport list (they never reach reportable callbacks)', function () {
    Route::get('/missing', fn () => throw new ModelNotFoundException('no model'));
    Route::post('/invalid', fn () => throw ValidationException::withMessages(['a' => 'required']));

    trace();
    $this->get('/missing')->assertNotFound();
    $this->post('/invalid')->assertStatus(302);

    expect(watchEvents('exception'))->toHaveCount(0)
        ->and(watchEvents('request')->pluck('status')->sort()->values()->all())->toBe(['302', '404']);
});

it('records plain exceptions as unhandled', function () {
    trace();
    report(new RuntimeException('x'));
    terminateWatch();

    expect(watchEvents('exception')->first()->status)->toBe('unhandled');
});

it('stores at most 30 stack frames with class, function, file, line and is_app', function () {
    $deep = function (int $depth) use (&$deep) {
        if ($depth === 0) {
            throw new RuntimeException('deep');
        }

        return $deep($depth - 1);
    };

    try {
        $deep(45);
    } catch (RuntimeException $e) {
        trace();
        report($e);
        terminateWatch();
    }

    $frames = watchEvents('exception')->first()->payload['trace'];

    expect($frames)->toHaveCount(30)
        ->and($frames[0])->toHaveKeys(['class', 'function', 'file', 'line', 'is_app']);
});

it('flags frames under the application base path as app frames', function () {
    app()->setBasePath(dirname(__DIR__, 3));

    Route::get('/frames', fn () => Thrower::boom());

    trace();
    $this->get('/frames');

    $frames = collect(watchEvents('exception')->first()->payload['trace']);
    $thrower = $frames->first(fn ($frame) => ($frame['class'] ?? null) === Thrower::class);

    expect($thrower['is_app'])->toBeTrue();
});

it('flags frames outside the application base path as non-app frames', function () {
    trace();

    try {
        Thrower::boom();
    } catch (Throwable $e) {
        report($e);
    }

    terminateWatch();

    $frames = watchEvents('exception')->first()->payload['trace'];

    expect(collect($frames)->every(fn ($frame) => $frame['is_app'] === false))->toBeTrue();
});

it('BUG: does not flag vendor frames as app frames (vendor lives under base_path())', function () {
    app()->setBasePath(dirname(__DIR__, 3));

    Route::get('/frames', fn () => Thrower::boom());

    trace();
    $this->get('/frames');

    $vendorFrames = collect(watchEvents('exception')->first()->payload['trace'])
        ->filter(fn ($frame) => str_contains((string) $frame['file'], '/vendor/'));

    expect($vendorFrames)->not->toBeEmpty()
        ->and($vendorFrames->every(fn ($frame) => $frame['is_app'] === false))->toBeTrue();
});

it('records exceptions even when the trace is not sampled', function () {
    config(['watch.sampling.requests' => 0.0]);
    rebuildWatch();

    trace();
    report(new RuntimeException('sampled out'));
    terminateWatch();

    expect(watchEvents('exception'))->toHaveCount(1);
});

it('truncates very long messages', function () {
    trace();
    report(new RuntimeException(str_repeat('x', 5000)));
    terminateWatch();

    expect(strlen(watchEvents('exception')->first()->payload['message']))->toBe(2000);
});

it('does not break the host app when recording an exception fails', function () {
    config(['watch.enabled' => true]);
    app()->instance(\Kalahroudi\Watch\Recorder\Recorder::class, new class
    {
        public function __call(string $name, array $arguments): never
        {
            throw new Error('recorder is broken');
        }
    });

    Route::get('/boom', fn () => Thrower::boom());

    $this->get('/boom')->assertStatus(500);
});
