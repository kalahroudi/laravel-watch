@props([
    'buckets',
    'max' => 1,
])

<div class="chart" role="img" aria-label="Stacked bar chart over the selected period">
    @foreach ($buckets as $bucket)
        <div class="chart-col">
            @foreach (['ok', 'warn', 'error'] as $segment)
                @php($count = (int) ($bucket[$segment] ?? 0))
                <div class="chart-seg chart-{{ $segment }}"
                     style="height: {{ $max > 0 ? round($count / $max * 100, 2) : 0 }}%;"></div>
            @endforeach
        </div>
    @endforeach
</div>
