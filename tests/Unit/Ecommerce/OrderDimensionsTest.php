<?php
/** @license GPL-2.0-or-later */
namespace WpSlimstat\Tests\Unit\Ecommerce;

use Brain\Monkey\Functions;
use SlimStat\Ecommerce\OrderData;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

class OrderDimensionsTest extends WpSlimstatTestCase
{
    public function test_order_dimensions_do_not_copy_identity_or_url_secrets(): void
    {
        Functions\when('wp_parse_url')->alias('parse_url');
        $order = new class {
            public function get_billing_country() { return 'GB'; }
            public function get_shipping_country() { return 'US'; }
            public function get_meta($key) {
                return [
                    '_wc_order_attribution_session_entry' => 'https://name:secret@example.test/shop/?email=person@example.test#token',
                    '_wc_order_attribution_device_type' => 'Tablet',
                ][$key] ?? '';
            }
        };
        self::assertSame(['country' => 'GB', 'landing' => '/shop/', 'device' => 'tablet'], OrderData::dimensions($order));
    }

    public function test_unknown_country_and_device_are_not_fabricated(): void
    {
        Functions\when('wp_parse_url')->alias('parse_url');
        $order = new class {
            public function get_billing_country() { return ''; }
            public function get_shipping_country() { return 'Canada'; }
            public function get_meta($key) { return ''; }
        };
        self::assertSame(['country' => '', 'landing' => '', 'device' => ''], OrderData::dimensions($order));
    }
}
