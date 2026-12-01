<?php

namespace Kalahroudi\Watch\Broadcasting;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class EventsIngested implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array<string, int>  $counts
     */
    public function __construct(
        public readonly array $counts,
        public readonly string $traceId = '',
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('watch.dashboard');
    }

    public function broadcastAs(): string
    {
        return 'events.ingested';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'counts' => $this->counts,
            'trace_id' => $this->traceId,
        ];
    }
}
