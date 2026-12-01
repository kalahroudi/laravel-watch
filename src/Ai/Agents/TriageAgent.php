<?php

namespace Kalahroudi\Watch\Ai\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;

final class TriageAgent implements Agent, HasStructuredOutput
{
    use Promptable;

    public function instructions(): string
    {
        return 'You are a senior Laravel engineer triaging a production issue. '
            .'You receive the issue title, the latest exception with stack frames, '
            .'the queries captured in the failing trace and a sample payload. '
            .'Identify the most likely root cause and describe the concrete fix, '
            .'referencing the actual classes, methods and queries from the data. '
            .'Reply with root_cause, fix (code allowed) and confidence between 0 and 1.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'root_cause' => $schema->string()->description('The most likely root cause of the issue.')->required(),
            'fix' => $schema->string()->description('The concrete fix, code allowed.')->required(),
            'confidence' => $schema->number()->description('Confidence in the diagnosis, between 0 and 1.')->required(),
        ];
    }
}
