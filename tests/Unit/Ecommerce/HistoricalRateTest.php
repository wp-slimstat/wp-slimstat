<?php
/** @license GPL-2.0-or-later */
namespace WpSlimstat\Tests\Unit\Ecommerce;

use SlimStat\Ecommerce\HistoricalRate;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

class HistoricalRateTest extends WpSlimstatTestCase
{
    private function order(string $currency, array $meta = [])
    {
        return new class($currency, $meta) {
            private $currency; private $meta;
            public function __construct($currency, $meta) { $this->currency = $currency; $this->meta = $meta; }
            public function get_currency() { return $this->currency; }
            public function get_meta($key) { return $this->meta[$key] ?? ''; }
        };
    }

    public function test_native_currency_needs_no_exchange_rate(): void
    {
        self::assertSame(['base_currency' => 'USD', 'fx_rate' => '1', 'fx_divide' => 0, 'fx_provider' => 'native'], HistoricalRate::read($this->order('USD'), 'USD'));
    }

    public function test_order_time_rate_has_explicit_direction_and_base(): void
    {
        $meta = ['_wcpay_multi_currency_order_exchange_rate' => '0.8', '_wcpay_multi_currency_order_default_currency' => 'USD'];
        self::assertSame(['base_currency' => 'USD', 'fx_rate' => '0.8', 'fx_divide' => 1, 'fx_provider' => 'woopayments'], HistoricalRate::read($this->order('EUR', $meta), 'USD'));
        self::assertNull(HistoricalRate::read($this->order('EUR', $meta), 'GBP')['fx_rate']);
    }

    public function test_missing_invalid_or_overprecise_rates_never_become_one(): void
    {
        foreach (['', '0', '-1', 'INF', '1e100', '0.1234567890123', '100000000000000'] as $value) {
            self::assertNull(HistoricalRate::read($this->order('EUR', ['_wcpay_multi_currency_order_exchange_rate' => $value, '_wcpay_multi_currency_order_default_currency' => 'USD']), 'USD')['fx_rate']);
        }
    }

    public function test_curcy_requires_the_historical_base_not_just_any_rate(): void
    {
        $meta = ['wmc_order_info' => ['USD' => ['is_main' => 1, 'rate' => 1], 'EUR' => ['rate' => '0.75']]];
        self::assertSame('0.75', HistoricalRate::read($this->order('EUR', $meta), 'USD')['fx_rate']);
        self::assertSame('curcy', HistoricalRate::read($this->order('EUR', $meta), 'USD')['fx_provider']);
        self::assertNull(HistoricalRate::read($this->order('EUR', $meta), 'GBP')['fx_rate']);
    }
}
