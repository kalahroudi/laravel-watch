<?php

namespace Kalahroudi\Watch\Storage\Models;

final class Event extends Model
{
    protected $table = 'watch_events';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'duration_ms' => 'float',
            'offset_ms' => 'float',
            'occurred_at' => 'integer',
        ];
    }
}
