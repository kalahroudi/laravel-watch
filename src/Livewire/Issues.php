<?php

namespace Kalahroudi\Watch\Livewire;

use Illuminate\Support\Collection;
use Kalahroudi\Watch\Livewire\Concerns\ListensForRefresh;
use Kalahroudi\Watch\Storage\Models\Issue;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

final class Issues extends Page
{
    use ListensForRefresh;

    #[Url(history: true)]
    public string $status = 'open';

    public string $type = '';

    public string $search = '';

    public ?int $selected = null;

    protected function viewName(): string
    {
        return 'watch::livewire.issues';
    }

    protected function title(): string
    {
        return 'Issues';
    }

    /**
     * @return array<string, mixed>
     */
    protected function viewData(): array
    {
        return ['totalIssues' => $this->issues()->count()];
    }

    /**
     * @return Collection<int, Issue>
     */
    #[Computed]
    public function issues(): Collection
    {
        $query = Issue::query()
            ->orderByDesc('last_seen_at')
            ->limit(50);

        if ($this->status !== 'all') {
            $query->where('status', $this->status);
        }

        if ($this->type !== '') {
            $query->where('type', $this->type);
        }

        if ($this->search !== '') {
            $query->where(function ($query): void {
                $query->where('title', 'like', '%'.$this->search.'%')
                    ->orWhere('assignee', 'like', '%'.$this->search.'%');
            });
        }

        $issues = $query->get();

        if ($this->selected === null) {
            $this->selected = $issues->first()?->id;
        }

        return $issues;
    }

    public function select(int $id): void
    {
        $this->selected = $id;
    }
}
