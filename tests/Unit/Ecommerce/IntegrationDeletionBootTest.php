<?php
/** @license GPL-2.0-or-later */
declare(strict_types=1);

namespace WpSlimstat\Tests\Unit\Ecommerce;

use Brain\Monkey\Functions;
use SlimStat\Ecommerce\Integration;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

class IntegrationDeletionBootTest extends WpSlimstatTestCase
{
    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @dataProvider schemaVersions
     */
    public function test_boot_keeps_deletions_and_checkout_links_while_upgrade_waits(int $version): void
    {
        define('WC_VERSION', '8.3.0');
        class_alias(DeletionBootOrderUtil::class, 'Automattic\\WooCommerce\\Utilities\\OrderUtil');
        Functions\when('wc_get_orders')->justReturn([]);
        Functions\when('as_enqueue_async_action')->justReturn(1);
        $GLOBALS['slimstat_test_options'][Integration::STATE] = ['version' => $version];

        Integration::boot();

        foreach (['woocommerce_before_delete_order', 'woocommerce_delete_order', 'woocommerce_refund_deleted', 'before_delete_post',
            // The visit behind an order is only known during checkout, so the link cannot wait for the upgrade.
            'woocommerce_checkout_order_created', 'woocommerce_store_api_checkout_order_processed', 'woocommerce_add_to_cart'] as $hook) {
            self::assertSame($version >= 1, (bool) has_action($hook), $hook);
        }
        foreach (['woocommerce_new_order', 'woocommerce_update_order'] as $hook) {
            self::assertSame(Integration::VERSION === $version, (bool) has_action($hook), $hook);
        }
        self::assertSame($version >= 1, (bool) has_filter('slimstat_filter_pageview_stat'));
        self::assertNotFalse(has_action('woocommerce_privacy_before_remove_order_personal_data', [Integration::class, 'eraseOrder']));
    }

    public static function schemaVersions(): array
    {
        return ['unconfigured' => [0], 'pending v1 upgrade' => [1], 'ready' => [Integration::VERSION]];
    }
}

class DeletionBootOrderUtil {}
