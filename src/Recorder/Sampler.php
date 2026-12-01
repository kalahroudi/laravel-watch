<?php

namespace Kalahroudi\Watch\Recorder;

final class Sampler
{
    /**
     * @param  array<string, float>  $rates
     */
    public function __construct(private readonly array $rates) {}

    public function shouldSample(string $traceType): bool
    {
        $key = match ($traceType) {
            'request' => 'requests',
            'command' => 'commands',
            'job' => 'jobs',
            default => $traceType,
        };

        $rate = (float) ($this->rates[$key] ?? 1.0);

        if ($rate >= 1.0) {
            return true;
        }

        if ($rate <= 0.0) {
            return false;
        }

        return mt_rand() / mt_getrandmax() < $rate;
    }
}
