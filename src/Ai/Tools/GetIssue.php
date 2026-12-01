<?php

namespace Kalahroudi\Watch\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Kalahroudi\Watch\Storage\Models\Issue;

final class GetIssue implements Tool
{
    public function description(): string
    {
        return 'Get a single Watch issue by its number, including its AI analysis, status, priority, '
            .'occurrence counts and the trace id of its most recent occurrence. Returns compact JSON.';
    }

    public function handle(Request $request): string
    {
        $data = $request->validate([
            'number' => ['required', 'integer', 'min:1'],
        ]);

        $issue = Issue::query()->where('number', (int) $data['number'])->first();

        if ($issue === null) {
            return (string) json_encode(['error' => 'Issue not found.']);
        }

        return (string) $issue->toJson(JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'number' => $schema->integer()->description('The numeric issue number, e.g. 7 for WATCH-7.')->required(),
        ];
    }
}
