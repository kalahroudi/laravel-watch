<?php

namespace Kalahroudi\Watch\Livewire;

use Illuminate\Support\Collection;
use Kalahroudi\Watch\Issues\Fingerprint;
use Kalahroudi\Watch\Livewire\Concerns\ListensForRefresh;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Storage\Models\Event;
use Kalahroudi\Watch\Storage\Models\Issue;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

final class TraceShow extends Page
{
    use ListensForRefresh;

    #[Url]
    public string $period = '24h';

    public string $traceId = '';

    public function mount(string $traceId): void
    {
        $this->traceId = $traceId;
    }

    protected function viewName(): string
    {
        return 'watch::livewire.trace-show';
    }

    protected function title(): string
    {
        return 'Trace';
    }

    protected function back(): ?array
    {
        $root = $this->root();

        $type = $root?->type ?? Entry::TYPE_REQUEST;
        $label = match ($type) {
            Entry::TYPE_JOB => 'Jobs',
            Entry::TYPE_COMMAND => 'Commands',
            Entry::TYPE_SCHEDULED_TASK => 'Scheduled tasks',
            default => 'Requests',
        };

        return ['href' => route('watch.events', ['type' => $type]), 'label' => $label];
    }

    /**
     * @return array<string, mixed>
     */
    protected function viewData(): array
    {
        $root = $this->root();

        return [
            'found' => $root !== null,
            'rootName' => (string) ($root?->name ?? $this->traceId),
            'rootStatus' => $root?->status,
            'traceShort' => $this->shortTrace($this->traceId),
            'traceDate' => $this->clock($root?->occurred_at),
        ];
    }

    /**
     * @return Collection<int, Event>
     */
    #[Computed]
    public function events(): Collection
    {
        return Event::query()
            ->where('trace_id', $this->traceId)
            ->orderBy('offset_ms')
            ->orderBy('id')
            ->limit(500)
            ->get();
    }

    #[Computed]
    public function root(): ?Event
    {
        $events = $this->events();

        return $events->first(fn (Event $event): bool => in_array($event->type, [
            Entry::TYPE_REQUEST,
            Entry::TYPE_JOB,
            Entry::TYPE_COMMAND,
            Entry::TYPE_SCHEDULED_TASK,
        ], true)) ?? $events->first();
    }

    #[Computed]
    public function totalMs(): float
    {
        $root = $this->root();

        if ($root?->duration_ms !== null) {
            return max(1.0, (float) $root->duration_ms);
        }

        $latest = $this->events()
            ->map(fn (Event $event): float => (float) $event->offset_ms + (float) ($event->duration_ms ?? 0))
            ->max();

        return max(1.0, (float) $latest);
    }

    /**
     * Timeline rows: label, kind, indentation and bar geometry as
     * percentages of the root duration.
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function spans(): array
    {
        $total = $this->totalMs();
        $root = $this->root();

        $spans = [];

        foreach ($this->events() as $event) {
            if ($event->is($root)) {
                continue;
            }

            $offset = max(0.0, (float) ($event->offset_ms ?? 0));
            $duration = max(0.0, (float) ($event->duration_ms ?? 0));

            $spans[] = [
                'kind' => $this->kind($event),
                'label' => $this->label($event),
                'indent' => 1,
                'left' => min(100, $offset / $total * 100),
                'width' => max(0.3, min(100, $duration / $total * 100)),
                'duration' => $this->fmtMs($duration === 0.0 ? null : $duration),
            ];
        }

        return $spans;
    }

    /**
     * @return list<array{k: string, v: string}>
     */
    #[Computed]
    public function facts(): array
    {
        $root = $this->root();

        if ($root === null) {
            return [];
        }

        $queries = $this->events()->filter(fn (Event $event): bool => $event->type === Entry::TYPE_QUERY);
        $queryMs = $queries->sum(fn (Event $event): float => (float) ($event->duration_ms ?? 0));

        $facts = [
            ['k' => 'Duration', 'v' => $this->fmtMs((float) ($root->duration_ms ?? $this->totalMs()))],
            ['k' => 'Queries', 'v' => $queries->isEmpty() ? '0' : $queries->count().' · '.$this->fmtMs((float) $queryMs)],
        ];

        $peakMemory = $root->payload['peak_memory'] ?? null;

        if ($peakMemory !== null) {
            $facts[] = ['k' => 'Peak memory', 'v' => $this->fmtNumber((float) $peakMemory / 1024 / 1024).' MB'];
        }

        if ($root->user_id !== null && $root->user_id !== '') {
            $facts[] = ['k' => 'User', 'v' => '#'.$root->user_id];
        }

        $facts[] = ['k' => 'Server', 'v' => (string) ($root->server !== '' ? $root->server : 'unknown')];

        if ($root->deploy !== null && $root->deploy !== '') {
            $facts[] = ['k' => 'Deploy', 'v' => $root->deploy];
        }

        return $facts;
    }

    /**
     * @return list<string>
     */
    #[Computed]
    public function ticks(): array
    {
        $total = $this->totalMs();

        return array_map(fn (float $fraction): string => $this->fmtMs($total * $fraction), [0.0, 0.25, 0.5, 0.75, 1.0]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function exceptions(): array
    {
        return $this->events()
            ->filter(fn (Event $event): bool => $event->type === Entry::TYPE_EXCEPTION)
            ->map(function (Event $event): array {
                $fingerprint = Fingerprint::exception(
                    $event->name,
                    (string) ($event->payload['file'] ?? ''),
                    (int) ($event->payload['line'] ?? 0),
                );

                $issue = Issue::query()->where('fingerprint', $fingerprint)->first(['number']);

                return [
                    'class' => basename(str_replace('\\', '/', $event->name)),
                    'message' => (string) ($event->payload['message'] ?? ''),
                    'unhandled' => $event->status === 'unhandled',
                    'issueNumber' => $issue?->number,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return list<array{t: string, lvl: string, lvlClass: string, msg: string}>
     */
    #[Computed]
    public function logs(): array
    {
        return $this->events()
            ->filter(fn (Event $event): bool => $event->type === Entry::TYPE_LOG)
            ->map(fn (Event $event): array => [
                't' => '+'.number_format((float) ($event->offset_ms ?? 0) / 1000, 3).'s',
                'lvl' => strtoupper((string) ($event->status ?? 'info')),
                'lvlClass' => 'log-'.match ((string) ($event->status ?? 'info')) {
                    'warning', 'notice', 'critical', 'alert' => 'warn',
                    'error', 'emergency' => 'error',
                    default => 'info',
                },
                'msg' => mb_substr($event->name, 0, 200),
            ])
            ->values()
            ->all();
    }

    private function kind(Event $event): string
    {
        return match ($event->type) {
            Entry::TYPE_REQUEST => 'REQUEST',
            Entry::TYPE_QUERY => 'QUERY',
            Entry::TYPE_CACHE => 'CACHE',
            Entry::TYPE_OUTGOING_REQUEST => 'HTTP',
            Entry::TYPE_JOB => 'JOB',
            Entry::TYPE_AI => 'AI',
            Entry::TYPE_EXCEPTION => 'EXCEPTION',
            Entry::TYPE_MAIL => 'MAIL',
            Entry::TYPE_NOTIFICATION => 'NOTIF',
            Entry::TYPE_LOG => 'LOG',
            Entry::TYPE_COMMAND => 'COMMAND',
            Entry::TYPE_SCHEDULED_TASK => 'TASK',
            default => 'EVENT',
        };
    }

    private function label(Event $event): string
    {
        $status = (string) ($event->status ?? '');

        return match ($event->type) {
            Entry::TYPE_CACHE, Entry::TYPE_MAIL, Entry::TYPE_NOTIFICATION, Entry::TYPE_OUTGOING_REQUEST => $status !== '' ? $status.'  '.$event->name : $event->name,
            Entry::TYPE_JOB => $status === 'queued' ? 'queued  '.$event->name : $event->name,
            Entry::TYPE_EXCEPTION => basename(str_replace('\\', '/', $event->name)).' '.($event->payload['code'] ?? ''),
            Entry::TYPE_AI => $this->aiLabel($event),
            default => $event->name,
        };
    }

    private function aiLabel(Event $event): string
    {
        $label = basename(str_replace('\\', '/', $event->name));

        $model = (string) ($event->payload['model'] ?? '');

        if ($model !== '') {
            $label .= ' · '.$model;

            $tokens = (int) ($event->payload['input_tokens'] ?? 0) + (int) ($event->payload['output_tokens'] ?? 0);

            if ($tokens > 0) {
                $label .= ' · '.$this->fmtNumber($tokens).' tok';
            }
        }

        return $label;
    }
}
