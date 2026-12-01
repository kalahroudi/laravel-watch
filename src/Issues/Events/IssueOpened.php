<?php

namespace Kalahroudi\Watch\Issues\Events;

use Kalahroudi\Watch\Storage\Models\Issue;

final class IssueOpened
{
    public function __construct(public readonly Issue $issue) {}
}
