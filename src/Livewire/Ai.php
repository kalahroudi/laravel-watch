<?php

namespace Kalahroudi\Watch\Livewire;

use Kalahroudi\Watch\Ai\Ai as WatchAi;
use Kalahroudi\Watch\Livewire\Concerns\ListensForRefresh;
use Livewire\Attributes\Computed;

final class Ai extends Page
{
    use ListensForRefresh;

    protected function viewName(): string
    {
        return 'watch::livewire.ai';
    }

    protected function title(): string
    {
        return 'Laravel AI';
    }

    /**
     * @return array<string, mixed>
     */
    protected function viewData(): array
    {
        return ['aiEnabled' => WatchAi::enabled()];
    }

    protected function back(): ?array
    {
        return ['href' => route('watch.dashboard'), 'label' => 'Dashboard'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function agents(): array
    {
        return $this->metrics()->aiUsage($this->period);
    }

    /**
     * @return list<array{date: string, cost_usd: float}>
     */
    #[Computed]
    public function spend(): array
    {
        return $this->metrics()->aiDailySpend(14);
    }

    /**
     * @return array{calls: int, tokensIn: int, tokensOut: int, cost: float, errors: int, failurePct: float}
     */
    #[Computed]
    public function totals(): array
    {
        $calls = 0;
        $tokensIn = 0;
        $tokensOut = 0;
        $cost = 0.0;
        $errors = 0;

        foreach ($this->agents() as $agent) {
            $calls += (int) $agent['calls'];
            $tokensIn += (int) $agent['input_tokens'];
            $tokensOut += (int) $agent['output_tokens'];
            $cost += (float) $agent['cost_usd'];
            $errors += (int) $agent['errors'];
        }

        return [
            'calls' => $calls,
            'tokensIn' => $tokensIn,
            'tokensOut' => $tokensOut,
            'cost' => round($cost, 4),
            'errors' => $errors,
            'failurePct' => $calls === 0 ? 0.0 : round($errors / $calls * 100, 1),
        ];
    }

    public function budget(): ?float
    {
        $budget = config('watch.ai.daily_budget');

        return $budget === null ? null : (float) $budget;
    }

    public function spendMax(): float
    {
        $maxDaily = collect($this->spend())->max('cost_usd') ?? 0.0;

        return max(0.000001, (float) $this->budget(), (float) $maxDaily);
    }

    public function budgetPct(): ?float
    {
        $budget = $this->budget();

        if ($budget === null || $budget <= 0.0) {
            return null;
        }

        return round((float) $this->totals()['cost'] / $budget * 100);
    }
}
