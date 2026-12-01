<x-watch::page>
    <div class="filters">
        <input type="search"
               placeholder="Search issues, routes, exceptions…"
               class="input input-search"
               wire:model.live.debounce.300ms="search"
               aria-label="Search issues">
        <select class="input" wire:model.live="status" aria-label="Status">
            <option value="open">Open</option>
            <option value="resolved">Resolved</option>
            <option value="ignored">Ignored</option>
            <option value="all">All statuses</option>
        </select>
        <select class="input" wire:model.live="type" aria-label="Type">
            <option value="">All types</option>
            <option value="exception">Exception</option>
            <option value="performance">Performance</option>
            <option value="job">Job</option>
            <option value="query">Query</option>
        </select>
    </div>

    <div class="issues-layout">
        <section class="panel issue-list" aria-label="Issue list">
            @if ($this->issues()->isEmpty())
                <x-watch::empty-state
                    message="{{ $search === '' && $type === '' ? 'No issues recorded yet. Failures and slow paths become issues automatically.' : 'No issues match these filters.' }}"/>
            @else
                @foreach ($this->issues() as $issue)
                    <button type="button" wire:click="select({{ $issue->id }})"
                            class="issue-item {{ $selected === $issue->id ? 'active' : '' }}">
                        <div class="issue-item-top">
                            <span class="mono issue-id">{{ $issue->displayNumber() }}</span>
                            <x-watch::tag :label="strtoupper($issue->type)" :tone="$issue->type"/>
                            <span class="muted issue-when">{{ $this->ago($issue->last_seen_at) }}</span>
                        </div>
                        <div class="issue-item-title">{{ $issue->title }}</div>
                        <div class="issue-item-meta">
                            <span>{{ number_format($issue->occurrences) }} events</span>
                            <span>{{ number_format($issue->users) }} users</span>
                            <span>{{ $issue->assignee ?? 'Unassigned' }}</span>
                        </div>
                    </button>
                @endforeach
            @endif
        </section>

        <section class="issue-detail" aria-label="Issue detail">
            @if ($selected !== null)
                <livewire:watch.issue-show :number="$selected" :key="'issue-'.$selected"/>
            @else
                <x-watch::panel>
                    <x-watch::empty-state message="Select an issue to see its detail."/>
                </x-watch::panel>
            @endif
        </section>
    </div>
</x-watch::page>
