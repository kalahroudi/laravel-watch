<?php

namespace Kalahroudi\Watch\Tests\Support;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

final class EchoTool implements Tool
{
    public function description(): string
    {
        return 'Echoes its input.';
    }

    public function handle(Request $request): string
    {
        return 'echo';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
