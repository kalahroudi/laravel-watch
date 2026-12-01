@props([
    'values',
    'accentRecent' => true,
])

@php
    $max = max(1, ...array_map(intval(...), $values));
    $recentFrom = (int) floor(count($values) * 0.75);
@endphp

<div class="spark" role="img" aria-label="Occurrences over the selected period">
    @foreach ($values as $index => $count)
        @php
            $color = $count > 0
                ? ($accentRecent && $index >= $recentFrom ? '#F87171' : '#8B7CF6')
                : '#3A4152';
        @endphp
        <div class="spark-bar" style="height: {{ max(4, round($count / $max * 100, 2)) }}%; background: {{ $color }};"></div>
    @endforeach
</div>
