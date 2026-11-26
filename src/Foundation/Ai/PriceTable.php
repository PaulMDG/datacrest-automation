<?php

namespace Datacrest\Automation\Foundation\Ai;

use Datacrest\Automation\Foundation\Settings\SettingsRepository;

/**
 * Model prices and the per-task model map, both from settings (never hard-coded).
 * ai.prices = {"gpt-4o-mini": {"input_per_1m": 0.15, "output_per_1m": 0.60}, ...} in USD per million tokens.
 * A model without a price cannot be used, because its cost could not be counted against the budget.
 */
final class PriceTable
{
    public function __construct(private readonly SettingsRepository $settings)
    {
    }

    public function modelFor(string $task): string
    {
        $map   = (array) $this->settings->get('ai.models', []);
        $model = $map[$task] ?? $map['default'] ?? '';
        if (! is_string($model) || $model === '') {
            throw new AiConfigException("No AI model configured for task {$task} (setting ai.models).");
        }

        return $model;
    }

    /** @return array{0: float, 1: float} USD per 1M input / output tokens */
    public function rates(string $model): array
    {
        $p = ((array) $this->settings->get('ai.prices', []))[$model] ?? null;
        if (! is_array($p) || ! is_numeric($p['input_per_1m'] ?? null) || ! is_numeric($p['output_per_1m'] ?? null)) {
            throw new AiConfigException("No price set for model {$model} (setting ai.prices). Add it from the provider's price page before using it.");
        }

        return [(float) $p['input_per_1m'], (float) $p['output_per_1m']];
    }

    public function cost(string $model, int $tokensIn, int $tokensOut): float
    {
        [$in, $out] = $this->rates($model);

        return round(($tokensIn * $in + $tokensOut * $out) / 1_000_000, 6);
    }
}
