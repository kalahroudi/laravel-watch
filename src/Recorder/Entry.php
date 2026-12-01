<?php

namespace Kalahroudi\Watch\Recorder;

final class Entry
{
    public const TYPE_REQUEST = 'request';

    public const TYPE_QUERY = 'query';

    public const TYPE_JOB = 'job';

    public const TYPE_CACHE = 'cache';

    public const TYPE_MAIL = 'mail';

    public const TYPE_NOTIFICATION = 'notification';

    public const TYPE_OUTGOING_REQUEST = 'outgoing_request';

    public const TYPE_COMMAND = 'command';

    public const TYPE_SCHEDULED_TASK = 'scheduled_task';

    public const TYPE_LOG = 'log';

    public const TYPE_EXCEPTION = 'exception';

    public const TYPE_AI = 'ai';

    public const TYPES = [
        self::TYPE_REQUEST,
        self::TYPE_QUERY,
        self::TYPE_JOB,
        self::TYPE_CACHE,
        self::TYPE_MAIL,
        self::TYPE_NOTIFICATION,
        self::TYPE_OUTGOING_REQUEST,
        self::TYPE_COMMAND,
        self::TYPE_SCHEDULED_TASK,
        self::TYPE_LOG,
        self::TYPE_EXCEPTION,
        self::TYPE_AI,
    ];

    public function __construct(
        public readonly string $type,
        public readonly string $name,
        public readonly ?string $status = null,
        public readonly ?float $durationMs = null,
        public readonly array $payload = [],
        public readonly ?string $groupHash = null,
        public readonly ?string $traceId = null,
        public readonly ?float $offsetMs = null,
        public readonly ?string $userId = null,
        public readonly ?string $server = null,
        public readonly ?string $deploy = null,
        public readonly ?int $occurredAt = null,
    ) {}

    /**
     * @param  array<string, mixed>  $overrides
     */
    public function with(array $overrides): self
    {
        return new self(...array_merge(get_object_vars($this), $overrides));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'trace_id' => $this->traceId,
            'type' => $this->type,
            'name' => $this->name,
            'group_hash' => $this->groupHash,
            'status' => $this->status,
            'duration_ms' => $this->durationMs,
            'offset_ms' => $this->offsetMs,
            'user_id' => $this->userId,
            'server' => $this->server,
            'deploy' => $this->deploy,
            'payload' => $this->payload,
            'occurred_at' => $this->occurredAt,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            type: (string) ($data['type'] ?? 'unknown'),
            name: (string) ($data['name'] ?? ''),
            status: isset($data['status']) ? (string) $data['status'] : null,
            durationMs: isset($data['duration_ms']) ? (float) $data['duration_ms'] : null,
            payload: is_array($data['payload'] ?? null) ? $data['payload'] : [],
            groupHash: isset($data['group_hash']) ? (string) $data['group_hash'] : null,
            traceId: isset($data['trace_id']) ? (string) $data['trace_id'] : null,
            offsetMs: isset($data['offset_ms']) ? (float) $data['offset_ms'] : null,
            userId: isset($data['user_id']) ? (string) $data['user_id'] : null,
            server: isset($data['server']) ? (string) $data['server'] : null,
            deploy: isset($data['deploy']) ? (string) $data['deploy'] : null,
            occurredAt: isset($data['occurred_at']) ? (int) $data['occurred_at'] : null,
        );
    }
}
