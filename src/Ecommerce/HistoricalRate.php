<?php
/** @license GPL-2.0-or-later */
namespace SlimStat\Ecommerce;

/** Historical order metadata only. Never fetch live rates or assume missing rates are one. */
final class HistoricalRate
{
    public static function read($order, string $base): array
    {
        $result = ['base_currency' => $base, 'fx_rate' => null, 'fx_divide' => 0, 'fx_provider' => ''];
        if ($order->get_currency() === $base) {
            return array_replace($result, ['fx_rate' => '1', 'fx_provider' => 'native']);
        }
        // WooPayments stores order currency per unit of its recorded default currency.
        // See WooPayments includes/multi-currency/Compatibility.php::convert_order_prices().
        if ($base === $order->get_meta('_wcpay_multi_currency_order_default_currency')) {
            $rate = self::decimal($order->get_meta('_wcpay_multi_currency_order_exchange_rate'));
            if (null !== $rate) { return array_replace($result, ['fx_rate' => $rate, 'fx_divide' => 1, 'fx_provider' => 'woopayments']); }
        }
        // CURCY's snapshot includes both the historical base and the effective rate (including fees).
        $currencies = $order->get_meta('wmc_order_info');
        if (is_array($currencies) && 1 === (int) ($currencies[$base]['is_main'] ?? 0)) {
            $rate = self::decimal($currencies[$order->get_currency()]['rate'] ?? null);
            if (null !== $rate) { return array_replace($result, ['fx_rate' => $rate, 'fx_divide' => 1, 'fx_provider' => 'curcy']); }
        }
        return $result;
    }

    /** Match the SQL DECIMAL column without coercing arrays, exponents or missing values. */
    private static function decimal($value): ?string
    {
        if (!is_scalar($value) || is_bool($value)) { return null; }
        $value = (string) $value;
        return preg_match('/\A\d{1,10}(?:\.\d{1,12})?\z/', $value) && preg_match('/[1-9]/', $value) ? $value : null;
    }
}
