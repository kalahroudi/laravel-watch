<?php

namespace Kalahroudi\Watch\Ai;

final class Costs
{
    /**
     * Cost in USD for the given token counts, priced from
     * config('watch.ai.prices') (USD per 1M tokens, keys are model
     * names, '*' is the fallback price for unknown models).
     */
    public static function usd(?string $model, int $inputTokens, int $outputTokens): float
    {
        $prices = (array) config('watch.ai.prices', []);

        $price = (array) ($model !== null ? ($prices[$model] ?? $prices['*'] ?? []) : ($prices['*'] ?? []));

        $inputPerMillion = (float) ($price['input'] ?? 0);
        $outputPerMillion = (float) ($price['output'] ?? 0);

        return round($inputTokens / 1e6 * $inputPerMillion + $outputTokens / 1e6 * $outputPerMillion, 6);
    }
}
