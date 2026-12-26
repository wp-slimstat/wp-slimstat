<?php
/**
 * Report figures from the two store tables against sums made here in PHP, on whatever server runs this.
 *
 * @license GPL-2.0-or-later
 */
use SlimStat\Ecommerce\Integration;
use SlimStat\Ecommerce\Report;
use SlimStat\Services\ProLicense;
if (!defined('WP_CLI') || !WP_CLI || 'tests-wordpress' !== DB_NAME) { throw new RuntimeException('Disposable tests-wordpress required.'); }
wp_set_current_user(1);
require_once dirname(SLIMSTAT_FILE) . '/admin/index.php';
require_once dirname(SLIMSTAT_FILE) . '/admin/view/wp-slimstat-db.php';
if (!Integration::ready()) { Integration::setup(); }
$db = Integration::db(); $prefix = $GLOBALS['wpdb']->prefix; $names = [Integration::table(), Integration::itemsTable()]; $stats = $prefix . 'slim_stats';
$checks = []; $visits = []; $seed = 20261225; mt_srand($seed);
$same = static function ($expected, $actual, $name) use (&$checks, $seed) {
	if ($expected !== $actual) { throw new RuntimeException("FAILED (seed {$seed}): {$name}: expected " . wp_json_encode($expected) . ', got ' . wp_json_encode($actual)); }
	$checks[] = $name;
};
$exec = static function ($sql) use ($db) { if (false === $db->query($sql)) { throw new RuntimeException('Query fixture SQL failed: ' . $db->last_error); } };
$verdict = get_option(ProLicense::OPTION); $settings = wp_slimstat::$settings; $filters = wp_slimstat_db::$filters_normalized;
if (!wp_slimstat::pro_is_installed()) {
	add_filter('option_active_plugins', static function ($plugins) { return array_merge((array) $plugins, ['wp-slimstat-pro/wp-slimstat-pro.php']); });
	add_filter('option_slimstat_options', static function ($options) { return ['slimstat_pro_license_key' => 'test'] + (array) $options; });
	ProLicense::record('test', 'valid');
}
$dec = static function ($units) { return sprintf('%s%d.%06d', $units < 0 ? '-' : '', intdiv(abs($units), 1000000), abs($units) % 1000000); };
$pick = static function (array $list) { return $list[mt_rand(0, count($list) - 1)]; };
$insert = static function ($table, array $rows) use ($exec) {
	$columns = '`' . implode('`,`', array_keys($rows[0])) . '`';
	$exec("INSERT INTO {$table} ({$columns}) VALUES " . implode(',', array_map(static function ($row) { return '(' . implode(',', array_map(static function ($value) { return null === $value ? 'NULL' : "'" . $value . "'"; }, $row)) . ')'; }, $rows)));
};
$home = get_woocommerce_currency(); $other = 'JPY' === $home ? 'EUR' : 'JPY'; $end = time() - 60; $start = $end - 60 * DAY_IN_SECONDS;
foreach ($names as $name) { $exec("CREATE TABLE {$name}_query_backup LIKE {$name}"); $exec("INSERT INTO {$name}_query_backup SELECT * FROM {$name}"); }
try {
	foreach (array_reverse($names) as $name) { $exec("DELETE FROM {$name}"); }
	wp_slimstat::$settings['auto_purge'] = 0;
	for ($i = 0; $i < 5; $i++) { $exec("INSERT INTO {$stats} (dt, resource, visit_id, country) VALUES ({$start}, '/query-fixture', " . (900000 + $i) . ", '" . ($i % 2 ? 'gb' : 'de') . "')"); $visits[] = (int) $db->insert_id; }
	// Amounts in millionths. An empty amount is stored as NULL, and a known other currency also has its own converted set.
	$facts = []; $orders = $lines = [];
	for ($id = 1; $id <= 400; $id++) {
		$currency = $pick([$home, $home, $other]); $rate = $currency === $home ? 1 : $pick([null, 3]);
		$fact = ['id' => $id * 13, 'currency' => $currency, 'rate' => $rate, 'status' => $pick(['completed', 'processing', 'refunded', 'pending']), 'channel' => $pick(['Organic', 'Email', '']), 'visit' => $pick(array_merge([null, null], $visits)), 'dt' => $pick([mt_rand($start, $end), mt_rand($start, $end), $start - 86400 * 70]),
			'net' => mt_rand(0, 9999999999), 'refund' => $pick([0, 2500001]), 'discount' => $pick([0, 0, 990000]), 'tax' => $pick([0, 190019]), 'shipping' => $pick([0, 4990000]), 'lines' => []];
		for ($line = mt_rand(0, 3); $line > 0; $line--) {
			$fact['lines'][] = ['item' => $id * 10 + $line, 'kind' => 1, 'key' => mt_rand(1, 6), 'net' => mt_rand(0, 99999999), 'refund' => $pick([0, 700000]), 'discount' => $pick([0, 300000]), 'quantity' => $pick([0, 1000000, 2500000])];
		}
		if ($id % 3) { $fact['lines'][] = ['item' => $id % 4 + 1, 'kind' => 3, 'key' => $id % 4 + 1, 'net' => mt_rand(0, 99999999), 'refund' => 0, 'discount' => 0, 'quantity' => 1000000]; }
		if (0 === $id % 5) { $fact['lines'][] = ['item' => $id * 10, 'kind' => 2, 'key' => 'save' . $id % 2, 'net' => 0, 'refund' => 0, 'discount' => $id % 2 ? 990000 : 0, 'quantity' => 0]; }
		// Another program can add a second coupon, or the same one again. The order still counts once for each code.
		if (0 === $id % 15) { $fact['lines'][] = ['item' => $id * 10 + 5, 'kind' => 2, 'key' => 'save' . $id % 2, 'net' => 0, 'refund' => 0, 'discount' => 120000, 'quantity' => 0]; }
		if (0 === $id % 25) { $fact['lines'][] = ['item' => $id * 10 + 6, 'kind' => 2, 'key' => 'save' . ($id + 1) % 2, 'net' => 0, 'refund' => 0, 'discount' => 130000, 'quantity' => 0]; }
		$fact['product_net'] = $fact['quantity'] = 0;
		foreach ($fact['lines'] as $line) { if (1 === $line['kind']) { $fact['product_net'] += $line['net']; $fact['quantity'] += $line['quantity']; } }
		$facts[] = $fact;
		$known = $rate && 1 !== $rate;
		$order = ['order_id' => $fact['id'], 'dt' => $fact['dt'], 'currency' => $currency, 'base_currency' => $home, 'status' => $fact['status'], 'channel' => $fact['channel'], 'stat_id' => $fact['visit'], 'quantity' => $dec($fact['quantity'])];
		foreach (['net', 'product_net', 'refund', 'discount', 'tax', 'shipping'] as $metric) {
			$order[$metric] = $fact[$metric] || 'net' === $metric || 'product_net' === $metric ? $dec($fact[$metric]) : null;
			$order['base_' . $metric] = $known ? $dec($fact[$metric] * $rate) : null;
		}
		$order['coupon'] = min(2, count(array_keys(array_column($fact['lines'], 'kind'), 2, true)));
		$orders[] = $order;
		foreach ($fact['lines'] as $line) {
			$row = ['order_id' => $fact['id'], 'item_id' => $line['item'], 'kind' => $line['kind'], 'product_id' => 1 === $line['kind'] ? $line['key'] : null, 'label' => 2 === $line['kind'] ? $line['key'] : 'L' . $line['key'], 'quantity' => $line['quantity'] ? $dec($line['quantity']) : null];
			foreach (['net', 'refund', 'discount'] as $metric) {
				$row[$metric] = $line[$metric] || 'net' === $metric ? $dec($line[$metric]) : null;
				$row['base_' . $metric] = $known ? $dec($line[$metric] * $rate) : null;
			}
			$lines[] = $row;
		}
	}
	$insert($names[0], $orders); $insert($names[1], $lines);

	$forget = static function () { $GLOBALS['wpdb']->query("DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE '%transient%slimstat\_ec\_%'"); wp_cache_flush(); };
	$has = static function ($fact, $kind, $key) { foreach ($fact['lines'] as $line) { if ($kind === $line['kind'] && $key === $line['key']) { return true; } } return false; };
	$scopes = [
		'all orders' => [[], static function () { return true; }],
		'one product' => [['addon_ecommerce_product' => ['equals', '3']], static function ($fact) use ($has) { return $has($fact, 1, 3); }],
		'one category and one coupon' => [['addon_ecommerce_category' => ['equals', '1'], 'addon_ecommerce_coupon' => ['equals', 'save1']], static function ($fact) use ($has) { return $has($fact, 3, 1) && $has($fact, 2, 'save1'); }],
		'one visitor country' => [['country' => ['equals', 'gb']], static function ($fact) use ($visits) { return $fact['visit'] && 1 === array_search($fact['visit'], $visits, true) % 2; }],
	];
	$hinted = [];
	$spy = static function ($sql) use (&$hinted) { if (false !== strpos($sql, '/*+')) { $hinted[] = $sql; } return $sql; };
	add_filter('query', $spy);
	foreach ([$home => $home, $other => $other, 'converted' => Report::CONVERTED] as $label => $currency) {
		foreach ($scopes as $scope => [$columns, $belongs]) {
			wp_slimstat_db::$filters_normalized['utime'] = ['start' => $start, 'end' => $end];
			wp_slimstat_db::$filters_normalized['columns'] = [Report::CURRENCY_FILTER => ['equals', $currency]] + $columns;
			$zero = ['net' => 0, 'orders' => 0, 'matched' => 0, 'refund' => 0, 'discount' => 0];
			$sum = $zero + ['tax' => 0, 'shipping' => 0, 'product_net' => 0, 'quantity' => 0]; $groups = ['channel' => [], 'product' => [], 'category' => [], 'coupon' => []];
			foreach ($facts as $fact) {
				if ($fact['dt'] < $start || 'pending' === $fact['status'] || !$belongs($fact) || (Report::CONVERTED === $currency ? !$fact['rate'] : $currency !== $fact['currency'])) { continue; }
				$times = Report::CONVERTED === $currency ? $fact['rate'] : 1;
				foreach (['net', 'refund', 'discount', 'tax', 'shipping', 'product_net'] as $metric) { $sum[$metric] += $fact[$metric] * $times; }
				$sum['quantity'] += $fact['quantity']; ++$sum['orders']; $sum['matched'] += (int) (bool) $fact['visit'];
				$parts = [['channel', $fact['channel'] ?: 'unattributed', $fact]];
				foreach ($fact['lines'] as $line) { $parts[] = [[1 => 'product', 2 => 'coupon', 3 => 'category'][$line['kind']], (string) $line['key'], $line]; }
				$seen = [];
				foreach ($parts as [$dimension, $key, $amounts]) {
					$group = $groups[$dimension][$key] ?? $zero;
					foreach (['net', 'refund', 'discount'] as $metric) { $group[$metric] += $amounts[$metric] * $times; }
					// Two lines of one product are still one order.
					if (!isset($seen[$dimension][$key])) { ++$group['orders']; $group['matched'] += (int) (bool) $fact['visit']; $seen[$dimension][$key] = true; }
					$groups[$dimension][$key] = $group;
				}
			}
			$text = static function ($values) use ($dec) { foreach ($values as $name => $value) { $values[$name] = in_array($name, ['orders', 'matched'], true) ? (string) $value : $dec($value); } ksort($values); return $values; };
			$forget(); $report = new Report(); $current = $report->overview([], true)->data()['current'];
			$current = array_map('strval', array_intersect_key($current, $sum)); ksort($current);
			$same($text($sum), $current, "{$label}, {$scope}: totals");
			foreach ($groups as $dimension => $wanted) {
				$got = [];
				foreach ($report->rows($dimension, 100) as $row) { $row = array_map('strval', $row); $got[$row['dimension']] = array_intersect_key($row, $zero); ksort($got[$row['dimension']]); }
				$wanted = array_map($text, $wanted); ksort($wanted); ksort($got);
				$same($wanted, $got, "{$label}, {$scope}: {$dimension}");
			}
		}
	}
	remove_filter('query', $spy);
	// A short view in all currencies names the order numbers of its dates, so the database never reads the whole table.
	$insert($names[0], array_map(static function ($n) use ($home, $end) { return ['order_id' => 6000 + $n, 'dt' => $end + 1 + $n % 50, 'currency' => $home, 'base_currency' => $home, 'status' => 'completed', 'net' => '2.000000', 'product_net' => '0', 'quantity' => '0']; }, range(1, 100)));
	wp_slimstat_db::$filters_normalized['utime'] = ['start' => $end + 1, 'end' => $end + 50]; wp_slimstat_db::$filters_normalized['columns'] = [Report::CURRENCY_FILTER => ['equals', Report::CONVERTED]];
	$forget(); $rows = (new Report())->rows('customer', 5); $sql = $db->last_query;
	$same(['orders' => 100, 'net' => '200.000000'], ['orders' => (int) $rows[0]['orders'], 'net' => $rows[0]['net']], 'a short view in all currencies');
	$same(true, false !== strpos($sql, 'e.order_id BETWEEN 6001 AND 6100'), 'a short view in all currencies names its order numbers: ' . $sql);
	(new Report())->rows('coupon', 5); $sql = $db->last_query;
	$same(true, false !== strpos($sql, 'e.coupon IN (1,2)') && false !== strpos($sql, 'e.currency IN ('), 'the coupon list in all currencies reads only orders with a coupon: ' . $sql);
	$same(true, count($hinted) > 10, 'the store filters use the optimizer hint');
	foreach (array_unique($hinted) as $sql) {
		$with = $db->get_results($sql, ARRAY_A); $notes = $db->get_results('SHOW WARNINGS', ARRAY_A);
		$plain = $db->get_results(preg_replace('#/\*\+.*?\*/#', '', $sql), ARRAY_A);
		sort($with); sort($plain); // Not every query asks for an order.
		if ($with !== $plain || $notes || $db->last_error) { throw new RuntimeException('FAILED: the hint changes or disturbs a query: ' . wp_json_encode([$notes, $sql])); }
	}
	$checks[] = 'the hint changes no answer and raises no warning';
	echo wp_json_encode(['result' => 'pass', 'server' => $db->get_var('SELECT VERSION()'), 'checks' => $checks, 'hinted queries' => count(array_unique($hinted))]) . "\n";
} finally {
	foreach (array_reverse($names) as $name) { $exec("DELETE FROM {$name}"); }
	foreach ($names as $name) { $exec("INSERT INTO {$name} SELECT * FROM {$name}_query_backup"); $exec("DROP TABLE {$name}_query_backup"); }
	if ($visits) { $exec("DELETE FROM {$stats} WHERE id IN (" . implode(',', $visits) . ')'); }
	false === $verdict ? delete_option(ProLicense::OPTION) : update_option(ProLicense::OPTION, $verdict, true);
	wp_slimstat::$settings = $settings; wp_slimstat_db::$filters_normalized = $filters;
	Integration::invalidate();
}
