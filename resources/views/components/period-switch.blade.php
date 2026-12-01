@props(['period'])

@php($current = $period ?? request()->query('period', '24h'))

<div class="period" role="group" aria-label="Time range">
    @foreach (\Kalahroudi\Watch\Livewire\Page::PERIODS as $option)
        <a href="{{ url()->current() }}?{{ http_build_query(array_merge(request()->query(), ['period' => $option])) }}"
           class="period-btn {{ $current === $option ? 'active' : '' }}">{{ $option }}</a>
    @endforeach
</div>
