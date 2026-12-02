<?php
/**
 * #442: real WooCommerce orders, queue processing and SQL/cache assertions.
 * Run with wp eval-file on the disposable WooCommerce CI lane.
 * @license GPL-2.0-or-later
 */
use SlimStat\Ecommerce\Integration;
use SlimStat\Ecommerce\Report;

if (!defined('WP_CLI') || !WP_CLI || 'tests-wordpress' !== DB_NAME) {
	throw new RuntimeException('Paid-status regression requires disposable tests-wordpress.');
}
if ('without-woocommerce' === ($args[0] ?? '')) {
	if (function_exists('wc_get_is_paid_statuses')) { throw new RuntimeException('Run this case with --skip-plugins=woocommerce.'); }
	require_once dirname(SLIMSTAT_FILE) . '/admin/view/wp-slimstat-db.php';
	wp_slimstat_db::init();
	$now = wp_slimstat::now();
	wp_slimstat_db::$filters_normalized['utime'] = ['start' => $now - 60, 'end' => $now];
	wp_slimstat_db::$filters_normalized['columns'] = [Report::CURRENCY_FILTER => ['equals', 'USD']];
	$where = new ReflectionMethod(Report::class, 'where');
	$where->setAccessible(true);
	$sql = $where->invoke(new Report(), $now - 60, $now, 0, false);
	$db = Integration::db(); $rows = [];
	foreach (['processing', 'completed', 'refunded', 'pending', 'shipped'] as $status) {
		$rows[] = $db->prepare('SELECT %s status, %s currency, %d dt, 0 kind', $status, 'USD', $now);
	}
	$actual = $db->get_col('SELECT e.status FROM (' . implode(' UNION ALL ', $rows) . ") e WHERE {$sql} ORDER BY e.status");
	if (['completed', 'processing', 'refunded'] !== $actual) { throw new RuntimeException('WooCommerce-absent fallback differs: ' . wp_json_encode($actual)); }
	echo "PASS: WooCommerce-absent fallback includes only the original paid/refunded statuses.\n";
	return;
}
// WooCommerce fixtures and cleanup need the admin memory allowance, beyond the CLI default.
wp_raise_memory_limit('admin');
if (!Integration::available()) { throw new RuntimeException('WooCommerce must be active for the order regression.'); }
if (get_option('slimstat_ecommerce_test_fixture', [])) {
	throw new RuntimeException('An Ecommerce fixture is already owned by another test.');
}
$fixture = static function (string $fixture_mode): array {
	ob_start();
	try {
		require dirname(__DIR__) . '/e2e/helpers/ecommerce-data.php';
		return json_decode(ob_get_contents(), true, 512, JSON_THROW_ON_ERROR);
	} finally { ob_end_clean(); }
};
$checks = 0;
$same = static function ($expected, $actual, string $label) use (&$checks): void {
	if ($expected !== $actual) { throw new RuntimeException($label . ': expected ' . wp_json_encode($expected) . ', got ' . wp_json_encode($actual)); }
	++$checks;
};
$paid = ['processing', 'completed'];
$calls = 0;
$paidFilter = static function () use (&$paid, &$calls) { ++$calls; return $paid; };
$registered = static function ($statuses) { return $statuses + ['wc-shipped' => 'Shipped', 'wc-delivered' => 'Delivered']; };
$queries = [];
$capture = static function ($sql) use (&$queries) {
	if (preg_match('/^SELECT\b/i', $sql) && false !== strpos($sql, Integration::table())) { $queries[] = $sql; }
	return $sql;
};
add_filter('wc_order_statuses', $registered);
add_filter('woocommerce_order_is_paid_statuses', $paidFilter);
register_post_status('wc-shipped', ['label' => 'Shipped', 'public' => true]);
register_post_status('wc-delivered', ['label' => 'Delivered', 'public' => true]);
$seed = [];
try {
	$seed = $fixture('seed');
	// Setup was first enabled in this process; register the normal lifecycle hooks now.
	if (!has_action('woocommerce_update_order', [Integration::class, 'changed'])) { Integration::boot(); }
	require_once dirname(SLIMSTAT_FILE) . '/admin/view/wp-slimstat-db.php';
	wp_slimstat_db::init();
	wp_slimstat_db::$filters_normalized['utime'] = ['start' => $seed['start'], 'end' => $seed['end'] + DAY_IN_SECONDS];
	wp_slimstat_db::$filters_normalized['columns'] = [Report::CURRENCY_FILTER => ['equals', 'USD']];
	// Existing fixture contract: inspect full calculations without pretending Pro is licensed.
	$query = new ReflectionMethod(Report::class, 'queryData');
	$query->setAccessible(true);
	$data = static function () use ($query): array { return $query->invoke(new Report(), 'daily'); };
	$baseline = $data();
	$same('115.000000', $baseline['current']['net'], 'Default paid statuses and refunds');
	$same('4', $baseline['current']['orders'], 'Default includes fully refunded and zero-value orders');
	$order = wc_get_order($seed['primary']);
	$transition = static function (string $status) use ($order, $same): void {
		as_unschedule_all_actions('slimstat_ecommerce_sync', [$order->get_id()], Integration::GROUP);
		$order->update_status($status);
		$id = as_get_scheduled_actions(['hook' => 'slimstat_ecommerce_sync', 'args' => [$order->get_id()], 'group' => Integration::GROUP, 'status' => 'pending'], 'ids');
		$same(1, count($id), 'Order update queues one synchronization');
		ActionScheduler::runner()->process_action($id[0], 'SlimStat regression');
		$same('complete', ActionScheduler::store()->get_status($id[0]), 'Real background action completes');
		$db = Integration::db();
		$same($status, $db->get_var($db->prepare('SELECT status FROM ' . Integration::table() . ' WHERE order_id = %d AND kind = 0', $order->get_id())), 'Projection preserves the WooCommerce status');
	};
	$transition('shipped');
	$same('50.000000', $data()['current']['net'], 'Unregistered paid meaning is excluded');
	// Do not invalidate the cache: changing store configuration must choose a new identity.
	$paid = ['processing', 'completed', 'shipped', 'delivered', 'shipped', 'refunded'];
	$calls = 0;
	add_filter('query', $capture);
	$included = $data();
	$coldQueries = count($queries);
	$same('115.000000', $included['current']['net'], 'Custom paid status restores net sales immediately');
	$same('4', $included['current']['orders'], 'Custom paid status restores order count');
	$same(1, $calls, 'Paid-status filter evaluated once per report, not per SQL query');
	$same($baseline['current'], $included['current'], 'Refunds, taxes, shipping and quantities unchanged');
	$same($baseline['previous'], $included['previous'], 'Previous period unchanged');
	$same($baseline['series'], $included['series'], 'Multi-day chart and buyer counts agree');
	$same($baseline['groups'], $included['groups'], 'Product, channel and source rankings agree');
	$same($baseline['journey'], $included['journey'], 'Purchase journey agrees');
	$queries = [];
	$same($included, $data(), 'Repeat response matches');
	$same(0, count($queries), 'Warm summary and chart perform no Ecommerce SELECTs');
	$paid = ['refunded', 'delivered', 'shipped', 'completed', 'processing'];
	$same($included, $data(), 'Ordering and duplicate statuses do not change cache identity');
	$same(0, count($queries), 'Equivalent status set reuses the cache');
	remove_filter('query', $capture);
	$same(wp_slimstat::pro_is_installed() ? $included : Report::freeData($included), (new Report())->data('daily'), 'Public response keeps its edition restrictions');
	$same($baseline['groups']['product'][0]['net'], (new Report())->rows('product')[0]['net'], 'Dimension download uses the same paid-status filter');
	$same(Report::plainMoney('115', 'USD'), array_column(Report::raw(['email' => true]), 'value', 'metric')['Net sales'], 'Native email/export net sales agree');
	$transition('delivered');
	$same($included['current'], $data()['current'], 'Shipped to Delivered neither loses nor duplicates revenue');
	foreach (['pending', 'failed', 'cancelled', 'on-hold'] as $status) {
		$transition($status);
		$same('50.000000', $data()['current']['net'], $status . ' stays excluded');
		$same('3', $data()['current']['orders'], $status . ' does not add an order');
	}
	$transition('shipped');
	$paid = ['shipped'];
	$same('65.000000', $data()['current']['net'], 'Removed default paid statuses are respected');
	$same('2', $data()['current']['orders'], 'Refunded remains included with a custom-only paid list');
	$paid = [];
	$same('0.000000', $data()['current']['net'], 'Empty paid set remains valid SQL');
	$same('1', $data()['current']['orders'], 'Empty paid set still includes refunded orders');
	$paid = ['shipped', "shipped') OR 1=1 --", '%s', 1, null, false];
	$same('65.000000', $data()['current']['net'], 'Status values are bound, never executable SQL');
	$same('2', $data()['current']['orders'], 'Non-string filter entries cannot match unpaid orders');
	$paid = ['processing', 'completed', 'shipped', 'delivered'];
	wp_slimstat_db::$filters_normalized['columns'][Report::CURRENCY_FILTER] = ['equals', 'EUR'];
	$same('200.000000', $data()['current']['net'], 'Currency filter remains isolated');
	wp_slimstat_db::$filters_normalized['columns'] = [Report::CURRENCY_FILTER => ['equals', 'USD'], 'traffic_source' => ['equals', 'google']];
	$same('65.000000', $data()['current']['net'], 'Traffic segment still excludes unlinked orders');
	$same('2', $data()['current']['orders'], 'Traffic segment includes the custom paid order and zero-value order');
	$paid = ['processing', 'completed'];
	wp_slimstat_db::$filters_normalized['columns'] = [Report::CURRENCY_FILTER => ['equals', 'USD']];
	$same('50.000000', $data()['current']['net'], 'Removing the custom paid status excludes it again');
	echo wp_json_encode(['result' => 'pass', 'checks' => $checks, 'cold_ecommerce_selects' => $coldQueries, 'warm_ecommerce_selects' => 0,
		'wp' => get_bloginfo('version'), 'wc' => WC_VERSION, 'php' => PHP_VERSION,
		'storage' => \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'hpos' : 'legacy']) . "\n";
} finally {
	remove_filter('query', $capture);
	remove_filter('woocommerce_order_is_paid_statuses', $paidFilter);
	$ownedOrders = get_option('slimstat_ecommerce_test_fixture', [])['orders'] ?? [];
	try { $fixture('cleanup'); } finally {
		foreach ($ownedOrders as $id) { as_unschedule_all_actions('slimstat_ecommerce_sync', [$id], Integration::GROUP); }
		remove_filter('wc_order_statuses', $registered);
	}
}
