<div class="ask-root">
    <div class="ask-head">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#A99BFF" stroke-width="2" aria-hidden="true"><path d="M12 3l1.8 4.7L18.5 9.5l-4.7 1.8L12 16l-1.8-4.7L5.5 9.5l4.7-1.8z"></path></svg>
        <h2>Ask Watch</h2>
        <span class="mono ask-tools">tools: query_events · get_trace · get_issue · get_metrics</span>
    </div>

    <div class="ask-thread">
        @forelse ($messages as $message)
            @if ($message['role'] === 'user')
                <div class="ask-bubble ask-user">{{ $message['content'] }}</div>
            @else
                <div class="ask-bubble ask-answer">{{ $message['content'] }}</div>
            @endif
        @empty
            <p class="ask-empty muted">Ask anything about what this app did: requests, jobs, errors, costs.</p>
        @endforelse

        @if ($error !== null)
            <p class="ai-muted">{{ $error }}</p>
        @endif
    </div>

    <div class="ask-chips">
        @foreach ($this->presets() as $index => $preset)
            <button type="button" class="chip" wire:click="askPreset({{ $index }})">{{ $preset }}</button>
        @endforeach
    </div>

    <form class="ask-form" wire:submit="ask">
        <label class="visually-hidden" for="watch-ask-input">Ask a question about your app</label>
        <input id="watch-ask-input" type="text" class="input ask-input" placeholder="Ask about requests, jobs, errors, costs…"
               wire:model="question" autocomplete="off">
        <button type="submit" class="btn btn-accent btn-ask" wire:loading.attr="disabled" wire:target="ask">
            <span wire:loading.remove wire:target="ask">Ask</span>
            <span wire:loading wire:target="ask">…</span>
        </button>
    </form>
</div>
