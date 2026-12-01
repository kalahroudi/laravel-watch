<?php

namespace Kalahroudi\Watch\Storage\Models;

final class IssueComment extends Model
{
    protected $table = 'watch_issue_comments';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'issue_id' => 'integer',
        ];
    }
}
