<?php

namespace Kalahroudi\Watch\Livewire\Concerns;

use Livewire\Attributes\On;

trait ListensForRefresh
{
    #[On('watch-refresh')]
    public function onWatchRefresh(): void {}
}
