<?php

namespace Kalahroudi\Watch\Storage\Models;

final class Issue extends Model
{
    protected $table = 'watch_issues';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'first_seen_at' => 'integer',
            'last_seen_at' => 'integer',
            'occurrences' => 'integer',
            'users' => 'integer',
            'ai_analysis' => 'array',
            'resolved_at' => 'datetime',
        ];
    }

    public function displayNumber(): string
    {
        return config('watch.issue_prefix', 'WATCH').'-'.$this->number;
    }
}
