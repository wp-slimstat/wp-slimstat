<?php
/** @license GPL-2.0-or-later */
namespace SlimStat\Ecommerce;

use SlimStat\Migration\MigrationService;
use SlimStat\Schema\Schema;
use SlimStat\StorageOptimization\SiteStorage;
use SlimStat\Tracker\Acquisition;
use SlimStat\Tracker\Processor;
use SlimStat\Tracker\Storage;
use SlimStat\Tracker\Utils;
use SlimStat\Utils\Consent;
use SlimStat\Utils\OptionClaim;

/** Optional WooCommerce lifecycle and bounded, rebuildable reporting projection. */
final class Integration
{
	public const VERSION = 3;
	public const GROUP = 'slimstat-ecommerce';
	public const STATE = 'slimstat_ecommerce_state';
	/** What an erased order keeps: nothing that describes the customer or the visit. */
	public const ERASED = array(
		'stat_id'   => null,
		'erased'    => 1,
		'channel'   => '',
		'source'    => '',
		'campaign'  => '',
		'country'   => '',
		'landing'   => '',
		'device'    => '',
		'returning' => null,
		'cohort_id' => 0,
	);

	/** Register hooks without probing optional Ecommerce state on ordinary page loads. */
	public static function boot(): void
	{
		// Privacy and retention still work after WooCommerce is deactivated.
		add_filter('wp_privacy_personal_data_erasers', [self::class, 'erasers'], 5);
		add_filter('wp_privacy_personal_data_exporters', [self::class, 'exporters']);
		add_action('slimstat_ecommerce_maintenance', [self::class, 'maintenance']);
		add_filter('slimstat_reports_info', [Widgets::class, 'register']);
		add_action('wp_slimstat_purge', [self::class, 'maintenance'], 20);
		add_action('woocommerce_privacy_before_remove_order_personal_data', [self::class, 'eraseOrder']);
		if (!self::available()) {
			return;
		}
		add_action('before_woocommerce_init', static function () {
			if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', SLIMSTAT_FILE, true);
			}
		});
		add_action('admin_post_slimstat_ecommerce_setup', [self::class, 'setupAction']);
		add_action('admin_notices', [self::class, 'setupNotice']);
		add_action('slimstat_ecommerce_sync', [self::class, 'sync']);
		add_action('slimstat_ecommerce_import', [self::class, 'import']);
		// Existing projections still need deletion cleanup while an upgrade waits.
		if (self::hasStorage()) {
			add_action('woocommerce_refund_deleted', static function ($refund, $order) { self::queue($order); }, 20, 2);
			add_action('woocommerce_before_delete_order', [self::class, 'beforeDelete'], 20, 2);
			// Legacy refund CRUD deletes a post before its WC deletion hook has the parent.
			add_action('before_delete_post', [self::class, 'legacyBeforeDelete']);
			add_action('woocommerce_delete_order', [self::class, 'queue']);
			// The visit behind an order is only known during checkout. The import that follows an upgrade
			// reads every order again, but it cannot find that visit later.
			add_action('woocommerce_checkout_order_created', [self::class, 'associate']);
			add_action('woocommerce_store_api_checkout_order_processed', [self::class, 'associate']);
			add_filter('slimstat_filter_pageview_stat', [self::class, 'markPageview'], 20);
			add_action('woocommerce_add_to_cart', [self::class, 'cart'], 20, 2);
		}
		if (!self::ready()) {
			return;
		}
		foreach (['woocommerce_new_order', 'woocommerce_update_order', 'woocommerce_new_order_refund', 'woocommerce_update_order_refund'] as $hook) {
			add_action($hook, [self::class, 'changed'], 20, 2);
		}
		add_action('woocommerce_order_refunded', [self::class, 'queue']);
		add_action('woocommerce_analytics_update_order_stats', [self::class, 'queue']);
		add_action('woocommerce_trash_order', [self::class, 'queue']);
		add_action('woocommerce_untrash_order', [self::class, 'queue']);
	}

	/** The analytics handle may be external; WC CRUD always resolves its own store. */
	public static function db(): \wpdb
	{
		return \wp_slimstat::$wpdb ?? $GLOBALS['wpdb'];
	}

	public static function table(): string
	{
		return Schema::tableName('slim_ecommerce', $GLOBALS['wpdb']->prefix);
	}

	/** Products, coupons and categories of the orders in table(). */
	public static function itemsTable(): string {
		return Schema::tableName( 'slim_ecommerce_items', $GLOBALS['wpdb']->prefix );
	}

	/**
	 * Figures are provisional only while the import runs. A failed order after it
	 * finished ($state['error']) is reported on its own; the totals stand.
	 */
	public static function provisional(array $state): bool
	{
		return empty($state['complete']);
	}

	public static function ready(): bool
	{
		$state = get_option(self::STATE, []);
		return self::VERSION === (int) ($state['version'] ?? 0)
			&& (!isset($state['database']) || $state['database'] === Acquisition::readinessKey());
	}

	/** Existing privacy controls remain available while an additive report upgrade waits. */
	public static function hasStorage(): bool
	{
		$state = get_option(self::STATE, []);
		return (int) ($state['version'] ?? 0) >= 1
			&& (!isset($state['database']) || $state['database'] === Acquisition::readinessKey());
	}

	/**
	 * Run a write on every table that holds orders. During the update that can be two copies, and both
	 * must obey erasure, removal and retention and receive the visits of new orders.
	 *
	 * @param callable $write Gets the table name and its columns; returns the changed rows or false.
	 */
	private static function each_order_table( callable $write ): int {
		$tables = self::ready() ? array( self::table() => array_merge( array( 'order_id' ), array_keys( self::ERASED ) ) ) : SplitUpgrade::orderTables();
		for ( $try = 1; ; $try++ ) {
			$changed = 0;
			foreach ( $tables as $table => $columns ) {
				$rows = $write( $table, $columns );
				if ( false === $rows ) {
					// The update can rename the tables between reading their names and this write.
					$now = SplitUpgrade::orderTables();
					if ( $try < 3 && $now !== $tables ) {
						$tables = $now;
						continue 2;
					}
					throw new \RuntimeException( 'Ecommerce order write failed.' );
				}
				$changed += $rows;
			}
			return $changed;
		}
	}

	/**
	 * Clear the customer and visit details while keeping order totals.
	 *
	 * @param int $id WooCommerce order ID.
	 */
	private static function clear_order( int $id ): int {
		return self::each_order_table(
			static function ( $table, $columns ) use ( $id ) {
				return self::db()->update( $table, array_intersect_key( self::ERASED, array_flip( $columns ) ), array( 'order_id' => $id ) );
			}
		);
	}

	/**
	 * Remove orders and their lines in a single statement.
	 *
	 * @param int[] $ids WooCommerce order IDs.
	 */
	private static function delete_orders( array $ids ): int {
		$ids = implode( ',', array_map( 'intval', $ids ) );
		if ( '' === $ids ) {
			return 0;
		}
		return self::each_order_table(
			static function ( $table, $columns ) use ( $ids ) {
				return self::db()->query(
					SplitUpgrade::isEarlier( $columns ) ? "DELETE FROM {$table} WHERE order_id IN ({$ids})"
					: "DELETE e, i FROM {$table} e LEFT JOIN " . self::itemsTable() . " i ON i.order_id = e.order_id WHERE e.order_id IN ({$ids})"
				);
			}
		);
	}

	/** HPOS, Blocks checkout and Action Scheduler APIs used by this integration. */
	public static function available(): bool
	{
		return PHP_INT_SIZE >= 8 && defined('WC_VERSION') && version_compare(WC_VERSION, '8.3', '>=')
			&& function_exists('wc_get_orders') && function_exists('as_enqueue_async_action')
			&& class_exists('\Automattic\WooCommerce\Utilities\OrderUtil');
	}

	/** Admin mutation; viewing traffic alone never grants access to store revenue. */
	public static function setupNotice(): void
	{
		$screen = get_current_screen();
		if (!$screen || !in_array($screen->id, ['woocommerce_page_wc-admin', 'woocommerce_page_wc-orders'], true) || self::ready() || !Report::canView()) { return; }
		echo '<div class="notice notice-info"><p>' . esc_html__('See your store sales alongside the traffic that brought buyers.', 'wp-slimstat') . ' <a href="' . esc_url(admin_url('admin.php?page=slimview7')) . '">' . esc_html__('Set up SlimStat store reports', 'wp-slimstat') . '</a></p></div>';
	}

	public static function setupAction(): void
	{
		if ((!current_user_can('manage_woocommerce') && !current_user_can('manage_options')) || !Report::canView()) {
			wp_die(esc_html__('You do not have permission to set up Ecommerce reports.', 'wp-slimstat'), '', ['response' => 403]);
		}
		check_admin_referer('slimstat_ecommerce_setup');
		try {
			if (isset($_POST['ecommerce_retry']) && '1' === $_POST['ecommerce_retry']) {
				$state = get_option(self::STATE, []);
				$ids = array_keys($state['failed_orders'] ?? []);
				if (!$ids && !empty($state['failed_order'])) { $ids[] = (int) $state['failed_order']; }
				foreach (array_slice($ids, 0, 20) as $id) { self::queue((int) $id); }
			} else {
				self::setup();
				$linking = isset($_POST['ecommerce_linking']) && is_string($_POST['ecommerce_linking']) ? sanitize_key(wp_unslash($_POST['ecommerce_linking'])) : 'keep';
				if (current_user_can('manage_options') && in_array($linking, ['on', 'off'], true)) {
					$options = get_option('slimstat_options', []);
					$options['set_tracker_cookie'] = $linking;
					\wp_slimstat::update_option('slimstat_options', $options, true);
				}
			}
		} catch (\Throwable $error) {
			self::failure($error);
		}
		wp_safe_redirect(admin_url('admin.php?page=slimview7&type=last_30_days'));
		exit;
	}

	/** Versioned, idempotent setup and resumable rebuild. Never changes WooCommerce data. */
	public static function setup(): void
	{
		if (!self::available() || MigrationService::migrationsDisabled()) {
			self::fail(__('Ecommerce setup is unavailable.', 'wp-slimstat'));
		}
		$token = OptionClaim::acquire('slimstat_ec_import', 300);
		if (null === $token) {
			// "Continue now" while the background job copies: the page shows its progress.
			if (!empty(get_option(self::STATE, [])['upgrading'])) { return; }
			self::fail(__('Ecommerce setup or import is already running. Try again in a few minutes.', 'wp-slimstat'));
		}
		try {
			self::build( $token );
		} finally {
			OptionClaim::delete( 'slimstat_ec_import', $token );
		}
	}

	/**
	 * Extend the lock during a long update.
	 *
	 * @param string $token Current lock token, updated on renewal.
	 */
	private static function renew( string &$token ): void {
		$next = (string) max( time() + 300, (int) $token );
		if ( $next !== $token && ! OptionClaim::compareAndSwap( 'slimstat_ec_import', $token, $next ) ) {
			self::fail( __( 'Ecommerce setup or import is already running. Try again in a few minutes.', 'wp-slimstat' ) );
		}
		$token = $next;
	}

	/**
	 * Save progress for the next update request.
	 *
	 * @param array $progress Copied and total order counts.
	 */
	private static function upgrading( array $progress ): void {
		update_option(
			self::STATE,
			array_replace(
				get_option( self::STATE, array() ),
				array(
					'upgrading'     => $progress,
					'error'         => false,
					'error_message' => '',
				)
			),
			true
		);
	}

	/**
	 * Create or update the tables and start the import under the same lock.
	 *
	 * @param string $token Current lock token, updated on renewal.
	 */
	private static function build( string &$token ): void {
		$db    = self::db();
		$stats = $GLOBALS['wpdb']->prefix . 'slim_stats';
		// The projection's foreign key needs an InnoDB parent; MyISAM refuses it with no useful error.
		self::requireInnoDb( $db, $stats );
		if ( SplitUpgrade::pending() ) {
			// Saved before the work: when this request is killed, the hourly maintenance sees it and goes on.
			self::upgrading( SplitUpgrade::progress() );
			if ( ! SplitUpgrade::run(
				static function () use ( &$token ) {
					self::renew( $token );
				}
			) ) {
				self::upgrading( SplitUpgrade::progress() );
				as_schedule_single_action( time() + 1, 'slimstat_ecommerce_import', array(), self::GROUP );
				return;
			}
			self::renew($token);
		}
		// A new order table or column would stop a storage conversion. A complete table can still be rebuilt.
		if (get_option(SiteStorage::OPTION)) {
			$columns = Schema::columnState($db, 'slim_ecommerce', $GLOBALS['wpdb']->prefix);
			if (!$columns['present'] || $columns['missing']) {
				self::fail(__('Storage Optimization is changing how SlimStat stores its data. Finish or cancel that change first, then set up Ecommerce.', 'wp-slimstat'));
			}
		}
		foreach (['slim_ecommerce', 'slim_ecommerce_items'] as $suffix) {
			if (false === $db->query(Schema::createTableSql($suffix, $GLOBALS['wpdb']->prefix, Schema::targetCollation($GLOBALS['wpdb'])))) {
				self::fail(__('The Ecommerce reporting table could not be created.', 'wp-slimstat'));
			}
		}
		$columns = Schema::columnState($db, 'slim_ecommerce', $GLOBALS['wpdb']->prefix);
		if ($columns['present'] && $columns['missing'] && !$columns['narrow']) {
			if (false === Schema::alterOnline($db, Schema::addColumnsSql('slim_ecommerce', $columns['missing'], $GLOBALS['wpdb']->prefix))) {
				self::fail(__('The store report update could not finish. Retry when the database is less busy.', 'wp-slimstat'));
			}
			$columns = Schema::columnState($db, 'slim_ecommerce', $GLOBALS['wpdb']->prefix);
		}
		if (!$columns['present'] || $columns['missing'] || $columns['narrow'] || $db->last_error) {
			self::fail(__('The Ecommerce reporting table needs repair.', 'wp-slimstat'));
		}
		foreach (['slim_ecommerce', 'slim_ecommerce_items'] as $suffix) {
			$indexes = Schema::indexState($db, $suffix, $GLOBALS['wpdb']->prefix);
			if ($indexes['malformed'] || (!$indexes['present'] && !$indexes['missing'])) { self::fail(__('The Ecommerce reporting indexes need repair.', 'wp-slimstat')); }
			foreach ($indexes['missing'] as $name) {
				if (false === Schema::alterOnline($db, Schema::addIndexSql($suffix, $name, $GLOBALS['wpdb']->prefix))) {
					self::fail(__('An Ecommerce reporting index could not be created.', 'wp-slimstat'));
				}
			}
		}
		$index = $db->get_results( "SHOW INDEX FROM {$stats} WHERE Key_name = 'idx_ecommerce_visit'", ARRAY_A );
		if ( ! is_array( $index ) || ( $index && ! Schema::indexMatches( $index, 'visit_id, dt, id' ) ) ) {
			self::fail( __( 'The Ecommerce visit index on the analytics table needs repair.', 'wp-slimstat' ) );
		}
		if ( ! $index && false === Schema::alterOnline( $db, Schema::addIndexSql( 'slim_stats', 'idx_ecommerce_visit', $GLOBALS['wpdb']->prefix ) ) ) {
			self::fail( __( 'The Ecommerce visit index on the analytics table could not be created.', 'wp-slimstat' ) );
		}
		$state = get_option( self::STATE, array() );
		$last  = wc_get_orders(
			array(
				'type'    => 'shop_order',
				'status'  => array_keys( wc_get_order_statuses() ),
				'limit'   => 1,
				'orderby' => 'ID',
				'order'   => 'DESC',
				'return'  => 'ids',
			)
		);
		unset( $state['upgrading'] );
		$state = array_merge(
			$state,
			array(
				'version'         => self::VERSION,
				'started'         => $state['started'] ?? \wp_slimstat::now(),
				'cursor'          => 0,
				'ceiling'         => max( (int) ( $last[0] ?? 0 ), (int) $db->get_var( 'SELECT MAX(order_id) FROM ' . self::table() ) ),
				'imported'        => 0,
				'recent_cursor'   => (int) ( $last[0] ?? 0 ) + 1,
				'recent_complete' => false,
				'recent_since'    => time() - 90 * DAY_IN_SECONDS,
				'complete'        => false,
				'error'           => false,
				'failed_reason'   => '',
				'failed_orders'   => array(),
				'failed_overflow' => false,
				'error_message'   => '',
				'failed_order'    => 0,
				'needs_rebuild'   => false,
				'timezone'        => wp_timezone_string(),
				'database'        => Acquisition::readinessKey(),
			)
		);
		update_option( self::STATE, $state, true );
		self::invalidate();
		as_enqueue_async_action( 'slimstat_ecommerce_import', array(), self::GROUP, true );
		if ( ! wp_next_scheduled( 'slimstat_ecommerce_maintenance' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'slimstat_ecommerce_maintenance' );
		}
	}

	/** Read through WC APIs with a stable ID cursor, including stores with large ID gaps. */
	public static function import(): void
	{
		$upgrading = ! self::ready();
		if ( ! self::available() || ( $upgrading && empty( get_option( self::STATE, array() )['upgrading'] ) ) ) {
			return;
		}
		$token = OptionClaim::acquire('slimstat_ec_import', 300);
		if (null === $token) {
			as_schedule_single_action(time() + 30, 'slimstat_ecommerce_import', [], self::GROUP);
			return;
		}
		if ($upgrading) {
			try {
				self::build($token);
			} catch (\Throwable $error) {
				self::failure($error);
			} finally {
				OptionClaim::delete('slimstat_ec_import', $token);
			}
			return;
		}
		$state = get_option(self::STATE, []);
		if (!empty($state['complete'])) {
			OptionClaim::delete('slimstat_ec_import', $token);
			return;
		}
		try {
			if (isset($state['recent_cursor']) && empty($state['recent_complete'])) {
				$ids = self::orderIds(0, (int) $state['recent_cursor'] - 1, (int) $state['recent_since']);
				foreach ($ids as $id) {
					try { self::sync((int) $id); } catch (\Throwable $error) { /* sync preserves the recovery pointer. */ }
				}
				$state = self::withRecordedFailures($state);
				$state['recent_cursor'] = $ids ? (int) end($ids) : 0;
				$state['recent_complete'] = count($ids) < 50;
				$state['imported'] += count($ids);
				self::changeState(static function ($latest) use ($state) { return array_replace($latest, array_intersect_key($state, array_flip(['recent_cursor', 'recent_complete', 'imported']))); });
				as_schedule_single_action(time() + 5, 'slimstat_ecommerce_import', [], self::GROUP);
				return;
			}
			$upper = (int) $state['ceiling'];
			$ids = [];
			if ($upper > $state['cursor']) {
				$ids = self::orderIds((int) $state['cursor'], $upper);
				// Include projected IDs so a rebuild also removes orders deleted while
				// SlimStat was inactive. Both sides are bounded by the same keyset.
				$projected = self::db()->get_col(self::db()->prepare('SELECT order_id FROM ' . self::table() . ' WHERE order_id BETWEEN %d AND %d ORDER BY order_id LIMIT 50', (int) $state['cursor'] + 1, $upper));
				if (self::db()->last_error) { throw new \RuntimeException('Ecommerce reconciliation read failed.'); }
				$ids = array_unique(array_merge($ids, $projected));
				sort($ids, SORT_NUMERIC);
				$ids = array_slice($ids, 0, 50);
				foreach ($ids as $id) {
					try {
						self::sync((int) $id);
					} catch (\Throwable $error) {
						// sync keeps a bounded recovery queue; continue the rest of the batch.
					}
				}
			}
			$state['cursor'] = count($ids) === 50 ? (int) end($ids) : $upper;
			$state['imported'] += count($ids);
			$state['complete'] = $state['cursor'] >= $state['ceiling'];
			$state = self::withRecordedFailures($state);
			self::changeState(static function ($latest) use ($state) { return array_replace($latest, array_intersect_key($state, array_flip(['cursor', 'imported', 'complete']))); });
			if (!$state['complete']) {
				// A delayed successor avoids an unbounded loop in one background request.
				as_schedule_single_action(time() + 5, 'slimstat_ecommerce_import', [], self::GROUP);
			}
		} catch (\Throwable $error) {
			self::failure();
			throw $error;
		} finally {
			OptionClaim::delete('slimstat_ec_import', $token);
		}
	}

	/** WC documents custom query parameters separately for HPOS and its legacy store. */
	private static function orderIds(int $cursor, int $ceiling, int $since = 0): array
	{
		$args = ['type' => 'shop_order', 'status' => array_keys(wc_get_order_statuses()),
			'limit' => 50, 'orderby' => 'ID', 'order' => $since ? 'DESC' : 'ASC', 'return' => 'ids'];
		if ($since) { $args['date_created'] = '>=' . $since; }
		$hpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		if ($hpos) {
			$args['field_query'] = [['field' => 'id', 'value' => [$cursor + 1, $ceiling], 'compare' => 'BETWEEN']];
		}
		// Legacy wc_get_orders delegates to WP_Query. Scope its documented query
		// extension to our marker, and remove both filters immediately after the call.
		$translate = static function ($query, $vars) use ($cursor, $ceiling) {
			if (!empty($vars['slimstat_ecommerce_cursor'])) { $query['slimstat_ecommerce_cursor'] = [$cursor + 1, $ceiling]; }
			return $query;
		};
		$where = static function ($sql, $query) {
			$bounds = $query->get('slimstat_ecommerce_cursor');
			if (is_array($bounds) && 2 === count($bounds)) {
				$sql .= $GLOBALS['wpdb']->prepare(" AND {$GLOBALS['wpdb']->posts}.ID BETWEEN %d AND %d", $bounds[0], $bounds[1]);
			}
			return $sql;
		};
		if (!$hpos) {
			$args['slimstat_ecommerce_cursor'] = true;
			add_filter('woocommerce_order_data_store_cpt_get_orders_query', $translate, 10, 2);
			add_filter('posts_where', $where, 10, 2);
		}
		try {
			$ids = wc_get_orders($args);
			if ($GLOBALS['wpdb']->last_error) { throw new \RuntimeException('WooCommerce import read failed.'); }
			return $ids;
		} finally {
			if (!$hpos) {
				remove_filter('woocommerce_order_data_store_cpt_get_orders_query', $translate, 10);
				remove_filter('posts_where', $where, 10);
			}
		}
	}

	/** Only IDs enter the queue; never customer data or browser identifiers. */
	public static function queue($id): void
	{
		if (self::hasStorage() && (int) $id > 0 && function_exists('as_enqueue_async_action')) {
			// A change during an in-progress sync needs a successor. Scheduler-level
			// uniqueness would drop it; atomic replacement makes duplicate jobs harmless.
			as_enqueue_async_action('slimstat_ecommerce_sync', [(int) $id], self::GROUP);
		}
	}

	public static function changed($id, $order = null): void
	{
		$order = $order ?: wc_get_order($id);
		if ($order) {
			self::queue('shop_order_refund' === $order->get_type() ? $order->get_parent_id() : $order->get_id());
		}
	}

	public static function beforeDelete($id, $order): void
	{
		self::changed($id, $order);
	}

	public static function legacyBeforeDelete($id): void
	{
		// WC's type lookup chooses the active storage; no direct postmeta/order SQL.
		if ('shop_order_refund' === \Automattic\WooCommerce\Utilities\OrderUtil::get_order_type($id)) {
			self::changed($id);
		}
	}

	/** Atomic replacement prevents half-imported products and duplicate sales. */
	public static function sync($id): void
	{
		if (!self::hasStorage() || !self::available()) {
			return;
		}
		$id = (int) $id;
		$db = self::db();
		$table = self::table();
		$lock = 'slimstat_ec_order_' . $id;
		$token = OptionClaim::acquire($lock, 180);
		if (null === $token) {
			as_schedule_single_action(time() + 30, 'slimstat_ecommerce_sync', [$id], self::GROUP);
			return;
		}
		try {
			$order = wc_get_order($id);
			// Pending upgrades can remove deleted orders using the old schema, but cannot rebuild yet.
			if (!self::ready()) {
				if (!$order) {
					if ( self::delete_orders( array( $id ) ) > 0 ) {
						self::invalidate();
						\wp_slimstat::bump_data_version();
					}
				}
				return;
			}
			$rows = $order ? OrderData::rows($order) : [];
			if (false === $db->query('START TRANSACTION')) {
				throw new \RuntimeException('Ecommerce transaction unavailable.');
			}
			// The checkout capture upsert locks this same summary row, avoiding lost associations.
			$association = $db->get_row($db->prepare("SELECT stat_id, erased, dt FROM {$table} WHERE order_id = %d FOR UPDATE", $id), ARRAY_A);
			if ($db->last_error) {
				throw new \RuntimeException('Ecommerce association unavailable.');
			}
			$items = self::itemsTable();
			foreach ( array( $items, $table ) as $name ) {
				if ( false === $db->query( $db->prepare( "DELETE FROM {$name} WHERE order_id = %d", $id ) ) ) {
					throw new \RuntimeException( 'Ecommerce replacement failed.' );
				}
			}
			// One stored rate per order. Without another currency there is none: empty converted money means the same amount.
			$summary  = $rows[0] ?? array();
			$foreign  = $rows && $summary['currency'] !== $summary['base_currency'];
			$products = array(
				'net'      => 0,
				'quantity' => 0,
			);
			foreach ( array_slice( $rows, 1 ) as $row ) {
				if ( 1 === $row['kind'] ) {
					foreach ( $products as $metric => $sum ) {
						$products[ $metric ] = $sum + Money::units( (string) $row[ $metric ] );
					}
				}
				if (false === $db->insert($items, self::without_zeros($row))) {
					throw new \RuntimeException('Ecommerce write failed.');
				}
			}
			if ($rows) {
				$row                = array_diff_key(
					self::without_zeros( $summary ),
					array(
						'item_id' => 1,
						'kind'    => 1,
					)
				);
				$row['coupon']      = min( 2, count( array_keys( array_column( $rows, 'kind' ), 2, true ) ) );
				$row['product_net'] = Money::decimal( $products['net'] );
				$row['quantity']    = Money::decimal( $products['quantity'] );
				// The same limit as every single amount: the database would cut a larger sum without a word.
				Money::units( $row['product_net'] );
				Money::units( $row['quantity'] );
				if ( ! $foreign ) {
					unset( $row['fx_rate'], $row['fx_divide'], $row['fx_provider'] );
				}
				$row = array_replace( $row, empty( $association['erased'] ) ? array( 'stat_id' => $association['stat_id'] ?? null ) : self::ERASED );
				if ( false === $db->insert( $table, $row ) ) {
					throw new \RuntimeException( 'Ecommerce write failed.' );
				}
			}
			if ( $foreign && null !== $summary['fx_rate'] ) {
				$rate    = $db->prepare( 'CAST(%s AS DECIMAL(22,12))', $summary['fx_rate'] );
				$updates = array();
				$invalid = 0;
				foreach ( array(
					$items => array( 'net', 'refund', 'discount' ),
					$table => array( 'net', 'refund', 'discount', 'tax', 'shipping' ),
				) as $name => $metrics ) {
					$converted = array();
					$overflow  = array();
					foreach ( $metrics as $metric ) {
						$amount      = 'ROUND(' . $metric . ( $summary['fx_divide'] ? " / NULLIF({$rate}, 0)" : " * {$rate}" ) . ', 6)';
						$converted[] = "base_{$metric} = CASE WHEN {$rate} > 0 THEN {$amount} ELSE NULL END";
						$overflow[]  = "ABS({$amount}) >= 100000000000000000000";
					}
					// Non-strict databases silently clamp overflowing DECIMAL values. Exclude the
					// entire order's conversion instead, preserving consistent summary/item totals.
					$count = $db->get_var( $db->prepare( "SELECT COUNT(*) FROM {$name} WHERE order_id = %d AND (" . implode( ' OR ', $overflow ) . ')', $id ) );
					if ( null === $count ) {
						throw new \RuntimeException( 'Ecommerce currency validation failed.' );
					}
					$invalid  += (int) $count;
					$updates[] = $db->prepare( "UPDATE {$name} SET " . implode( ', ', $converted ) . ' WHERE order_id = %d', $id );
				}
				// After the lines, so the converted product total is the exact sum of the converted lines.
				$updates[] = $db->prepare( "UPDATE {$table} SET base_product_net = (SELECT COALESCE(SUM(base_net), 0) FROM {$items} WHERE order_id = %d AND kind = 1) WHERE order_id = %d AND base_net IS NOT NULL", $id, $id );
				// Exact DECIMAL arithmetic once per background job, never in the browser or a money float.
				foreach ( $invalid ? array( $db->prepare( "UPDATE {$table} SET fx_rate = NULL WHERE order_id = %d", $id ) ) : $updates as $update ) {
					if ( false === $db->query( $update ) ) {
						throw new \RuntimeException( 'Ecommerce currency conversion failed.' );
					}
				}
			}
			if (false === $db->query('COMMIT')) {
				throw new \RuntimeException('Ecommerce commit failed.');
			}
			$state = get_option(self::STATE, []);
			if ((int) ($state['failed_order'] ?? 0) === $id || isset($state['failed_orders'][$id])) {
				self::changeState(static function ($latest) use ($id) { return self::importFailureState($latest, $id, null); });
			}
			self::invalidate();
			$today = intdiv(\wp_slimstat::now(), DAY_IN_SECONDS) * DAY_IN_SECONDS;
			if (isset($association['dt']) && (int) $association['dt'] < $today) {
				\wp_slimstat::bump_data_version();
			}
		} catch (\Throwable $error) {
			$db->query('ROLLBACK');
			$state = get_option(self::STATE, []);
			self::changeState(static function ($latest) use ($id, $error) { return self::importFailureState($latest, $id, self::importReason($error)); });
			throw $error;
		} finally {
			OptionClaim::delete($lock, $token);
		}
	}

	/**
	 * Omit zero amounts and line quantities stored as empty values.
	 *
	 * @param array $row Order or line to store.
	 */
	private static function without_zeros( array $row ): array {
		foreach ( array( 'refund', 'discount', 'tax', 'shipping', 'quantity' ) as $metric ) {
			if ( isset( $row[ $metric ] ) && ! preg_match( '/[1-9]/', (string) $row[ $metric ] ) ) {
				unset( $row[ $metric ] );
			}
		}
		return $row;
	}

	/** sync() records failures in the stored state while a batch is running; carry them into the local copy. */
	private static function withRecordedFailures(array $state): array
	{
		return array_merge($state, array_intersect_key(get_option(self::STATE, []), array_flip(['error', 'failed_order', 'failed_reason', 'failed_orders', 'failed_overflow'])));
	}

	/** Preserve concurrent import progress and failures using the existing options CAS primitive. */
	private static function changeState(callable $change): array
	{
		$db = $GLOBALS['wpdb'];
		for ($attempt = 0; $attempt < 5; $attempt++) {
			$raw = $db->get_var($db->prepare("SELECT option_value FROM {$db->options} WHERE option_name = %s", self::STATE));
			if ($db->last_error || null === $raw) { throw new \RuntimeException('Ecommerce state unavailable.'); }
			$state = maybe_unserialize($raw);
			if (!is_array($state)) { throw new \RuntimeException('Ecommerce state invalid.'); }
			$next = $change($state);
			if ($next === $state || OptionClaim::compareAndSwap(self::STATE, $raw, maybe_serialize($next), 'yes')) { return $next; }
		}
		throw new \RuntimeException('Ecommerce state changed concurrently; retry this job.');
	}

	/** Bounded state: a repaired order must not hide another failed order. */
	private static function importFailureState(array $state, int $id, ?string $reason): array
	{
		$failed = $state['failed_orders'] ?? [];
		if (!$failed && !empty($state['failed_order'])) { $failed[(int) $state['failed_order']] = $state['failed_reason'] ?? ''; }
		if (null === $reason) { unset($failed[$id]); }
		elseif (isset($failed[$id]) || count($failed) < 20) { $failed[$id] = $reason; }
		else { $state['failed_overflow'] = true; }
		$state['failed_orders'] = $failed;
		$state['failed_order'] = $failed ? (int) array_key_first($failed) : 0;
		$state['failed_reason'] = $failed ? reset($failed) : '';
		$state['error'] = (bool) $failed || !empty($state['failed_overflow']) || !empty($state['error_message']);
		return $state;
	}

	/** Never display third-party exception contents: they can contain order/customer secrets. */
	private static function importReason(\Throwable $error): string
	{
		if ($error instanceof \OverflowException || $error instanceof \InvalidArgumentException) {
			return __('An order amount or field is invalid. Review the order, then retry.', 'wp-slimstat');
		}
		if ($error instanceof \RuntimeException && 0 === strpos($error->getMessage(), 'Ecommerce ')) {
			return __('The reporting database could not save this order. Check the connection, then retry.', 'wp-slimstat');
		}
		return __('WooCommerce could not read this order. Check its products and refunds, then retry.', 'wp-slimstat');
	}

	/** Add stage markers after the tracker has applied consent and exclusions. */
	public static function markPageview(array $stat): array
	{
		if ('404' === ($stat['content_type'] ?? '') || Utils::isNonPageResource((string) ($stat['resource'] ?? ''))
			|| !self::trackingAllowed() || empty($stat['visit_id']) || !in_array((int) ($stat['browser_type'] ?? 1), [0, 2], true)) {
			return $stat;
		}
		$stat['notes'] = isset($stat['notes']) && is_array($stat['notes']) ? $stat['notes'] : [];
		// A recorded prefetch is not evidence that the visitor reached a commerce page.
		if (in_array('pre:yes', $stat['notes'], true)) {
			$stat['notes'][] = 'ec:pending';
			return $stat;
		}
		$stat['notes'][] = 'ec:eligible';
		if (in_array($stat['content_type'] ?? '', ['taxonomy:product_cat', 'taxonomy:product_cat:paged'], true) && ctype_digit((string) ($stat['category'] ?? ''))) {
			$stat['notes'][] = 'ec:category:' . (int) $stat['category'];
		}
		if ('cpt:product' === ($stat['content_type'] ?? '')) {
			$stat['notes'][] = 'ec:product';
		}
		$endpoint = (string) get_option('woocommerce_checkout_order_received_endpoint', 'order-received');
		$query = [];
		wp_parse_str((string) wp_parse_url($stat['resource'] ?? '', PHP_URL_QUERY), $query);
		if ((int) ($stat['content_id'] ?? 0) > 0 && (int) $stat['content_id'] === (int) wc_get_page_id('checkout')
			&& !isset($query[$endpoint]) && false === strpos((string) ($stat['resource'] ?? ''), '/' . $endpoint . '/')) {
			$stat['notes'][] = 'ec:checkout';
		}
		return $stat;
	}

	/** Exclude historical non-page rows at query time without rewriting retained history. */
	public static function pageviewScope(string $alias = ''): string
	{
		if ('' !== $alias && !preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $alias)) { throw new \InvalidArgumentException('Invalid pageview alias.'); }
		$prefix = '' === $alias ? '' : $alias . '.';
		$resource = "COALESCE({$prefix}resource,'')";
		// Every match of the pattern has a dot or the store API path. Two plain searches spare most addresses the slow pattern.
		return self::db()->prepare("COALESCE({$prefix}content_type,'') <> %s AND ((INSTR({$resource},'.') = 0 AND INSTR(LOWER({$resource}),'wc/store/v') = 0) OR LOWER({$resource}) NOT REGEXP %s)", '404', Utils::NON_PAGE_RESOURCE_REGEX);
	}

	/** Match only a verified retained visit; never guess from IP or email. */
	private static function trackedPage(bool $recoverPending = true): ?array
	{
		if (!self::trackingAllowed() || empty($_COOKIE['slimstat_tracking_code']) || !is_string($_COOKIE['slimstat_tracking_code'])) {
			return null;
		}
		$cookie = Utils::getValueWithoutChecksum(sanitize_text_field(wp_unslash($_COOKIE['slimstat_tracking_code'])), Utils::DOMAIN_VISIT);
		if (!is_string($cookie) || !ctype_digit($cookie) || (int) $cookie < 1) {
			return null;
		}
		$db = self::db();
		$table = $GLOBALS['wpdb']->prefix . 'slim_stats';
		$now = \wp_slimstat::now();
		$pageScope = self::pageviewScope();
		$row = $db->get_row($db->prepare(
			"SELECT id, visit_id, dt, resource, notes, content_type, referer, browser, platform, country FROM {$table} WHERE visit_id = %d AND dt BETWEEN %d AND %d AND browser_type IN (0,2) AND notes LIKE %s AND (notes NOT LIKE %s OR notes LIKE %s) AND ({$pageScope}) ORDER BY dt DESC, id DESC LIMIT 1",
			(int) $cookie, $now - max(1, (int) (\wp_slimstat::$settings['session_duration'] ?? 1800)), $now, '%[ec:eligible]%', '%[pre:yes]%', '%[ec:activated]%'
		), ARRAY_A);
		if ($db->last_error) { return null; }
		// A stale cookie from an earlier allowed page must not bypass an excluded checkout.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Type-checked below and compared only against URL/exclusion rules; never output, stored or interpolated into SQL.
		$ref = $_SERVER['HTTP_REFERER'] ?? '';
		$refPath = is_string($ref) ? wp_parse_url($ref, PHP_URL_PATH) : null;
		if (!is_string($refPath) || wp_parse_url($ref, PHP_URL_HOST) !== wp_parse_url(home_url(), PHP_URL_HOST)) { return null; }
		$resource = $refPath . (($query = wp_parse_url($ref, PHP_URL_QUERY)) ? '?' . $query : '');
		$resource = esc_url_raw(Utils::normalizeResourceParameters(Processor::sanitizeResource($resource)));
		$activate = false;
		if ($recoverPending && (!$row || $row['resource'] !== $resource)
			&& 'off' === (\wp_slimstat::$settings['javascript_mode'] ?? 'on') && !Processor::is_prefetch()) {
			// Successful WC actions can prove use of a prefetched document without tracker JS.
			// Never recover an older speculative page past a newer ordinary navigation.
			$row = $db->get_row($db->prepare(
				"SELECT id, visit_id, dt, resource, notes, content_type, content_id, referer, browser, platform, country FROM {$table} WHERE visit_id = %d AND dt BETWEEN %d AND %d AND browser_type IN (0,2) AND (notes LIKE %s OR notes LIKE %s) AND notes LIKE %s AND BINARY resource = BINARY %s AND (dt > %d OR (dt = %d AND id > %d)) AND ({$pageScope}) ORDER BY dt DESC, id DESC LIMIT 1",
				(int) $cookie, $now - max(1, (int) (\wp_slimstat::$settings['session_duration'] ?? 1800)), $now,
				'%[ec:pending]%', '%[ec:eligible]%', '%[pre:yes]%', $resource, (int) ($row['dt'] ?? 0), (int) ($row['dt'] ?? 0), (int) ($row['id'] ?? 0)
			), ARRAY_A);
			$activate = null !== $row;
		}
		if (!$row
			|| $row['resource'] !== $resource
			|| Utils::isBlacklisted($row['resource'], \wp_slimstat::$settings['ignore_resources'] ?? '')) {
			return null;
		}
		foreach (['referer' => 'ignore_referers', 'content_type' => 'ignore_content_types', 'browser' => 'ignore_browsers', 'platform' => 'ignore_platforms', 'country' => 'ignore_countries'] as $column => $setting) {
			if (Utils::isBlacklisted($row[$column] ?? '', \wp_slimstat::$settings[$setting] ?? '')) { return null; }
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Type-checked below and compared only against URL/exclusion rules; never output, stored or interpolated into SQL.
		$agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
		if (!is_string($agent) || Utils::isBlacklisted($agent, \wp_slimstat::$settings['ignore_browsers'] ?? '')) { return null; }
		$browser = \SlimStat\Services\Browscap::apply_bot_safety_net(['user_agent' => $agent, 'browser_type' => 0]);
		if (1 === $browser['browser_type'] || \SlimStat\Tracker\Acquisition::aiAgent($agent)) { return null; }
		// Preserve the commerce boundary's refusal of malformed legacy headers.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Shape checks only; header values are not stored or rendered.
		if ( ! is_string( $_SERVER['HTTP_X_MOZ'] ?? '' ) || ! is_string( $_SERVER['HTTP_X_PURPOSE'] ?? '' ) ) {
			return null;
		}
		if ( 'on' === ( \wp_slimstat::$settings['ignore_prefetch'] ?? 'on' ) && Processor::is_prefetch() ) {
			return null;
		}
		[$ip, $otherIp] = Utils::getRemoteIp();
		if (Processor::isIpExcluded($ip, $otherIp)) { return null; }
		if ($activate) {
			$activated = self::markPageview(array_merge($row, ['browser_type' => 0, 'notes' => ['ec:activated']]));
			$notes = '[' . implode('][', $activated['notes']) . ']';
			// One conditional write per consumed page; no options or per-request timer writes.
			$written = $db->query($db->prepare(
				"UPDATE {$table} SET notes = CONCAT(notes, %s) WHERE id = %d AND visit_id = %d AND (notes LIKE %s OR notes LIKE %s) AND notes LIKE %s AND notes NOT LIKE %s",
				$notes, $row['id'], (int) $cookie, '%[ec:pending]%', '%[ec:eligible]%', '%[pre:yes]%', '%[ec:activated]%'
			));
			if (false === $written) { throw new \RuntimeException('Ecommerce page activation write failed.'); }
			// Another callback may have promoted it; recheck all guards without another write.
			if (0 === $written) { return self::trackedPage(false); }
			$row['notes'] .= $notes;
		}
		return $row;
	}

	private static function trackingAllowed(): bool
	{
		return 'on' === (\wp_slimstat::$settings['tracking'] ?? 'on')
			&& 'on' === (\wp_slimstat::$settings['set_tracker_cookie'] ?? 'off')
			&& !\wp_slimstat::$is_programmatic_tracking && !Processor::isUserExcluded()
			&& Consent::canTrack() && Consent::piiAllowed();
	}

	/** Constant-size association capture; money and product work stays in the background. */
	public static function associate($order): void
	{
		try {
			$page = self::trackedPage();
			if (!$page) {
				return;
			}
			$db = self::db();
			$stats = $GLOBALS['wpdb']->prefix . 'slim_stats';
			$entry = (int) $db->get_var($db->prepare("SELECT id FROM {$stats} WHERE visit_id = %d AND dt <= %d ORDER BY dt, id LIMIT 1", $page['visit_id'], $page['dt']));
			if (!$entry) {
				return;
			}
			$id = $order->get_id();
			self::each_order_table(static function ($table) use ($db, $id, $entry) {
				// An upgrade fills its copy in order ID order and takes over the links itself.
				return self::table() . '_new' === $table ? 0 : $db->query($db->prepare(
					"INSERT INTO {$table} (order_id, stat_id) VALUES (%d, %d) ON DUPLICATE KEY UPDATE stat_id = IF(stat_id IS NULL AND erased = 0, VALUES(stat_id), stat_id)",
					$id, $entry
				));
			});
			// While an upgrade waits, the import that follows it reads the order.
			if (self::ready()) {
				self::queue($id);
			}
		} catch (\Throwable $error) {
			// Analytics must never interrupt checkout; expose failure in the report.
			self::failure();
		}
	}

	/** Successful WC cart action, including Blocks; no click-intent masquerading as success. */
	public static function cart($key, $product): void
	{
		try {
			$page = self::trackedPage();
			if ($page) {
				$result = Storage::insertRow([
					'id' => $page['id'], 'dt' => \wp_slimstat::now(), 'type' => 0,
					'event_description' => 'ecommerce_add_to_cart', 'notes' => '[ec:cart]',
				], $GLOBALS['wpdb']->prefix . 'slim_events');
				if (!$result->isStored()) {
					self::failure();
				}
			}
		} catch (\Throwable $error) {
			self::failure();
		}
	}

	public static function retentionStart(): int
	{
		$days = max(0, (int) (\wp_slimstat::$settings['auto_purge'] ?? 420));
		return $days ? \wp_slimstat::now() - $days * DAY_IN_SECONDS : 0;
	}

	/** Bounded retention; associations are never recovered from archived visitor records. */
	public static function maintenance(): void
	{
		if (!self::hasStorage()) {
			return;
		}
		$db = self::db();
		$table = self::table();
		if (self::retentionStart()) {
			$ids = $db->get_col( $db->prepare( "SELECT DISTINCT order_id FROM {$table} WHERE dt > 0 AND dt < %d LIMIT 1000", self::retentionStart() ) );
			if ( $db->last_error ) {
				self::failure();
			}
			try {
				if ( self::delete_orders( $ids ) > 0 ) {
					\wp_slimstat::bump_data_version();
				}
			} catch ( \RuntimeException $error ) {
				self::failure();
				$ids = array();
			}
			if ( 1000 === count( $ids ) ) {
				// Drain large retention backlogs without an unbounded request.
				wp_schedule_single_event(time() + 10, 'slimstat_ecommerce_maintenance');
			}
		}
		if (self::available()) {
			$state = get_option( self::STATE, array() );
			// The request that ran the update was killed; go on from what it finished.
			if ( ! empty( $state['upgrading'] ) ) {
				as_enqueue_async_action( 'slimstat_ecommerce_import', array(), self::GROUP, true );
			}
			$failed = array_keys($state['failed_orders'] ?? []);
			if (!$failed && !empty($state['failed_order'])) { $failed[] = (int) $state['failed_order']; }
			foreach (array_slice($failed, 0, 20) as $id) {
				try {
					$order = wc_get_order($id);
					$created = $order && $order->get_date_created() ? (new \DateTimeImmutable(wp_date('Y-m-d H:i:s', $order->get_date_created()->getTimestamp(), wp_timezone()), new \DateTimeZone('UTC')))->getTimestamp() : 0;
					if (!$order || ($created && $created < self::retentionStart())) { self::changeState(static function ($latest) use ($id) { return self::importFailureState($latest, (int) $id, null); }); }
				} catch (\Throwable $error) { /* Keep the warning if WooCommerce still cannot read the order. */ }
			}
		}
		self::invalidate();
	}

	/** Clear retained customer dimensions before WooCommerce removes its identity lookup. */
	public static function eraseOrder($order): void
	{
		if (!self::hasStorage()) { return; }
		self::clear_order( (int) $order->get_id() );
		self::invalidate();
	}

	public static function exporters(array $exporters): array
	{
		if (!self::hasStorage()) {
			return $exporters;
		}
		$exporters['slimstat-ecommerce'] = [
			'exporter_friendly_name' => __('SlimStat Ecommerce associations', 'wp-slimstat'),
			'callback' => [self::class, 'exportPersonalData'],
		];
		return $exporters;
	}

	/** WooCommerce owns identity; resolve at request time instead of copying emails. */
	private static function privacyOrderIds(string $email, int $page): array
	{
		if (!self::hasStorage() || !function_exists('wc_get_orders')) { return []; }
		$ids = wc_get_orders(['type' => 'shop_order', 'billing_email' => $email,
			'limit' => 100, 'offset' => max(0, $page - 1) * 100, 'orderby' => 'ID', 'order' => 'ASC', 'return' => 'ids']);
		if ($GLOBALS['wpdb']->last_error) { throw new \RuntimeException('Ecommerce privacy order lookup failed.'); }
		return array_map('intval', $ids);
	}

	/** Only expose the association; WooCommerce's exporter owns customer/order details. */
	/** A failed lookup must stop the privacy export instead of claiming no retained data. */
	private static function privacyRows(string $sql): array
	{
		$db = self::db();
		$rows = $db->get_results($sql, ARRAY_A);
		if ($db->last_error || !is_array($rows)) { throw new \RuntimeException('Ecommerce privacy export failed.'); }
		return $rows;
	}

	public static function exportPersonalData($email, $page = 1): array
	{
		if (!is_string($email) || !is_email($email)) { return ['data' => [], 'done' => true]; }
		$db = self::db();
		$table = self::table();
		$stats = $GLOBALS['wpdb']->prefix . 'slim_stats';
		if (!function_exists('wc_get_orders')) { throw new \RuntimeException('Activate WooCommerce to complete the Ecommerce privacy export.'); }
		$columns = array_keys( self::ERASED );
		$orders  = '';
		if ( ! self::ready() ) {
			$present = SplitUpgrade::orderTables()[ $table ] ?? array();
			$columns = array_intersect( $columns, $present );
			// Before the update the table also holds the lines of each order.
			$orders = SplitUpgrade::isEarlier( $present ) ? 'e.kind = 0 AND ' : '';
		}
		$select      = 'e.order_id, e.`' . implode( '`, e.`', $columns ) . '`';
		// Zero is an unassigned visit, never evidence that two pageviews belong to one person.
		$rows        = self::privacyRows( $db->prepare(
			"SELECT {$select} FROM {$table} e INNER JOIN {$stats} s ON s.id = e.stat_id WHERE {$orders}s.email = %s
			UNION
			SELECT {$select} FROM {$table} e INNER JOIN {$stats} s ON s.id = e.stat_id INNER JOIN {$stats} p ON p.visit_id = s.visit_id WHERE {$orders}s.visit_id > 0 AND p.email = %s
			ORDER BY order_id LIMIT 100 OFFSET %d",
			$email, $email, max( 0, (int) $page - 1 ) * 100
		) );
		$linkedCount = count($rows);
		$wcIds = self::privacyOrderIds((string) $email, (int) $page);
		if ($wcIds) {
			$placeholders = implode(',', array_fill(0, count($wcIds), '%d'));
			$matched      = self::privacyRows( $db->prepare( "SELECT {$select} FROM {$table} e WHERE {$orders}e.erased = 0 AND e.order_id IN ({$placeholders})", $wcIds ) );
			$rows         = array_values( array_column( array_merge( $rows, $matched ), null, 'order_id' ) );
		}
		$data = [];
		foreach ($rows as $row) {
			$data[] = ['group_id' => 'slimstat-ecommerce', 'group_label' => __('SlimStat Ecommerce associations', 'wp-slimstat'), 'item_id' => 'slimstat-order-' . $row['order_id'], 'data' => [
				['name' => __('Order ID', 'wp-slimstat'), 'value' => $row['order_id']],
				['name' => __('Associated entry pageview ID', 'wp-slimstat'), 'value' => $row['stat_id'] ?? ''],
				['name' => __('Acquisition channel', 'wp-slimstat'), 'value' => $row['channel'] ?? ''],
				['name' => __('Acquisition source', 'wp-slimstat'), 'value' => $row['source'] ?? ''],
				['name' => __('Campaign', 'wp-slimstat'), 'value' => $row['campaign'] ?? ''],
				['name' => __('Customer country', 'wp-slimstat'), 'value' => $row['country'] ?? ''],
				['name' => __('Returning customer', 'wp-slimstat'), 'value' => isset($row['returning']) ? (string) $row['returning'] : ''],
				['name' => __('Landing page', 'wp-slimstat'), 'value' => $row['landing'] ?? ''],
				['name' => __('Device', 'wp-slimstat'), 'value' => $row['device'] ?? ''],
				['name' => __('WooCommerce analytics customer reference', 'wp-slimstat'), 'value' => $row['cohort_id'] ?? ''],
			]];
		}
		return ['data' => $data, 'done' => $linkedCount < 100 && count($wcIds) < 100];
	}

	/** Remove associations before SlimStat erases their parent pageviews. */
	public static function erasers(array $erasers): array
	{
		if (!self::hasStorage()) {
			return $erasers;
		}
		return ['slimstat-ecommerce' => [
			'eraser_friendly_name' => __('SlimStat Ecommerce associations', 'wp-slimstat'),
			'callback' => [self::class, 'erase'],
		]] + $erasers;
	}

	public static function erase($email, $page = 1, string $column = 'email'): array
	{
		if (!in_array($column, ['email', 'ip'], true)) { throw new \InvalidArgumentException('Unknown privacy identifier.'); }
		if ('email' === $column && (!is_string($email) || !is_email($email))) {
			return ['items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true];
		}
		$db = self::db();
		$table = self::table();
		$stats = $GLOBALS['wpdb']->prefix . 'slim_stats';
		$ids = $db->get_col($db->prepare(
			"SELECT e.order_id FROM {$table} e INNER JOIN {$stats} s ON s.id = e.stat_id WHERE s.{$column} = %s
			UNION
			SELECT e.order_id FROM {$table} e INNER JOIN {$stats} s ON s.id = e.stat_id INNER JOIN {$stats} p ON p.visit_id = s.visit_id WHERE s.visit_id > 0 AND p.{$column} = %s
			LIMIT 100",
			$email, $email
		));
		if ($db->last_error) { throw new \RuntimeException('Ecommerce privacy erasure failed.'); }
		$linkedCount = count($ids);
		$wcIds = 'email' === $column ? self::privacyOrderIds((string) $email, (int) $page) : [];
		$ids = array_unique(array_merge($ids, $wcIds));
		$removed = false;
		foreach ($ids as $id) {
			$removed = self::clear_order( (int) $id ) > 0 || $removed;
		}
		self::invalidate();
		return ['items_removed' => $removed, 'items_retained' => !function_exists('wc_get_orders'), 'messages' => function_exists('wc_get_orders') ? [] : [__('Activate WooCommerce and repeat erasure to remove retained order dimensions that have no visit association.', 'wp-slimstat')], 'done' => $linkedCount < 100 && count($wcIds) < 100];
	}

	public static function invalidate(): void
	{
		update_option('slimstat_ecommerce_generation', sprintf('%.6F', microtime(true)), false);
	}

	/** Setup passes its exception so the admin sees why it stopped instead of the same button again. */
	private static function failure(?\Throwable $error = null): void
	{
		$state = get_option(self::STATE, []);
		$state['error'] = true;
		if ($error) {
			unset( $state['upgrading'] );
			$message = $error instanceof \RuntimeException ? $error->getMessage() : __('Ecommerce setup stopped unexpectedly. Check the PHP error log, then try again.', 'wp-slimstat');
			$state['error_message'] = mb_substr(sanitize_text_field($message), 0, 500);
		}
		update_option(self::STATE, $state, true);
	}

	private static function requireInnoDb(\wpdb $db, string $table): void
	{
		$engine = Schema::tableEngine($db, $table);
		if ('' !== $engine && 0 !== strcasecmp($engine, 'InnoDB')) {
			self::fail(__('Your SlimStat analytics table uses the MyISAM storage engine, and Ecommerce needs InnoDB. Ask your host to convert the table to InnoDB, then set up Ecommerce again.', 'wp-slimstat'));
		}
	}

	/** @return never */
	private static function fail(string $message)
	{
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain exception diagnostics, not HTML output; the setup notice escapes the stored message.
		throw new \RuntimeException($message);
	}
}
