<?php
/** @license GPL-2.0-or-later */
namespace SlimStat\Ecommerce;

use SlimStat\Tracker\Acquisition;
use SlimStat\Utils\NetworkMerge;
use SlimStat\Utils\Query;

/** One metric/query contract for Free, Pro, HTML and exports. */
final class Report
{
	public const CURRENCY_FILTER = 'addon_ecommerce_currency';
	private array $range;
	private string $currency;
	private array $statuses;
	private string $scope;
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
		foreach (array_keys(\wp_slimstat_db::$filters_normalized['columns'] ?? []) as $key) {
			if (false !== strpos($key, 'addon_') && self::CURRENCY_FILTER !== $key) {
				self::fail(__('This addon filter cannot be applied to Ecommerce. Remove it to load this report.', 'wp-slimstat'));
			}
		}
		if (NetworkMerge::isMerging()) {
			self::fail(__('Ecommerce reports use one store at a time. Open the store dashboard to review its revenue.', 'wp-slimstat'));
		}
		$this->table = Integration::table();
		$this->stats = $GLOBALS['wpdb']->prefix . 'slim_stats';
		$this->join = " LEFT JOIN {$this->stats} s ON s.id = e.stat_id ";
		$this->acquisition = '1' === get_option(Acquisition::readinessKey(), '0');
		$this->scope = \wp_slimstat_db::get_combined_where('', '', false, 'p');
		// One status set for every query and cache entry in this report.
		$paid = function_exists('wc_get_is_paid_statuses') ? wc_get_is_paid_statuses() : ['processing', 'completed'];
		$this->statuses = array_unique(array_merge(array_filter((array) $paid, 'is_string'), ['refunded']));
		sort($this->statuses, SORT_STRING);
	}

	/** Date/currency/status always scope money; traffic filters select associated visits. */
	private function where(int $start, int $end, ?int $kind = 0, bool $trafficScope = true): string
	{
		$db = Integration::db();
		$start = max($start, Integration::retentionStart());
		$placeholders = implode(',', array_fill(0, count($this->statuses), '%s'));
		$where = $db->prepare("e.dt BETWEEN %d AND %d AND e.currency = %s AND e.status IN ({$placeholders})", array_merge([$start, $end, $this->currency], $this->statuses));
		if (null !== $kind) {
			$where .= $db->prepare(' AND e.kind = %d', $kind);
		} else {
			$where .= ' AND e.kind IN (0,1)';
		}
		if ($trafficScope && '1=1' !== $this->scope) {
			$where .= $db->prepare(" AND EXISTS (SELECT 1 FROM {$this->stats} p WHERE p.visit_id = s.visit_id AND p.dt BETWEEN %d AND %d AND ({$this->scope}))", $start, $end);
		}
		return $where;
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

	/** The same per-order basis is used in every summary and dimension. */
	private function summary(int $start, int $end): array
	{
		$where = $this->where($start, $end, null);
		$rows = $this->query("SELECT
			COALESCE(SUM(CASE WHEN e.kind = 0 THEN e.net ELSE 0 END),0) net,
			COUNT(CASE WHEN e.kind = 0 THEN 1 END) orders,
			COUNT(CASE WHEN e.kind = 0 AND s.id IS NOT NULL THEN 1 END) matched,
			COUNT(CASE WHEN e.kind = 0 AND s.id IS NULL AND e.channel <> '' THEN 1 END) wc_attributed,
			COALESCE(SUM(CASE WHEN e.kind = 0 THEN e.refund ELSE 0 END),0) refund,
			COALESCE(SUM(CASE WHEN e.kind = 0 THEN e.discount ELSE 0 END),0) discount,
			COALESCE(SUM(CASE WHEN e.kind = 0 THEN e.tax ELSE 0 END),0) tax,
			COALESCE(SUM(CASE WHEN e.kind = 0 THEN e.shipping ELSE 0 END),0) shipping,
			COALESCE(SUM(CASE WHEN e.kind = 1 THEN e.net ELSE 0 END),0) product_net,
			COALESCE(SUM(CASE WHEN e.kind = 1 THEN e.quantity ELSE 0 END),0) quantity
			FROM {$this->table} e {$this->join} WHERE {$where}");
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
			'landing' => ["COALESCE(SUBSTRING_INDEX(SUBSTRING_INDEX(s.resource,'?',1),'#',1),'')", 0],
			'device' => ["CASE WHEN s.id IS NULL THEN '' WHEN s.browser_type = 2 THEN 'mobile' WHEN s.browser_type = 0 THEN 'desktop' ELSE '' END", 0],
			'customer' => ["CASE WHEN e.customer = 1 THEN 'account' ELSE 'guest' END", 0],
			'product' => ['e.product_id', 1],
			'coupon' => ['e.label', 2],
		];
	}

	/** Bounded rankings; callers render the remaining value as Other, not a false total. */
	public function rows(string $dimension, int $limit = 10): array
    {
        if (\wp_slimstat::pro_is_installed()) { return $this->queryRows($dimension, $limit); }
        if (!in_array($dimension, ['channel', 'source', 'product'], true)) { return []; }
        return array_map([self::class, 'freeRow'], $this->queryRows($dimension, min(2, $limit)));
    }

    private static function freeRow(array $row): array
    {
        return array_intersect_key($row, array_flip(['dimension', 'label', 'net'])) + ['can_filter' => !empty($row['matched'])];
    }

    /** Remove locked fields after cache reads so a previously cached Pro response stays private. */
    public static function freeData(array $data): array
    {
        $data['has_orders'] = !empty($data['current']['orders']);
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
            if (!in_array($dimension, ['channel', 'source', 'product'], true)) {
                unset($data['groups'][$dimension]); continue;
            }
            $data['group_totals'][$dimension] = count($rows);
            $data['groups'][$dimension] = array_map([self::class, 'freeRow'], array_slice($rows, 0, 2));
        }
        return $data;
    }

    private function queryRows(string $dimension, int $limit = 10): array
    {
		$dimensions = $this->dimensions();
		if (!isset($dimensions[$dimension])) {
			throw new \InvalidArgumentException('Unknown Ecommerce dimension.');
		}
		[$expression, $kind] = $dimensions[$dimension];
		$limit = max(1, min(1000, $limit));
		$where = $this->where((int) $this->range['start'], (int) $this->range['end'], $kind);
		$order = 'coupon' === $dimension ? 'discount' : 'net';
		// Summary facts have exactly one row per order (item_id = 0). Only item
		// dimensions need distinct-order aggregation across multiple line items.
		$count = 0 === $kind ? 'COUNT(*)' : 'COUNT(DISTINCT e.order_id)';
		$matched = 0 === $kind ? 'COUNT(CASE WHEN s.id IS NOT NULL THEN 1 END)' : 'COUNT(DISTINCT CASE WHEN s.id IS NOT NULL THEN e.order_id END)';
		return $this->query("SELECT {$expression} dimension, MAX(e.label) label, SUM(e.net) net,
			{$count} orders, SUM(e.quantity) quantity, SUM(e.refund) refund, SUM(e.discount) discount,
			{$matched} matched
			FROM {$this->table} e {$this->join} WHERE {$where}
			GROUP BY {$expression} ORDER BY {$order} DESC, dimension LIMIT {$limit}");
	}

	/** Ordered observations only; checkout visits and successful cart changes are different events. */
	private function journey(): array
	{
		$db = Integration::db();
		$start = max((int) $this->range['start'], Integration::retentionStart());
		$end = (int) $this->range['end'];
		$events = $GLOBALS['wpdb']->prefix . 'slim_events';
		$today = intdiv($this->now, DAY_IN_SECONDS) * DAY_IN_SECONDS;
		$statsIdWhere = self::idRangeSql($db, $this->stats, $start, $end, $today, 'p.id', 'id');
		$eventIdWhere = self::idRangeSql($db, $events, $start, $end, $today, 'v.event_id', 'event_id');

		// Single-pass set-based funnel: replaces 3 nested O(V) correlated subqueries with
		// bounded hash joins while preserving exact timestamp ordering (product <= cart <= checkout <= purchase).
		$products = $db->prepare(
			"SELECT p.visit_id, MIN(CASE WHEN p.notes LIKE %s THEN p.dt END) product_at
			FROM {$this->stats} p
			WHERE p.dt BETWEEN %d AND %d{$statsIdWhere} AND p.visit_id > 0
				AND (p.notes LIKE %s OR p.notes LIKE %s)
			GROUP BY p.visit_id
			HAVING MAX(CASE WHEN p.browser_type IN (0,2) AND p.notes LIKE %s AND ({$this->scope}) THEN 1 ELSE 0 END) = 1",
			'%[ec:product]%', $start, $end, '%[ec:eligible]%', '%[ec:product]%', '%[ec:eligible]%'
		);
		// DISTINCT forces derived-table materialization (preventing MySQL/MariaDB derived_merge
		// from turning the LEFT JOIN into an O(V * N) nested loop when idx_ecommerce_visit is absent)
		// so the optimizer builds an automatic index on (visit_id, dt) in one bounded pass.
		$cartEvents = $db->prepare(
			"SELECT DISTINCT p.visit_id, v.dt
			FROM {$events} v INNER JOIN {$this->stats} p ON p.id = v.id
			WHERE v.dt BETWEEN %d AND %d{$eventIdWhere} AND v.notes = '[ec:cart]' AND p.visit_id > 0",
			$start, $end
		);
		$carts = "SELECT a.visit_id, a.product_at, MIN(ec.dt) cart_at
			FROM ({$products}) a
			LEFT JOIN ({$cartEvents}) ec ON ec.visit_id = a.visit_id AND ec.dt >= a.product_at
			GROUP BY a.visit_id, a.product_at";
		$checkoutRows = $db->prepare(
			"SELECT DISTINCT p.visit_id, p.dt
			FROM {$this->stats} p
			WHERE p.dt BETWEEN %d AND %d{$statsIdWhere} AND p.visit_id > 0 AND p.notes LIKE %s",
			$start, $end, '%[ec:checkout]%'
		);
		$checkouts = "SELECT b.visit_id, b.product_at, b.cart_at, MIN(ch.dt) checkout_at
			FROM ({$carts}) b
			LEFT JOIN ({$checkoutRows}) ch ON ch.visit_id = b.visit_id AND ch.dt >= b.cart_at
			GROUP BY b.visit_id, b.product_at, b.cart_at";
		// The eligible cohort already applies traffic filters. Aggregate purchases once;
		// repeating the same filtered EXISTS per visit becomes quadratic on MariaDB.
		$where = $this->where($start, $end, 0, false);
		$purchases = "SELECT s.visit_id, MAX(e.dt) last_purchase FROM {$this->table} e INNER JOIN {$this->stats} s ON s.id = e.stat_id WHERE {$where} GROUP BY s.visit_id";
		$result = $this->query("SELECT COUNT(*) visits, COUNT(product_at) products, COUNT(cart_at) carts, COUNT(checkout_at) checkouts,
			COUNT(p.last_purchase) buyers, COUNT(CASE WHEN p.last_purchase >= d.checkout_at THEN 1 END) completed
			FROM ({$checkouts}) d LEFT JOIN ({$purchases}) p ON p.visit_id = d.visit_id");
		return array_map('intval', $result[0]);
	}

	/** Lossless primary-key range predicate for journey() scans, or '' when pruning does not apply. */
	private static function idRangeSql($db, string $table, int $start, int $end, int $today, string $qualifiedCol, string $idCol): string
	{
		$range = Query::resolveStatsIdRange($db, $table, $start, $end, $today, $idCol);
		if (!is_array($range)) {
			return '';
		}
		return null === $range['max_id']
			? sprintf(' AND %s >= %d', $qualifiedCol, $range['min_id'])
			: sprintf(' AND %s BETWEEN %d AND %d', $qualifiedCol, $range['min_id'], $range['max_id']);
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
			$money = count($bins) === 1 ? [array_key_first($bins) => $data[$period]] : array_column($this->query("SELECT {$orderBucket} bucket, SUM(e.net) net, COUNT(*) orders FROM {$this->table} e {$this->join} WHERE {$where} GROUP BY bucket"), null, 'bucket');
			// Distinct visits per bucket, not summed daily rates. Multiple purchases count once.
			$today        = intdiv($this->now, DAY_IN_SECONDS) * DAY_IN_SECONDS;
			$statsIdWhere = self::idRangeSql(Integration::db(), $this->stats, $retainedFrom, $to, $today, 'p.id', 'id');
			$cohort = "SELECT {$visitBucket} bucket, p.visit_id FROM {$this->stats} p WHERE p.dt BETWEEN {$retainedFrom} AND {$to}{$statsIdWhere} AND p.visit_id > 0 AND p.browser_type IN (0,2) AND p.notes LIKE '%[ec:eligible]%' AND ({$this->scope}) GROUP BY bucket, p.visit_id";
			$purchasesWhere = $this->where($from, $to, 0, false);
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
					// Retained intervals without orders or visits plot at zero; only expired history is unavailable.
					'aov' => $unavailable ? null : ($orders ? $net / $orders : 0.0), 'visits' => $count, 'buyers' => $buyers,
					'rate' => $unavailable ? null : ($count ? 100 * $buyers / $count : 0.0),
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
		return ['currency' => $this->currency, 'range' => [(int) $this->range['start'], (int) $this->range['end']],
			'provisional' => Integration::provisional($state),
			'retention_limited' => $this->range['start'] < Integration::retentionStart()];
	}

	/** Cached response; email omits interactive rankings/series that it does not render. */
	public function data(string $interval = 'auto', bool $details = true, ?string $onlyView = null): array
	{
		$data = $this->queryData($interval, $details, $onlyView);
		return \wp_slimstat::pro_is_installed() ? $data : self::freeData($data);
	}

	private function queryData(string $interval = 'auto', bool $details = true, ?string $onlyView = null): array
	{
		$this->context();
		$state = get_option(Integration::STATE, []);
		$extra = array_values(array_intersect(['campaign', 'landing', 'device', 'customer', 'coupon'], (array) apply_filters('slimstat_ecommerce_dimensions', [])));
		$days = ($this->range['end'] - $this->range['start']) / DAY_IN_SECONDS;
		$interval = in_array($interval, ['daily', 'weekly', 'monthly'], true) ? $interval : ($days > 730 ? 'monthly' : ($days > 62 ? 'weekly' : 'daily'));
		// Bound response size even for a manually requested all-time range.
		if ($days > 366 && 'daily' === $interval) { $interval = 'weekly'; }
		if ($days > 2562) { $interval = 'monthly'; }
		$allDimensions = array_merge(['channel', 'product', 'source'], $extra);
		$viewScope = null !== $onlyView && '' !== $onlyView ? $onlyView : null;
		$key = 'slimstat_ec_' . md5(wp_json_encode([
			self::cacheIdentity([(int) $this->range['start'], (int) $this->range['end']], $this->now, $this->scope), $this->currency, $extra, $this->acquisition, get_current_blog_id(), Acquisition::readinessKey(), $details, 4, $this->statuses,
		]));
		$signature = [get_option('slimstat_ecommerce_generation', ''), $state, \wp_slimstat::$settings['auto_purge'] ?? 420];
		$extCache = function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache() && function_exists('wp_cache_get') && function_exists('wp_cache_set');
		$cached   = $extCache ? wp_cache_get($key, \SlimStat\Utils\Query::LIVE_CACHE_GROUP) : get_transient($key);
		if (is_array($cached) && ($cached['signature'] ?? []) === $signature) {
			$data = $cached['data'];
		} else {
			$start = (int) $this->range['start'];
			$end = (int) $this->range['end'];
			$span = $end - $start + 1;
			$needPrevious = null === $viewScope || in_array($viewScope, ['summary', 'trend'], true);
			$needJourney  = null === $viewScope || in_array($viewScope, ['summary', 'trend', 'journey'], true);
			$dimensions   = !$details ? [] : (null !== $viewScope ? array_values(array_intersect([$viewScope], $allDimensions)) : $allDimensions);
			$data = [
				'currency' => $this->currency, 'range' => [$start, $end], 'previous_range' => [$start - $span, $start - 1],
				'current' => $this->summary($start, $end),
				'previous' => $needPrevious ? $this->summary($start - $span, $start - 1) : [],
				'filtered' => '1=1' !== $this->scope,
				'currencies' => null === $viewScope ? $this->query("SELECT DISTINCT currency FROM {$this->table} WHERE kind = 0 AND currency <> '' ORDER BY currency") : [],
				'journey' => $needJourney ? $this->journey() : [],
				'groups' => [],
			];
			foreach ($dimensions as $dimension) {
				$data['groups'][$dimension] = $this->queryRows($dimension, 1000);
			}
			// Only persist complete responses under the shared dashboard cache key.
			if (null === $viewScope) {
				if ($extCache) {
					wp_cache_set($key, ['signature' => $signature, 'data' => $data], \SlimStat\Utils\Query::LIVE_CACHE_GROUP, MINUTE_IN_SECONDS);
				} else {
					set_transient($key, ['signature' => $signature, 'data' => $data], MINUTE_IN_SECONDS);
				}
			}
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
		if (!$details || (null !== $viewScope && 'trend' !== $viewScope)) { return $data; }
		// Interval changes reuse summaries/rankings and query only their own trend.
		$this->range['start'] = $data['range'][0]; $this->range['end'] = $data['range'][1];
		$locale = is_locale_switched() ? get_locale() : determine_locale();
		$seriesKey = $key . '_' . $interval . '_' . (int) get_option('start_of_week', 1) . '_' . $locale;
		$cachedSeries = $extCache ? wp_cache_get($seriesKey, \SlimStat\Utils\Query::LIVE_CACHE_GROUP) : get_transient($seriesKey);
		if (is_array($cachedSeries) && ($cachedSeries['signature'] ?? []) === $signature && ($cachedSeries['range'] ?? []) === $data['range']) {
			$data['series'] = $cachedSeries['data'];
		} else {
			$data['series'] = $this->series($interval, $state, $data);
			if ($extCache) {
				wp_cache_set($seriesKey, ['signature' => $signature, 'range' => $data['range'], 'data' => $data['series']], \SlimStat\Utils\Query::LIVE_CACHE_GROUP, MINUTE_IN_SECONDS);
			} else {
				set_transient($seriesKey, ['signature' => $signature, 'range' => $data['range'], 'data' => $data['series']], MINUTE_IN_SECONDS);
			}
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
				__('Average order value', 'wp-slimstat') => self::plainMoney($orders ? (float) $data['current']['net'] / $orders : 0.0, $data['currency']),
				__('Purchase rate (tracked visits)', 'wp-slimstat') => number_format_i18n($journey['visits'] ? 100 * $journey['buyers'] / $journey['visits'] : 0, 2) . '%',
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
				$data = (new self())->data($interval);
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
			return Acquisition::labels()[$value] ?? __('Unassigned', 'wp-slimstat');
		}
		if ('product' === $dimension) {
			return $row['label'] ?: __('Deleted product', 'wp-slimstat');
		}
		$labels = [
			'mobile' => __('Mobile', 'wp-slimstat'), 'desktop' => __('Desktop', 'wp-slimstat'),
			'tablet' => __('Tablet', 'wp-slimstat'), 'guest' => __('Guest checkout', 'wp-slimstat'),
			'account' => __('Registered account', 'wp-slimstat'),
		];
		if ('campaign' === $dimension && '' === $value) {
			// Channels' "Unassigned" means a pageview from before report setup (QA U1).
			return __('No campaign', 'wp-slimstat');
		}
		return '' === $value ? __('Unassigned', 'wp-slimstat') : (in_array($dimension, ['device', 'customer'], true) ? ($labels[$value] ?? $value) : $value);
	}
}
