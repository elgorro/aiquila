<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit\Service\Pricing;

use OCA\AIquila\Service\Pricing\MoneyFormatter;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

class MoneyFormatterTest extends TestCase {
    public function testFallbackWithoutIntl(): void {
        $money = new MoneyFormatter(useIntl: false);
        $this->assertSame('1,234.50 EUR', $money->format(1234.5, 'EUR', 'de_DE'));
        $this->assertSame('< 0.01 USD', $money->format(0.004, 'USD', 'en_US'));
        $this->assertSame('0.00 USD', $money->format(0.0, 'USD', 'en_US'));
    }

    #[RequiresPhpExtension('intl')]
    public function testFormatsInTheViewersLocale(): void {
        $money = new MoneyFormatter();
        // ICU separates the amount from a trailing symbol with a no-break space.
        $this->assertSame("1.234,50\u{a0}€", $money->format(1234.5, 'EUR', 'de_DE'));
        $this->assertSame('$0.42', $money->format(0.42, 'USD', 'en_US'));
        $this->assertSame("<\u{20}0,01\u{a0}€", $money->format(0.001, 'EUR', 'de_DE'));
    }
}
