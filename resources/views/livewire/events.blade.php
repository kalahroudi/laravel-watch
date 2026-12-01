<x-watch::page>
    <x-watch::panel :title="$this->typeLabel($type).' · grouped'">
        <x-slot:action><span class="muted mono">period {{ $period }}</span></x-slot:action>

        @if ($this->groups() === [])
            <x-watch::empty-state message="No {{ $this->typeLabel($type) }} recorded in this period."/>
        @else
            <div class="tbl-wrap">
                <table class="tbl">
                    <thead>
                    <tr>
                        <th>Name</th>
                        <th class="num">Count</th>
                        <th class="num">Avg</th>
                        <th class="num">P95</th>
                        <th class="num">Max</th>
                        <th class="num">Failures</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($this->groups() as $index => $group)
                        <tr class="row-clickable {{ $selected === $index ? 'active' : '' }}" wire:click="select({{ $index }})">
                            <td class="mono group-name">{{ $group['name'] }}</td>
                            <td class="num">{{ number_format($group['count']) }}</td>
                            <td class="num">{{ $this->fmtMs($group['avg_ms']) }}</td>
                            <td class="num">{{ $this->fmtMs($group['p95_ms']) }}</td>
                            <td class="num {{ $group['max_ms'] !== null && $group['max_ms'] > 1000 ? 'text-error' : '' }}">{{ $this->fmtMs($group['max_ms']) }}</td>
                            <td class="num {{ $group['failure_pct'] > 0 ? 'text-error' : 'muted' }}">{{ $this->fmtPct($group['failure_pct']) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>

            @if ($selected !== null && ($this->groups()[$selected]['name'] ?? null) !== null)
                @php($groupName = $this->groups()[$selected]['name'])
                <div class="drilldown">
                    <h3>Recent occurrences <span class="muted mono">· {{ $groupName }}</span></h3>
                    @if ($this->occurrences()->isEmpty())
                        <p class="panel-empty">No occurrences stored recently.</p>
                    @else
                        <div class="tbl-wrap">
                            <table class="tbl">
                                <thead>
                                <tr><th>When</th><th>Status</th><th class="num">Duration</th><th>Trace</th></tr>
                                </thead>
                                <tbody>
                                @foreach ($this->occurrences() as $occurrence)
                                    <tr>
                                        <td class="mono muted">{{ $this->clock($occurrence->occurred_at) }}</td>
                                        <td><x-watch::tag :label="(string) $occurrence->status" :tone="$this->statusTone($occurrence)"/></td>
                                        <td class="num">{{ $this->fmtMs($occurrence->duration_ms) }}</td>
                                        <td class="mono">
                                            @if ($occurrence->trace_id)
                                                <a href="{{ route('watch.trace', ['traceId' => $occurrence->trace_id]) }}">{{ $this->shortTrace($occurrence->trace_id) }} &rarr;</a>
                                            @else
                                                <span class="muted">—</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            @endif
        @endif
    </x-watch::panel>
</x-watch::page>
