<?php
/** Custom fulfilment plugin for the disposable #442 browser test. @license GPL-2.0-or-later */
if (!defined('SLIMSTAT_E2E_TESTING') || !SLIMSTAT_E2E_TESTING || !defined('DB_NAME') || 'tests-wordpress' !== DB_NAME) { return; }
add_action('init', static function () {
	register_post_status('wc-shipped', ['label' => 'Shipped', 'public' => true]);
});
add_filter('wc_order_statuses', static function ($statuses) { return $statuses + ['wc-shipped' => 'Shipped']; });
add_filter('woocommerce_order_is_paid_statuses', static function ($statuses) {
	return array_merge($statuses, get_option('slimstat_e2e_paid_statuses', []));
});
