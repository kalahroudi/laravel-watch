<x-watch::page>
    <div class="ai-layout">
        <section id="ask" class="ask" aria-label="Ask Watch">
            <livewire:watch.ask-watch/>
        </section>

        <section class="ai-usage" aria-label="AI usage">
            <div class="stat-grid">
                <x-watch::stat-card label="AI calls" :value="$this->fmtNumber($this->totals()['calls'])" delta="{{ $period }}"/>
                <x-watch::stat-card label="Tokens" :value="$this->fmtNumber($this->totals()['tokensIn'] + $this->totals()['tokensOut'])" delta="{{ $this->fmtNumber($this->totals()['tokensIn']) }} in · {{ $this->fmtNumber($this->totals()['tokensOut']) }} out"/>
                <x-watch::stat-card label="Spend" :value="$this->fmtUsd($this->totals()['cost'])" delta="{{ $this->budgetPct() !== null ? $this->budgetPct().'% of daily budget' : 'no budget set' }}"/>
                <x-watch::stat-card label="Failures" :value="$this->fmtPct($this->totals()['failurePct'])" delta="{{ number_format($this->totals()['errors']) }} failed calls"/>
            </div>

            <x-watch::panel title="Agents">
                @if ($this->agents() === [])
                    <x-watch::empty-state message="No AI activity recorded in this period." hint="Agent calls are recorded automatically when laravel/ai runs."/>
                @else
                    <div class="tbl-wrap">
                        <table class="tbl">
                            <thead>
                            <tr>
                                <th>Agent</th>
                                <th>Model</th>
                                <th class="num">Calls</th>
                                <th class="num">Tokens in/out</th>
                                <th class="num">P95</th>
                                <th class="num">Cost</th>
                                <th class="num">Errors</th>
                            </tr>
                            </thead>
                            <tbody>
                            @foreach ($this->agents() as $agent)
                                <tr>
                                    <td class="mono">{{ $agent['agent'] }}</td>
                                    <td class="mono muted">{{ $agent['model'] }}</td>
                                    <td class="num">{{ $this->fmtNumber($agent['calls']) }}</td>
                                    <td class="num">{{ $this->fmtNumber($agent['input_tokens']) }} / {{ $this->fmtNumber($agent['output_tokens']) }}</td>
                                    <td class="num">{{ $this->fmtMs($agent['p95_ms']) }}</td>
                                    <td class="num">{{ $this->fmtUsd((float) $agent['cost_usd']) }}</td>
                                    <td class="num {{ $agent['errors'] > 0 ? 'text-error' : 'muted' }}">{{ number_format($agent['errors']) }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-watch::panel>

            <x-watch::panel :title="'Daily spend'.($this->budget() !== null ? ' vs budget ('.$this->fmtUsd($this->budget()).'/day)' : '')">
                @if ($this->spend() === [])
                    <x-watch::empty-state message="No spend recorded." hint="AI costs are derived from recorded agent calls."/>
                @else
                    <div class="spend {{ $this->budget() !== null ? 'spend-budget' : '' }}" role="img" aria-label="Daily AI spend for the last 14 days">
                        @foreach ($this->spend() as $day)
                            @php($pct = round($day['cost_usd'] / $this->spendMax() * 100, 2))
                            <div class="spend-col" title="{{ $day['date'] }}: {{ $this->fmtUsd($day['cost_usd']) }}">
                                <div class="spend-bar" style="height: {{ $pct }}%; background: {{ $this->budget() !== null && $day['cost_usd'] > $this->budget() ? '#F59E0B' : '#8B7CF6' }};"></div>
                            </div>
                        @endforeach
                    </div>
                    <div class="axis mono">
                        <span>{{ \Illuminate\Support\Str::of($this->spend()[0]['date'])->after('-')->replace('-', '/') }}</span>
                        <span></span>
                        <span>today</span>
                    </div>
                @endif
            </x-watch::panel>
        </section>
    </div>

    <x-watch::panel title="Install in any Laravel app">
        <pre class="mono code-block">composer require kalahroudi/laravel-watch
php artisan watch:install      # config, migrations, Reverb channel, dashboard route
php artisan watch:agent        # buffers events and ships them in batches</pre>
    </x-watch::panel>
</x-watch::page>
