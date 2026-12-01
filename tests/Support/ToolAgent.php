<?php

namespace Kalahroudi\Watch\Tests\Support;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;

final class ToolAgent implements Agent, HasTools
{
    use Promptable;

    public function instructions(): string
    {
        return 'You are a test agent.';
    }

    public function tools(): iterable
    {
        return [new EchoTool];
    }
}
