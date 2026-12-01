<?php

namespace Kalahroudi\Watch\Issues\Events;

use Kalahroudi\Watch\Storage\Models\Issue;

final class IssueRegressed
{
    public function __construct(public readonly Issue $issue) {}
}
