<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service\Pricing;

/**
 * Formats a cost in the viewer's locale: "0,42 €" for de_DE, "$0.42" for
 * en_US. Without the intl extension (optional for Nextcloud) it falls back
 * to "0.42 EUR". A cost under one cent shows as "< 0,01 €" rather than
 * rounding to zero.
 */
class MoneyFormatter {
    public function __construct(
        private bool $useIntl = true,
    ) {
    }

    public function format(float $amount, string $currency, string $locale): string {
        $under = $amount > 0 && $amount < 0.01;
        $value = $under ? 0.01 : $amount;
        $formatted = null;
        if ($this->useIntl && class_exists(\NumberFormatter::class)) {
            $result = (new \NumberFormatter($locale, \NumberFormatter::CURRENCY))->formatCurrency($value, $currency);
            $formatted = $result === false ? null : $result;
        }
        $formatted ??= number_format($value, 2) . ' ' . $currency;
        return $under ? '< ' . $formatted : $formatted;
    }
}
