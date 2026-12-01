@props(['title'])

@php($meta = $meta ?? null)

<section {{ $attributes->merge(['class' => 'ai-card']) }}>
    <div class="ai-card-head">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#A99BFF" stroke-width="2" aria-hidden="true"><path d="M12 3l1.8 4.7L18.5 9.5l-4.7 1.8L12 16l-1.8-4.7L5.5 9.5l4.7-1.8z"></path></svg>
        <h3>{{ $title }}</h3>
        @if ($meta !== null && $meta !== '')
            <span class="ai-card-meta mono">{{ $meta }}</span>
        @endif
    </div>
    {{ $slot }}
</section>
