<?php
/** @license GPL-2.0-or-later */
namespace SlimStat\Ecommerce;

use SlimStat\Tracker\Acquisition;
use SlimStat\Utils\NetworkMerge;
use SlimStat\Utils\Query;

/** One metric/query contract for Free, Pro, HTML and exports. */
final class Report
{
	/** MySQL: read the matching set once, not once per order. Other servers see a plain comment. */
	private const ONCE = '/*+ SEMIJOIN(MATERIALIZATION) */';

	/** No observed denominator is missing data, not a measured zero conversion. */
	public static function purchaseRate(int $buyers, int $visits): ?float
	{
		return $visits > 0 ? 100.0 * $buyers / $visits : null;
	}

	public const CURRENCY_FILTER = 'addon_ecommerce_currency';
	public const CONVERTED = 'ALL';
	public const DIMENSIONS = ['channel', 'source', 'campaign', 'landing', 'device', 'customer', 'country', 'returning', 'category', 'product', 'coupon'];
	public static function isFilter(string $key): bool
	{
		return self::CURRENCY_FILTER === $key || (0 === strpos($key, 'addon_ecommerce_') && in_array(substr($key, 16), self::DIMENSIONS, true));
	}

	/** These values are stored exactly as received, so filter readers must not decode or unslash them. */
	public static function isLiteralFilter(string $key): bool
	{
		return self::isFilter($key) || 0 === strpos($key, 'utm_') || in_array($key, ['traffic_source', 'resource'], true);
	}

	public static function filterNames(): array
	{
		$names = [self::CURRENCY_FILTER => [__('Order currency', 'wp-slimstat'), 'varchar']];
		foreach (Widgets::dimensions() as $key => $label) {
			if (in_array($key, self::DIMENSIONS, true)) { $names['addon_ecommerce_' . $key] = [$label, 'varchar']; }
		}
		return $names;
	}
	private bool $converted = false;
	private ?array $expanded = null;
	private bool $more = true;
	private array $ranking = [];
	private array $range;
	/**
	 * First and last order IDs by date range.
	 *
	 * @var array
	 */
	private array $order_ids = [];
	/**
	 * Currencies in the stored orders.
	 *
	 * @var string[]|null
	 */
	private ?array $currencies = null;
	private string $currency;
	private array $statuses;
	private string $scope;
	private string $pageScope;
	private string $orderScope = '1=1';
	/**
	 * Table containing product, category and coupon lines.
	 *
	 * @var string
	 */
	private string $items;
	private string $join;
	private string $table;
	private string $stats;
	private bool $acquisition;
	/** One clock read per report, for the end clamp and the cache key (CodeRabbit on #411). */
	private int $now;

	/** Commerce permissions are additional to the native analytics permission. */
	public static function canView(): bool
	{
		return class_exists('wp_slimstat_admin') && \wp_slimstat_admin::can_view_stats()
			&& (current_user_can('view_woocommerce_reports') || current_user_can('manage_options'));
	}

	/**
	 * One key per question. A range still running in the current minute is open-ended and keyed 'now' (the 60 s TTL bounds staleness);
	 * a closed range ends on an :59 boundary before that minute, so "Yesterday" at 00:00:30 keeps its own key. The scope is hashed
	 * without wpdb's per-request LIKE marker (PITFALLS 257).
	 */
	private static function cacheIdentity(array $range, int $now, string $scope): array
	{
		return [$range[0], $range[1] >= $now - $now % MINUTE_IN_SECONDS ? 'now' : $range[1], Query::cacheHash($GLOBALS['wpdb'], $scope)];
	}

	/** @return never */
	private static function fail(string $message)
	{
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain exception diagnostics, not HTML output; presentation layers escape or JSON-encode caught messages.
		throw new \RuntimeException($message);
	}

	public function __construct()
	{
		$this->now = \wp_slimstat::now();
		$this->range = \wp_slimstat_db::$filters_normalized['utime'];
		$this->range['end'] = min((int) $this->range['end'], $this->now);
		$this->currency = (string) (\wp_slimstat_db::$filters_normalized['columns'][self::CURRENCY_FILTER][1] ?? get_woocommerce_currency());
		if (!preg_match('/\A[A-Z0-9]{3,8}\z/', $this->currency)
			|| 'equals' !== (\wp_slimstat_db::$filters_normalized['columns'][self::CURRENCY_FILTER][0] ?? 'equals')) {
			self::fail(__('Choose a valid order currency.', 'wp-slimstat'));
		}
		$this->converted = self::CONVERTED === $this->currency;
		if ($this->converted) {
			if (!\wp_slimstat::pro_is_installed()) { self::fail(__('Combined currencies are available with Pro.', 'wp-slimstat')); }
			$this->currency = get_woocommerce_currency();
		}
		foreach (array_keys(\wp_slimstat_db::$filters_normalized['columns'] ?? []) as $key) {
			if (false !== strpos($key, 'addon_') && self::CURRENCY_FILTER !== $key && 0 !== strpos($key, 'addon_ecommerce_')) {
				self::fail(__('This addon filter cannot be applied to Ecommerce. Remove it to load this report.', 'wp-slimstat'));
			}
		}
		if (NetworkMerge::isMerging()) {
			self::fail(__('Ecommerce reports use one store at a time. Open the store dashboard to review its revenue.', 'wp-slimstat'));
		}
		$this->table = Integration::table(); $this->items = Integration::itemsTable();
		$this->stats = $GLOBALS['wpdb']->prefix . 'slim_stats';
		$this->join = " LEFT JOIN {$this->stats} s ON s.id = e.stat_id ";
		$this->acquisition = '1' === get_option(Acquisition::readinessKey(), '0');
		$this->scope = \wp_slimstat_db::get_combined_where('', '', false, 'p');
		$this->pageScope = Integration::pageviewScope('p');
		// One status set for every query and cache entry in this report.
		$paid = function_exists('wc_get_is_paid_statuses') ? wc_get_is_paid_statuses() : ['processing', 'completed'];
		$this->statuses = array_unique(array_merge(array_filter((array) $paid, 'is_string'), ['refunded']));
		sort($this->statuses, SORT_STRING);
		foreach (\wp_slimstat_db::$filters_normalized['columns'] ?? [] as $key => $filter) {
			if (0 !== strpos($key, 'addon_ecommerce_') || self::CURRENCY_FILTER === $key) { continue; }
			$dimension = substr($key, strlen('addon_ecommerce_'));
			if (!in_array($filter[0], ['equals', 'is_empty'], true) || !is_scalar($filter[1])) { self::fail(__('Choose a valid store filter.', 'wp-slimstat')); }
			$this->filterOrders($dimension, 'is_empty' === $filter[0] ? '' : (string) $filter[1]);
		}

	}

	/** The interactive overview loads five rows first; detail requests stay explicitly bounded. */
	public function overview(array $expanded, bool $more, array $ranking = []): self
	{
		$report = clone $this;
		$report->expanded = array_values(array_intersect(self::DIMENSIONS, array_filter($expanded, 'is_string')));
		$report->more = $more;
		foreach (self::DIMENSIONS as $dimension) {
			$sort = $ranking[$dimension] ?? [];
			if (!is_array($sort) || !in_array($sort['metric'] ?? '', ['net', 'orders', 'discount'], true)) { continue; }
			$ascending = in_array($sort['ascending'] ?? false, [true, 'true', '1'], true);
			// The screen also sends the order it started with. Leaving that out keeps its next request on the same stored figures.
			if ($ascending || ('coupon' === $dimension ? 'discount' : 'net') !== $sort['metric']) { $report->ranking[$dimension] = ['metric' => $sort['metric'], 'ascending' => $ascending]; }
		}
		return $report;
	}

	/** A comparison inherits the exact date, currency, author and traffic scope. */
	public function segment(string $dimension, string $value): self
	{
		$segment = clone $this;
		$segment->filterOrders($dimension, $value);
		return $segment;
	}

	/** Saved boxes add their filters to the active screen; they cannot expand a traffic scope. */
	public function withFilters(array $filters): self
	{
		$report = clone $this;
		if (count($filters) > 12) { self::fail(__('Too many store filters.', 'wp-slimstat')); }
		foreach ($filters as $key => $pair) {
			if (!is_string($key) || !is_array($pair) || count($pair) !== 2 || !is_string($pair[0]) || !is_string($pair[1]) || strlen($pair[1]) > 255) { self::fail(__('Choose a valid store filter.', 'wp-slimstat')); }
			if (self::CURRENCY_FILTER === $key) {
				if ('equals' !== $pair[0] || !preg_match('/\A[A-Z0-9]{3,8}\z/', $pair[1])) { self::fail(__('Choose a valid order currency.', 'wp-slimstat')); }
				$report->converted = self::CONVERTED === $pair[1];
				if ($report->converted && !\wp_slimstat::pro_is_installed()) { self::fail(__('Combined currencies are available with Pro.', 'wp-slimstat')); }
				$report->currency = $report->converted ? get_woocommerce_currency() : $pair[1];
			} elseif (self::isFilter($key)) {
				if (!in_array($pair[0], ['equals', 'is_empty'], true)) { self::fail(__('Choose a valid store filter.', 'wp-slimstat')); }
				$report->filterOrders(substr($key, 16), 'is_empty' === $pair[0] ? '' : $pair[1]);
			} else {
				if (!in_array($key, ['traffic_channel', 'traffic_source', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'utm_id', 'country', 'browser', 'platform', 'resource'], true)
					|| !in_array($pair[0], ['equals', 'is_not_equal_to', 'contains', 'starts_with', 'ends_with', 'is_empty', 'is_not_empty'], true)
					|| !\SlimStat\Reports\ReportPrivacy::canFilter($key)) { self::fail(__('Choose a valid store filter.', 'wp-slimstat')); }
				$clause = \wp_slimstat_db::get_single_where_clause($key, $pair[0], $pair[1], 'p');
				if (!$clause) { self::fail(__('This traffic filter is unavailable.', 'wp-slimstat')); }
				$report->scope = '(' . $report->scope . ') AND (' . $clause . ')';
			}
		}
		return $report;
	}

	/** First known purchases only; missing/erased history never becomes a new-customer cohort. */
	public function cohorts(): array
	{
		if (!\wp_slimstat::pro_is_installed()) { return []; }
		$this->context();
		$start = max((int) $this->range['start'], Integration::retentionStart());
		$end = (int) $this->range['end'];
		if ($end - $start > 366 * DAY_IN_SECONDS) { self::fail(__('Choose up to one year of first purchases for customer cohorts.', 'wp-slimstat')); }
		$db = Integration::db();
		$statuses = implode(',', array_fill(0, count($this->statuses), '%s'));
		$paid = $db->prepare("f.status IN ({$statuses})", $this->statuses);
		$earlier = str_replace('f.status', 'prior.status', $paid);
		$first = $db->prepare("f.cohort_id > 0 AND f.returning = 0 AND f.erased = 0 AND f.dt BETWEEN %d AND %d AND {$paid}", $start, $end);
		$first .= " AND NOT EXISTS (SELECT 1 FROM {$this->table} prior WHERE prior.cohort_id = f.cohort_id AND {$earlier} AND (prior.dt < f.dt OR (prior.dt = f.dt AND prior.order_id < f.order_id)))";
		$first .= ' AND (' . str_replace(['e.', 's.'], ['f.', 'fs.'], $this->where($start, $end, true, true, true, false, 'first')) . ')';
		$where = $this->where($start, $end, false, true, false);
		$net = $this->amount('net');
		$month = "DATE_FORMAT(DATE_ADD('1970-01-01', INTERVAL f.dt SECOND), '%Y-%m')";
		$age = "TIMESTAMPDIFF(MONTH, CONCAT({$month}, '-01'), DATE_ADD('1970-01-01', INTERVAL e.dt SECOND))";
		$channel = $this->acquisition ? "COALESCE(NULLIF(fs.traffic_channel,''),NULLIF(f.channel,''),'unattributed')" : "COALESCE(NULLIF(f.channel,''),'unattributed')";
		// ROLLUP keeps the total in DECIMAL arithmetic without summing money floats in PHP.
		$sql = "SELECT * FROM (SELECT {$month} cohort_month, {$channel} first_channel, {$age} age,
			COUNT(DISTINCT e.cohort_id) customers, COUNT(*) orders, SUM({$net}) net,
			COUNT(DISTINCT CASE WHEN e.order_id <> f.order_id THEN e.cohort_id END) returning_customers
			FROM {$this->table} f INNER JOIN {$this->table} e ON e.cohort_id = f.cohort_id AND e.dt >= f.dt LEFT JOIN {$this->stats} fs ON fs.id = f.stat_id {$this->join}
			WHERE {$first} AND {$where} GROUP BY cohort_month, first_channel, age WITH ROLLUP) cohorts
			WHERE cohort_month IS NOT NULL AND first_channel IS NOT NULL ORDER BY cohort_month DESC, first_channel, age LIMIT 2501";
		$key = 'slimstat_ec_cohorts_' . Query::cacheHash($db, $sql . get_option('slimstat_ecommerce_generation', ''));
		$rows = get_transient($key);
		if (!is_array($rows)) {
			$rows = $this->query($sql);
			if (count($rows) > 2500) { self::fail(__('Choose a shorter period for customer cohorts.', 'wp-slimstat')); }
			set_transient($key, $rows, MINUTE_IN_SECONDS);
		}
		$totals = []; $result = [];
		foreach ($rows as $row) { if (null === $row['age']) { $totals[$row['cohort_month'] . '|' . $row['first_channel']] = $row['net']; } }
		foreach ($rows as $row) {
			if (null === $row['age']) { continue; }
			$row['month'] = $row['cohort_month']; $row['channel'] = $row['first_channel'];
			$row['cohort_net'] = $totals[$row['month'] . '|' . $row['channel']];
			unset($row['cohort_month'], $row['first_channel']); $result[] = $row;
		}
		return $result;
	}

	private function filterOrders(string $dimension, string $value): void
	{
		$dimensions = $this->dimensions();
		if (!isset($dimensions[$dimension]) || strlen($value) > 255 || ('landing' === $dimension && !\SlimStat\Reports\ReportPrivacy::canFilter('resource'))) {
			self::fail(__('Choose a valid store filter.', 'wp-slimstat'));
		}
		[$expression, $kind] = $dimensions[$dimension];
		if (0 === $kind) {
			$this->orderScope .= Integration::db()->prepare(" AND ({$expression}) = %s", $value);
		} else {
			// For long periods read the matching line keys once, for short ones probe each order.
			$once              = (int) $this->range['end'] - (int) $this->range['start'] > 31 * DAY_IN_SECONDS ? self::ONCE : '';
			$column = 'product' === $dimension ? 'product_id' : ('category' === $dimension ? 'item_id' : 'label');
			$this->orderScope .= Integration::db()->prepare(" AND EXISTS (SELECT {$once} 1 FROM {$this->items} item WHERE item.order_id = e.order_id AND item.kind = %d AND item.{$column} = %s)", $kind, $value);
		}
	}

	/** One grouped query for visible traffic rows; matches applying those native filters. */
	public function trafficRows(array $fields, array $values, bool $entryOnly = false): array
	{
		$this->context();
		$allowed = ['traffic_channel', 'traffic_source', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'utm_id', 'country', 'resource'];
		if (!$fields || count($fields) > 6 || array_diff($fields, $allowed) || count($values) > 100) { throw new \InvalidArgumentException('Unsupported traffic sales grouping.'); }
		if (!$values) { return []; }
		$db = Integration::db(); $select = []; $group = []; $conditions = [];
		foreach ($fields as $field) { $select[] = "COALESCE(p.{$field},'') {$field}"; $group[] = "COALESCE(p.{$field},'')"; }
		foreach ($values as $row) {
			$parts = [];
			foreach ($fields as $field) { $parts[] = $db->prepare("COALESCE(p.{$field},'') = %s", (string) ($row[$field] ?? '')); }
			$conditions[] = '(' . implode(' AND ', $parts) . ')';
		}
		$start = max((int) $this->range['start'], Integration::retentionStart()); $end = (int) $this->range['end'];
		$select = implode(', ', $select); $group = implode(', ', $group); $conditions = implode(' OR ', array_unique($conditions));
		$entry = $entryOnly ? " INNER JOIN (SELECT MIN(p.id) id FROM {$this->stats} p WHERE p.visit_id > 0 AND p.dt BETWEEN {$start} AND {$end} AND ({$this->scope}) AND ({$this->pageScope}) GROUP BY p.visit_id) first_page ON first_page.id = p.id " : '';
		$members = "SELECT p.visit_id, {$select}, MAX(p.browser_type IN (0,2) AND p.notes LIKE '%[ec:eligible]%') measured FROM {$this->stats} p {$entry}
			WHERE p.visit_id > 0 AND p.dt BETWEEN {$start} AND {$end} AND ({$this->scope}) AND ({$this->pageScope}) AND ({$conditions}) GROUP BY p.visit_id, {$group}";
		$where = $this->where($start, $end, false, true, true, false, 'traffic'); $net = $this->amount('net');
		$purchases = "SELECT s.visit_id, e.order_id, {$net} net FROM {$this->table} e INNER JOIN {$this->stats} s ON s.id = e.stat_id WHERE {$where}";
		$columns = 'm.' . implode(', m.', $fields);
		$sql = "SELECT {$columns}, COALESCE(SUM(o.net),0) net, COUNT(o.order_id) orders,
			COUNT(DISTINCT CASE WHEN m.measured = 1 THEN m.visit_id END) visits,
			COUNT(DISTINCT CASE WHEN m.measured = 1 AND o.order_id IS NOT NULL THEN m.visit_id END) buyers
			FROM ({$members}) m LEFT JOIN ({$purchases}) o ON o.visit_id = m.visit_id GROUP BY {$columns}";
		$key = 'slimstat_ec_traffic_' . Query::cacheHash($db, $sql . get_option('slimstat_ecommerce_generation', ''));
		$rows = get_transient($key);
		if (!is_array($rows)) { $rows = $this->query($sql); set_transient($key, $rows, MINUTE_IN_SECONDS); }
		foreach ($rows as &$row) {
			$row['rate'] = self::purchaseRate((int) $row['buyers'], (int) $row['visits']);
			$row['currency'] = $this->currency;
			if (!\wp_slimstat::pro_is_installed()) { unset($row['orders'], $row['visits'], $row['buyers'], $row['rate']); }
		}
		unset($row);
		return $rows;
	}

	/**
	 * Scope order totals by date, status, currency and optional visit filters.
	 *
	 * @param int    $start         Start timestamp.
	 * @param int    $end           End timestamp.
	 * @param bool   $trafficScope  Apply visit filters.
	 * @param bool   $currency_scope Apply the selected currency.
	 * @param bool   $orderScope    Apply order filters.
	 * @param bool   $coupons       Restrict results to orders with coupons.
	 * @param string $source        Query context for selecting the date filter.
	 */
	private function where( int $start, int $end, bool $trafficScope = true, bool $currency_scope = true, bool $orderScope = true, bool $coupons = false, string $source = '' ): string {
		$db = Integration::db();
		$start = max($start, Integration::retentionStart());
		$placeholders = implode(',', array_fill(0, count($this->statuses), '%s'));
		// All values of the coupon mark, so the database can use the sales index from its first column.
		$where = 'e.coupon IN (' . ($coupons ? '1,2' : '0,1,2') . ')' . $db->prepare(" AND e.dt BETWEEN %d AND %d AND e.status IN ({$placeholders})", array_merge([$start, $end], $this->statuses));
		if ($currency_scope) {
			$where .= $this->converted ? $db->prepare(' AND e.base_currency = %s AND (e.base_net IS NOT NULL OR e.currency = %s)', $this->currency, $this->currency) : $db->prepare(' AND e.currency = %s', $this->currency);
		}
		if ( $coupons && $this->converted ) {
			// Few orders have a coupon. With every currency named, the sales index finds just those.
			$where .= $db->prepare( ' AND e.currency IN (' . implode( ',', array_fill( 0, count( $this->currencies() ), '%s' ) ) . ')', $this->currencies() );
		} elseif ( 'traffic' !== $source && ( ! $currency_scope || $this->converted ) ) {
			// Visible traffic rows already find orders by stat_id. Only date-led scans need order bounds.
			$where .= $this->order_ids( $start, $end );
		}
		if ($trafficScope && '1=1' !== $this->scope) {
			// First purchases and short periods can match very few visits. Avoid building the full visit set.
			$once   = 'first' !== $source && $end - $start > 31 * DAY_IN_SECONDS ? self::ONCE : '';
			$where .= $db->prepare( " AND EXISTS (SELECT {$once} 1 FROM {$this->stats} p WHERE p.visit_id = s.visit_id AND p.dt BETWEEN %d AND %d AND ({$this->scope}))", $start, $end );
		}
		return $where . ($orderScope ? ' AND (' . $this->orderScope . ')' : '');
	}

	/** Every currency of the stored orders; the sales index answers this without reading them. */
	private function currencies(): array {
		if ( null === $this->currencies ) {
			$currencies       = array_column( $this->query( "SELECT DISTINCT currency FROM (SELECT DISTINCT coupon, currency FROM {$this->table}) c ORDER BY currency" ), 'currency' );
			$this->currencies = $currencies ? $currencies : array( '' );
		}
		return $this->currencies;
	}

	/**
	 * The order numbers of a short period. The sales index finds dates within one currency only;
	 * for all currencies the database would read every order. A long period needs most orders anyway.
	 *
	 * @param int $start Start timestamp.
	 * @param int $end   End timestamp.
	 */
	private function order_ids( int $start, int $end ): string {
		if ( $end - $start > 62 * DAY_IN_SECONDS ) {
			return '';
		}
		// The one-row table keeps MySQL 8 on the date index: it skips through the sales index, which is slower, only when a query has one table.
		$ids = $this->order_ids[ "{$start}-{$end}" ] ??= $this->query( "SELECT MIN(order_id) low, MAX(order_id) high FROM {$this->table} JOIN (SELECT 1 one) x WHERE dt BETWEEN {$start} AND {$end}" )[0];
		return sprintf( ' AND e.order_id BETWEEN %d AND %d', $ids['low'], $ids['high'] );
	}

	/** Preserve database errors as unavailable data instead of turning them into zero. */
	private function query(string $sql): array
	{
		$db = Integration::db();
		$old = $db->suppress_errors(true);
		try {
			$result = $db->get_results($sql, ARRAY_A);
			if ('' !== (string) $db->last_error || !is_array($result)) {
				throw new \RuntimeException(__('Ecommerce data could not be loaded. Check reporting setup and the database connection, then retry.', 'wp-slimstat'));
			}
			return $result;
		} finally {
			$db->suppress_errors($old);
		}
	}

	private function amount( string $metric, string $row = 'e' ): string {
		return $this->converted ? "COALESCE({$row}.base_{$metric}, {$row}.{$metric})" : "{$row}.{$metric}";
	}

	/** The same per-order basis is used in every summary and dimension. */
	private function summary(int $start, int $end): array
	{
		$where = $this->where($start, $end);
		$net = $this->amount('net'); $refund = $this->amount('refund'); $discount = $this->amount('discount');
		$tax = $this->amount('tax'); $shipping = $this->amount('shipping');
		// The order total adds the four finished sums, not four amounts on every row. Converted amounts are all known or all missing.
		$product_net = $this->amount('product_net');
		$rows = $this->query("SELECT t.*, t.net + t.refund + t.tax + t.shipping order_total FROM (SELECT
			COALESCE(SUM({$net}),0) net, COUNT(*) orders, COUNT(s.id) matched,
			COUNT(CASE WHEN s.id IS NULL AND e.channel <> '' THEN 1 END) wc_attributed,
			COALESCE(SUM({$refund}),0) refund, COALESCE(SUM({$discount}),0) discount,
			COALESCE(SUM({$tax}),0) tax, COALESCE(SUM({$shipping}),0) shipping,
			COALESCE(SUM({$product_net}),0) product_net, COALESCE(SUM(e.quantity),0) quantity
			FROM {$this->table} e {$this->join} WHERE {$where}) t");
		return $rows[0];
	}

	/** Fixed whitelist of SQL expressions; addons select dimensions, never inject SQL. */
	private function dimensions(): array
	{
		$channel = $this->acquisition ? "NULLIF(s.traffic_channel,'')," : '';
		// Choose the provider once. A missing SlimStat campaign is not evidence
		// that a different WooCommerce campaign drove this same visit.
		$source = $this->acquisition ? "CASE WHEN s.traffic_channel <> '' THEN s.traffic_source ELSE e.source END" : 'e.source';
		$campaign = $this->acquisition ? "CASE WHEN s.traffic_channel <> '' THEN s.utm_campaign ELSE e.campaign END" : 'e.campaign';
		return [
			'channel' => ["COALESCE({$channel} NULLIF(e.channel,''),'unattributed')", 0],
			'source' => ["COALESCE({$source},'')", 0],
			'campaign' => ["COALESCE({$campaign},'')", 0],
			'landing' => ["COALESCE(NULLIF(SUBSTRING_INDEX(SUBSTRING_INDEX(s.resource,'?',1),'#',1),''),e.landing)", 0],
			'device' => ["CASE WHEN s.id IS NULL THEN e.device WHEN s.browser_type = 2 THEN 'mobile' WHEN s.browser_type = 0 THEN 'desktop' ELSE e.device END", 0],
			'customer' => ["CASE WHEN e.customer = 1 THEN 'account' ELSE 'guest' END", 0],
			'country' => ['e.country', 0],
			'returning' => ["CASE WHEN e.returning = 1 THEN 'returning' WHEN e.returning = 0 THEN 'new' ELSE '' END", 0],
			'category'  => array( 'i.item_id', 3 ),
			'product'   => array( 'i.product_id', 1 ),
			'coupon'    => array( 'i.label', 2 ),
		];
	}

	/** Bounded rankings; callers render the remaining value as Other, not a false total. */
	public function rows(string $dimension, int $limit = 10, string $sort = 'net'): array
    {
        if (\wp_slimstat::pro_is_installed()) { return self::protectRows($dimension, $this->queryRows($dimension, $limit, $sort)); }
        if (!in_array($dimension, ['channel', 'source', 'product', 'country', 'returning', 'category'], true)) { return []; }
        return array_map([self::class, 'freeRow'], $this->queryRows($dimension, min(2, $limit)));
    }

    private static function protectRows(string $dimension, array $rows): array
    {
        if ('landing' === $dimension && \SlimStat\Reports\ReportPrivacy::enabled()) {
            foreach ($rows as &$row) {
                $row['dimension'] = \SlimStat\Tracker\Storage::redactSensitiveUrl((string) $row['dimension']);
                $row['can_filter'] = false;
            }
            unset($row);
        }
        return $rows;
    }

    private static function freeRow(array $row): array
    {
        return array_intersect_key($row, array_flip(['dimension', 'label', 'net'])) + ['can_filter' => $row['can_filter'] ?? true];
    }

    /** Remove locked fields after cache reads so a previously cached Pro response stays private. */
    public static function freeData(array $data): array
    {
        $data['comparison_eligible'] = min((int) ($data['current']['orders'] ?? 0), (int) ($data['previous']['orders'] ?? 0)) >= 20;
        $data['has_orders'] = !empty($data['current']['orders']);
        $data['conversion_available'] = !empty($data['journey']['visits']);
        $data['reconciliation'] = array_intersect_key($data['current'], array_flip(['net', 'order_total', 'tax', 'shipping', 'refund']));
        foreach (['current', 'previous'] as $period) {
            $data[$period] = array_intersect_key($data[$period], ['net' => true]);
            if (isset($data['series'][$period])) {
                $data['series'][$period] = array_map(static function ($point) {
                    return array_intersect_key($point, array_flip(['start', 'end', 'label', 'short', 'net', 'partial', 'provisional']));
                }, $data['series'][$period]);
            }
        }
        unset($data['journey']);
        foreach ($data['groups'] ?? [] as $dimension => $rows) {
            if (!in_array($dimension, ['channel', 'source', 'product', 'country', 'returning', 'category'], true)) {
                unset($data['groups'][$dimension]); continue;
            }
            $data['group_totals'][$dimension] = count($rows);
            $data['groups'][$dimension] = array_map([self::class, 'freeRow'], array_slice($rows, 0, 2));
        }
        return $data;
    }

    private function queryRows(string $dimension, int $limit = 10, string $sort = 'net', bool $ascending = false): array
    {
		$dimensions = $this->dimensions();
		if (!isset($dimensions[$dimension])) {
			throw new \InvalidArgumentException('Unknown Ecommerce dimension.');
		}
		[$expression, $kind] = $dimensions[$dimension];
		$limit = max(1, min(1000, $limit));
		if ('rate' === $sort && \wp_slimstat::pro_is_installed()) {
			$rows = array_slice(array_values($this->rates($dimension, true)), 0, $limit);
			foreach ($rows as &$row) { $row['rate'] = self::purchaseRate((int) $row['buyers'], (int) $row['visits']); }
			unset($row);
			return $rows;
		}
		$where = $this->where((int) $this->range['start'], (int) $this->range['end'], true, true, true, 2 === $kind);
		$direction = $ascending ? 'ASC' : 'DESC';
		$order = in_array($sort, ['net', 'orders', 'refund', 'discount', 'quantity', 'aov'], true) ? $sort : 'net';
		if ('coupon' === $dimension && 'net' === $order) { $order = 'discount'; }
		$row      = 0 === $kind ? 'e' : 'i';
		$net      = $this->amount( 'net', $row );
		$refund   = $this->amount( 'refund', $row );
		$discount = $this->amount( 'discount', $row );
		$label    = array(
			0 => "''",
			2 => 'i.label',
		)[ $kind ] ?? 'MAX(i.label)';
		$quantity = 0 === $kind ? 'CAST(0 AS DECIMAL(20,6))' : 'COALESCE(SUM(i.quantity), 0)';
		// From the orders to their lines: in a grouped subquery the database would sort every stored line first.
		$lines = 0 === $kind ? '' : "STRAIGHT_JOIN {$this->items} i ON i.order_id = e.order_id AND i.kind = {$kind}";
		// The orders table has exactly one row per order. Only item
		// dimensions need distinct-order aggregation across multiple line items.
		$count = 0 === $kind ? 'COUNT(*)' : 'COUNT(DISTINCT e.order_id)';
		$matched = 0 === $kind ? 'COUNT(s.id)' : 'COUNT(DISTINCT CASE WHEN s.id IS NULL THEN e.order_id END)';
		if ( 2 === $kind ) {
			// Nearly every order has one coupon at most, so its line counts without a look at the others.
			// With more (mark 2), only the first line of each code counts the order.
			$first   = "e.coupon = 1 OR NOT EXISTS (SELECT 1 FROM {$this->items} d WHERE d.order_id = i.order_id AND d.kind = 2 AND d.label = i.label AND d.item_id < i.item_id)";
			$count   = "COUNT(CASE WHEN {$first} THEN 1 END)";
			$matched = "COUNT(CASE WHEN {$first} THEN s.id END)";
		}
		// Few orders have no visit, so products and categories count those and subtract them.
		$visits = in_array( $kind, array( 0, 2 ), true ) ? 'matched' : 'orders - matched';
		// The average comes from the grouped rows, so the database counts the orders of a group only once.
		$rows = $this->query(
			"SELECT dimension, label, net, net / NULLIF(orders, 0) aov, orders, quantity, refund, discount, {$visits} matched FROM (
			SELECT {$expression} dimension, {$label} label, SUM({$net}) net, {$count} orders, {$quantity} quantity, COALESCE(SUM({$refund}), 0) refund, COALESCE(SUM({$discount}), 0) discount,
			{$matched} matched
			FROM {$this->table} e {$lines} {$this->join} WHERE {$where}
			GROUP BY {$expression}) g ORDER BY {$order} {$direction}, dimension LIMIT {$limit}");
        if (\wp_slimstat::pro_is_installed()) {
            $rates = ('category' === $dimension || 'rate' === $sort) ? $this->rates($dimension) : [];
            foreach ($rows as &$row) {
                $observed = $rates[(string) $row['dimension']] ?? [];
                $row['visits'] = (int) ($observed['visits'] ?? 0);
                $row['buyers'] = (int) ($observed['buyers'] ?? 0);
                $row['rate'] = self::purchaseRate($row['buyers'], $row['visits']);
            }
            unset($row);
        }
        return $rows;
	}

    /** Measured visits and later purchases; customer country/type have no visit denominator. */
    private function rates(string $dimension, bool $rank = false): array
    {
        if ('1=1' !== $this->orderScope || !in_array($dimension, ['channel', 'source', 'campaign', 'landing', 'category'], true)) { return []; }
        if ('category' !== $dimension && !$this->acquisition) { return []; }
        $start = max((int) $this->range['start'], Integration::retentionStart()); $end = (int) $this->range['end'];
        $eligible = "p.dt BETWEEN {$start} AND {$end} AND p.visit_id > 0 AND p.browser_type IN (0,2) AND p.notes LIKE '%[ec:eligible]%' AND ({$this->scope}) AND ({$this->pageScope})";
        if ('category' === $dimension) {
            $value = "SUBSTRING_INDEX(SUBSTRING_INDEX(p.notes,'[ec:category:',-1),']',1)";
            $visits = "SELECT {$value} dimension, p.visit_id, MIN(p.dt) viewed FROM {$this->stats} p WHERE {$eligible} AND p.notes LIKE '%[ec:category:%]%' GROUP BY dimension, p.visit_id";
        } else {
            $values = ['channel' => "COALESCE(NULLIF(p.traffic_channel,''),'unattributed')", 'source' => "COALESCE(p.traffic_source,'')", 'campaign' => "COALESCE(p.utm_campaign,'')", 'landing' => "SUBSTRING_INDEX(SUBSTRING_INDEX(p.resource,'?',1),'#',1)"];
            // Exactly one retained entry per eligible visit, even when it views many pages.
            $visits = "SELECT {$values[$dimension]} dimension, p.visit_id, p.dt viewed FROM {$this->stats} p INNER JOIN (SELECT p.visit_id, MIN(p.id) entry_id FROM {$this->stats} p WHERE {$eligible} GROUP BY p.visit_id) eligible ON eligible.entry_id = p.id";
        }
		$where     = $this->where( $start, $end, false );
        $purchases = "SELECT s.visit_id, MAX(e.dt) purchased FROM {$this->table} e INNER JOIN {$this->stats} s ON s.id = e.stat_id WHERE {$where} GROUP BY s.visit_id";
        $buyers = 'COUNT(CASE WHEN b.purchased >= v.viewed THEN 1 END)';
        // MariaDB refuses to calculate with the column names `buyers` and `visits` here.
        $order = $rank ? "{$buyers} / COUNT(*) DESC, visits DESC, v.dimension" : 'visits DESC, v.dimension';
        $sql = "SELECT v.dimension, COUNT(*) visits, {$buyers} buyers FROM ({$visits}) v LEFT JOIN ({$purchases}) b ON b.visit_id = v.visit_id GROUP BY v.dimension ORDER BY {$order} LIMIT 1000";
        $key = 'slimstat_ec_rates_' . Query::cacheHash(Integration::db(), $sql . get_option('slimstat_ecommerce_generation', ''));
        $rows = get_transient($key);
        if (!is_array($rows)) { $rows = $this->query($sql); set_transient($key, $rows, MINUTE_IN_SECONDS); }
        return array_column($rows, null, 'dimension');
    }

	/** Ordered observations only; checkout visits and successful cart changes are different events. */
	private function journey(bool $details = true): array
	{
		$db = Integration::db();
		$start = max((int) $this->range['start'], Integration::retentionStart());
		$end = (int) $this->range['end'];
		$events = $GLOBALS['wpdb']->prefix . 'slim_events';
		$cohort = $db->prepare("SELECT p.visit_id FROM {$this->stats} p WHERE p.dt BETWEEN %d AND %d AND p.visit_id > 0 AND p.browser_type IN (0,2) AND p.notes LIKE %s AND ({$this->scope}) AND ({$this->pageScope}) GROUP BY p.visit_id", $start, $end, '%[ec:eligible]%');
		$products = "SELECT c.visit_id, (SELECT MIN(p.dt) FROM {$this->stats} p WHERE p.visit_id = c.visit_id AND p.dt BETWEEN {$start} AND {$end} AND p.notes LIKE '%[ec:product]%' AND ({$this->pageScope})) product_at FROM ({$cohort}) c";
		$carts = "SELECT a.*, (SELECT MIN(v.dt) FROM {$this->stats} p INNER JOIN {$events} v ON v.id = p.id WHERE p.visit_id = a.visit_id AND v.dt BETWEEN a.product_at AND {$end} AND v.notes = '[ec:cart]') cart_at FROM ({$products}) a";
		$checkouts = "SELECT b.*, (SELECT MIN(p.dt) FROM {$this->stats} p WHERE p.visit_id = b.visit_id AND p.dt BETWEEN b.cart_at AND {$end} AND p.notes LIKE '%[ec:checkout]%' AND ({$this->pageScope})) checkout_at FROM ({$carts}) b";
		// The eligible cohort already applies traffic filters. Aggregate purchases once;
		// repeating the same filtered EXISTS per visit becomes quadratic on MariaDB.
		$where     = $this->where( $start, $end, false );
		$purchases = "SELECT s.visit_id, MAX(e.dt) last_purchase FROM {$this->table} e INNER JOIN {$this->stats} s ON s.id = e.stat_id WHERE {$where} GROUP BY s.visit_id";
		if (!$details) {
			$result = $this->query("SELECT COUNT(*) visits, COUNT(p.last_purchase) buyers FROM ({$cohort}) d LEFT JOIN ({$purchases}) p ON p.visit_id = d.visit_id");
			return array_map('intval', $result[0]) + array_fill_keys(['products', 'carts', 'checkouts', 'completed'], 0);
		}
		$result = $this->query("SELECT COUNT(*) visits, COUNT(product_at) products, COUNT(cart_at) carts, COUNT(checkout_at) checkouts,
			COUNT(p.last_purchase) buyers, COUNT(CASE WHEN p.last_purchase >= d.checkout_at THEN 1 END) completed
			FROM ({$checkouts}) d LEFT JOIN ({$purchases}) p ON p.visit_id = d.visit_id");
		return array_map('intval', $result[0]);
	}

	/** Calendar buckets in SlimStat wall time. Previous points cover equal elapsed windows. */
	private function series(string $interval, array $state, array $data): array
	{
		$start = (int) $this->range['start']; $end = (int) $this->range['end'];
		$span = $end - $start + 1;
		$weekStart = (int) get_option('start_of_week', 1);
		$shift = ((4 - $weekStart + 7) % 7) * DAY_IN_SECONDS;
		$bucket = static function (string $column, int $offset) use ($interval, $shift): string {
			$time = "({$column} + {$offset})";
			if ('monthly' === $interval) { return "EXTRACT(YEAR_MONTH FROM DATE_ADD('1970-01-01', INTERVAL {$time} SECOND))"; }
			return 'weekly' === $interval ? "FLOOR(({$time} + {$shift}) / 604800)" : "FLOOR({$time} / 86400)";
		};
		$netColumn = $this->amount('net');
		$bins = [];
		$cursor = $start;
		while ($cursor <= $end && count($bins) < 366) {
			$day = (int) floor($cursor / DAY_IN_SECONDS) * DAY_IN_SECONDS;
			if ('monthly' === $interval) {
				$next = (new \DateTimeImmutable(gmdate('Y-m-01', $cursor), new \DateTimeZone('UTC')))->modify('+1 month')->getTimestamp();
				$key = (int) gmdate('Ym', $cursor);
			} elseif ('weekly' === $interval) {
				$key = (int) floor(($cursor + $shift) / WEEK_IN_SECONDS);
				$next = ($key + 1) * WEEK_IN_SECONDS - $shift;
			} else { $key = (int) floor($cursor / DAY_IN_SECONDS); $next = $day + DAY_IN_SECONDS; }
			$bins[$key] = [$cursor, min($end, $next - 1), $cursor !== ('monthly' === $interval ? strtotime(gmdate('Y-m-01', $cursor) . ' UTC') : ('weekly' === $interval ? $key * WEEK_IN_SECONDS - $shift : $day)) || $next - 1 > $end];
			$cursor = $next;
		}
		if ($cursor <= $end) { self::fail(__('Choose a shorter period to explore Ecommerce trends (up to 366 monthly points).', 'wp-slimstat')); }
		$result = ['interval' => $interval, 'current' => [], 'previous' => []];
		foreach (['current' => 0, 'previous' => $span] as $period => $offset) {
			$from = $start - $offset; $to = $end - $offset;
			$retainedFrom = max($from, Integration::retentionStart());
			$where = $this->where($from, $to);
			$orderBucket = $bucket('e.dt', $offset); $visitBucket = $bucket('p.dt', $offset);
			// Sales per day need the visit row only when a filter reads it.
			$join = false === strpos($where, 's.') ? '' : $this->join;
			$money = count($bins) === 1 ? [array_key_first($bins) => $data[$period]] : array_column($this->query("SELECT {$orderBucket} bucket, SUM({$netColumn}) net, COUNT(*) orders FROM {$this->table} e {$join} WHERE {$where} GROUP BY bucket"), null, 'bucket');
			// Distinct visits per bucket, not summed daily rates. Multiple purchases count once.
			$cohort = "SELECT {$visitBucket} bucket, p.visit_id FROM {$this->stats} p WHERE p.dt BETWEEN {$retainedFrom} AND {$to} AND p.visit_id > 0 AND p.browser_type IN (0,2) AND p.notes LIKE '%[ec:eligible]%' AND ({$this->scope}) AND ({$this->pageScope}) GROUP BY bucket, p.visit_id";
			$purchasesWhere = $this->where( $from, $to, false );
			$purchases = "SELECT {$orderBucket} bucket, s.visit_id FROM {$this->table} e INNER JOIN {$this->stats} s ON s.id = e.stat_id WHERE {$purchasesWhere} GROUP BY bucket, s.visit_id";
			$visits = count($bins) === 1 && 'current' === $period ? [array_key_first($bins) => $data['journey']] : array_column($this->query("SELECT c.bucket, COUNT(*) visits, COUNT(b.visit_id) buyers FROM ({$cohort}) c LEFT JOIN ({$purchases}) b ON b.bucket = c.bucket AND b.visit_id = c.visit_id GROUP BY c.bucket"), null, 'bucket');
			foreach ($bins as $key => [$first, $last, $partial]) {
				$first -= $offset; $last -= $offset;
				$unavailable = $last < Integration::retentionStart();
				$net = $unavailable ? null : (float) ($money[$key]['net'] ?? 0);
				$orders = $unavailable ? null : (int) ($money[$key]['orders'] ?? 0);
				$count = (int) ($visits[$key]['visits'] ?? 0); $buyers = (int) ($visits[$key]['buyers'] ?? 0);
				$result[$period][] = [
					'start' => $first, 'end' => $last, 'label' => self::date('M j, Y H:i', $first) . ' – ' . self::date('M j, Y H:i', $last),
					'short' => self::date('M j', $first), 'net' => $net, 'orders' => $orders,
					'aov' => $unavailable || !$orders ? null : $net / $orders, 'visits' => $count, 'buyers' => $buyers,
					'rate' => $unavailable ? null : ('1=1' === $this->orderScope ? self::purchaseRate($buyers, $count) : null),
					'partial' => $partial || $first < Integration::retentionStart(),
					'provisional' => Integration::provisional($state),
				];
			}
		}
		return $result;
	}

	/** Validate freshness once for HTML, email and dimension-only downloads. */
	public function context(): array
	{
		$state = get_option(Integration::STATE, []);
		if (!Integration::ready()) {
			self::fail(__('Set up Ecommerce for the current analytics database before loading reports.', 'wp-slimstat'));
		}
		if (!empty($state['needs_rebuild'])) {
			self::fail(__('SlimStat was deactivated and may have missed order changes. Rebuild Ecommerce reports to reconcile with WooCommerce.', 'wp-slimstat'));
		}
		if (($state['timezone'] ?? '') !== wp_timezone_string()) {
			self::fail(__('The store timezone changed. Rebuild Ecommerce reports to align order dates with the date picker.', 'wp-slimstat'));
		}
		if ($this->range['start'] > $this->range['end']) {
			self::fail(__('This date range is in the future. Choose a period with observed activity.', 'wp-slimstat'));
		}
		return ['currency' => $this->currency, 'converted' => $this->converted, 'range' => [(int) $this->range['start'], (int) $this->range['end']],
			'provisional' => Integration::provisional($state),
			'retention_limited' => $this->range['start'] < Integration::retentionStart()];
	}

	/** Cached response; email omits interactive rankings/series that it does not render. */
	public function data(string $interval = 'auto', bool $details = true, bool $rankings = true): array
	{
		$data = $this->queryData($interval, $details, $rankings);
		foreach ($data['groups'] ?? [] as $dimension => $rows) { $data['groups'][$dimension] = self::protectRows($dimension, $rows); }
		return \wp_slimstat::pro_is_installed() ? $data : self::freeData($data);
	}

	private function queryData(string $interval = 'auto', bool $details = true, bool $rankings = true): array
	{
		$this->context();
		$state = get_option(Integration::STATE, []);
		$extra = array_values(array_intersect(['campaign', 'landing', 'device', 'customer', 'coupon', 'country', 'returning', 'category'], (array) apply_filters('slimstat_ecommerce_dimensions', [])));
		$days = ($this->range['end'] - $this->range['start']) / DAY_IN_SECONDS;
		$interval = in_array($interval, ['daily', 'weekly', 'monthly'], true) ? $interval : ($days > 730 ? 'monthly' : ($days > 62 ? 'weekly' : 'daily'));
		// Bound response size even for a manually requested all-time range.
		if ($days > 366 && 'daily' === $interval) { $interval = 'weekly'; }
		if ($days > 2562) { $interval = 'monthly'; }
		$identity = [
			self::cacheIdentity([(int) $this->range['start'], (int) $this->range['end']], $this->now, $this->scope), $this->currency, $extra, $this->acquisition, get_current_blog_id(), Acquisition::readinessKey(), $details, $rankings, 12, $this->converted, $this->statuses, $this->orderScope, \wp_slimstat::pro_is_installed(), $this->expanded, $this->ranking,
		];
		$firstKey = 'slimstat_ec_' . md5(wp_json_encode($identity));
		$key = $this->more ? $firstKey . '_more' : $firstKey;
		$signature = [get_option('slimstat_ecommerce_generation', ''), $state, \wp_slimstat::$settings['auto_purge'] ?? 420];
		$stored = static function (string $key) use ($signature): ?array {
			$entry = get_transient($key);
			return is_array($entry) && ($entry['signature'] ?? []) === $signature ? $entry : null;
		};
		$cached = $stored($key);
		// Opening "More reports" adds to the figures the first view just stored.
		$first = !$cached && $this->more && null !== $this->expanded ? $stored($firstKey) : null;
		if ($cached) {
			$data = $cached['data'];
		} else {
			// Without Pro the screen has no purchase journey, so it does not ask for the steps. A direct read always gets them.
			$steps = $this->more && (null === $this->expanded || \wp_slimstat::pro_is_installed());
			if ($first) {
				$data = $first['data'];
				[$this->range['start'], $this->range['end']] = $data['range'];
				if ($steps && !$data['order_filtered']) { $data['journey'] = $this->journey(); }
			} else {
				$start = (int) $this->range['start'];
				$end = (int) $this->range['end'];
				$span = $end - $start + 1;
				$data = [
					'currency' => $this->currency, 'converted' => $this->converted, 'range' => [$start, $end], 'previous_range' => [$start - $span, $start - 1],
					'current' => $this->summary($start, $end), 'previous' => $this->summary($start - $span, $start - 1),
					'filtered' => '1=1' !== $this->scope,
					'currencies'     => array_map( static fn( $currency ) => array( 'currency' => $currency ), array_values( array_filter( $this->currencies(), static fn( $currency ): bool => is_string( $currency ) && '' !== $currency ) ) ),
					'journey' => '1=1' === $this->orderScope ? $this->journey($steps) : array_fill_keys(['visits', 'buyers', 'products', 'carts', 'checkouts', 'completed'], 0), 'groups' => [], 'group_pending' => [],
					'order_filtered' => '1=1' !== $this->orderScope,
				];
				$data['unconverted_orders'] = 0;
				if ($this->converted) {
					$all                        = $this->where( $start, $end, true, false );
					$missing                    = Integration::db()->prepare( '(e.base_currency <> %s OR (e.base_net IS NULL AND e.currency <> %s))', $this->currency, $this->currency );
					$data['unconverted_orders'] = (int) $this->query("SELECT COUNT(*) missing FROM {$this->table} e {$this->join} WHERE {$all} AND {$missing}")[0]['missing'];
				}
				$data['excluded_orders'] = $data['unlinked_orders'] = 0;
				if ($data['filtered']) {
					$all                     = $this->where( $start, $end, false );
					$coverage = $this->query("SELECT COUNT(*) orders, COUNT(CASE WHEN s.id IS NULL THEN 1 END) unlinked FROM {$this->table} e {$this->join} WHERE {$all}")[0];
					$data['excluded_orders'] = max(0, (int) $coverage['orders'] - (int) $data['current']['orders']);
					$data['unlinked_orders'] = (int) $coverage['unlinked'];
				}
			}
			foreach ($details && $rankings ? array_unique(array_merge(['channel', 'product', 'source', 'country', 'returning', 'category'], $extra)) : [] as $dimension) {
				if (isset($data['groups'][$dimension]) && empty($data['group_pending'][$dimension]) && empty($data['group_errors'][$dimension])) { continue; }
				unset($data['group_pending'][$dimension], $data['group_errors'][$dimension]);
				$limit = null === $this->expanded || in_array($dimension, $this->expanded, true) ? 1000 : 5;
				$data['group_limits'][$dimension] = $limit;
				if (!$this->more && !in_array($dimension, array_merge(['channel', 'source', 'product'], $this->expanded ?? []), true)) {
					$data['groups'][$dimension] = [];
					$data['group_pending'][$dimension] = true;
					continue;
				}
				try {
					$sort = \wp_slimstat::pro_is_installed() ? ($this->ranking[$dimension] ?? []) : [];
					$data['groups'][$dimension] = $this->queryRows($dimension, \wp_slimstat::pro_is_installed() ? $limit : 2, $sort['metric'] ?? 'net', $sort['ascending'] ?? false);
				} catch (\RuntimeException $error) {
					$data['groups'][$dimension] = [];
					$data['group_errors'][$dimension] = true;
				}
			}
			// Added lists end with the first view, so no figure is shown for longer than a minute.
			$ends = $first['ends'] ?? time() + MINUTE_IN_SECONDS;
			set_transient($key, ['signature' => $signature, 'data' => $data, 'ends' => $ends], max(1, $ends - time()));
		}
		// Active WooPayments currencies can have no orders yet; historical order currencies remain available.
		$currencies = array_column($data['currencies'], 'currency');
		$currencies[] = get_woocommerce_currency();
		if (function_exists('WC_Payments_Multi_Currency')) {
			$multi = WC_Payments_Multi_Currency();
			if ($multi && is_callable([$multi, 'get_enabled_currencies'])) {
				$currencies = array_merge($currencies, array_keys($multi->get_enabled_currencies()));
			}
		}
		$currencies = array_values(array_unique(array_filter($currencies, static function ($code) { return is_string($code) && preg_match('/\A[A-Z0-9]{3,8}\z/', $code); })));
		sort($currencies);
		$data['currencies'] = array_map(static function ($code) { return ['currency' => $code]; }, $currencies);
		if (!$details) { return $data; }
		// Interval changes reuse summaries/rankings and query only their own trend.
		$this->range['start'] = $data['range'][0]; $this->range['end'] = $data['range'][1];
		$locale = is_locale_switched() ? get_locale() : determine_locale();
		$seriesKey = $firstKey . '_' . $interval . '_' . (int) get_option('start_of_week', 1) . '_' . $locale;
		$cachedSeries = get_transient($seriesKey);
		if (is_array($cachedSeries) && ($cachedSeries['signature'] ?? []) === $signature && ($cachedSeries['range'] ?? []) === $data['range']) {
			$data['series'] = $cachedSeries['data'];
		} else {
			$data['series'] = $this->series($interval, $state, $data);
			set_transient($seriesKey, ['signature' => $signature, 'range' => $data['range'], 'data' => $data['series']], MINUTE_IN_SECONDS);
		}
		return $data;
	}

	/** Plain native metric/value rows. Email context is supplied only by the trusted scheduler. */
	public static function raw(array $args = []): array
	{
		if (empty($args['email']) && !self::canView()) { return []; }
		if (!Integration::available() || !Integration::ready()) {
			return [['metric' => __('Data quality', 'wp-slimstat'), 'value' => __('Ecommerce is unavailable. Activate WooCommerce and set up reporting.', 'wp-slimstat')]];
		}
		$columns = \wp_slimstat_db::$filters_normalized['columns'];
		// Native export's transport filters are not analytical segments.
		unset(\wp_slimstat_db::$filters_normalized['columns']['addon_e2e_id'], \wp_slimstat_db::$filters_normalized['columns']['addon_e2e_nonce']);
		try {
			$data = (new self())->data('auto', false);
            if (!\wp_slimstat::pro_is_installed()) {
                return [
                    ['metric' => __('Currency', 'wp-slimstat'), 'value' => $data['currency']],
                    ['metric' => __('Net sales', 'wp-slimstat'), 'value' => self::plainMoney($data['current']['net'], $data['currency'])],
                ];
            }
			$state = get_option(Integration::STATE, []);
			$orders = (int) $data['current']['orders']; $journey = $data['journey'];
			$quality = Integration::provisional($state) ? __('Provisional: synchronization is incomplete.', 'wp-slimstat') : (!empty($state['error']) ? __('Some orders could not be imported, so totals may miss them.', 'wp-slimstat') : __('WooCommerce totals; attribution covers retained tracked visits only.', 'wp-slimstat'));
			if ($data['range'][0] < Integration::retentionStart()) { $quality .= ' ' . __('Part of this period is outside analytics retention.', 'wp-slimstat'); }
			$values = [
				__('Reporting period', 'wp-slimstat') => self::date('Y-m-d H:i', $data['range'][0]) . ' – ' . self::date('Y-m-d H:i', $data['range'][1]) . ' (' . wp_timezone_string() . ')',
				__('Currency', 'wp-slimstat') => $data['currency'], __('Data quality', 'wp-slimstat') => $quality,
				__('Net sales', 'wp-slimstat') => self::plainMoney($data['current']['net'], $data['currency']), __('Orders', 'wp-slimstat') => number_format_i18n($orders),
				__('Average order value', 'wp-slimstat') => ($orders ? self::plainMoney((float) $data['current']['net'] / $orders, $data['currency']) : __('Not available', 'wp-slimstat')),
				__('Purchase rate (tracked visits)', 'wp-slimstat') => $journey['visits'] ? number_format_i18n(self::purchaseRate((int) $journey['buyers'], (int) $journey['visits']), 2) . '%' : __('Not available', 'wp-slimstat'),
				__('Tracked buying / eligible visits', 'wp-slimstat') => $journey['buyers'] . ' / ' . $journey['visits'],
				__('Linked / included orders', 'wp-slimstat') => $data['current']['matched'] . ' / ' . $orders,
				__('Scope', 'wp-slimstat') => $data['filtered'] ? __('Selected traffic filters; unlinked orders excluded.', 'wp-slimstat') : __('All included orders in this currency and period.', 'wp-slimstat'),
				__('Basis', 'wp-slimstat') => __('Order-created cohort; refunds revise original orders; net sales exclude tax and shipping.', 'wp-slimstat'),
			];
			$rows = [];
			foreach ($values as $metric => $value) { $rows[] = compact('metric', 'value'); }
			return $rows;
		} catch (\Throwable $error) {
			return [['metric' => __('Data quality', 'wp-slimstat'), 'value' => __('Ecommerce could not be loaded. Review its reporting setup and selected filters.', 'wp-slimstat')]];
		} finally {
			\wp_slimstat_db::$filters_normalized['columns'] = $columns;
		}
	}

	/** Native report callback; async loading, manual refresh and shared filters remain native. */
	public static function render(array $args = []): void
	{
		if (!self::canView()) {
			echo '<p>' . esc_html__('Store reporting permission is required to view Ecommerce.', 'wp-slimstat') . '</p>';
			return;
		}
		if ('on' === (\wp_slimstat::$settings['async_load'] ?? '') && !wp_doing_ajax() && empty($args['is_widget'])) {
			return;
		}
		$data = null;
		$error = '';
		$state = get_option(Integration::STATE, []);
		$available = Integration::available();
		// Why the last setup attempt stopped; cleared when setup succeeds. A failed rebuild leaves
		// the store ready, so the reason is checked here too or the page blames an order import.
		$setup_error = (string) ($state['error_message'] ?? '');
		if ($available && Integration::ready() && '' === $setup_error) {
			try {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only aggregation selector; canView gates the report and the AJAX route checks its nonce.
				$interval = isset($_POST['ecommerce_interval']) && is_string($_POST['ecommerce_interval']) ? sanitize_key(wp_unslash($_POST['ecommerce_interval'])) : 'auto';
				// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- overview() intersects dimension names with its fixed allowlist; native route verifies nonce/capability.
				$expanded = isset($_POST['ecommerce_expanded']) && is_array($_POST['ecommerce_expanded']) ? wp_unslash($_POST['ecommerce_expanded']) : [];
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Same read-only report request.
				$more = isset($_POST['ecommerce_more']) && '1' === $_POST['ecommerce_more'];
				// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- overview() reconstructs bounded ranking options using literal metric and boolean allowlists.
				$ranking = isset($_POST['ecommerce_sort']) && is_array($_POST['ecommerce_sort']) ? wp_unslash($_POST['ecommerce_sort']) : [];
				$more = (bool) apply_filters('slimstat_ecommerce_load_more', $more);
				$data = (new self())->overview($expanded, $more, $ranking)->data($interval);
			} catch (\Throwable $exception) {
				$error = $exception instanceof \RuntimeException ? $exception->getMessage() : __('Ecommerce data could not be loaded. Check reporting setup and the database connection, then retry.', 'wp-slimstat');
			}
		} elseif ($available) {
			$error = $setup_error;
		}
		include dirname(__DIR__, 2) . '/admin/view/partials/ecommerce.php';
		if (wp_doing_ajax()) {
			wp_die();
		}
	}

	/** WC formatting deliberately follows the store's currency/decimal/separator settings. */
	public static function money($amount, string $currency): string
	{
		return wc_price($amount, ['currency' => $currency]);
	}

	/** money() as plain text, for chart labels, data attributes and email/CSV cells. */
	public static function plainMoney($amount, string $currency): string
	{
		return html_entity_decode(wp_strip_all_tags(self::money($amount, $currency)), ENT_QUOTES, 'UTF-8');
	}

	/** Localized labels for SlimStat's already-local wall timestamps, without a second offset. */
	public static function date(string $format, int $timestamp): string
	{
		return wp_date($format, $timestamp, new \DateTimeZone('UTC'));
	}

	/** Shared human labels for the dashboard and Pro CSV. */
	public static function label(string $dimension, array $row): string
	{
		$value = (string) $row['dimension'];
		if ('channel' === $dimension) {
			return Acquisition::labels()[$value] ?? __('Unknown', 'wp-slimstat');
		}
		if (in_array($dimension, ['product', 'category'], true)) {
			if (!empty($row['label'])) { return $row['label']; }
			if ('category' === $dimension) { $term = get_term((int) $value, 'product_cat'); return $term && !is_wp_error($term) ? $term->name : __('Deleted category', 'wp-slimstat'); }
			return __('Deleted product', 'wp-slimstat');
		}
		if ('country' === $dimension && '' !== $value) {
			return WC()->countries->get_countries()[$value] ?? $value;
		}
		$labels = [
			'mobile' => __('Mobile', 'wp-slimstat'), 'desktop' => __('Desktop', 'wp-slimstat'),
			'tablet' => __('Tablet', 'wp-slimstat'), 'guest' => __('Guest checkout', 'wp-slimstat'),
			'account' => __('Registered account', 'wp-slimstat'),
			'new' => __('New customers', 'wp-slimstat'), 'returning' => __('Returning customers', 'wp-slimstat'),
		];
		if ('campaign' === $dimension && '' === $value) {
			// Channels' "Unassigned" means a pageview from before report setup (QA U1).
			return __('No campaign', 'wp-slimstat');
		}
		return '' === $value ? __('Unknown', 'wp-slimstat') : (in_array($dimension, ['device', 'customer', 'returning'], true) ? ($labels[$value] ?? $value) : $value);
	}
}
