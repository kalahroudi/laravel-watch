<x-watch::page>
    @php($issue = $this->issue())
    @php($aiEnabled = config('watch.ai.enabled', true) && class_exists(\Laravel\Ai\Ai::class))

    @if ($issue === null)
        <x-watch::panel>
            <x-watch::empty-state message="Issue not found." hint="Pick an issue from the list."/>
        </x-watch::panel>
    @else
        <div class="detail-col">
            <x-watch::panel class="detail-head">
                <div class="detail-actions">
                    <span class="mono muted">{{ $issue->displayNumber() }}</span>
                    <x-watch::tag :label="strtoupper($issue->type)" :tone="$issue->type"/>
                    @if ($issue->status !== 'open')
                        <x-watch::tag :label="ucfirst($issue->status)" tone="status"/>
                    @endif
                    <div class="detail-buttons">
                        <input type="text"
                               class="input input-assign"
                               placeholder="Assign: name"
                               wire:model.live.debounce.500ms="assignee"
                               wire:change="saveAssignee"
                               aria-label="Assignee">
                        <select class="input input-priority" wire:model.live="priority" wire:change="savePriority" aria-label="Priority">
                            <option value="high">High priority</option>
                            <option value="medium">Medium priority</option>
                            <option value="low">Low priority</option>
                        </select>
                        @if ($issue->status === 'open')
                            <button type="button" class="btn btn-accent" wire:click="resolve">Resolve</button>
                            <button type="button" class="btn btn-ghost" wire:click="ignore">Ignore</button>
                        @else
                            <button type="button" class="btn btn-ghost" wire:click="reopen">Reopen</button>
                        @endif
                    </div>
                </div>

                <h2 class="detail-title">{{ $issue->title }}</h2>

                <div class="detail-meta">
                    <span>First seen {{ $this->ago($issue->first_seen_at) }}</span>
                    <span>Last seen {{ $this->ago($issue->last_seen_at) }}</span>
                    <span>{{ number_format($issue->occurrences) }} events</span>
                    <span>{{ number_format($issue->users) }} users</span>
                    @if ($this->where !== '')
                        <span class="mono">{{ $this->where }}</span>
                    @endif
                </div>

                @if ($this->series() !== [])
                    <x-watch::sparkline :values="$this->series()"/>
                @endif
            </x-watch::panel>

            <x-watch::ai-card title="AI root-cause analysis"
                              :meta="isset($issue->ai_analysis['model']) ? 'TriageAgent · '.$issue->ai_analysis['model'] : null">
                @if ($aiEnabled === false)
                    <p class="ai-muted">Watch AI is disabled — install <span class="mono">laravel/ai</span> or set <span class="mono">WATCH_AI_ENABLED=true</span> to triage this issue.</p>
                @elseif ($issue->ai_analysis !== null)
                    @php($analysis = $issue->ai_analysis)
                    <p class="ai-body">{{ $analysis['root_cause'] ?? '' }}</p>
                    @if (($analysis['fix'] ?? '') !== '')
                        <pre class="mono code-block">{{ $analysis['fix'] }}</pre>
                    @endif
                    <div class="ai-meta">
                        confidence {{ number_format(($analysis['confidence'] ?? 0) * 100) }}% · {{ number_format(($analysis['input_tokens'] ?? 0) + ($analysis['output_tokens'] ?? 0)) }} tokens
                    </div>
                @elseif ($this->aiHint !== null)
                    <p class="ai-muted">{{ $this->aiHint }}</p>
                @endif

                @if ($aiEnabled && $this->aiHint !== null && $issue->ai_analysis !== null)
                    <p class="ai-muted">{{ $this->aiHint }}</p>
                @endif

                <div class="ai-actions">
                    <button type="button" class="btn btn-ai" wire:click="analyse" wire:loading.attr="disabled" wire:target="analyse">
                        {{ $issue->ai_analysis === null ? 'Analyse with AI' : 'Regenerate analysis' }}
                    </button>
                    <span class="wire-loading" wire:loading wire:target="analyse">Analysing…</span>
                </div>
            </x-watch::ai-card>

            @if ($this->exceptionMessage !== null || $this->frames() !== [])
                <x-watch::panel title="Stack trace">
                    @if ($this->exceptionMessage !== null)
                        <p class="mono exception-message">{{ $this->exceptionMessage }}</p>
                    @endif
                    @foreach ($this->frames() as $frame)
                        <div class="frame {{ $frame['app'] ? 'app' : '' }}">
                            <span class="mono frame-fn">{{ $frame['fn'] }}</span>
                            <span class="mono muted frame-at">{{ $frame['at'] }}</span>
                        </div>
                    @endforeach
                </x-watch::panel>
            @endif

            <x-watch::panel title="Activity">
                <div class="activity">
                    <div class="activity-system muted">
                        Watch opened this issue {{ $this->ago($issue->first_seen_at) }} · {{ number_format($issue->occurrences) }} occurrences recorded
                    </div>
                    @foreach ($this->comments() as $comment)
                        <div class="comment">
                            <span class="comment-author">{{ $comment->author }}</span>
                            <span class="muted"> · {{ $this->ago(strtotime($comment->created_at) * 1000) }}</span>
                            <div class="comment-body">{{ $comment->body }}</div>
                        </div>
                    @endforeach
                    <label class="muted" for="watch-comment">Add a comment</label>
                    <textarea id="watch-comment" rows="2" class="input textarea" wire:model="comment"
                              placeholder="What did you find out?"></textarea>
                    <div class="comment-actions">
                        <button type="button" class="btn btn-accent" wire:click="addComment" wire:loading.attr="disabled" wire:target="addComment">Comment</button>
                    </div>
                </div>
            </x-watch::panel>
        </div>
    @endif
</x-watch::page>
