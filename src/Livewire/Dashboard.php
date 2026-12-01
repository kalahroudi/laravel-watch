<?php

namespace Kalahroudi\Watch\Livewire;

use Illuminate\Support\Collection;
use Kalahroudi\Watch\Livewire\Concerns\ListensForRefresh;
use Kalahroudi\Watch\Storage\Models\Insight;
use Kalahroudi\Watch\Storage\Models\Issue;
use Livewire\Attributes\Computed;

final class Dashboard extends Page
{
    use ListensForRefresh;

    protected function viewName(): string
    {
        return 'watch::livewire.dashboard';
    }

    protected function title(): string
    {
        return 'Dashboard';
    }

    /**
     * @return array<string, mixed>
     */
    protected function viewData(): array
    {
        return [
            'totalEvents' => array_sum($this->typeCounts()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function summary(): array
    {
        return $this->metrics()->summary($this->period);
    }

    /**
     * @return list<array{t: int, ok: int, warn: int, error: int}>
     */
    #[Computed]
    public function series(): array
    {
        return $this->metrics()->requestSeries($this->period);
    }

    #[Computed]
    public function seriesMax(): int
    {
        $max = 0;

        foreach ($this->series() as $bucket) {
            $max = max($max, $bucket['ok'] + $bucket['warn'] + $bucket['error']);
        }

        return max(1, $max);
    }

    /**
     * Four axis labels across the window, oldest first.
     *
     * @return list<string>
     */
    #[Computed]
    public function axis(): array
    {
        $series = $this->series();

        if ($series === []) {
            return [];
        }

        $format = match ($this->period) {
            '1h' => 'H:i',
            '24h' => 'M j, H:i',
            default => 'M j',
        };

        $ticks = [0, intdiv(count($series) - 1, 3), intdiv(count($series) - 1, 3) * 2, count($series) - 1];

        return array_map(
            fn (int $index): string => date($format, (int) ($series[$index]['t'] / 1000)),
            $ticks,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function routes(): array
    {
        return $this->metrics()->routesOverThreshold($this->period);
    }

    /**
     * @return Collection<int, Issue>
     */
    #[Computed]
    public function issues(): Collection
    {
        return Issue::query()
            ->where('status', 'open')
            ->orderByDesc('last_seen_at')
            ->limit(5)
            ->get();
    }

    /**
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function queues(): array
    {
        return $this->metrics()->queues($this->period);
    }

    /**
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function tasks(): array
    {
        return $this->metrics()->scheduledTasks($this->period);
    }

    #[Computed]
    public function digest(): ?Insight
    {
        return Insight::query()
            ->where('kind', 'digest')
            ->orderByDesc('created_at')
            ->first();
    }

    /**
     * The five headline stat cards with trend text and tone.
     *
     * @return list<array{label: string, value: string, delta: string, tone: string}>
     */
    #[Computed]
    public function stats(): array
    {
        $summary = $this->summary();

        $requests = $summary['requests'];
        $p95 = $summary['request_p95_ms'];
        $handled = $summary['exceptions_handled'];
        $unhandled = $summary['exceptions_unhandled'];
        $jobs = $summary['job_attempts'];
        $jobFail = $summary['job_failure_pct'];
        $users = $summary['users_impacted'];

        return [
            [
                'label' => 'Requests',
                'value' => $this->fmtNumber($requests['value']),
                'delta' => $this->trend($requests),
                'tone' => 'flat',
            ],
            [
                'label' => 'P95 duration',
                'value' => $this->fmtMs($p95['value']),
                'delta' => $this->trend($p95, 'since last period'),
                'tone' => $this->tone($p95),
            ],
            [
                'label' => 'Exceptions',
                'value' => $this->fmtNumber($handled['value'] + $unhandled['value']),
                'delta' => $this->fmtNumber($handled['value']).' handled · '.$this->fmtNumber($unhandled['value']).' unhandled',
                'tone' => $this->tone($unhandled) === 'flat' ? 'flat' : 'up',
            ],
            [
                'label' => 'Job attempts',
                'value' => $this->fmtNumber($jobs['value']),
                'delta' => $this->fmtPct((float) $jobFail['value']).' failed',
                'tone' => (float) $jobFail['value'] > 0 ? 'up' : 'flat',
            ],
            [
                'label' => 'Users impacted',
                'value' => $this->fmtNumber($users['value']),
                'delta' => $this->trend($users, 'vs previous'),
                'tone' => $users['delta'] > 0 ? 'up' : ($users['delta'] < 0 ? 'down' : 'flat'),
            ],
        ];
    }

    /**
     * @param  array{value: mixed, previous: mixed, delta: mixed}  $compare
     */
    private function trend(array $compare, string $suffix = 'vs previous'): string
    {
        $previous = (float) ($compare['previous'] ?? 0);

        if ($previous <= 0.0) {
            return (float) ($compare['value'] ?? 0) > 0 ? 'new this period' : '—';
        }

        $pct = round(((float) $compare['value'] - $previous) / $previous * 100);

        if ($pct === 0.0) {
            return 'flat '.$suffix;
        }

        return ($pct > 0 ? '+' : '').$pct.'% '.$suffix;
    }

    /**
     * @param  array{value: mixed, previous: mixed, delta: mixed}  $compare
     */
    private function tone(array $compare): string
    {
        if ((float) $compare['delta'] > 0.0) {
            return 'up';
        }

        return (float) $compare['delta'] < 0.0 ? 'down' : 'flat';
    }
}
