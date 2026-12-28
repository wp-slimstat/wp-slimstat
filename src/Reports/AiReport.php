<?php
/**
 * Authorized, minimized data for native analysis; all queries remain report-owned.
 *
 * @package SlimStat
 */

namespace SlimStat\Reports;

use SlimStat\Ecommerce\Report as Ecommerce;
use SlimStat\Heatmap\Query as Heatmap;
use SlimStat\Forms\Report as Forms;
use SlimStat\Modules\Chart;
use SlimStat\Shortcodes\Shortcode;
use SlimStat\Utils\NetworkMerge;

/** Reject arbitrary browser data, callbacks, personal reports and unsupported contexts. */
final class AiReport {

	public const MAX_ROWS = 20;

	private const STORE_PRIMARY = ['summary', 'trend', 'channel', 'source', 'product', 'category', 'country', 'returning'];
	private const SUMMARY_READERS = array( 'get_overview_summary', 'get_visitors_summary', 'get_traffic_sources_summary', 'get_visits_duration', 'get_your_blog' );
	private const NUMBERS         = array( 'seen', 'started', 'submitted', 'converted', 'invalid', 'spam', 'failed', 'counthits', 'total', 'uniques', 'cr', 'pct', 'visitors', 'dropoff', 'step_order', 'clicks', 'pageviews', 'desktop', 'tablet', 'mobile', 'dead', 'rage', 'scroll', 'addon_hm_clicks', 'addon_hm_pageviews', 'addon_hm_dead', 'addon_hm_rage', 'addon_hm_scroll' );

	/** Initialize the existing registry without running an analytics query. */
	public static function catalog(): array {
		require_once dirname( __DIR__, 2 ) . '/admin/view/wp-slimstat-reports.php';
		\wp_slimstat_reports::init( false, false );
		return \wp_slimstat_reports::$reports + array( 'slimheatmap' => array( 'title' => __( 'Heatmaps', 'wp-slimstat' ) ) );
	}

	/**
	 * Validate context before any report query. This is also the cache access boundary.
	 *
	 * @param array $input JSON context, never a dataset or prompt.
	 * @return array|\WP_Error Normalized private context and its public metadata.
	 */
	public static function context( array $input ) {
		if ( ! Shortcode::canView() || NetworkMerge::isMerging() || is_network_admin() ) {
			return self::error( 'permission', __( 'Open a site dashboard with permission to view this report.', 'wp-slimstat' ), 403 );
		}
		$allowed = array( 'report', 'from', 'to', 'filters', 'granularity', 'page', 'device', 'search', 'fs', 'goal', 'converted', 'selection', 'consent', 'ecommerce' );
		if ( array_diff( array_keys( $input ), $allowed ) ) {
			return self::invalid();
		}
		$catalog = self::catalog();
		$id      = $input['report'] ?? null;
		if ( ! is_string( $id ) || ! isset( $catalog[ $id ] ) || ( 'slimheatmap' !== $id && ! Shortcode::allowed( $id ) ) ) {
			return self::invalid();
		}
		$report = $catalog[ $id ];
		$ecommerce = $input['ecommerce'] ?? array();
		if (!is_array($ecommerce) || ($ecommerce && 'slim_p10_01' !== $id)
			|| array_diff(array_keys($ecommerce), array('view', 'metric', 'compare', 'ascending'))) {
			return self::invalid();
		}
		$ecommerce += array('view' => 'summary', 'metric' => 'net', 'compare' => true, 'ascending' => false);
		if (!in_array($ecommerce['view'], array('summary', 'trend', 'journey', 'channel', 'source', 'campaign', 'product', 'coupon', 'device', 'customer', 'landing', 'country', 'returning', 'category'), true)
			|| !in_array($ecommerce['metric'], array('net', 'orders', 'aov', 'rate', 'discount'), true)
			|| !is_bool($ecommerce['compare']) || !is_bool($ecommerce['ascending'])
			|| ('slim_p10_01' === $id && !\wp_slimstat::pro_is_installed() && (!in_array($ecommerce['view'], self::STORE_PRIMARY, true) || 'net' !== $ecommerce['metric']))) {
			return self::invalid();
		}
		$metrics = in_array($ecommerce['view'], array('summary', 'trend'), true) ? array('net', 'orders', 'aov', 'rate')
			: ('coupon' === $ecommerce['view'] ? array('discount', 'orders') : array('net', 'orders'));
		if ('slim_p10_01' === $id && !in_array($ecommerce['metric'], $metrics, true)) {
			return self::invalid();
		}
		if ( ( 'slim_p10_01' === $id && ! Ecommerce::canView() ) || ( 'slim_forms_01' === $id && ! Forms::canView() ) ) {
			return self::error( 'permission', __( 'Store reporting permission is required.', 'wp-slimstat' ), 403 );
		}
		if ( in_array( $id, Shortcode::PRO_REPORTS, true ) && ! \wp_slimstat::pro_is_installed() ) {
			return self::invalid();
		}
		$from = self::date( $input['from'] ?? null );
		$to   = self::date( $input['to'] ?? null );
		if ( null === $from || null === $to || $from > $to || $to - $from >= 366 * DAY_IN_SECONDS ) {
			return self::error( 'range', __( 'Choose a valid date range of at most 366 days for AI analysis.', 'wp-slimstat' ) );
		}
		$filters = $input['filters'] ?? array();
		if ( ! is_array( $filters ) || count( $filters ) > 12 ) {
			return self::invalid();
		}
		$fs = $input['fs'] ?? '';
		if ( ! is_string( $fs ) || strlen( $fs ) > 2000 || ( '' !== $fs && ( 'slimheatmap' !== $id || $filters ) ) ) {
			return self::invalid();
		}
		if ( '' !== $fs ) {
			foreach ( explode( '&&&', $fs ) as $filter ) {
				if ( ! preg_match( '/\A([a-z_]+) (.+)\z/s', $filter, $parts ) || isset( $filters[ $parts[1] ] ) ) {
					return self::invalid();
				}
				$filters[ $parts[1] ] = $parts[2];
			}
		}
		$normalized = self::filters( $filters, '' === $fs );
		if ( is_wp_error( $normalized ) || ! AiPromptButton::eligible( $id, $report, $normalized ) ) {
			return self::error( 'privacy', __( 'This report selection cannot be sent to AI. Remove personal or unsupported filters, or copy an eligible aggregate report.', 'wp-slimstat' ), 400 );
		}
		if ( 'slim_p10_01' !== $id && array_filter(array_keys($normalized), [Ecommerce::class, 'isFilter']) ) {
			return self::invalid();
		}
		if ( 'slim_forms_01' !== $id && isset( $normalized[ Forms::FORM_FILTER ] ) ) { return self::invalid(); }
		$device    = $input['device'] ?? '';
		$page      = $input['page'] ?? '';
		$search    = $input['search'] ?? '';
		$converted = $input['converted'] ?? '';
		$goal      = $input['goal'] ?? 0;
		$gran      = $input['granularity'] ?? 'daily';
		if ( ! in_array( $device, array( '', 'desktop', 'tablet', 'mobile' ), true )
			|| ! is_string( $page ) || strlen( $page ) > 2048 || ( '' !== $page && ! preg_match( '~\A/[^\x00-\x20]*\z~', $page ) )
			|| ! is_string( $search ) || strlen( $search ) > 200 || ! is_int( $goal ) || $goal < 0
			|| ! in_array( $converted, array( '', 'yes', 'no' ), true )
			|| ! in_array( $gran, array( 'hourly', 'daily', 'weekly', 'monthly', 'yearly' ), true ) ) {
			return self::invalid();
		}
		if ( 'slimheatmap' !== $id && ( $page || $device || $search || $goal || $converted ) ) {
			return self::invalid();
		}
		if ( 'slimheatmap' === $id && ( ( '' === $page && ( $normalized || $goal || $converted ) ) || ( '' !== $page && ( $search || '' === $device ) ) ) ) {
			return self::error( 'context', __( 'This heatmap selection is not supported for native analysis. Use a page and device selection, or an unfiltered page list.', 'wp-slimstat' ) );
		}
		if ( ( $goal > 0 ) !== ( '' !== $converted ) ) {
			return self::invalid();
		}
		if ( 'slim_heatmap_01' === $id && $normalized ) {
			return self::invalid(); }
		$args = $report['callback_args'] ?? array();
		if ( 'slimheatmap' !== $id && ! isset( $args['chart_data'] ) && ! is_callable( $args['raw'] ?? null ) ) {
			return self::error( 'unsupported', __( 'Native analysis is not available for this report. You can still copy its prompt.', 'wp-slimstat' ) );
		}
		if ( 'slim_p4_22' === $id && ( ! current_user_can( 'manage_options' ) || $normalized ) ) {
			return self::error( 'unsupported', __( 'Website inventory requires an administrator and does not support report filters.', 'wp-slimstat' ), 403 );
		}
		$labels = array();
		foreach ( $normalized as $column => $filter ) {
			$labels[] = wp_strip_all_tags( \wp_slimstat_db::$all_columns_names[ $column ][0] ?? $column ) . ': ' . __( 'selected value withheld', 'wp-slimstat' );
		}
		if ( $page ) {
			$labels[] = __( 'Selected page address withheld', 'wp-slimstat' ); }
		if ( $device ) {
			$labels[] = $device; }
		if ( $search ) {
			$labels[] = __( 'Page search applied; text withheld', 'wp-slimstat' ); }
		if ( $goal ) {
			$labels[] = 'yes' === $converted ? __( 'Visitors who converted', 'wp-slimstat' ) : __( 'Visitors who did not convert', 'wp-slimstat' ); }
		$public                   = array(
			'title'    => wp_strip_all_tags( $report['title'] ),
			'from'     => $input['from'],
			'to'       => $input['to'],
			'timezone' => wp_timezone_string(),
			'filters'  => $labels,
		);
		$context                  = compact( 'id', 'from', 'to', 'normalized', 'device', 'page', 'search', 'goal', 'converted', 'gran', 'public' );
		if ('slim_p10_01' === $id) {
			$context['ecommerce'] = $ecommerce;
		}
		$context['authorization'] = self::fingerprint( array( get_current_blog_id(), get_current_user_id(), \wp_slimstat::report_scope()['cache'], ReportPrivacy::enabled() ) );
		$context['fingerprint']   = self::fingerprint( array( $context, $args, AiPrompt::VERSION, array_intersect_key( \wp_slimstat::$settings, array_flip( array( 'hash_ip', 'anonymize_ip', 'geolocation_country' ) ) ) ) );
		return $context;
	}

	/** Reuse the dashboard reader, including its Free field removal and currency boundary. */
	private static function ecommerce(array $context): array {
		$selection = $context['ecommerce'];
		$reader = new Ecommerce();
		$lists = 'summary' === $selection['view'] ? array('returning', 'country') : array($selection['view']);
		$reader = $reader->overview($lists, !in_array($selection['view'], self::STORE_PRIMARY, true), [$selection['view'] => $selection]);
		$data = $reader->data($context['gran']) + $reader->context();
		$view = $selection['view'];
		$metric = $selection['metric'];
		$titles = array('summary' => __('Store summary', 'wp-slimstat'), 'trend' => __('Store performance', 'wp-slimstat'),
			'journey' => __('Purchase journey', 'wp-slimstat'), 'channel' => __('Channels', 'wp-slimstat'), 'source' => __('Sources', 'wp-slimstat'),
			'campaign' => __('Campaigns', 'wp-slimstat'), 'product' => __('Products', 'wp-slimstat'), 'coupon' => __('Coupons', 'wp-slimstat'),
			'device' => __('Devices', 'wp-slimstat'), 'customer' => __('Customer segments', 'wp-slimstat'), 'landing' => __('Landing pages', 'wp-slimstat'), 'country' => __('Customer country', 'wp-slimstat'), 'returning' => __('New and returning customers', 'wp-slimstat'), 'category' => __('Product categories', 'wp-slimstat'));
		$public = $context['public'];
		$public['title'] .= ' · ' . $titles[$view];
		$public['currency'] = $data['currency'];
		$public['metric'] = $metric;
		$public['provisional'] = $data['provisional'];
		$public['retention_limited'] = $data['retention_limited'];
		$public['converted'] = $data['converted'];
		$public['orders_missing_historical_rate'] = $data['unconverted_orders'];
		$public['orders_excluded_by_traffic_filters'] = $data['excluded_orders'];
		$public['from'] = gmdate('Y-m-d H:i:s', $data['range'][0]);
		$public['to'] = gmdate('Y-m-d H:i:s', $data['range'][1]);
		if ($selection['compare'] && in_array($view, array('summary', 'trend'), true)) {
			$public['previous_period'] = gmdate('Y-m-d H:i:s', $data['previous_range'][0]) . ' – ' . gmdate('Y-m-d H:i:s', $data['previous_range'][1]);
		}
		$rows = array();
		$labels = array();
		$fields = array('net', 'orders', 'matched', 'wc_attributed', 'refund', 'discount', 'tax', 'shipping', 'product_net', 'quantity');
		if ('summary' === $view) {
			foreach ($selection['compare'] ? array('current', 'previous') : array('current') as $period) {
				$row = array('period' => $period) + array_intersect_key($data[$period], array_flip($fields));
				if (isset($row['orders'])) {
					$row['aov'] = $row['orders'] ? (float) $row['net'] / (int) $row['orders'] : null;
					if ('current' === $period) {
						$row['visits'] = $data['journey']['visits'];
						$row['buyers'] = $data['journey']['buyers'];
						$row['rate'] = Ecommerce::purchaseRate((int) $row['buyers'], (int) $row['visits']);
					}
				}
				$rows[] = $row;
			}
			foreach (['channel', 'product', 'returning', 'country'] as $dimension) {
				foreach (array_slice($data['groups'][$dimension] ?? [], 0, 4) as $index => $group) {
					$name = self::clean(Ecommerce::label($dimension, $group));
					$label = 'product' === $dimension ? self::row(count($labels)) : $name;
					if ($label !== $name) { $labels[$label] = $name; }
					$rows[] = ['dimension' => $dimension, 'label' => $label] + array_intersect_key($group, array_flip(['net', 'orders']));
				}
			}
		} elseif ('trend' === $view) {
			$periods = $selection['compare'] ? array('current', 'previous') : array('current');
			$limit = (int) floor(self::MAX_ROWS / count($periods));
			$count = count($data['series']['current']);
			$positions = $count > $limit ? array_map(static function ($index) use ($count, $limit) {
				return (int) round($index * ($count - 1) / ($limit - 1));
			}, range(0, $limit - 1)) : array_keys($data['series']['current']);
			foreach ($periods as $period) {
				foreach ($positions as $position) {
					$point = $data['series'][$period][$position] ?? null;
					if (null === $point) { continue; }
					$rows[] = array('period' => $period, 'from' => gmdate('Y-m-d H:i:s', $point['start']), 'to' => gmdate('Y-m-d H:i:s', $point['end']),
						'value' => $point[$metric] ?? null, 'partial' => $point['partial'], 'provisional' => $point['provisional']);
				}
			}
			$public['intervals_available'] = count($data['series']['current']);
			$public['sampling'] = __('Intervals are sampled evenly across the full period; comparisons use matching positions. Missing intervals are omitted, not treated as zero.', 'wp-slimstat');
		} elseif ('journey' === $view) {
			$rows[] = array_intersect_key($data['journey'], array_flip(array('visits', 'products', 'carts', 'checkouts', 'buyers', 'completed')));
		} else {
			if (!isset($data['groups'][$view])) { throw new \RuntimeException('Unavailable Ecommerce dimension.'); }
			$ranked = $data['groups'][$view];
			usort($ranked, static function ($a, $b) use ($selection, $metric) {
				return ((float) ($a[$metric] ?? 0) <=> (float) ($b[$metric] ?? 0)) * ($selection['ascending'] ? 1 : -1);
			});
			// Coupon facts carry only the discount; units exist only on product lines.
			$kept = 'product' === $view ? array('net', 'orders', 'quantity', 'refund', 'discount', 'matched')
				: ('coupon' === $view ? array('discount', 'orders', 'matched') : array('net', 'orders', 'refund', 'discount', 'matched'));
			foreach (array_slice($ranked, 0, self::MAX_ROWS) as $index => $row) {
				$name = self::clean(Ecommerce::label($view, $row));
				// Channel, device and customer names are fixed vocabulary. Product names, coupons,
				// campaigns, sources and URLs stay on the site; the panel maps the opaque label back.
				$label = in_array($view, array('channel', 'device', 'customer'), true) ? $name : self::row($index);
				if ($label !== $name) { $labels[$label] = $name; }
				$rows[] = array('label' => $label) + array_intersect_key($row, array_flip($kept));
			}
			$public['groups_available'] = count($ranked);
			$public['ascending'] = $selection['ascending'];
		}
		$public['rows_included'] = count($rows);
		$public['definitions'] = array_intersect_key(self::definitions($view, $data['currency']), array_merge(...$rows));
		$public['limitations'] = __('Net sales is after discounts and refunds, excluding tax and shipping, for paid and refunded orders by creation date. Product amounts use itemized refunds; fees and amount-only refunds are unallocated. Coupon discounts are not incremental revenue; orders can use multiple coupons. Checkout segments mean guest or account; new and returning customers use WooCommerce analytics history and can be unknown. Purchase rate is buying divided by eligible tracked visits; average order value is net sales divided by included orders. Attribution depends on retained visits or WooCommerce acquisition; landing and device may fall back to WooCommerce order metadata. Customer country comes from the order, not visitor geolocation. Categories overlap when products belong to more than one category. Converted currency totals use stored historical rates and exclude orders with missing rates or an unknown historical base currency. Traffic filters exclude unlinked orders. Missing data is unknown, not zero.', 'wp-slimstat');
		$public['limitations'] .= ' ' . __('At most 20 rows or intervals are included. Ranked reports start from at most 1,000 groups and may be limited further by access. These rows are not the entire dataset; do not sum them as a store total. Free-form labels and personal identifiers are withheld. Different currencies are combined only in the explicitly selected historical-rate view. Comparisons, partial intervals and provisional or retention-limited data must be qualified.', 'wp-slimstat');
		return array('prompt' => AiPrompt::build($public, $rows), 'context' => $public, 'labels' => $labels);
	}

	/**
	 * What each Ecommerce field means in this view, so the model never guesses.
	 *
	 * @param string $view Selected Ecommerce view.
	 * @param string $currency Report currency code.
	 */
	private static function definitions(string $view, string $currency): array {
		$product = 'product' === $view;
		$coupon = 'coupon' === $view;
		return array(
			'label' => __('Item name, in ranked order. A label such as "Row 3" stands for a name withheld from this prompt.', 'wp-slimstat'),
			'period' => __('current is the selected period; previous is the comparison period of equal length.', 'wp-slimstat'),
			/* translators: %s: currency code. */
			'net' => sprintf($product ? __('Net product sales in %s: line totals after discounts and itemized refunds, excluding tax and shipping.', 'wp-slimstat') : __('Net sales in %s: order totals after discounts and refunds, excluding tax and shipping.', 'wp-slimstat'), $currency),
			'orders' => $product ? __('Orders that include this product.', 'wp-slimstat') : ($coupon ? __('Orders that used this coupon.', 'wp-slimstat') : __('Included orders: paid and refunded, by creation date.', 'wp-slimstat')),
			'matched' => __('Orders linked to a retained SlimStat visit. This is not a count of customers or visits.', 'wp-slimstat'),
			'wc_attributed' => __('Orders without a retained SlimStat visit that carry WooCommerce order attribution.', 'wp-slimstat'),
			/* translators: %s: currency code. */
			'refund' => sprintf($product ? __('Itemized refunds of this product in %s.', 'wp-slimstat') : __('Refunded amount in %s.', 'wp-slimstat'), $currency),
			/* translators: %s: currency code. */
			'discount' => sprintf($coupon ? __('Discount given by this coupon in %s. It is not incremental revenue.', 'wp-slimstat') : __('Discounts in %s.', 'wp-slimstat'), $currency),
			/* translators: %s: currency code. */
			'tax' => sprintf(__('Tax in %s, net of refunds.', 'wp-slimstat'), $currency),
			/* translators: %s: currency code. */
			'shipping' => sprintf(__('Shipping in %s, net of refunds.', 'wp-slimstat'), $currency),
			/* translators: %s: currency code. */
			'product_net' => sprintf(__('Net product sales in %s across all line items; fees and amount-only refunds are not allocated.', 'wp-slimstat'), $currency),
			'quantity' => __('Net units sold after itemized refunds.', 'wp-slimstat'),
			/* translators: %s: currency code. */
			'aov' => sprintf(__('Average order value in %s: net divided by orders.', 'wp-slimstat'), $currency),
			'visits' => __('Eligible tracked visits in the selected period.', 'wp-slimstat'),
			'products' => __('Eligible visits that viewed a product.', 'wp-slimstat'),
			'carts' => __('Visits that added to cart after viewing a product.', 'wp-slimstat'),
			'checkouts' => __('Visits that reached checkout after adding to cart.', 'wp-slimstat'),
			'buyers' => __('Eligible tracked visits that placed an included order.', 'wp-slimstat'),
			'completed' => __('Visits that placed an order after reaching checkout.', 'wp-slimstat'),
			'rate' => __('Purchase rate in percent: buyers divided by visits, times 100.', 'wp-slimstat'),
			'value' => __('Value of the selected metric (report.metric) for the interval.', 'wp-slimstat'),
			'partial' => __('The interval is cut short by the start or end of the period.', 'wp-slimstat'),
			'provisional' => __('Recent data that may still change.', 'wp-slimstat'),
		);
	}

	/**
	 * Opaque, translated row reference shared by the prompt and the local label map.
	 *
	 * @param int $index Zero-based row position.
	 */
	private static function row(int $index): string {
		/* translators: %d: ordinal row number; the original label is withheld for privacy. */
		return sprintf(__('Row %d', 'wp-slimstat'), $index + 1);
	}

	/**
	 * Plain, bounded display text; the browser inserts it as text, never as HTML.
	 *
	 * @param string $value Report label.
	 */
	private static function clean(string $value): string {
		$value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', wp_strip_all_tags(html_entity_decode(wp_check_invalid_utf8($value, true), ENT_QUOTES, 'UTF-8'))));
		return '' === $value ? __('Unknown', 'wp-slimstat') : mb_substr($value, 0, 120);
	}

	/**
	 * Local names for opaque labels that survived minimization: shown in the admin panel, never sent to the provider.
	 *
	 * @param array  $rows Report rows before minimization.
	 * @param array  $kept Minimized rows.
	 * @param string $column Report column that names each row.
	 */
	public static function labels(array $rows, array $kept, string $column): array {
		$kept = array_flip(array_column($kept, 'label'));
		$labels = array();
		foreach (array_slice($rows, 0, self::MAX_ROWS) as $index => $row) {
			$key = self::row($index);
			if (!isset($kept[$key]) || !is_array($row)) { continue; }
			$value = (string) ($row[$column] ?? '');
			if ('' !== $value && in_array($column, array('country', 'language'), true)) {
				$value = \wp_slimstat_i18n::get_string(('country' === $column ? 'c-' : 'l-') . $value);
			} elseif ('' !== $value && 'platform' === $column) {
				$value = \wp_slimstat_i18n::get_string($value);
			} elseif ('resource' === $column && class_exists('wp_slimstat_reports')) {
				$value = \wp_slimstat_reports::get_resource_title($value);
			} else {
				$value = urldecode($value);
			}
			$labels[$key] = self::clean($value);
		}
		return $labels;
	}

	/**
	 * Strict calendar dates, using SlimStat's existing wall-clock timestamp convention.
	 *
	 * @param mixed $value Value to validate or encode.
	 */
	private static function date( $value ): ?int {
		if ( ! is_string( $value ) || ! preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value ) ) {
			return null; }
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new \DateTimeZone( 'UTC' ) );
		return $date && $date->format( 'Y-m-d' ) === $value ? $date->getTimestamp() : null;
	}

	/**
	 * Browser filters use existing dimensions/operators, with one bounded scalar value each.
	 *
	 * @param array $filters Submitted report filters.
	 * @param bool  $literal_acquisition Acquisition values came from already-decoded admin fields.
	 */
	private static function filters( array $filters, bool $literal_acquisition = true ) {
		if ( count( $filters ) > 12 ) {
			return self::invalid(); }
		$result = array();
		foreach ( $filters as $column => $expression ) {
			if ( ! is_string( $column ) || ( ! isset( \wp_slimstat_db::$columns_names[ $column ] ) && ! Ecommerce::isFilter( $column ) && Forms::FORM_FILTER !== $column )
				|| ( 0 === strpos( $column, 'addon_' ) && ! Ecommerce::isFilter( $column ) && Forms::FORM_FILTER !== $column ) || 0 === strpos( $column, 'no_filter' )
				|| ! is_string( $expression ) || strlen( $expression ) > 256
				|| ! preg_match( '/\A([a-z_]+)(?: (.*))?\z/s', ( $literal_acquisition && ( Ecommerce::isFilter($column) || 0 === strpos( $column, 'utm_' ) || 'traffic_source' === $column ) ? $expression : urldecode( $expression ) ), $parts )
				|| ! isset( \wp_slimstat_db::$operator_names[ $parts[1] ] )
				|| in_array( $parts[1], array( 'matches', 'does_not_match', 'sounds_like' ), true ) ) {
				return self::invalid();
			}
			$value = $parts[2] ?? '';
			if ( wp_check_invalid_utf8( $value ) !== $value || preg_match( '/[\x00-\x1F]/', $value ) || ( '' === $value && ! in_array( $parts[1], array( 'is_empty', 'is_not_empty' ), true ) ) ) {
				return self::invalid();
			}
			$result[ $column ] = array( $parts[1], $value );
		}
		ksort( $result );
		return $result;
	}

	/**
	 * No raw filter values or personal report labels enter saved metadata.
	 *
	 * @param array $value Value to validate or encode.
	 */
	public static function fingerprint( array $value ): string {
		return hash_hmac( 'sha256', (string) wp_json_encode( $value ), wp_salt( 'auth' ) );
	}

	/**
	 * Execute only the registered reader once, preserving all surrounding report state.
	 *
	 * @param array $context Previously authorized context, never supplied by the browser.
	 * @return array|\WP_Error Shared prompt and safe display metadata.
	 */
	public static function build( array $context ) {
		$memory_limit = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
		if ( $memory_limit > 0 && $memory_limit - memory_get_usage( true ) < 16 * MB_IN_BYTES ) {
			return self::error( 'resources', __( 'There is not enough available server memory to prepare this report. Copy its prompt instead.', 'wp-slimstat' ), 503 );
		}
		$old       = array( \wp_slimstat_db::$filters_normalized, \wp_slimstat_db::$sql_where, \wp_slimstat_db::$pageviews, \wp_slimstat::$settings['limit_results'] );
		$databases = array( $GLOBALS['wpdb'] );
		if ( \wp_slimstat::$wpdb !== $GLOBALS['wpdb'] ) {
			$databases[] = \wp_slimstat::$wpdb; }
		$database_state = array();
		foreach ( $databases as $database ) {
			$database_state[]     = array( $database->suppress_errors( true ), $database->last_error );
			$database->last_error = '';
		}
		$check_database = static function ( $sql ) use ( $databases ) {
			foreach ( $databases as $database ) {
				if ( '' !== $database->last_error ) {
					throw new \RuntimeException( 'Report query failed.' ); }
			}
			return $sql;
		};
		// Some legacy readers coerce failed aggregates to zero. Do not send partial data as fact.
		add_filter( 'query', $check_database, PHP_INT_MAX );
		try {
			$filters = array();
			foreach ( $context['normalized'] as $column => $filter ) {
				$filters[] = $column . ' ' . $filter[0] . ' ' . rawurlencode( $filter[1] );
			}
			$fs                                      = implode( '&&&', $filters );
			\wp_slimstat::$settings['limit_results'] = self::MAX_ROWS;
			\wp_slimstat_db::init( $fs, false, false );
			\wp_slimstat_db::$filters_normalized['utime']                 = array(
				'start' => $context['from'],
				'end'   => $context['to'] + DAY_IN_SECONDS - 1,
			);
			\wp_slimstat_db::$filters_normalized['misc']['limit_results'] = self::MAX_ROWS;
			\wp_slimstat_db::$filters_normalized['misc']['start_from']    = 0;
			\wp_slimstat_db::$pageviews                                   = 0;
			$report = self::catalog()[ $context['id'] ];
			if ( ! AiPromptButton::eligible( $context['id'], $report, \wp_slimstat_db::$filters_normalized['columns'] ) ) {
				return self::invalid(); }
			$args    = $report['callback_args'] ?? array();
			if ('slim_p10_01' === $context['id']) {
				$data = self::ecommerce($context);
				$check_database('');
				return $data;
			}
			$rows    = array();
			$summary = false;
			if ( 'slimheatmap' === $context['id'] ) {
				if ( $context['page'] ) {
					$rows = apply_filters( 'slimstat_native_ai_heatmap', null, $context, $fs );
					if ( ! is_array( $rows ) ) {
						return self::invalid(); }
					$summary = true;
				} else {
					$data = Heatmap::cachedPages( $context['from'], $context['to'] + DAY_IN_SECONDS - 1, $context['device'] );
					$rows = array_values(
						array_filter(
							$data['rows'],
							static function ( $row ) use ( $context ) {
								return '' === $context['search'] || false !== stripos( $row['page'], $context['search'] );
							}
						)
					);
				}
			} elseif ( isset( $args['chart_data'] ) ) {
				$args['granularity'] = $context['gran'];
				$chart               = ( new Chart() )->reportData( $args );
				$rows                = self::chartRows( $chart );
				$summary             = true;
			} else {
				$reader  = is_array( $args['raw'] ) ? $args['raw'][1] : '';
				$summary = in_array( $reader, self::SUMMARY_READERS, true );
				if ( in_array( $reader, self::SUMMARY_READERS, true ) && 'get_your_blog' !== $reader ) {
					\wp_slimstat_db::$pageviews = \wp_slimstat_db::count_records();
					if ( ! \wp_slimstat_db::$pageviews ) {
						return self::emptyReport(); }
				}
				$rows = ReportData::rawData( $args );
			}
			$check_database( '' );
			if ( $summary && ! isset( $args['chart_data'] ) && 'slimheatmap' !== $context['id'] ) {
				foreach ( $rows as &$row ) {
					if ( isset( $row['metric'], $row['value'] ) ) {
						$row['value'] = ReportData::summaryValue( $row );
					}
				}
				unset( $row );
			}
			$kept = self::minimize( $rows, $summary );
			if ( ! $kept ) {
				return self::emptyReport(); }
			$column = trim( explode( ',', (string) ( ( $args['as_column'] ?? '' ) ?: ( ( $args['outer_select_column'] ?? '' ) ?: ( $args['columns'] ?? '' ) ) ) )[0] );
			$public = $context['public'];
			if ( isset( $args['chart_data'] ) ) {
				$length                    = $context['to'] - $context['from'] + DAY_IN_SECONDS;
				$public['previous_period'] = gmdate( 'Y-m-d', $context['from'] - $length ) . ' – ' . gmdate( 'Y-m-d', $context['from'] - 1 );
			}
			$public['limitations'] = __( 'At most 20 representative rows; this is not the complete dataset. Free-form labels, page addresses and personal identifiers are withheld. Small samples are directional. Some summary metrics explicitly cover today or another period. Saved analyses are snapshots and are not refreshed automatically.', 'wp-slimstat' );
			if ( 'slim_p4_22' === $context['id'] ) {
				$public['limitations'] .= ' ' . __( 'Website inventory is site-wide and independent of the selected date range.', 'wp-slimstat' ); }
			return array(
				'prompt'  => AiPrompt::build( $public, $kept ),
				'context' => $context['public'],
				'labels'  => $summary ? array() : self::labels( $rows, $kept, 'slimheatmap' === $context['id'] ? 'page' : $column ),
			);
		} catch ( \Throwable $exception ) {
			return self::error( 'data', __( 'This report could not be prepared safely within the analysis limits. Try a shorter range or copy the prompt.', 'wp-slimstat' ), 400 );
		} finally {
			remove_filter( 'query', $check_database, PHP_INT_MAX );
			foreach ( $databases as $index => $database ) {
				$database->suppress_errors( $database_state[ $index ][0] );
				$database->last_error = $database_state[ $index ][1];
			}
			list( \wp_slimstat_db::$filters_normalized, \wp_slimstat_db::$sql_where, \wp_slimstat_db::$pageviews, \wp_slimstat::$settings['limit_results'] ) = $old;
		}
	}

	/**
	 * An allowlist, not PII pattern matching: visitor-controlled strings never leave.
	 * Summary strings are permitted only for the audited constant-metric readers above.
	 *
	 * @param array $rows Bounded report rows.
	 * @param bool  $summary Whether the reader supplies audited constant metrics.
	 */
	public static function minimize( array $rows, bool $summary = false ): array {
		$result = array();
		$groups = array();
		foreach ( array_slice( $rows, 0, self::MAX_ROWS ) as $index => $row ) {
			if ( ! is_array( $row ) ) {
				continue; }
			$clean = array();
			if ( $summary ) {
				foreach ( array( 'metric', 'value', 'tooltip' ) as $field ) {
					if ( isset( $row[ $field ] ) && is_scalar( $row[ $field ] ) ) {
						$clean[ $field ] = mb_substr( wp_strip_all_tags( (string) $row[ $field ] ), 0, 600 );
					}
				}
			} else {
				$clean['label'] = self::row( $index );
				if ( isset( $row['funnel_name'] ) ) {
					$key             = (string) $row['funnel_name'];
					$groups[ $key ]  = $groups[ $key ] ?? count( $groups ) + 1;
					$clean['funnel'] = $groups[ $key ];
				}
			}
			foreach ( self::NUMBERS as $key ) {
				if ( isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) && preg_match( '/\A-?[0-9]+(?:\.[0-9]+)?%?\z/', (string) $row[ $key ] ) ) {
					$clean[ $key ] = $row[ $key ];
				}
			}
			if ( $summary ? isset( $clean['value'] ) : count( $clean ) > ( isset( $clean['funnel'] ) ? 2 : 1 ) ) {
				$result[] = $clean;
			}
		}
		return $result;
	}

	/**
	 * Existing chart totals plus bounded points; never sum unique counts across buckets.
	 *
	 * @param array $chart Existing chart pipeline output.
	 */
	private static function chartRows( array $chart ): array {
		$data   = $chart['data'];
		$rows   = array();
		$totals = Chart::summarizeTotals( $data['totals'] ?? array() );
		if ( ! array_sum( $totals['current'] ) ) {
			return array(); }
		foreach ( array( 'v1', 'v2' ) as $index => $key ) {
			$label = $chart['labels'][ $index ] ?? $key;
			foreach ( $totals as $period => $values ) {
				$rows[] = array(
					'metric' => $label . ' · ' . ( 'current' === $period ? __( 'Current period total', 'wp-slimstat' ) : __( 'Previous period total', 'wp-slimstat' ) ),
					'value'  => $values[ $key ],
				);
			}
			$points    = $data['datasets'][ $key ] ?? array();
			$positions = array_unique(
				array_map(
					static function ( $index ) use ( $points ) {
						return (int) round( $index * ( count( $points ) - 1 ) / 7 );
					},
					range( 0, 7 )
				)
			);
			foreach ( $positions as $position ) {
				$value = $points[ $position ] ?? null;
				if ( null !== $value && is_numeric( $value ) ) {
					$rows[] = array(
						'metric' => $label . ' · ' . trim( $data['labels'][ $position ] ?? '', "'" ),
						'value'  => $value,
					);
				}
			}
		}
		return $rows;
	}

	/**
	 * Explain that no usable data can be sent.
	 */
	private static function emptyReport(): \WP_Error {
		return self::error( 'empty', __( 'There is no usable aggregate data to analyze for this selection.', 'wp-slimstat' ) );
	}

	/**
	 * Reject an unsupported or malformed report context.
	 */
	private static function invalid(): \WP_Error {
		return self::error( 'context', __( 'This report selection is invalid or unavailable. Reload the report and try again.', 'wp-slimstat' ) );
	}

	/**
	 * Return a safe report preparation error.
	 *
	 * @param string $code Safe internal error category.
	 * @param string $message Translated safe error message.
	 * @param int    $status HTTP error status.
	 */
	private static function error( string $code, string $message, int $status = 400 ): \WP_Error {
		return new \WP_Error( 'slimstat_ai_' . $code, $message, array( 'status' => $status ) );
	}
}
