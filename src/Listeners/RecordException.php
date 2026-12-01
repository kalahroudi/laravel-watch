<?php

namespace Kalahroudi\Watch\Listeners;

use Throwable;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Recorder\Recorder;

final class RecordException
{
    /**
     * Framework exceptions that are internally reported and converted into
     * responses — reported as "handled" rather than "unhandled".
     */
    private const HANDLED = [
        \Illuminate\Auth\Access\AuthorizationException::class,
        \Illuminate\Auth\AuthenticationException::class,
        \Illuminate\Database\Eloquent\ModelNotFoundException::class,
        \Illuminate\Database\MultipleRecordsFoundException::class,
        \Illuminate\Database\RecordsNotFoundException::class,
        \Illuminate\Http\Exceptions\HttpResponseException::class,
        \Illuminate\Http\Exceptions\PostTooLargeException::class,
        \Illuminate\Session\TokenMismatchException::class,
        \Illuminate\Validation\ValidationException::class,
    ];

    public function handle(Throwable $e): void
    {
        Recorder::quiet(function () use ($e): void {
            $file = (string) $e->getFile();
            $line = (int) $e->getLine();

            app(Recorder::class)->record(new Entry(
                type: Entry::TYPE_EXCEPTION,
                name: get_class($e),
                status: $this->wasHandled($e) ? 'handled' : 'unhandled',
                payload: [
                    'message' => substr((string) $e->getMessage(), 0, 2000),
                    'file' => $file,
                    'line' => $line,
                    'code' => $e->getCode(),
                    'trace' => $this->frames($e),
                ],
            ));
        });
    }

    private function wasHandled(Throwable $e): bool
    {
        foreach (self::HANDLED as $class) {
            if ($e instanceof $class) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function frames(Throwable $e): array
    {
        return array_map(
            fn (array $frame): array => [
                'class' => $frame['class'] ?? null,
                'function' => $frame['function'] ?? null,
                'file' => $frame['file'] ?? null,
                'line' => $frame['line'] ?? null,
                'is_app' => isset($frame['file']) && $this->isAppFrame((string) $frame['file']),
            ],
            array_slice($e->getTrace(), 0, 30),
        );
    }

    private function isAppFrame(string $file): bool
    {
        return str_starts_with($file, base_path())
            && ! str_starts_with($file, base_path('vendor').DIRECTORY_SEPARATOR)
            && $file !== base_path('vendor');
    }
}
