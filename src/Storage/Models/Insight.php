<?php

namespace Kalahroudi\Watch\Storage\Models;

final class Insight extends Model
{
    protected $table = 'watch_insights';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
        ];
    }
}
