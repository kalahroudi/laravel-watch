<?php

namespace Kalahroudi\Watch\Livewire;

use Illuminate\Support\Collection;
use Kalahroudi\Watch\Livewire\Concerns\ListensForRefresh;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Storage\Metrics;
use Kalahroudi\Watch\Storage\Models\Event;
use Livewire\Attributes\Computed;

final class Events extends Page
{
    use ListensForRefresh;

    public string $type = Entry::TYPE_QUERY;

    public ?int $selected = null;

    public function mount(string $type): void
    {
        if (! in_array($type, Entry::TYPES, true)) {
            abort(404);
        }

        $this->type = $type;
    }

    protected function viewName(): string
    {
        return 'watch::livewire.events';
    }

    protected function title(): string
    {
        return $this->typeLabel($this->type);
    }

    /**
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function groups(): array
    {
        return $this->metrics()->groups($this->type, $this->period);
    }

    /**
     * Recent occurrences of the selected group, newest first.
     *
     * @return Collection<int, Event>
     */
    #[Computed]
    public function occurrences(): Collection
    {
        if ($this->selected === null) {
            return collect();
        }

        $group = $this->groups()[$this->selected] ?? null;

        if ($group === null) {
            return collect();
        }

        return Event::query()
            ->where('type', $this->type)
            ->where('name', $group['name'])
            ->orderByDesc('occurred_at')
            ->limit(12)
            ->get(['trace_id', 'name', 'status', 'duration_ms', 'occurred_at']);
    }

    public function select(int $index): void
    {
        $this->selected = $this->selected === $index ? null : $index;

        unset($this->occurrences);
    }

    /**
     * Tag tone for an occurrence's status, per event type.
     */
    public function statusTone(Event $event): string
    {
        $status = (string) ($event->status ?? '');

        if ($status === '' || $status === 'null') {
            return 'muted';
        }

        if (Metrics::isFailure($event->type, $status)) {
            return 'error';
        }

        return match ($event->type) {
            Entry::TYPE_REQUEST => str_starts_with($status, '4') ? 'warn' : 'ok',
            Entry::TYPE_CACHE => $status,
            default => 'ok',
        };
    }
}
