<?php

namespace Kalahroudi\Watch\Tests\Support;

use Illuminate\Support\Facades\DB;
use Livewire\Component;

final class OtherCounter extends Component
{
    public int $count = 0;

    public function increment(): void
    {
        $this->count++;

        DB::select('select 1 as other_counter_query');
    }

    public function render(): string
    {
        return '<div>count: {{ $count }}</div>';
    }
}
