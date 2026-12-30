<?php
/**
 * Upgrade the WooCommerce report tables in bounded steps.
 *
 * @package SlimStat
 * @license GPL-2.0-or-later
 */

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
final class SplitUpgrade {

	private const BATCH   = 2000;
	private const SECONDS = 10;
	private const MONEY   = array( 'refund', 'discount', 'tax', 'shipping' );

	/** Every table that can hold orders now, earliest copy first, with its columns. */
	public static function orderTables(): array {
		$tables = array();
		foreach ( array( '_old', '', '_new' ) as $suffix ) {
			$columns = self::columns( Integration::table() . $suffix );
			if ( $columns ) {
				$tables[ Integration::table() . $suffix ] = $columns;
			}
		}
		return $tables;
	}

	/**
	 * Identify the earlier order table by its columns.
	 *
	 * @param string[] $columns Existing column names.
	 */
	public static function isEarlier( array $columns ): bool {
		return in_array( 'item_id', $columns, true );
	}

	/** Check whether the original order table still needs migration or removal. */
	public static function pending(): bool {
		$tables = self::orderTables();
		return isset( $tables[ Integration::table() . '_old' ] ) || self::isEarlier( $tables[ Integration::table() ] ?? array() );
	}

	/**
	 * Report progress from the physical tables.
	 *
	 * @return array{0:int,1:int} Orders copied so far and orders in total.
	 */
	public static function progress(): array {
		$live   = Integration::table();
		$tables = self::orderTables();
		$total  = isset( $tables[ $live ] ) ? (int) self::value( "SELECT COUNT(DISTINCT order_id) FROM {$live}" ) : 0;
		if ( isset( $tables[ $live . '_old' ] ) ) {
			return array( $total, $total );
		} // Only the last check and the removal of the earlier table are left.
		return array( isset( $tables[ $live . '_new' ] ) ? (int) self::value( "SELECT COUNT(*) FROM {$live}_new" ) : 0, $total );
	}

	/**
	 * One bounded part of the work.
	 *
	 * @param callable $renew Extends the import lock, or throws when another process holds it.
	 * @return bool True when all is finished, false when the time for this request is over.
	 */
	public static function run( callable $renew ): bool {
		$live    = Integration::table();
		$old     = $live . '_old';
		$new     = $live . '_new';
		$items   = Integration::itemsTable();
		$started = microtime( true );
		if ( get_option( SiteStorage::OPTION ) ) {
			self::fail( __( 'A change of the SlimStat database layout is open. Finish or cancel it first, then update the store reports.', 'wp-slimstat' ) );
		}
		$tables = self::orderTables();
		if ( ! isset( $tables[ $live ] ) ) {
			// MySQL 5.7 can stop between the two renames. The earlier table is complete, so go back to it.
			self::write( "RENAME TABLE {$old} TO {$live}" );
			$tables = self::orderTables();
		}
		if ( self::isEarlier( $tables[ $live ] ) ) {
			if ( ! isset( $tables[ $new ] ) ) {
				self::create( $new, $items );
			}
			while ( self::copy( $live, $new, $items, $tables[ $live ] ) ) {
				$renew();
				if ( microtime( true ) - $started >= self::SECONDS ) {
					return false;
				}
			}
			$renew();
			if ( ! self::settle( $live, $new, $items, $tables[ $live ] ) ) {
				// Do not keep an abandoned copy of customer data; the next try starts from the complete table.
				self::write( "DROP TABLE {$new}" );
				self::write( "DROP TABLE {$items}" );
				self::fail( __( 'The copied store orders did not match the originals. Nothing was changed. Try again.', 'wp-slimstat' ) );
			}
			$renew();
			self::write( "RENAME TABLE {$live} TO {$old}, {$new} TO {$live}" );
			$tables = self::orderTables();
		}
		// An order erased or removed between the check and the rename is only recorded in the earlier table.
		if ( ! self::settle( $old, $live, $items, $tables[ $old ] ) ) {
			self::fail( __( 'The store report update could not confirm the copied orders. Both copies are kept. Try again.', 'wp-slimstat' ) );
		}
		self::write( "DROP TABLE {$old}" );
		return true;
	}

	/**
	 * Create the destination tables, with the orders table last.
	 *
	 * @param string $destination Name for the new orders table.
	 * @param string $items       Name for the new items table.
	 */
	private static function create( string $destination, string $items ): void {
		$prefix    = $GLOBALS['wpdb']->prefix;
		$collation = Schema::targetCollation( $GLOBALS['wpdb'] );
		// The orders copy is created last: when it exists, the lines table beside it belongs to it.
		self::write( "DROP TABLE IF EXISTS {$items}" );
		self::write( Schema::createTableSql( 'slim_ecommerce_items', $prefix, $collation ) );
		self::write( str_replace( '`' . Integration::table() . '`', '`' . $destination . '`', Schema::createTableSql( 'slim_ecommerce', $prefix, $collation ) ) );
	}

	/**
	 * Copy the next batch of orders and their lines in one transaction.
	 *
	 * @param string   $from    Original orders table.
	 * @param string   $to      Destination orders table.
	 * @param string   $items   Destination items table.
	 * @param string[] $columns Original column names.
	 * @return bool Whether a batch was copied.
	 */
	private static function copy( string $from, string $to, string $items, array $columns ): bool {
		$db    = Integration::db();
		$after = (int) self::value( "SELECT COALESCE(MAX(order_id), 0) FROM {$to}" );
		$last  = (int) self::value( $db->prepare( "SELECT COALESCE(MAX(order_id), 0) FROM (SELECT order_id FROM {$from} WHERE kind = 0 AND item_id = 0 AND order_id > %d ORDER BY order_id LIMIT %d) b", $after, self::BATCH ) );
		if ( ! $last ) {
			return false;
		}
		$range     = $db->prepare( 'BETWEEN %d AND %d', $after + 1, $last );
		$stats     = $GLOBALS['wpdb']->prefix . 'slim_stats';
		$converted = in_array( 'base_net', $columns, true );
		$foreign   = 'o.currency <> o.base_currency';

		$order = array(
			'order_id'    => 'o.order_id',
			'net'         => 'o.net',
			'dt'          => self::date( 'o.dt' ),
			// A visit that no longer exists cannot be linked; the foreign key would refuse the order.
			'stat_id'     => "(SELECT s.id FROM {$stats} s WHERE s.id = o.stat_id)",
			'product_net' => 'COALESCE(p.net, 0)',
			'quantity'    => 'COALESCE(p.quantity, 0)',
		);
		$line  = array(
			'order_id'   => 'o.order_id',
			'item_id'    => 'o.item_id',
			'kind'       => 'o.kind',
			'label'      => 'o.label',
			'net'        => 'o.net',
			'product_id' => 'IF(o.kind = 1, o.product_id, NULL)',
			'quantity'   => 'NULLIF(o.quantity, 0)',
			'refund'     => 'NULLIF(o.refund, 0)',
			'discount'   => 'NULLIF(o.discount, 0)',
		);
		foreach ( self::MONEY as $metric ) {
			$order[ $metric ] = "NULLIF(o.{$metric}, 0)";
		}
		$order['coupon'] = "LEAST(2, (SELECT COUNT(*) FROM {$from} c WHERE c.order_id = o.order_id AND c.kind = 2))";
		foreach ( array( 'currency', 'status', 'erased', 'customer', 'country', 'returning', 'cohort_id', 'landing', 'device', 'channel', 'source', 'campaign', 'base_currency' ) as $column ) {
			if ( in_array( $column, $columns, true ) ) {
				$order[ $column ] = "o.`{$column}`";
			}
		}
		if ( $converted ) {
			foreach ( array( 'fx_rate', 'fx_divide', 'fx_provider', 'base_net', 'base_refund', 'base_discount', 'base_tax', 'base_shipping' ) as $column ) {
				$order[ $column ] = "IF({$foreign}, o.{$column}, NULL)";
			}
			$order['base_product_net'] = "IF({$foreign} AND o.base_net IS NOT NULL, COALESCE(p.base_net, 0), NULL)";
			foreach ( array( 'base_net', 'base_refund', 'base_discount' ) as $column ) {
				$line[ $column ] = "IF({$foreign}, o.{$column}, NULL)";
			}
		}
		$products   = 'SELECT order_id, SUM(net) net, SUM(quantity) quantity' . ( $converted ? ', SUM(base_net) base_net' : '' ) . " FROM {$from} WHERE kind = 1 AND order_id {$range} GROUP BY order_id";
		$statements = array(
			'START TRANSACTION',
			// Lines can only be here already when the connection broke inside an earlier transaction.
			"DELETE FROM {$items} WHERE order_id {$range}",
			self::insert( $items, $line ) . " FROM {$from} o WHERE o.kind > 0 AND o.order_id {$range} AND " . self::has_order( $from ) . ' ORDER BY o.order_id, o.kind, o.item_id',
			self::insert( $to, $order ) . " FROM {$from} o LEFT JOIN ({$products}) p ON p.order_id = o.order_id WHERE o.kind = 0 AND o.item_id = 0 AND o.order_id {$range} ORDER BY o.order_id",
			'COMMIT',
		);
		for ( $try = 1; ; $try++ ) {
			foreach ( $statements as $sql ) {
				if ( false === $db->query( $sql ) ) {
					$db->query( 'ROLLBACK' );
					if ( $try < 3 ) {
						continue 2;
					}
					self::stopped();
				}
			}
			return true;
		}
	}

	/**
	 * Build an insert statement from the column expressions.
	 *
	 * @param string $table  Destination table.
	 * @param array  $values SQL expressions keyed by destination column.
	 */
	private static function insert( string $table, array $values ): string {
		return "INSERT INTO {$table} (`" . implode( '`, `', array_keys( $values ) ) . '`) SELECT ' . implode( ', ', $values );
	}

	/**
	 * Constrain order timestamps to the storage range.
	 *
	 * @param string $column Timestamp expression.
	 */
	private static function date( string $column ): string {
		return "LEAST(GREATEST({$column}, 0), 4294967295)";
	}

	/**
	 * Build the condition that excludes lines without an order header.
	 *
	 * @param string $from Original orders table.
	 */
	private static function has_order( string $from ): string {
		return "EXISTS (SELECT 1 FROM {$from} h WHERE h.order_id = o.order_id AND h.item_id = 0 AND h.kind = 0)";
	}

	/**
	 * Bring over erasures, removals and the visits of new orders, then compare the totals.
	 *
	 * @param string   $from    Original orders table.
	 * @param string   $to      Destination orders table.
	 * @param string   $items   Destination items table.
	 * @param string[] $columns Original column names.
	 */
	private static function settle( string $from, string $to, string $items, array $columns ): bool {
		$cleared = array();
		foreach ( Integration::ERASED as $column => $value ) {
			$cleared[] = "n.`{$column}` = " . ( null === $value ? 'NULL' : "'{$value}'" );
		}
		$stats = $GLOBALS['wpdb']->prefix . 'slim_stats';
		for ( $try = 0; $try < 3; $try++ ) {
			self::write( "DELETE n, i FROM {$to} n LEFT JOIN {$items} i ON i.order_id = n.order_id LEFT JOIN {$from} o ON o.order_id = n.order_id AND o.item_id = 0 AND o.kind = 0 WHERE o.order_id IS NULL" );
			// Checkout records the visit behind a new order in the original table only. A real order that is
			// missing here still fails the comparison, because it comes without its money.
			self::write( "INSERT INTO {$to} (order_id) SELECT o.order_id FROM {$from} o LEFT JOIN {$to} n ON n.order_id = o.order_id WHERE o.item_id = 0 AND o.kind = 0 AND n.order_id IS NULL" );
			self::write( "UPDATE {$to} n INNER JOIN {$from} o ON o.order_id = n.order_id AND o.item_id = 0 AND o.kind = 0 INNER JOIN {$stats} s ON s.id = o.stat_id SET n.stat_id = o.stat_id WHERE n.stat_id IS NULL AND o.erased = 0" );
			self::write( "UPDATE {$to} n INNER JOIN {$from} o ON o.order_id = n.order_id AND o.item_id = 0 AND o.kind = 0 SET " . implode( ', ', $cleared ) . ' WHERE o.erased = 1 AND n.erased = 0' );
			if ( self::totals( $from, $from, $columns ) === self::totals( $to, $items, array() ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Counts and exact sums of one side. $columns is empty for the two new tables.
	 *
	 * The totals query reads the entire table and may reach the request time limit on large stores.
	 *
	 * @param string   $orders  Source of order headers.
	 * @param string   $lines   Source of line items.
	 * @param string[] $columns Original column names or an empty array for the new layout.
	 */
	private static function totals( string $orders, string $lines, array $columns ): array {
		$earlier   = (bool) $columns;
		$converted = ! $earlier || in_array( 'base_net', $columns, true );
		$stats     = $GLOBALS['wpdb']->prefix . 'slim_stats';
		$sums      = array(
			'orders' => 'COUNT(*)',
			'ids'    => 'SUM(o.order_id)',
			'dates'  => 'SUM(' . self::date( 'o.dt' ) . ')',
			'erased' => 'SUM(o.erased)',
			'visits' => $earlier ? "SUM((SELECT s.id FROM {$stats} s WHERE s.id = o.stat_id))" : 'SUM(o.stat_id)',
			'net'    => 'SUM(o.net)',
		);
		foreach ( self::MONEY as $metric ) {
			$sums[ $metric ] = "SUM(COALESCE(o.{$metric}, 0))";
		}
		foreach ( array_merge( array( 'net' ), self::MONEY ) as $metric ) {
			$sums[ 'base_' . $metric ] = $converted ? "SUM(IF(o.currency <> o.base_currency, COALESCE(o.base_{$metric}, 0), 0))" : 'SUM(0 * o.net)';
		}
		$result = self::rows( 'SELECT ' . self::select( $sums ) . " FROM {$orders} o" . ( $earlier ? ' WHERE o.kind = 0 AND o.item_id = 0' : '' ) );

		$sums = array(
			'kind'  => 'o.kind',
			'lines' => 'COUNT(*)',
			'net'   => 'SUM(o.net)',
		);
		foreach ( array( 'refund', 'discount', 'quantity' ) as $metric ) {
			$sums[ $metric ] = "SUM(COALESCE(o.{$metric}, 0))";
		}
		foreach ( array( 'net', 'refund', 'discount' ) as $metric ) {
			$foreign                   = $earlier ? 'o.currency <> o.base_currency' : '1';
			$sums[ 'base_' . $metric ] = $converted ? "SUM(IF({$foreign}, COALESCE(o.base_{$metric}, 0), 0))" : 'SUM(0 * o.net)';
		}
		$kinds    = self::rows( 'SELECT ' . self::select( $sums ) . " FROM {$lines} o" . ( $earlier ? ' WHERE o.kind > 0 AND ' . self::has_order( $orders ) : '' ) . ' GROUP BY o.kind ORDER BY o.kind' );
		$result[] = $kinds;
		// The product totals on the order rows are new; they must be the sums of the earlier product lines.
		$product  = array_column( $kinds, null, 'kind' )[1] ?? array(
			'net'      => '0.000000',
			'quantity' => '0.000000',
		);
		$result[] = $earlier ? array(
			'net'      => $product['net'],
			'quantity' => $product['quantity'],
		)
			: self::rows( "SELECT COALESCE(SUM(product_net), 0) net, COALESCE(SUM(quantity), 0) quantity FROM {$orders}" )[0];
		return $result;
	}

	/**
	 * Build a list of aliased aggregate expressions.
	 *
	 * @param array $sums SQL expressions keyed by output name.
	 */
	private static function select( array $sums ): string {
		$list = array();
		foreach ( $sums as $name => $sql ) {
			$list[] = "{$sql} `{$name}`";
		}
		return implode( ', ', $list );
	}

	/**
	 * List the columns of an existing table or return an empty array.
	 *
	 * @param string $table Table to inspect.
	 * @throws \RuntimeException When the database cannot read table metadata.
	 */
	private static function columns( string $table ): array {
		$db      = Integration::db();
		$columns = $db->get_col( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $table ) ) ) ? $db->get_col( "SHOW COLUMNS FROM {$table}" ) : array();
		if ( $db->last_error ) {
			throw new \RuntimeException( 'Ecommerce tables unavailable.' );
		}
		return $columns;
	}

	/**
	 * Read result rows or stop the current upgrade step.
	 *
	 * @param string $sql Query to execute.
	 */
	private static function rows( string $sql ): array {
		$rows = Integration::db()->get_results( $sql, ARRAY_A );
		if ( Integration::db()->last_error || ! is_array( $rows ) ) {
			self::stopped();
		}
		return $rows;
	}

	/**
	 * Read the first value of the first row.
	 *
	 * @param string $sql Query to execute.
	 */
	private static function value( string $sql ): string {
		return (string) current( self::rows( $sql )[0] );
	}

	/**
	 * Limit the metadata lock wait to five seconds during the write.
	 *
	 * @param string $sql Statement to execute.
	 */
	private static function write( string $sql ): void {
		$db   = Integration::db();
		$wait = (int) $db->get_var( 'SELECT @@SESSION.lock_wait_timeout' );
		$db->query( 'SET SESSION lock_wait_timeout = ' . min( 5, $wait ? $wait : 5 ) );
		$done = $db->query( $sql );
		$db->query( 'SET SESSION lock_wait_timeout = ' . ( $wait ? $wait : 'DEFAULT' ) );
		if ( false === $done ) {
			self::stopped();
		}
	}

	/**
	 * Stop the current step with a retry message.
	 *
	 * @return never
	 */
	private static function stopped() {
		self::fail( __( 'The store report update could not finish. Your store orders are kept as they were. Retry when the database is less busy.', 'wp-slimstat' ) );
	}

	/**
	 * Stop the upgrade with a message for the administrator.
	 *
	 * @param string $message Explanation of the failure.
	 * @return never
	 * @throws \RuntimeException Always.
	 */
	private static function fail( string $message ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain exception diagnostics, not HTML output; the setup notice escapes the stored message.
		throw new \RuntimeException( $message );
	}
}
