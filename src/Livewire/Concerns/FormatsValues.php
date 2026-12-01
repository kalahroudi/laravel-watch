<?php

namespace Kalahroudi\Watch\Livewire\Concerns;

trait FormatsValues
{
    public function fmtNumber(int|float|null $value): string
    {
        $value = (float) ($value ?? 0);

        $abs = abs($value);

        if ($abs >= 1_000_000) {
            return $this->trimNumber($value / 1_000_000, 1).'M';
        }

        if ($abs >= 1000) {
            return $this->trimNumber($value / 1000, $abs < 10_000 ? 1 : 0).'k';
        }

        return (string) (int) round($value);
    }

    public function fmtMs(?float $ms): string
    {
        if ($ms === null) {
            return '—';
        }

        return $ms >= 1000
            ? $this->trimNumber($ms / 1000, 2).'s'
            : round($ms).'ms';
    }

    public function fmtUsd(float $usd): string
    {
        if ($usd > 0 && $usd < 0.01) {
            return '$'.number_format($usd, 4);
        }

        return '$'.number_format($usd, 2);
    }

    public function fmtPct(float $pct): string
    {
        return $this->trimNumber($pct, 1).'%';
    }

    public function ago(?int $ms, string $fallback = '—'): string
    {
        if ($ms === null) {
            return $fallback;
        }

        $seconds = max(0, (int) floor((int) round(microtime(true) * 1000) - $ms) / 1000);

        if ($seconds < 60) {
            return 'just now';
        }

        $minutes = (int) floor($seconds / 60);

        if ($minutes < 60) {
            return $minutes.'m ago';
        }

        $hours = (int) floor($minutes / 60);

        if ($hours < 24) {
            return $hours.'h ago';
        }

        $days = (int) floor($hours / 24);

        if ($days < 30) {
            return $days.'d ago';
        }

        return date('M j', (int) ($ms / 1000));
    }

    public function clock(?int $ms, bool $withDate = true): string
    {
        if ($ms === null) {
            return '—';
        }

        $format = $withDate ? 'M j, H:i:s' : 'H:i';

        return date($format, (int) ($ms / 1000)).' UTC';
    }

    public function shortTrace(?string $traceId): string
    {
        if ($traceId === null || $traceId === '') {
            return '—';
        }

        if (strlen($traceId) <= 12) {
            return $traceId;
        }

        return substr($traceId, 0, 6).'…'.substr($traceId, -4);
    }

    private function trimNumber(float $value, int $decimals): string
    {
        $formatted = number_format($value, $decimals);

        return str_ends_with($formatted, str_repeat('0', $decimals)) && $decimals > 0
            ? rtrim(rtrim($formatted, '0'), '.')
            : $formatted;
    }
}
