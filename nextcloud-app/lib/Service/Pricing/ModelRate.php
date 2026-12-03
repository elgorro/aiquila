<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service\Pricing;

/**
 * What one model charges per million tokens, in `currency` (ISO 4217).
 *
 * Prices are kept in the currency they were entered in and never converted:
 * Anthropic bills in USD, Mistral in EUR, and an exchange rate picked by the
 * app would drift from what the bank actually charged. Costs in different
 * currencies are reported side by side (CostEstimate).
 *
 * The four token kinds match the columns of `aiquila_usage_stats`. A cache
 * write and a cache read have their own rates because they differ a lot from
 * the base input rate (1.25x and 0.025x–0.1x on Anthropic's models), and
 * billing a cache read at the input rate overstates spend many times over.
 * When an entry leaves them out they fall back to the input rate: a provider
 * that offers no cache discount bills cached tokens as plain input.
 *
 * `fastMultiplier` scales all four rates for a request served in fast mode.
 */
final class ModelRate {
    public const DEFAULT_CURRENCY = 'USD';

    public function __construct(
        public readonly float $input,
        public readonly float $output,
        public readonly float $cacheWrite,
        public readonly float $cacheRead,
        public readonly ?float $fastMultiplier = null,
        public readonly string $currency = self::DEFAULT_CURRENCY,
    ) {
    }

    /**
     * Parse one pricing entry: {input, output, cache_write?, cache_read?, fast_multiplier?, currency?}.
     * $currency applies when the entry names none.
     *
     * @throws \InvalidArgumentException when a rate is missing, not a number, or negative, or the currency is not an ISO 4217 code
     */
    public static function fromArray(mixed $entry, string $currency = self::DEFAULT_CURRENCY): self {
        if (!is_array($entry)) {
            throw new \InvalidArgumentException('a pricing entry must be an object');
        }
        $unknown = array_diff(array_keys($entry), ['input', 'output', 'cache_write', 'cache_read', 'fast_multiplier', 'currency']);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('unknown pricing field(s): ' . implode(', ', $unknown));
        }
        $input = self::rate($entry, 'input');
        $output = self::rate($entry, 'output');
        if ($input === null || $output === null) {
            throw new \InvalidArgumentException('input and output rates are required');
        }
        $fast = self::rate($entry, 'fast_multiplier');
        if ($fast !== null && $fast <= 0.0) {
            throw new \InvalidArgumentException('fast_multiplier must be greater than 0');
        }

        $code = $entry['currency'] ?? $currency;
        if (!is_string($code) || preg_match('/^[A-Z]{3}$/', $code) !== 1) {
            throw new \InvalidArgumentException('currency must be a three-letter ISO 4217 code, such as USD or EUR');
        }

        return new self(
            $input,
            $output,
            self::rate($entry, 'cache_write') ?? $input,
            self::rate($entry, 'cache_read') ?? $input,
            $fast,
            $code,
        );
    }

    /** @return array{currency: string, input: float, output: float, cache_write: float, cache_read: float, fast_multiplier?: float} */
    public function toArray(): array {
        $out = [
            'currency' => $this->currency,
            'input' => $this->input,
            'output' => $this->output,
            'cache_write' => $this->cacheWrite,
            'cache_read' => $this->cacheRead,
        ];
        if ($this->fastMultiplier !== null) {
            $out['fast_multiplier'] = $this->fastMultiplier;
        }
        return $out;
    }

    /** @param array<array-key, mixed> $entry */
    private static function rate(array $entry, string $key): ?float {
        if (!array_key_exists($key, $entry) || $entry[$key] === null) {
            return null;
        }
        $value = $entry[$key];
        if (!is_int($value) && !is_float($value)) {
            throw new \InvalidArgumentException("$key must be a number");
        }
        if (!is_finite((float)$value) || $value < 0) {
            throw new \InvalidArgumentException("$key must be a non-negative number");
        }
        return (float)$value;
    }
}
