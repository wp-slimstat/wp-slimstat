<?php
/**
 * The guided store update on a disposable store: from the 6.1.5 table and from the 6.1.6 test table,
 * stopped at every statement it runs, with erased and removed orders in between.
 *
 * `eval-file … rest` leaves out the many stops, which take most of the time.
 *
 * @license GPL-2.0-or-later
 */
use SlimStat\Ecommerce\Integration;
use SlimStat\Ecommerce\Report;
use SlimStat\Ecommerce\SplitUpgrade;
use SlimStat\Schema\Schema;
use SlimStat\Utils\OptionClaim;
if (!defined('WP_CLI') || !WP_CLI || 'tests-wordpress' !== DB_NAME) { throw new RuntimeException('Disposable tests-wordpress required.'); }
add_filter('action_scheduler_allow_async_request_runner', '__return_false');
wp_set_current_user(1);
if (!Integration::ready()) { Integration::setup(); }
$db = Integration::db(); $prefix = $GLOBALS['wpdb']->prefix;
$table = Integration::table(); $items = Integration::itemsTable(); $stats = $prefix . 'slim_stats';
$backup = '_fixture_' . substr(wp_generate_uuid4(), 0, 8);
$state = get_option(Integration::STATE); $settings = get_option('slimstat_options'); $checks = [];
$check = static function ($condition, $name) use (&$checks) { if (!$condition) { throw new RuntimeException('FAILED: ' . $name); } $checks[$name] = true; };
$exec = static function ($sql) use ($db) { if (false === $db->query($sql)) { throw new RuntimeException('Upgrade fixture SQL failed: ' . $db->last_error); } };
$rows = static function ($sql) use ($db) {
	$rows = $db->get_results($sql, ARRAY_A);
	if ($db->last_error) { throw new RuntimeException('Upgrade fixture read failed: ' . $db->last_error); }
	return $rows;
};
$tables = static function () use ($db, $table, $backup) { return array_values(preg_grep('/' . $backup . '$/', $db->get_col($db->prepare('SHOW TABLES LIKE %s', $db->esc_like($table) . '%')), PREG_GREP_INVERT)); };
/** What a killed PHP process leaves behind: the server ends the session and rolls back. */
final class SlimStatFixtureStop extends Error {}
$reconnect = static function () use ($db) { $db->close(); $db->db_connect(); };

// The two starting tables as real sites have them, written out: today's manifest cannot describe them.
$money = 'DECIMAL(26,6) NOT NULL DEFAULT 0';
$common = "order_id BIGINT UNSIGNED NOT NULL, item_id BIGINT UNSIGNED NOT NULL DEFAULT 0, kind TINYINT UNSIGNED NOT NULL DEFAULT 0,
	dt BIGINT NOT NULL DEFAULT 0, created_utc BIGINT NOT NULL DEFAULT 0, currency VARCHAR(8) NOT NULL DEFAULT '', status VARCHAR(32) NOT NULL DEFAULT '',
	stat_id INT UNSIGNED DEFAULT NULL, erased TINYINT UNSIGNED NOT NULL DEFAULT 0, product_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
	label VARCHAR(255) NOT NULL DEFAULT '', customer TINYINT UNSIGNED NOT NULL DEFAULT 0, channel VARCHAR(32) NOT NULL DEFAULT '',
	source VARCHAR(191) NOT NULL DEFAULT '', campaign VARCHAR(191) NOT NULL DEFAULT '', net {$money}, refund {$money}, discount {$money},
	tax {$money}, shipping {$money}, quantity DECIMAL(20,6) NOT NULL DEFAULT 0";
$ends = ", KEY idx_ecommerce_period (kind, currency, dt), KEY idx_ecommerce_stat (stat_id), KEY idx_ecommerce_retention (dt),
	CONSTRAINT fk_{$prefix}slim_ecommerce_stat FOREIGN KEY (stat_id) REFERENCES {$stats} (id) ON DELETE SET NULL ON UPDATE CASCADE
	) ENGINE=InnoDB COLLATE " . Schema::targetCollation($GLOBALS['wpdb']);
$shapes = [
	'6.1.5' => "CREATE TABLE {$table} ({$common}, PRIMARY KEY (order_id, item_id){$ends}",
	'6.1.6 test build' => "CREATE TABLE {$table} ({$common}, country CHAR(2) NOT NULL DEFAULT '', `returning` TINYINT UNSIGNED DEFAULT NULL,
		cohort_id BIGINT UNSIGNED NOT NULL DEFAULT 0, landing VARCHAR(255) NOT NULL DEFAULT '', device VARCHAR(16) NOT NULL DEFAULT '',
		base_currency VARCHAR(8) NOT NULL DEFAULT '', fx_rate DECIMAL(22,12) DEFAULT NULL, fx_divide TINYINT UNSIGNED NOT NULL DEFAULT 0,
		fx_provider VARCHAR(24) NOT NULL DEFAULT '', base_net DECIMAL(26,6) DEFAULT NULL, base_refund DECIMAL(26,6) DEFAULT NULL,
		base_discount DECIMAL(26,6) DEFAULT NULL, base_tax DECIMAL(26,6) DEFAULT NULL, base_shipping DECIMAL(26,6) DEFAULT NULL,
		PRIMARY KEY (order_id, item_id, kind), KEY idx_ecommerce_base (base_currency, kind, dt), KEY idx_ecommerce_cohort (cohort_id, kind, dt, order_id),
		KEY idx_ecommerce_sales (currency, kind, dt, status, stat_id, net){$ends}",
];

// More than two batches of orders, far above the ids WooCommerce gives here.
const FIRST = 50000000;
const ORDERS = 4100;
const ERASE = FIRST + 7;
const REMOVE = FIRST + 9;
$dec = static function ($units) { return sprintf('%s%d.%06d', $units < 0 ? '-' : '', intdiv(abs($units), 1000000), abs($units) % 1000000); };
$fixture = static function (string $shape, array $visits) use ($dec) {
	$later = '6.1.5' !== $shape;
	$zero = ['refund' => 0, 'discount' => 0, 'tax' => 0, 'shipping' => 0, 'quantity' => 0];
	for ($n = 0; $n < ORDERS; $n++) {
		// Every id is used twice as far apart as the last: batches must not count on dense ids.
		$id = FIRST + $n + (int) floor($n / 100) * 37;
		$erased = 0 === $n % 97;
		$currency = 0 === $n % 5 ? 'EUR' : 'USD';
		$rate = 'EUR' === $currency ? (0 === $n % 15 ? null : 2) : 1;
		$dt = 1700000000 + $n * 901;
		$base = [
			'order_id' => $id, 'dt' => $dt, 'created_utc' => $dt - 3600, 'currency' => $currency, 'status' => 0 === $n % 11 ? 'refunded' : 'completed',
			'stat_id' => $erased || 0 === $n % 3 ? null : $visits[$n % count($visits)], 'erased' => (int) $erased, 'customer' => $n % 3,
			'channel' => $erased ? '' : 'Organic', 'source' => $erased ? '' : 'müller "' . ($n % 7) . '"', 'campaign' => $erased ? '' : '夏' . $n % 4,
		];
		if ($later) {
			$base += ['country' => $erased ? '' : 'DE', 'returning' => $erased ? null : $n % 2, 'cohort_id' => $erased ? 0 : $id - $n % 2, 'landing' => $erased ? '' : '/start', 'device' => $erased ? '' : 'mobile',
				'base_currency' => 'USD', 'fx_rate' => 'EUR' === $currency && $rate ? '2.000000000000' : null, 'fx_divide' => 0, 'fx_provider' => 'EUR' === $currency && $rate ? 'fixture' : ''];
		}
		$one = 10000001 + $n; $two = 0 === $n % 4 ? 333333 : 0;
		$parts = [['item_id' => 0, 'kind' => 0, 'net' => $one + $two, 'refund' => 0 === $n % 11 ? $one : 0, 'discount' => 0 === $n % 6 ? 500001 : 0, 'tax' => $n % 2 ? 190019 : 0, 'shipping' => 0 === $n % 8 ? 4990000 : 0]];
		// One order without any product line, as a shipping-only or fee-only order has.
		if (3 !== $n) { $parts[] = ['item_id' => $id * 4, 'kind' => 1, 'product_id' => 100 + $n % 9, 'label' => 'Product ' . $n % 9, 'net' => $one, 'refund' => 0 === $n % 11 ? $one : 0, 'quantity' => 1500000]; }
		if ($two && 3 !== $n) { $parts[] = ['item_id' => $id * 4 + 1, 'kind' => 1, 'product_id' => 200, 'label' => '', 'net' => $two, 'quantity' => 0]; }
		if (0 === $n % 6) { $parts[] = ['item_id' => $id * 4 + 2, 'kind' => 2, 'label' => 'SAVE', 'net' => 0, 'discount' => 500001]; }
		// The same coupon once more, as another program can add it.
		if (0 === $n % 12) { $parts[] = ['item_id' => $id * 4 + 3, 'kind' => 2, 'label' => 'SAVE', 'net' => 0, 'discount' => 1]; }
		// A coupon for free delivery takes nothing off the price.
		if (3 === $n % 12) { $parts[] = ['item_id' => $id * 4 + 2, 'kind' => 2, 'label' => 'FREEPOST', 'net' => 0]; }
		if ($later && 0 === $n % 2) { $parts[] = ['item_id' => $id * 4, 'kind' => 3, 'label' => 'Shoes', 'net' => $one, 'quantity' => 1000000]; }
		foreach ($parts as $part) {
			$part += ['product_id' => 0, 'label' => ''] + $zero;
			if ($later) {
				foreach (['net', 'refund', 'discount', 'tax', 'shipping'] as $metric) { $part['base_' . $metric] = $rate ? $dec($part[$metric] * $rate) : null; }
			}
			foreach (array_merge(['net'], array_keys($zero)) as $metric) { $part[$metric] = $dec($part[$metric]); }
			yield $part + $base;
		}
	}
};
/** The answer, worked out here in PHP from the earlier rows and the rules of the two tables, not by the update's SQL. */
$expected = static function (iterable $list) use ($dec) {
	$units = static function ($value) { return (int) str_replace('.', '', $value); };
	$orders = []; $lines = [];
	foreach ($list as $row) {
		if (REMOVE === $row['order_id']) { continue; }
		$foreign = $row['currency'] !== ($row['base_currency'] ?? '');
		$known = $foreign && isset($row['base_net']);
		$empty = static function ($name) use ($row, $units) { return 0 === $units($row[$name]) ? null : $row[$name]; };
		if (0 === $row['kind']) {
			$order = array_intersect_key($row, array_flip(['order_id', 'dt', 'currency', 'status', 'stat_id', 'erased', 'customer', 'channel', 'source', 'campaign', 'net']))
				+ ['product_net' => 0, 'quantity' => 0, 'coupon' => 0, 'base_product_net' => $known ? 0 : null, 'country' => $row['country'] ?? '', 'returning' => $row['returning'] ?? null, 'cohort_id' => $row['cohort_id'] ?? 0,
					'landing' => $row['landing'] ?? '', 'device' => $row['device'] ?? '', 'base_currency' => $row['base_currency'] ?? '',
					'fx_rate' => $foreign ? $row['fx_rate'] ?? null : null, 'fx_divide' => $foreign ? $row['fx_divide'] ?? null : null, 'fx_provider' => $foreign ? $row['fx_provider'] ?? null : null];
			foreach (['refund', 'discount', 'tax', 'shipping'] as $metric) { $order[$metric] = $empty($metric); }
			foreach (['net', 'refund', 'discount', 'tax', 'shipping'] as $metric) { $order['base_' . $metric] = $known ? $row['base_' . $metric] : null; }
			if (ERASE === $row['order_id']) { $order = array_replace($order, Integration::ERASED); }
			$orders[$row['order_id']] = $order;
			continue;
		}
		$line = array_intersect_key($row, array_flip(['order_id', 'item_id', 'kind', 'label', 'net']))
			+ ['product_id' => 1 === $row['kind'] ? $row['product_id'] : null, 'refund' => $empty('refund'), 'discount' => $empty('discount'), 'quantity' => $empty('quantity')];
		foreach (['net', 'refund', 'discount'] as $metric) { $line['base_' . $metric] = $known ? $row['base_' . $metric] : null; }
		$lines[] = $line;
		if (2 === $row['kind']) { $orders[$row['order_id']]['coupon'] = min(2, $orders[$row['order_id']]['coupon'] + 1); }
		if (1 === $row['kind']) {
			$orders[$row['order_id']]['product_net'] += $units($row['net']);
			$orders[$row['order_id']]['quantity'] += $units($row['quantity']);
			if ($known) { $orders[$row['order_id']]['base_product_net'] += $units($row['base_net']); }
		}
	}
	foreach ($orders as &$order) {
		foreach (['product_net', 'quantity', 'base_product_net'] as $sum) { if (null !== $order[$sum]) { $order[$sum] = $dec($order[$sum]); } }
	}
	unset($order);
	$text = static function ($row) { ksort($row); return array_map(static function ($value) { return null === $value ? null : (string) $value; }, $row); };
	return [array_map($text, array_values($orders)), array_map($text, $lines)];
};
// Keep whole orders together so even the last line contributes to its order totals.
$batches = static function (iterable $source) {
	$batch = [];
	$last = null;
	foreach ($source as $row) {
		if (count($batch) >= 500 && $row['order_id'] !== $last) {
			yield $batch;
			$batch = [];
		}
		$batch[] = $row;
		$last = $row['order_id'];
	}
	if ($batch) { yield $batch; }
};
$answers = static function (iterable $source, int $first = 0) use ($batches, $expected) {
	foreach ($batches($source) as $batch) {
		$tables = $expected($batch);
		usort($tables[1], static function ($a, $b) { return [(int) $a['order_id'], (int) $a['item_id'], (int) $a['kind']] <=> [(int) $b['order_id'], (int) $b['item_id'], (int) $b['kind']]; });
		foreach ($tables as $side => $records) {
			foreach ($records as $row) {
				if ($row['order_id'] >= $first) { yield $side => $row; }
			}
		}
	}
};
// Each comparison runs against stationary tables. Page in primary key order, including the unsplit 6.1.5 key.
$scan = static function ($sql, $side = 0) use ($rows) {
	for ($offset = 0; ; $offset += 500) {
		$page = $rows("{$sql} LIMIT 500 OFFSET {$offset}");
		foreach ($page as $row) { ksort($row); yield $side => $row; }
		if (count($page) < 500) { return; }
	}
};
$actual = static function ($unsplit = false) use ($scan, $table, $items) {
	yield from $scan("SELECT * FROM {$table} ORDER BY order_id" . ($unsplit ? ', item_id' : ''));
	yield from $scan("SELECT * FROM {$items} ORDER BY order_id, item_id, kind", 1);
};
// One spillable stream per table. Compare the exact bytes of each typed row, including NULLs.
$snapshot = static function (iterable $records) {
	$streams = [fopen('php://temp/maxmemory:524288', 'w+b'), fopen('php://temp/maxmemory:524288', 'w+b')];
	if (in_array(false, $streams, true)) { throw new RuntimeException('Cannot open fixture snapshot'); }
	$counts = [0, 0];
	foreach ($records as $side => $row) {
		$bytes = serialize($row);
		if (strlen($bytes) !== fwrite($streams[$side], $bytes)) { throw new RuntimeException('Incomplete fixture snapshot'); }
		++$counts[$side];
	}
	return ['counts' => $counts, 'streams' => $streams];
};
$same = static function ($snapshot, iterable $records, &$difference = null) {
	['counts' => $counts, 'streams' => $streams] = $snapshot;
	foreach ($streams as $stream) { if (!rewind($stream)) { throw new RuntimeException('Cannot rewind fixture snapshot'); } }
	$seen = [0, 0];
	foreach ($records as $side => $row) {
		++$seen[$side];
		$bytes = serialize($row);
		if ($bytes !== fread($streams[$side], strlen($bytes))) {
			$difference = "Table {$side}, row {$seen[$side]} differs. ";
			return false;
		}
	}
	$difference = $counts === $seen ? '' : 'Expected ' . implode('/', $counts) . ' rows, found ' . implode('/', $seen) . '. ';
	return $counts === $seen;
};
$drop = static function () use ($exec, $table, $items, $db) {
	foreach (["{$table}_new", $items, $table, "{$table}_old"] as $name) { $exec("DROP TABLE IF EXISTS {$name}"); }
};
$loaded = null;
$load = static function (string $shape, ?iterable $list = null) use (&$loaded, $batches, $drop, $exec, $shapes, $db, $table, $state, $backup) {
	$drop();
	$exec($shapes[$shape]);
	$old = $state; $old['version'] = '6.1.5' === $shape ? 1 : 2; unset($old['upgrading']);
	update_option(Integration::STATE, $old, true);
	delete_option('slimstat_ec_import');
	// Written once, then copied: this runs before every stop.
	if (null === $list) {
		if ($loaded !== $shape) { throw new RuntimeException('No saved fixture for this schema'); }
		$exec("INSERT INTO {$table} SELECT * FROM {$table}_filled{$backup}");
		return;
	}
	$count = 0;
	foreach ($batches($list) as $chunk) {
		$columns = array_keys($chunk[0]);
		$count += count($chunk);
		$values = [];
		foreach ($chunk as $row) {
			$row = array_replace(array_flip($columns), $row);
			$values[] = '(' . implode(',', array_map(static function ($value) use ($db) { return null === $value ? 'NULL' : "'" . $db->_real_escape((string) $value) . "'"; }, $row)) . ')';
		}
		$exec("INSERT INTO {$table} (`" . implode('`,`', $columns) . '`) VALUES ' . $db->remove_placeholder_escape(implode(',', $values)));
	}
	$exec("DROP TABLE IF EXISTS {$table}_filled{$backup}");
	$exec("CREATE TABLE {$table}_filled{$backup} LIKE {$table}"); $exec("INSERT INTO {$table}_filled{$backup} SELECT * FROM {$table}");
	$loaded = $shape;
	return $count;
};
$setup = static function () { Integration::setup(); };
$order = null; $visits = []; $real = []; $entry = 0;
// A shopper on the checkout page, for this process and for the real request further down.
$shopper = <<<'PHP'
wp_set_current_user(0);
wp_slimstat::$settings = array_merge(wp_slimstat::$settings, ['tracking' => 'on', 'set_tracker_cookie' => 'on', 'gdpr_enabled' => 'off', 'ignore_ip' => '', 'ignore_browsers' => '', 'ignore_resources' => '']);
$_COOKIE['slimstat_tracking_code'] = SlimStat\Tracker\Utils::getValueWithChecksum(1900009998);
$_SERVER['HTTP_REFERER'] = home_url('/upgrade-fixture/checkout'); $_SERVER['REMOTE_ADDR'] = '198.51.100.32';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
PHP;
$sell = static function (int $id) { Integration::associate(new class($id) { private $id; public function __construct($id) { $this->id = $id; } public function get_id() { return $this->id; } }); };

foreach ([$table, $items] as $name) { $exec("CREATE TABLE {$name}{$backup} LIKE {$name}"); $exec("INSERT INTO {$name}{$backup} SELECT * FROM {$name}"); }
try {
	for ($i = 0; $i < 6; $i++) { $exec("INSERT INTO {$stats} (dt, resource, visit_id) VALUES (1700000000, '/upgrade-fixture', 0)"); $visits[] = (int) $db->insert_id; }
	$exec("INSERT INTO {$stats} (dt, resource, visit_id, browser_type, notes) VALUES (" . wp_slimstat::now() . ", '/upgrade-fixture/checkout', 1900009998, 0, '[ec:eligible]')"); $entry = (int) $db->insert_id;

	foreach (array_keys($shapes) as $shape) {
		// Generate the expected rows separately so WP-CLI never holds three full tables in memory.
		$inputCount = $load($shape, $fixture($shape, $visits));
		$want = $snapshot($answers($fixture($shape, $visits)));
		$check(!Integration::ready() && SplitUpgrade::pending(), "{$shape}: the earlier table asks for the update");
		// The first admin request after a plugin update runs ensure(); a large shop must not wait there.
		$before = $rows("SHOW CREATE TABLE {$table}");
		$report = Schema::ensure($db, $prefix, static function () { return Schema::targetCollation($GLOBALS['wpdb']); });
		$check([] === $report['failed'] && $before === $rows("SHOW CREATE TABLE {$table}") && [$table] === $tables(), "{$shape}: a plugin update leaves the shop table to the update button");
		$drift = Schema::requiredColumnDrift(Schema::columnDrift($db, $prefix), []);
		$check(!preg_grep('/slim_ecommerce/', array_merge($drift['missing'], $drift['narrow'])), "{$shape}: the waiting table is not reported as damaged");

		// Uninterrupted, counting the statements. Erase and remove first: both must survive the change.
		$writes = 0; $count = static function ($sql) use (&$writes, $table) {
			if (preg_match('/^\s*(START|COMMIT)/', $sql) || (preg_match('/^\s*(CREATE|DROP|RENAME|DELETE|INSERT|UPDATE|ALTER)/', $sql) && false !== strpos($sql, $table))) { ++$writes; }
			return $sql;
		};
		Integration::eraseOrder(new class { public function get_id() { return ERASE; } });
		Integration::sync(REMOVE);
		add_filter('query', $count);
		$setup();
		remove_filter('query', $count);
		$check($same($want, $actual()), "{$shape}: every order, line, sum, visit link and erased mark is carried over");
		$check(Integration::ready() && [$table, $items] === $tables(), "{$shape}: only the two tables remain");
		$indexes = Schema::indexState($db, 'slim_ecommerce', $prefix);
		$check(!$indexes['missing'] && !$indexes['malformed'], "{$shape}: the orders table has every index");
		$itemsIndexes = Schema::indexState($db, 'slim_ecommerce_items', $prefix);
		$check(!$itemsIndexes['missing'] && !$itemsIndexes['malformed'], "{$shape}: the line table has both lookup indexes");
		$linked = (int) $db->get_var("SELECT COUNT(*) FROM {$table} WHERE stat_id = {$visits[1]}");
		$exec("DELETE FROM {$stats} WHERE id = {$visits[1]}");
		$check($linked > 0 && 0 === (int) $db->get_var("SELECT COUNT(*) FROM {$table} e LEFT JOIN {$stats} s ON s.id = e.stat_id WHERE e.stat_id IS NOT NULL AND s.id IS NULL"), "{$shape}: a removed visit still clears its order link");
		$exec("INSERT INTO {$stats} (id, dt, resource, visit_id) VALUES ({$visits[1]}, 1700000000, '/upgrade-fixture', 0)");
		$before = $snapshot($actual()); $setup();
		$check($same($before, $actual()) && [$table, $items] === $tables(), "{$shape}: pressing the button again changes nothing");
		unset($before);

		// Stop before every single statement; then erase, remove, and press the button again.
		$check($writes > 20, "{$shape}: the statement counter sees the update");
		for ($stop = 1; 'rest' !== ($args[0] ?? '') && $stop <= $writes; $stop++) {
			$load($shape);
			$seen = 0;
			$kill = static function ($sql) use (&$seen, &$writes, $stop, $count) {
				$last = $writes; $count($sql); if ($writes > $last) { $writes = $last; if (++$seen === $stop) { throw new SlimStatFixtureStop(); } }
				return $sql;
			};
			add_filter('query', $kill);
			try { $setup(); $stopped = false; } catch (SlimStatFixtureStop $error) { $stopped = true; }
			remove_filter('query', $kill);
			$check($stopped, "{$shape}: every statement can be stopped");
			$reconnect();
			// A killed request cannot give its lock back; the next one starts when that lock is out of date.
			$db->query("UPDATE {$GLOBALS['wpdb']->options} SET option_value = '1' WHERE option_name = 'slimstat_ec_import'");
			wp_cache_flush();
			$present = SplitUpgrade::orderTables();
			$earlier = array_filter($present, [SplitUpgrade::class, 'isEarlier']);
			if (isset($present[$table], $present[$table . '_old'])) { $check([ORDERS, ORDERS] === SplitUpgrade::progress(), "{$shape}: after the switch the page shows all orders as copied"); }
			if ($earlier) {
				$check($inputCount === (int) $db->get_var('SELECT COUNT(*) FROM ' . key($earlier)), "{$shape}: the earlier table stays whole until the end");
			} else {
				$check($want['counts'][0] + 1 === (int) $db->get_var("SELECT COUNT(*) FROM {$table}"), "{$shape}: the earlier table leaves only after the new one is complete");
			}
			Integration::eraseOrder(new class { public function get_id() { return ERASE; } });
			Integration::sync(REMOVE);
			foreach (array_keys($present) as $name) {
				$check(0 === (int) $db->get_var($db->prepare("SELECT COUNT(*) FROM {$name} WHERE order_id = %d OR (order_id = %d AND (erased = 0 OR stat_id IS NOT NULL OR source <> ''))", REMOVE, ERASE)), "{$shape}: erasure and removal reach every copy");
			}
			$setup();
			if (!$same($want, $actual(), $difference) || [$table, $items] !== $tables() || !Integration::ready()) { throw new RuntimeException("FAILED: {$shape}: stopped before statement {$stop}, the next try does not give the same result. " . $difference . implode(' ', $tables())); }
		}
		if ($stop > $writes) { $check(true, "{$shape}: stopped before each of its {$writes} statements, the next try gives the same result"); }
		unset($want, $error);
	}

	// The rest once, on the released shape.
	$load('6.1.5', $fixture('6.1.5', $visits));
	$want = $snapshot($answers($fixture('6.1.5', $visits)));
	Integration::eraseOrder(new class { public function get_id() { return ERASE; } }); Integration::sync(REMOVE);
	$check([['erased' => '1', 'source' => '']] === $rows("SELECT DISTINCT erased, source FROM {$table} WHERE order_id = " . ERASE), 'erasure works on the 6.1.5 table, which lacks some of the cleared columns');
	$linked = $rows("SELECT order_id, stat_id FROM {$table} WHERE kind = 0 AND stat_id IS NOT NULL LIMIT 1")[0];
	$exec('START TRANSACTION');
	$exec("UPDATE {$stats} SET ip = '203.0.113.7', visit_id = 4000000000 WHERE id = {$linked['stat_id']}");
	SlimStat\Services\Privacy\DataEraser::anonymizeByIp('203.0.113.7');
	$check([['erased' => '1', 'stat_id' => null]] === $rows("SELECT DISTINCT erased, stat_id FROM {$table} WHERE order_id = {$linked['order_id']}"), 'erasing by IP address also clears its orders before the update');
	$exec('ROLLBACK');

	// MySQL 5.7 and MariaDB before 10.6 can stop between the two renames.
	$exec("CREATE TABLE {$table}_new LIKE {$table}"); $exec("RENAME TABLE {$table} TO {$table}_old");
	$exec("DROP TABLE {$table}_new");
	$setup();
	$check($same($want, $actual()) && [$table, $items] === $tables(), 'an update stopped between the two renames is taken up again');

	// Something writes a wrong copy: it must be noticed, and the originals stay.
	$load('6.1.5');
	$earlierSql = "SELECT * FROM {$table} ORDER BY order_id, item_id";
	$original = $snapshot($scan($earlierSql));
	$spoil = static function ($sql) use ($table) { return 0 === strpos($sql, "INSERT INTO {$table}_new") ? str_replace('o.net,', 'o.net + 0.000001,', $sql) : $sql; };
	add_filter('query', $spoil);
	try { $setup(); $message = ''; } catch (RuntimeException $error) { $message = $error->getMessage(); }
	remove_filter('query', $spoil);
	$check(false !== strpos($message, 'did not match') && !Integration::ready() && [$table] === $tables() && $same($original, $scan($earlierSql)), 'a copy that is wrong by a millionth is refused and the originals stay');

	// A server that refuses the work: a few tries, a message, and the old table untouched.
	$attempts = 0;
	$deny = static function ($sql) use ($table, &$attempts) { if (0 === strpos($sql, "INSERT INTO {$table}")) { ++$attempts; return 'INSERT INTO slimstat_fixture_missing_table VALUES (1)'; } return $sql; };
	$suppress = $db->suppress_errors(true); add_filter('query', $deny);
	try { $setup(); $message = ''; } catch (RuntimeException $error) { $message = $error->getMessage(); }
	finally { remove_filter('query', $deny); $db->suppress_errors($suppress); }
	$check('' !== $message && $attempts > 0 && $attempts <= 3 && !Integration::ready() && $same($original, $scan($earlierSql)), 'a refusing server ends after a few tries and keeps the originals');
	unset($original);

	$load('6.1.5');
	$lock = OptionClaim::acquire('slimstat_ec_import', 60);
	try { $setup(); $message = ''; } catch (RuntimeException $error) { $message = $error->getMessage(); }
	finally { OptionClaim::delete('slimstat_ec_import', $lock); }
	$check(false !== strpos($message, 'already running'), 'the lock keeps a second update out');

	// An erasure and a removal that ran while their orders were being copied reach only the earlier table.
	// The shop sells before, during and after the copy. FIRST + 1 has a visit already, FIRST + 3 has none.
	$load('6.1.5');
	$settingsNow = wp_slimstat::$settings; $server = $_SERVER; $cookies = $_COOKIE; eval($shopper);
	$new = FIRST + 100000; $sell($new);
	$step = 0; $renamed = 0;
	$late = static function ($sql) use ($table, $exec, $sell, $new, &$step, &$renamed) {
		if (0 === strpos($sql, "RENAME TABLE {$table} TO")) { $renamed = 1; } elseif (1 === $renamed) {
			$renamed = 2;
			$sell($new + 2); $sell(ERASE);
		}
		if ('COMMIT' === $sql) { $step++; } elseif (1 === $step) {
			$step = 2;
			$exec("UPDATE {$table} SET erased = 1, stat_id = NULL, source = '' WHERE order_id = " . ERASE);
			$exec("DELETE FROM {$table} WHERE order_id = " . REMOVE);
			foreach ([$new + 1, FIRST + 1, FIRST + 3] as $id) { $sell($id); }
		}
		return $sql;
	};
	add_filter('query', $late); $setup(); remove_filter('query', $late);
	wp_slimstat::$settings = $settingsNow; $_SERVER = $server; $_COOKIE = $cookies; wp_set_current_user(1);
	$check(2 === $renamed && [(string) (FIRST + 3), (string) $new, (string) ($new + 1), (string) ($new + 2)] === $db->get_col("SELECT order_id FROM {$table} WHERE stat_id = {$entry} ORDER BY order_id"), 'orders taken before, during and after the copy keep the visit behind them');
	$exec("DELETE FROM {$table} WHERE order_id >= {$new}"); $exec("UPDATE {$table} SET stat_id = NULL WHERE order_id = " . (FIRST + 3));
	$check(2 < $step && Integration::ready() && $same($want, $actual()), 'an erasure and a removal that miss the copy are repeated on it');

	// A slow server: the request ends after its time, the background job does the rest.
	$load('6.1.5');
	$slept = false;
	$slow = static function ($sql) use ($table, &$slept) { if (!$slept && 'COMMIT' === $sql) { $slept = true; sleep(10); } return $sql; };
	add_filter('query', $slow); $setup(); remove_filter('query', $slow);
	$next = get_option(Integration::STATE);
	$check(!Integration::ready() && 2000 === $next['upgrading'][0] && ORDERS === $next['upgrading'][1], 'a request stops after its time and records how far it is');
	$check(as_has_scheduled_action('slimstat_ecommerce_import', [], Integration::GROUP), 'the background job continues the update');
	$shown = static function () { ob_start(); $available = true; $state = get_option(Integration::STATE); include SLIMSTAT_DIR . '/admin/view/partials/ecommerce.php'; return ob_get_clean(); };
	$check(false !== strpos($shown(), '2,000 of 4,100 orders'), 'the page shows the progress');
	$lock = OptionClaim::acquire('slimstat_ec_import', 60); $before = $snapshot($actual(true)); $setup();
	$check($same($before, $actual(true)) && !empty(get_option(Integration::STATE)['upgrading']), 'the button leaves a running update to the job that holds the lock');
	unset($before);
	OptionClaim::delete('slimstat_ec_import', $lock);
	// While it waits: a killed job is picked up by the hourly maintenance.
	as_unschedule_all_actions('slimstat_ecommerce_import', [], Integration::GROUP);
	Integration::maintenance();
	$check(as_has_scheduled_action('slimstat_ecommerce_import', [], Integration::GROUP), 'the hourly maintenance takes up a killed update');
	Integration::eraseOrder(new class { public function get_id() { return ERASE; } }); Integration::sync(REMOVE);
	Integration::import();
	// The same hourly job removes the 1,000 oldest orders past the retention time. They must not come back.
	$first = FIRST + 1370;
	unset($want);
	$left = $snapshot($answers($fixture('6.1.5', $visits), $first));
	$check(ORDERS - 1000 === $left['counts'][0] && Integration::ready() && $same($left, $actual()) && !isset(get_option(Integration::STATE)['upgrading']), 'the background job finishes the update, without the orders the clean-up removed meanwhile');
	unset($left);

	// Real orders and a real WordPress request between the plugin update and the button.
	$real[] = $order = wc_create_order(); $order->set_status('completed'); $order->set_total('12.00'); $order->save();
	$real[] = $deleted = wc_create_order(); $deleted->set_status('completed'); $deleted->set_total('7.00'); $deleted->save();
	$load('6.1.5', new LimitIterator($fixture('6.1.5', $visits), 0, 30));
	foreach ($real as $one) { $exec("INSERT INTO {$table} (order_id, dt, currency, status, net, stat_id) VALUES ({$one->get_id()}, " . time() . ", 'USD', 'completed', 12, {$visits[0]})"); }
	$retained = $rows("SELECT * FROM {$table} WHERE order_id <> {$deleted->get_id()} ORDER BY order_id, item_id");
	Integration::sync($order->get_id());
	$check($retained === $rows("SELECT * FROM {$table} WHERE order_id <> {$deleted->get_id()} ORDER BY order_id, item_id"), 'an order change before the update leaves the earlier table as it is');
	$code = '$id = ' . (int) $deleted->get_id() . '; ' . <<<'PHP'
if (SlimStat\Ecommerce\Integration::ready()) { throw new RuntimeException('Expected pending upgrade'); }
echo "shop:pending\n";
$order = wc_get_order($id);
if (!$order) { throw new RuntimeException('Missing deletion fixture'); }
echo "shop:loaded\n";
$order->delete(true);
echo "shop:deleted\n";
$jobs = as_get_scheduled_actions(['hook' => 'slimstat_ecommerce_sync', 'args' => [$id], 'group' => SlimStat\Ecommerce\Integration::GROUP, 'status' => 'pending'], 'ids');
if (!$jobs) { throw new RuntimeException('Permanent deletion did not enqueue cleanup'); }
foreach ($jobs as $job) {
	ActionScheduler::runner()->process_action($job, 'upgrade-deletion-regression');
	echo 'shop:job-' . ActionScheduler::store()->get_status($job) . "\n";
}
// Keep WooCommerce's order hooks and email rendering. Don't send this synthetic
// notification through the E2E mail sink, which decodes the entire suite's inbox.
add_filter( 'woocommerce_mail_callback', static function () { return '__return_true'; } );
$new = wc_create_order();
echo "shop:created\n";
$new->set_status('completed'); $new->set_total('5.00'); $new->save();
PHP
	. "\n{$shopper}\n" . <<<'PHP'
do_action('woocommerce_checkout_order_created', $new);
echo 'new-order-' . $new->get_id() . '-end';
PHP;
	as_unschedule_all_actions('slimstat_ecommerce_sync', [$deleted->get_id()], Integration::GROUP);
	$result = WP_CLI::runcommand('eval ' . escapeshellarg($code), ['launch' => true, 'return' => 'all', 'exit_error' => false]);
	// Only report fixture markers and known errors. WP-CLI output can include paths, SQL and order details.
	preg_match_all( '/^(?:shop:(?:pending|loaded|deleted|job-(?:complete|failed|pending|canceled|in-progress)|created)|new-order-\d+-end)$/m', $result->stdout, $stages );
	preg_match_all( '/Expected pending upgrade|Missing deletion fixture|Permanent deletion did not enqueue cleanup|Allowed memory size of \d+ bytes exhausted|Fatal error/i', $result->stderr, $errors );
	fwrite( STDERR, 'Store upgrade child ' . wp_json_encode( [
		'exit' => $result->return_code, 'stdout' => $stages[0], 'stderr' => $errors[0], 'stderr_bytes' => strlen( $result->stderr ),
	] ) . PHP_EOL );
	$check(0 === $result->return_code && 1 === preg_match('/new-order-(\d+)-end/', $result->stdout, $match), 'before the update a shop can take and delete orders');
	wp_cache_flush();
	$real[1] = $new = wc_get_order((int) $match[1]);
	$check([['stat_id' => (string) $entry]] === $rows("SELECT stat_id FROM {$table} WHERE order_id = {$new->get_id()}"), 'before the update a checkout still records the visit behind its order');
	$check($retained === $rows("SELECT * FROM {$table} WHERE order_id <> {$new->get_id()} ORDER BY order_id, item_id"), 'a deleted order leaves the earlier table, all others stay unchanged');

	// Two refunds of one order must count once each, however often the order is read.
	wc_create_refund(['order_id' => $order->get_id(), 'amount' => '2.00']); wc_create_refund(['order_id' => $order->get_id(), 'amount' => '3.00']);
	$setup();
	$check(get_option('slimstat_options') === $settings, 'the update leaves the privacy and retention settings alone');
	$next = get_option(Integration::STATE);
	$check(false === $next['recent_complete'] && abs($next['recent_since'] - (time() - 90 * DAY_IN_SECONDS)) < 30, 'the import starts with the last ninety days');
	for ($i = 0; $i < 100 && empty(get_option(Integration::STATE)['complete']); $i++) { Integration::import(); }
	$check(!empty(get_option(Integration::STATE)['complete']), 'the import finishes');
	foreach ([1, 2] as $again) { Integration::sync($order->get_id()); }
	$stored = $rows("SELECT net, refund, stat_id FROM {$table} WHERE order_id = {$order->get_id()}");
	$check([['net' => '7.000000', 'refund' => '5.000000', 'stat_id' => (string) $visits[0]]] === $stored, 'two refunds are counted once each and the visit link stays');
	$check([['net' => '5.000000', 'stat_id' => (string) $entry]] === $rows("SELECT net, stat_id FROM {$table} WHERE order_id = {$new->get_id()}"), 'an order placed before the update is in the reports after it, with its visit');
	$check(0 === (int) $db->get_var("SELECT COUNT(*) FROM {$table} WHERE order_id >= " . FIRST) + (int) $db->get_var("SELECT COUNT(*) FROM {$items} WHERE order_id >= " . FIRST), 'orders WooCommerce no longer has leave with their lines');
	echo wp_json_encode(['result' => 'pass', 'server' => $db->get_var('SELECT VERSION()'), 'checks' => array_keys($checks)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
} finally {
	wp_cache_flush();
	$drop();
	$exec("DROP TABLE IF EXISTS {$table}_filled{$backup}");
	foreach (['slim_ecommerce' => $table, 'slim_ecommerce_items' => $items] as $suffix => $name) {
		$exec(Schema::createTableSql($suffix, $prefix, Schema::targetCollation($GLOBALS['wpdb'])));
		$exec("INSERT INTO {$name} SELECT * FROM {$name}{$backup}"); $exec("DROP TABLE {$name}{$backup}");
	}
	if ($visits) { $exec("DELETE FROM {$stats} WHERE id IN (" . implode(',', array_merge($visits, [$entry])) . ')'); }
	delete_option('slimstat_ec_import');
	update_option(Integration::STATE, $state, true);
	foreach ($real as $one) {
		$one = $one ? wc_get_order($one->get_id()) : null;
		if ($one) { $id = $one->get_id(); $one->delete(true); Integration::sync($id); }
	}
	Integration::invalidate();
}
