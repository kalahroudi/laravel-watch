<?php

namespace Kalahroudi\Watch\Ai\Agents;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;
use Kalahroudi\Watch\Ai\Tools\GetIssue;
use Kalahroudi\Watch\Ai\Tools\GetMetrics;
use Kalahroudi\Watch\Ai\Tools\GetTrace;
use Kalahroudi\Watch\Ai\Tools\QueryEvents;

final class AskWatchAgent implements Agent, HasTools
{
    use Promptable;

    public function instructions(): string
    {
        return 'You answer questions about what the monitored Laravel app did recently. '
            .'Use the provided tools to inspect stored events, traces, issues and metrics '
            .'before answering; do not invent data you did not retrieve. '
            .'Be concise and factual, and mention concrete numbers, issue numbers and trace ids.';
    }

    public function tools(): iterable
    {
        return [
            new QueryEvents,
            new GetTrace,
            new GetIssue,
            new GetMetrics,
        ];
    }
}
