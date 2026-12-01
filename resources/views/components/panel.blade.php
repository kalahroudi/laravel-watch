@props(['title' => null])

<section {{ $attributes->merge(['class' => 'panel']) }}>
    @if ($title !== null)
        <div class="panel-head">
            <h2>{{ $title }}</h2>
            @isset($action)
                <div class="panel-action">{{ $action }}</div>
            @endisset
        </div>
    @endif
    {{ $slot }}
</section>
