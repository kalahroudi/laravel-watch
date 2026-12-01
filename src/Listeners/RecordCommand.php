<?php

namespace Kalahroudi\Watch\Listeners;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Recorder\Recorder;

final class RecordCommand
{
    public function handle(object $event): void
    {
        Recorder::quiet(function () use ($event): void {
            if (! $event instanceof CommandStarting && ! $event instanceof CommandFinished) {
                return;
            }

            $name = $event->command;

            if ($this->ignored($name)) {
                return;
            }

            $recorder = app(Recorder::class);

            if ($event instanceof CommandStarting) {
                $recorder->start('command');

                return;
            }

            $recorder->record(new Entry(
                type: Entry::TYPE_COMMAND,
                name: $name,
                status: (string) $event->exitCode,
                durationMs: $recorder->current()?->elapsedMs(),
            ));

            $recorder->end();
            $recorder->flush();
        });
    }

    private function ignored(string $name): bool
    {
        if (str_starts_with($name, 'watch:')) {
            return true;
        }

        return in_array($name, (array) config('watch.ignore_commands', []), true);
    }
}
