<div class="page" @if (! config('watch.broadcast', true)) wire:poll.{{ (int) config('watch.poll_seconds', 15) }}s.visible @endif>
    {{ $slot }}
</div>
