<?php

namespace Kalahroudi\Watch\Ai\Agents;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

final class DigestAgent implements Agent
{
    use Promptable;

    public function instructions(): string
    {
        return 'You are the monitoring assistant of a Laravel app. '
            .'You receive a JSON health summary for a time window: request counts and latency, '
            .'exceptions, job throughput and failures, affected users, top issues and AI spend. '
            .'Write a short health digest (at most 120 words) as plain text: overall health, '
            .'what changed versus the previous window, the issues that deserve attention first '
            .'and anything anomalous. No markdown, no lists.';
    }
}
