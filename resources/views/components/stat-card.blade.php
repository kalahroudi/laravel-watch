@props([
    'label',
    'value',
    'delta' => null,
    'tone' => 'flat',
])

<div class="stat">
    <span class="stat-label">{{ $label }}</span>
    <span class="stat-value">{{ $value }}</span>
    @if ($delta !== null)
        <span class="stat-delta tone-{{ $tone }}">{{ $delta }}</span>
    @endif
</div>
