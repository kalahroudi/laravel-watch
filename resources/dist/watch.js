/*
 * Watch live updates.
 *
 * When Echo is available (Reverb/Pusher configured), subscribe to the
 * private watch.dashboard channel and ask Livewire components to refresh.
 * Without Echo this file does nothing — views fall back to wire:poll when
 * config('watch.broadcast') is false.
 */
(function () {
    'use strict';

    if (typeof window.Echo === 'undefined' || window.Echo === null) {
        return;
    }

    var subscribe = function () {
        if (typeof window.Livewire === 'undefined' || window.Livewire === null) {
            return;
        }

        window.Echo.private('watch.dashboard').listen('.events.ingested', function () {
            window.Livewire.dispatch('watch-refresh');
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', subscribe);
    } else {
        subscribe();
    }
})();
