<?php

namespace Kalahroudi\Watch\Tests\Support;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

final class PlainAgent implements Agent
{
    use Promptable;

    public function instructions(): string
    {
        return 'You are a plain test agent.';
    }
}
