<?php

namespace Kalahroudi\Watch\Listeners;

use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\EmbeddingsGenerated;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\ToolInvoked;
use Kalahroudi\Watch\Ai\Costs;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Recorder\Recorder;

final class RecordAi
{
    /** @var array<string, int> hrtime nanos keyed by invocation id */
    private static array $started = [];

    public function handle(object $event): void
    {
        Recorder::quiet(function () use ($event): void {
            match (true) {
                $event instanceof PromptingAgent => $this->prompting($event),
                $event instanceof AgentPrompted => $this->prompted($event),
                $event instanceof AgentFailed => $this->failed($event),
                $event instanceof ToolInvoked => $this->tool($event),
                $event instanceof EmbeddingsGenerated => $this->embeddings($event),
                default => null,
            };
        });
    }

    private function prompting(PromptingAgent $event): void
    {
        self::$started[$event->invocationId] = hrtime(true);
    }

    private function prompted(AgentPrompted $event): void
    {
        $startedNanos = self::$started[$event->invocationId] ?? null;
        unset(self::$started[$event->invocationId]);

        $agent = get_class($event->prompt->agent);
        $usage = $event->response?->usage;
        $meta = $event->response?->meta;

        $inputTokens = $usage?->inputTokens ?? 0;
        $outputTokens = $usage?->outputTokens ?? 0;

        app(Recorder::class)->record(new Entry(
            type: Entry::TYPE_AI,
            name: substr($agent, 0, 255),
            status: 'ok',
            durationMs: $startedNanos !== null ? (hrtime(true) - $startedNanos) / 1e6 : null,
            payload: [
                'provider' => $meta?->provider,
                'model' => $meta?->model,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'cache_read_input_tokens' => $usage?->cacheReadInputTokens,
                'reasoning_tokens' => $usage?->reasoningTokens,
                'cost_usd' => Costs::usd($meta?->model, $inputTokens, $outputTokens),
                'invocation_id' => $event->invocationId,
            ],
        ));
    }

    private function failed(AgentFailed $event): void
    {
        $startedNanos = self::$started[$event->invocationId] ?? null;
        unset(self::$started[$event->invocationId]);

        $agent = get_class($event->prompt->agent);

        app(Recorder::class)->record(new Entry(
            type: Entry::TYPE_AI,
            name: substr($agent, 0, 255),
            status: 'failed',
            durationMs: $startedNanos !== null ? (hrtime(true) - $startedNanos) / 1e6 : null,
            payload: [
                'exception' => get_class($event->exception),
                'message' => substr((string) $event->exception->getMessage(), 0, 2000),
                'invocation_id' => $event->invocationId,
            ],
        ));
    }

    private function tool(ToolInvoked $event): void
    {
        app(Recorder::class)->record(new Entry(
            type: Entry::TYPE_AI,
            name: substr('tool:'.get_class($event->tool), 0, 255),
            status: 'ok',
            durationMs: (float) $event->time,
            payload: [
                'invocation_id' => $event->invocationId,
                'tool_invocation_id' => $event->toolInvocationId,
            ],
        ));
    }

    private function embeddings(EmbeddingsGenerated $event): void
    {
        $usage = $event->response?->usage;
        $meta = $event->response?->meta;

        $inputTokens = $usage?->inputTokens ?? 0;
        $outputTokens = $usage?->outputTokens ?? 0;

        app(Recorder::class)->record(new Entry(
            type: Entry::TYPE_AI,
            name: substr('embeddings:'.$event->model, 0, 255),
            status: 'ok',
            payload: [
                'provider' => $meta?->provider ?? get_class($event->provider),
                'model' => $event->model,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'cost_usd' => Costs::usd($event->model, $inputTokens, $outputTokens),
                'invocation_id' => $event->invocationId,
            ],
        ));
    }
}
