<?php

namespace Kalahroudi\Watch\Recorder;

use Illuminate\Support\Str;

final class Trace
{
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly int $startedAtNanos,
        public readonly bool $sampled = true,
    ) {}

    public static function start(string $type, bool $sampled = true): self
    {
        return new self(
            id: Str::ulid(),
            type: $type,
            startedAtNanos: hrtime(true),
            sampled: $sampled,
        );
    }

    public function elapsedMs(): float
    {
        return (hrtime(true) - $this->startedAtNanos) / 1e6;
    }
}
