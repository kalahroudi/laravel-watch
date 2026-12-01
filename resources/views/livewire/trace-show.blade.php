<x-watch::page>
    @if (! $found)
        <x-watch::panel>
            <x-watch::empty-state message="Trace not found." hint="The trace may have been pruned — check a recent occurrence instead."/>
        </x-watch::panel>
    @else
        <div class="trace-header">
            @if ($rootStatus !== null)
                <span class="badge-status {{ str_starts_with((string) $rootStatus, '5') || in_array((string) $rootStatus, ['failed', 'unhandled'], true) || (is_numeric($rootStatus) && (int) $rootStatus !== 0 && (int) $rootStatus < 100) ? 'badge-error' : (str_starts_with((string) $rootStatus, '4') || in_array((string) $rootStatus, ['released', 'skipped'], true) ? 'badge-warn' : 'badge-ok') }}">{{ $rootStatus }}</span>
            @endif
            <h1 class="mono">{{ $rootName }}</h1>
            <span class="muted">{{ $traceDate }} · trace {{ $traceShort }}</span>
        </div>

        <section class="fact-grid" aria-label="Request summary">
            @foreach ($this->facts() as $fact)
                <div class="fact">
                    <span class="fact-key">{{ $fact['k'] }}</span>
                    <span class="mono fact-value">{{ $fact['v'] }}</span>
                </div>
            @endforeach
        </section>

        <x-watch::panel title="Timeline">
            <div class="timeline">
                <div class="tl-grid tl-head mono">
                    <span>EVENT</span>
                    <div class="tl-axis">
                        @foreach ($this->ticks() as $tick)
                            <span>{{ $tick }}</span>
                        @endforeach
                    </div>
                    <span class="num">DURATION</span>
                </div>

                @php($root = $this->root())
                <div class="tl-grid tl-row">
                    <div class="tl-label">
                        <span class="kind kind-REQUEST">REQUEST</span>
                        <span class="mono tl-name">{{ $rootName }}</span>
                    </div>
                    <div class="tl-track"><div class="tl-bar bar-REQUEST" style="left: 0%; width: 100%;"></div></div>
                    <span class="mono tl-duration">{{ $this->fmtMs($this->totalMs()) }}</span>
                </div>

                @foreach ($this->spans() as $span)
                    <div class="tl-grid tl-row">
                        <div class="tl-label">
                            <span class="kind kind-{{ $span['kind'] }}">{{ $span['kind'] }}</span>
                            <span class="mono tl-name" style="padding-left: {{ $span['indent'] * 14 }}px;">{{ $span['label'] }}</span>
                        </div>
                        <div class="tl-track">
                            <div class="tl-bar bar-{{ $span['kind'] }}" style="left: {{ round($span['left'], 2) }}%; width: {{ round($span['width'], 2) }}%;"></div>
                        </div>
                        <span class="mono tl-duration">{{ $span['duration'] }}</span>
                    </div>
                @endforeach
            </div>
        </x-watch::panel>

        <div class="grid-2">
            @if ($this->exceptions() !== [])
                @foreach ($this->exceptions() as $exception)
                    <x-watch::panel :class="$exception['unhandled'] ? 'panel-exception' : 'panel-exception panel-exception-handled'"
                                    title="{{ $exception['unhandled'] ? 'Unhandled exception' : 'Handled exception' }}">
                        <div class="mono exception-message">
                            {{ $exception['class'] }}<br>{{ $exception['message'] }}
                        </div>
                        @if ($exception['issueNumber'] !== null)
                            <a href="{{ route('watch.issues.show', ['number' => $exception['issueNumber']]) }}" class="issue-link">
                                Open issue {{ config('watch.issue_prefix', 'WATCH') }}-{{ $exception['issueNumber'] }} &rarr;
                            </a>
                        @endif
                    </x-watch::panel>
                @endforeach
            @endif

            <x-watch::panel title="Logs in this trace">
                @if ($this->logs() === [])
                    <p class="panel-empty">No log entries recorded in this trace.</p>
                @else
                    @foreach ($this->logs() as $log)
                        <div class="mono log-row">
                            <span class="muted">{{ $log['t'] }}</span>
                            <span class="{{ $log['lvlClass'] }}">{{ $log['lvl'] }}</span>
                            <span class="log-msg">{{ $log['msg'] }}</span>
                        </div>
                    @endforeach
                @endif
            </x-watch::panel>
        </div>
    @endif
</x-watch::page>
