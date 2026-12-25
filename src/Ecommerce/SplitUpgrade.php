<?php
/** @license GPL-2.0-or-later */
namespace SlimStat\Ecommerce;

use SlimStat\Schema\Schema;
use SlimStat\StorageOptimization\SiteStorage;

/**
 * Moves the shop table of 6.1.5 and of the 6.1.6 test builds (orders and their lines in one table) into
 * slim_ecommerce and slim_ecommerce_items.
 *
 * The earlier table stays in use, unchanged, until a full copy beside it has the same orders, lines and
 * money. Then the two change names in one statement. Each request continues from what the tables show,
 * so it may stop anywhere.
 */
final class SplitUpgrade
{
	private const BATCH = 2000;
	private const SECONDS = 10;
	private const MONEY = ['refund', 'discount', 'tax', 'shipping'];

	/** Every table that can hold orders now, earliest copy first, with its columns. */
	public static function orderTables(): array
	{
		$tables = [];
		foreach (['_old', '', '_new'] as $suffix) {
			$columns = self::columns(Integration::table() . $suffix);
			if ($columns) { $tables[Integration::table() . $suffix] = $columns; }
		}
		return $tables;
	}

	/** The earlier shape by its columns, never by a version number. */
	public static function isEarlier(array $columns): bool
	{
		return in_array('item_id', $columns, true);
	}

	public static function pending(): bool
	{
		$tables = self::orderTables();
		return isset($tables[Integration::table() . '_old']) || self::isEarlier($tables[Integration::table()] ?? []);
	}

	/** @return array{0:int,1:int} Orders copied so far and orders in total. */
	public static function progress(): array
	{
		$live = Integration::table();
		$tables = self::orderTables();
		$total = isset($tables[$live]) ? (int) self::value("SELECT COUNT(DISTINCT order_id) FROM {$live}") : 0;
		if (isset($tables[$live . '_old'])) { return [$total, $total]; } // Only the last check and the removal of the earlier table are left.
		return [isset($tables[$live . '_new']) ? (int) self::value("SELECT COUNT(*) FROM {$live}_new") : 0, $total];
	}

	/**
	 * One bounded part of the work.
	 *
	 * @param callable $renew Extends the import lock, or throws when another process holds it.
	 * @return bool True when all is finished, false when the time for this request is over.
	 */
	public static function run(callable $renew): bool
	{
		$live = Integration::table();
		$old = $live . '_old';
		$new = $live . '_new';
		$items = Integration::itemsTable();
		$started = microtime(true);
		if (get_option(SiteStorage::OPTION)) {
			self::fail(__('A change of the SlimStat database layout is open. Finish or cancel it first, then update the store reports.', 'wp-slimstat'));
		}
		$tables = self::orderTables();
		if (!isset($tables[$live])) {
			// MySQL 5.7 can stop between the two renames. The earlier table is complete, so go back to it.
			self::write("RENAME TABLE {$old} TO {$live}");
			$tables = self::orderTables();
		}
		if (self::isEarlier($tables[$live])) {
			if (!isset($tables[$new])) { self::create($new, $items); }
			while (self::copy($live, $new, $items, $tables[$live])) {
				$renew();
				if (microtime(true) - $started >= self::SECONDS) { return false; }
			}
			$renew();
			if (!self::settle($live, $new, $items, $tables[$live])) {
				// Do not keep an abandoned copy of customer data; the next try starts from the complete table.
				self::write("DROP TABLE {$new}");
				self::write("DROP TABLE {$items}");
				self::fail(__('The copied store orders did not match the originals. Nothing was changed. Try again.', 'wp-slimstat'));
			}
			$renew();
			self::write("RENAME TABLE {$live} TO {$old}, {$new} TO {$live}");
			$tables = self::orderTables();
		}
		// An order erased or removed between the check and the rename is only recorded in the earlier table.
		if (!self::settle($old, $live, $items, $tables[$old])) {
			self::fail(__('The store report update could not confirm the copied orders. Both copies are kept. Try again.', 'wp-slimstat'));
		}
		self::write("DROP TABLE {$old}");
		return true;
	}

	private static function create(string $new, string $items): void
	{
		$prefix = $GLOBALS['wpdb']->prefix;
		$collation = Schema::targetCollation($GLOBALS['wpdb']);
		// The orders copy is created last: when it exists, the lines table beside it belongs to it.
		self::write("DROP TABLE IF EXISTS {$items}");
		self::write(Schema::createTableSql('slim_ecommerce_items', $prefix, $collation));
		self::write(str_replace('`' . Integration::table() . '`', '`' . $new . '`', Schema::createTableSql('slim_ecommerce', $prefix, $collation)));
	}

	/** Copy the next orders with all their lines in one transaction. False when none are left. */
	private static function copy(string $from, string $to, string $items, array $columns): bool
	{
		$db = Integration::db();
		$after = (int) self::value("SELECT COALESCE(MAX(order_id), 0) FROM {$to}");
		$last = (int) self::value($db->prepare("SELECT COALESCE(MAX(order_id), 0) FROM (SELECT order_id FROM {$from} WHERE kind = 0 AND item_id = 0 AND order_id > %d ORDER BY order_id LIMIT %d) b", $after, self::BATCH));
		if (!$last) { return false; }
		$range = $db->prepare('BETWEEN %d AND %d', $after + 1, $last);
		$stats = $GLOBALS['wpdb']->prefix . 'slim_stats';
		$converted = in_array('base_net', $columns, true);
		$foreign = 'o.currency <> o.base_currency';

		$order = [
			'order_id' => 'o.order_id', 'net' => 'o.net', 'dt' => self::date('o.dt'),
			// A visit that no longer exists cannot be linked; the foreign key would refuse the order.
			'stat_id' => "(SELECT s.id FROM {$stats} s WHERE s.id = o.stat_id)",
			'product_net' => 'COALESCE(p.net, 0)', 'quantity' => 'COALESCE(p.quantity, 0)',
		];
		$line = [
			'order_id' => 'o.order_id', 'item_id' => 'o.item_id', 'kind' => 'o.kind', 'label' => 'o.label', 'net' => 'o.net',
			'product_id' => 'IF(o.kind = 1, o.product_id, NULL)', 'quantity' => 'NULLIF(o.quantity, 0)',
			'refund' => 'NULLIF(o.refund, 0)', 'discount' => 'NULLIF(o.discount, 0)',
		];
		foreach (self::MONEY as $metric) { $order[$metric] = "NULLIF(o.{$metric}, 0)"; }
		// Zero stays on an order with a coupon, as in Integration::sync().
		$order['discount'] = "IF(o.discount <> 0 OR EXISTS (SELECT 1 FROM {$from} c WHERE c.order_id = o.order_id AND c.kind = 2), o.discount, NULL)";
		foreach (['currency', 'status', 'erased', 'customer', 'country', 'returning', 'cohort_id', 'landing', 'device', 'channel', 'source', 'campaign', 'base_currency'] as $column) {
			if (in_array($column, $columns, true)) { $order[$column] = "o.`{$column}`"; }
		}
		if ($converted) {
			foreach (['fx_rate', 'fx_divide', 'fx_provider', 'base_net', 'base_refund', 'base_discount', 'base_tax', 'base_shipping'] as $column) {
				$order[$column] = "IF({$foreign}, o.{$column}, NULL)";
			}
			$order['base_product_net'] = "IF({$foreign} AND o.base_net IS NOT NULL, COALESCE(p.base_net, 0), NULL)";
			foreach (['base_net', 'base_refund', 'base_discount'] as $column) { $line[$column] = "IF({$foreign}, o.{$column}, NULL)"; }
		}
		$products = 'SELECT order_id, SUM(net) net, SUM(quantity) quantity' . ($converted ? ', SUM(base_net) base_net' : '') . " FROM {$from} WHERE kind = 1 AND order_id {$range} GROUP BY order_id";
		$statements = [
			'START TRANSACTION',
			// Lines can only be here already when the connection broke inside an earlier transaction.
			"DELETE FROM {$items} WHERE order_id {$range}",
			self::insert($items, $line) . " FROM {$from} o WHERE o.kind > 0 AND o.order_id {$range} AND " . self::hasOrder($from) . ' ORDER BY o.order_id, o.item_id, o.kind',
			self::insert($to, $order) . " FROM {$from} o LEFT JOIN ({$products}) p ON p.order_id = o.order_id WHERE o.kind = 0 AND o.item_id = 0 AND o.order_id {$range} ORDER BY o.order_id",
			'COMMIT',
		];
		for ($try = 1; ; $try++) {
			foreach ($statements as $sql) {
				if (false === $db->query($sql)) {
					$db->query('ROLLBACK');
					if ($try < 3) { continue 2; }
					self::stopped();
				}
			}
			return true;
		}
	}

	private static function insert(string $table, array $values): string
	{
		return "INSERT INTO {$table} (`" . implode('`, `', array_keys($values)) . '`) SELECT ' . implode(', ', $values);
	}

	private static function date(string $column): string
	{
		return "LEAST(GREATEST({$column}, 0), 4294967295)";
	}

	/** A line without its order row belongs to no order; the import after the update reads that order again. */
	private static function hasOrder(string $from): string
	{
		return "EXISTS (SELECT 1 FROM {$from} h WHERE h.order_id = o.order_id AND h.item_id = 0 AND h.kind = 0)";
	}

	/** Repeat privacy erasures and removals on the copy, then compare. Orders can be erased meanwhile, hence the tries. */
	private static function settle(string $from, string $to, string $items, array $columns): bool
	{
		$cleared = [];
		foreach (Integration::ERASED as $column => $value) {
			$cleared[] = "n.`{$column}` = " . (null === $value ? 'NULL' : "'{$value}'");
		}
		for ($try = 0; $try < 3; $try++) {
			self::write("DELETE n, i FROM {$to} n LEFT JOIN {$items} i ON i.order_id = n.order_id LEFT JOIN {$from} o ON o.order_id = n.order_id AND o.item_id = 0 AND o.kind = 0 WHERE o.order_id IS NULL");
			self::write("UPDATE {$to} n INNER JOIN {$from} o ON o.order_id = n.order_id AND o.item_id = 0 AND o.kind = 0 SET " . implode(', ', $cleared) . ' WHERE o.erased = 1 AND n.erased = 0');
			if (self::totals($from, $from, $columns) === self::totals($to, $items, [])) { return true; }
		}
		return false;
	}

	/**
	 * Counts and exact sums of one side. $columns is empty for the two new tables.
	 *
	 * ponytail: reads the whole table in one go; split it by order ranges if shops with many millions
	 * of orders reach their time limit here.
	 */
	private static function totals(string $orders, string $lines, array $columns): array
	{
		$earlier = (bool) $columns;
		$converted = !$earlier || in_array('base_net', $columns, true);
		$stats = $GLOBALS['wpdb']->prefix . 'slim_stats';
		$sums = [
			'orders' => 'COUNT(*)', 'ids' => 'SUM(o.order_id)', 'dates' => 'SUM(' . self::date('o.dt') . ')', 'erased' => 'SUM(o.erased)',
			'visits' => $earlier ? "SUM((SELECT s.id FROM {$stats} s WHERE s.id = o.stat_id))" : 'SUM(o.stat_id)', 'net' => 'SUM(o.net)',
		];
		foreach (self::MONEY as $metric) { $sums[$metric] = "SUM(COALESCE(o.{$metric}, 0))"; }
		foreach (array_merge(['net'], self::MONEY) as $metric) {
			$sums['base_' . $metric] = $converted ? "SUM(IF(o.currency <> o.base_currency, COALESCE(o.base_{$metric}, 0), 0))" : 'SUM(0 * o.net)';
		}
		$result = self::rows('SELECT ' . self::select($sums) . " FROM {$orders} o" . ($earlier ? ' WHERE o.kind = 0 AND o.item_id = 0' : ''));

		$sums = ['kind' => 'o.kind', 'lines' => 'COUNT(*)', 'net' => 'SUM(o.net)'];
		foreach (['refund', 'discount', 'quantity'] as $metric) { $sums[$metric] = "SUM(COALESCE(o.{$metric}, 0))"; }
		foreach (['net', 'refund', 'discount'] as $metric) {
			$foreign = $earlier ? 'o.currency <> o.base_currency' : '1';
			$sums['base_' . $metric] = $converted ? "SUM(IF({$foreign}, COALESCE(o.base_{$metric}, 0), 0))" : 'SUM(0 * o.net)';
		}
		$kinds = self::rows('SELECT ' . self::select($sums) . " FROM {$lines} o" . ($earlier ? ' WHERE o.kind > 0 AND ' . self::hasOrder($orders) : '') . ' GROUP BY o.kind ORDER BY o.kind');
		$result[] = $kinds;
		// The product totals on the order rows are new; they must be the sums of the earlier product lines.
		$product = array_column($kinds, null, 'kind')[1] ?? ['net' => '0.000000', 'quantity' => '0.000000'];
		$result[] = $earlier ? ['net' => $product['net'], 'quantity' => $product['quantity']]
			: self::rows("SELECT COALESCE(SUM(product_net), 0) net, COALESCE(SUM(quantity), 0) quantity FROM {$orders}")[0];
		return $result;
	}

	private static function select(array $sums): string
	{
		$list = [];
		foreach ($sums as $name => $sql) { $list[] = "{$sql} `{$name}`"; }
		return implode(', ', $list);
	}

	/** Names of the columns, or [] when the table does not exist. */
	private static function columns(string $table): array
	{
		$db = Integration::db();
		$columns = $db->get_col($db->prepare('SHOW TABLES LIKE %s', $db->esc_like($table))) ? $db->get_col("SHOW COLUMNS FROM {$table}") : [];
		if ($db->last_error) { throw new \RuntimeException('Ecommerce tables unavailable.'); }
		return $columns;
	}

	private static function rows(string $sql): array
	{
		$rows = Integration::db()->get_results($sql, ARRAY_A);
		if (Integration::db()->last_error || !is_array($rows)) { self::stopped(); }
		return $rows;
	}

	private static function value(string $sql): string
	{
		return (string) current(self::rows($sql)[0]);
	}

	/** Wait at most five seconds for a table that is in use, so visits are not held up behind this statement. */
	private static function write(string $sql): void
	{
		$db = Integration::db();
		$wait = (int) $db->get_var('SELECT @@SESSION.lock_wait_timeout');
		$db->query('SET SESSION lock_wait_timeout = ' . min(5, $wait ?: 5));
		$done = $db->query($sql);
		$db->query('SET SESSION lock_wait_timeout = ' . ($wait ?: 'DEFAULT'));
		if (false === $done) { self::stopped(); }
	}

	/** @return never */
	private static function stopped()
	{
		self::fail(__('The store report update could not finish. Your store orders are kept as they were. Retry when the database is less busy.', 'wp-slimstat'));
	}

	/** @return never */
	private static function fail(string $message)
	{
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain exception diagnostics, not HTML output; the setup notice escapes the stored message.
		throw new \RuntimeException($message);
	}
}
