<?php
/** @license GPL-2.0-or-later */
namespace SlimStat\Services\Admin;

use SlimStat\Ecommerce\Integration;
use SlimStat\Ecommerce\Report;
use SlimStat\Tracker\Acquisition;
use SlimStat\Utils\Query;

/** Reads verified checkout associations. Never identifies a customer by IP or email. */
final class OrderJourney {
	public static function boot(): void {
		add_action( 'add_meta_boxes', [ self::class, 'register' ], 10, 2 );
		add_action( 'wp_ajax_slimstat_order_insights', [ self::class, 'ajax' ] );
	}

	/** Stable keyset pagination: no offsets, unbounded responses or SQL fragments. */
	public static function cursor( $value ): ?array {
		if ( ! is_string( $value ) || ! preg_match( '/\A([1-9][0-9]{0,9}):([1-9][0-9]{0,18})\z/', $value, $parts )
			|| ! filter_var( $parts[1], FILTER_VALIDATE_INT ) || ! filter_var( $parts[2], FILTER_VALIDATE_INT ) ) {
			return null;
		}
		return [ (int) $parts[1], (int) $parts[2] ];
	}

	private static function allowed( $order ): bool {
		return Integration::available() && $order instanceof \WC_Order && 'shop_order' === $order->get_type()
			&& 'admin' !== $order->get_created_via() && ! in_array( $order->get_status(), [ 'auto-draft', 'trash' ], true )
			&& ! is_network_admin() && Report::canView() && current_user_can( 'edit_shop_order', $order->get_id() )
			&& 'on' === ( \wp_slimstat::$settings['order_insights'] ?? 'on' );
	}

	public static function register( string $screen, $object ): void {
		if ( ! Integration::available() || ( $object instanceof \WP_Post && 'shop_order' !== $object->post_type ) ) {
			return;
		}
		$order = $object instanceof \WP_Post ? wc_get_order( $object->ID ) : $object;
		if ( self::allowed( $order ) ) {
			add_meta_box( 'slimstat_order_insights', __( 'Recorded journey to this order', 'wp-slimstat' ), [ self::class, 'render' ], $screen, 'normal', 'default' );
			InsightPanel::assets();
		}
	}

	public static function render( $object ): void {
		$order = $object instanceof \WP_Post ? wc_get_order( $object->ID ) : $object;
		if ( self::allowed( $order ) ) {
			InsightPanel::placeholder( 'slimstat_order_insights', $order->get_id() );
		}
	}

	public static function ajax(): void {
		check_ajax_referer( 'slimstat_order_insights', 'security' );
		$id = isset( $_POST['id'] ) && is_scalar( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$order = $id && function_exists( 'wc_get_order' ) ? wc_get_order( $id ) : false;
		if ( ! self::allowed( $order ) ) {
			wp_send_json_error( null, 403 );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cursor() accepts only two bounded positive integers; malformed shapes are rejected below.
		$raw = isset( $_POST['cursor'] ) ? wp_unslash( $_POST['cursor'] ) : '';
		$cursor = self::cursor( $raw );
		if ( '' !== $raw && null === $cursor ) {
			wp_send_json_error( null, 400 );
		}
		$suppressed = Integration::db()->suppress_errors( true );
		ob_start();
		try {
			self::content( $order, $cursor );
			$html = ob_get_clean();
		} catch ( \Throwable $error ) {
			ob_end_clean();
			wp_send_json_error( null, 503 );
		} finally {
			Integration::db()->suppress_errors( $suppressed );
		}
		wp_send_json_success( [ 'html' => $html ] );
	}

	/** No journey cache: a subsequent erasure must immediately remove access. */
	private static function rows( Query $query ): array {
		$rows = $query->allowCaching( false )->getAll();
		if ( ! is_array( $rows ) || ! empty( Integration::db()->last_error ) ) {
			throw new \RuntimeException( 'Order history unavailable.' );
		}
		return $rows;
	}

	/** Never turn an absent source into a claimed direct visit. */
	private static function source( array $row ): string {
		return empty( $row['source'] ) ? __( 'Unassigned', 'wp-slimstat' ) : (string) $row['source'];
	}

	private static function noHistory(): void {
		echo '<p>' . esc_html__( 'No visit history for this order.', 'wp-slimstat' ) . '</p><p class="slimstat-insight__note">' . esc_html__( 'A verified checkout link is required. Consent choices, blockers, older orders, or deleted records can leave gaps. No history is inferred from an email address or IP.', 'wp-slimstat' ) . '</p>';
	}

	private static function content( $order, ?array $cursor ): void {
		if ( ! Integration::ready() ) {
			echo '<p>' . esc_html__( 'No verified visit history is available. Ecommerce reporting has not been set up on this site.', 'wp-slimstat' ) . '</p><p><a href="' . esc_url( admin_url( 'admin.php?page=slimview7' ) ) . '">' . esc_html__( 'Open Ecommerce reporting', 'wp-slimstat' ) . '</a></p>';
			return;
		}
		$table = $GLOBALS['wpdb']->prefix . 'slim_stats';
		$anchor = self::rows( Query::select( 's.id, s.visit_id, s.fingerprint, s.dt, e.dt AS order_dt' )->from( Integration::table() . ' e' )
			->join( $table . ' s', 's.id = e.stat_id' )->where( 'e.order_id', '=', $order->get_id() )
			->where( 'e.item_id', '=', 0 )->where( 'e.erased', '=', 0 )->where( 's.visit_id', '>', 0 )
			->whereRaw( \wp_slimstat::report_scope()['where'] )->limit( 1 ) );
		if ( ! $anchor ) {
			self::noHistory();
			return;
		}
		$anchor = $anchor[0];
		$end = (int) $anchor['order_dt'];
		if ( ! $end ) {
			echo '<p>' . esc_html__( 'Order analytics are still updating. Reopen this panel after Ecommerce synchronization finishes.', 'wp-slimstat' ) . '</p>';
			return;
		}
		$start = max( $end - 28 * DAY_IN_SECONDS, Integration::retentionStart() );
		// Probe only on this requested order. Missing optional indexes never trigger DDL or a broad scan.
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core-derived table name; fresh index state selects a bounded read path, not cached customer data.
		$indexes = Integration::db()->get_results( "SHOW INDEX FROM {$table}", ARRAY_A );
		if ( ! is_array( $indexes ) || Integration::db()->last_error ) {
			throw new \RuntimeException( 'Index state unavailable.' );
		}
		$leading = [];
		foreach ( $indexes as $index ) {
			if ( 1 === (int) $index['Seq_in_index'] ) {
				$leading[] = $index['Column_name'];
			}
		}
		$identity = ! empty( $anchor['fingerprint'] ) && in_array( 'fingerprint', $leading, true ) ? 'fingerprint' : ( in_array( 'visit_id', $leading, true ) ? 'visit_id' : 'id' );
		$association = Query::select( '1' )->from( Integration::table() )
			->where( 'order_id', '=', $order->get_id() )->where( 'item_id', '=', 0 )
			->where( 'erased', '=', 0 )->where( 'stat_id', '=', $anchor['id'] )->where( 'dt', '=', $end );
		$association_sql = 'EXISTS (' . $association->getSqlQuery() . ')';
		// Legacy pageviews have only local wall time: omit repeated fall-back intervals.
		$ambiguous = [];
		$previous_offset = null;
		foreach ( wp_timezone()->getTransitions( $start - DAY_IN_SECONDS, $end + DAY_IN_SECONDS ) ?: [] as $transition ) {
			$offset = (int) $transition['offset'];
			if ( null !== $previous_offset && $offset < $previous_offset ) {
				$ambiguous[] = Integration::db()->prepare( '(dt < %d OR dt >= %d)', $transition['ts'] + $offset, $transition['ts'] + $previous_offset );
			}
			$previous_offset = $offset;
		}
		$history = static function ( string $select ) use ( $table, $anchor, $identity, $start, $end, $association_sql, $ambiguous ): Query {
			$query = Query::select( $select )->from( $table )->where( $identity, '=', $anchor[ $identity ] )
				->where( 'visit_id', '>', 0 )->where( 'dt', '>=', $start )->where( 'dt', '<=', $end )
				->whereRaw( \wp_slimstat::report_scope()['humans'] )->whereRaw( $association_sql );
			foreach ( $ambiguous as $interval ) { $query->whereRaw( $interval ); }
			return $query;
		};
		$summary = self::rows( $history( 'COUNT(DISTINCT visit_id) AS visits, MIN(dt) AS first_dt, MAX(dt) AS last_dt' ) )[0];
		if ( ! self::rows( $association ) ) { self::noHistory(); return; }
		if ( ! $summary['visits'] ) {
			echo '<p>' . esc_html__( 'No retained pageviews in the 28 days before this order.', 'wp-slimstat' ) . '</p>';
			return;
		}
		$source = '1' === get_option( Acquisition::readinessKey(), '0' ) ? 'traffic_source AS source' : "'' AS source";
		$first = self::rows( $history( $source )->orderBy( 'dt ASC, id ASC' )->limit( 1 ) );
		$last = self::rows( $history( $source )->orderBy( 'dt DESC, id DESC' )->limit( 1 ) );
		if ( ! $first || ! $last ) {
			echo '<p>' . esc_html__( 'No retained pageviews in the 28 days before this order.', 'wp-slimstat' ) . '</p>';
			return;
		}
		$first = $first[0];
		$last = $last[0];
		$pro = \wp_slimstat::pro_is_installed();
		$query = $history( 'id, visit_id, dt, resource, ' . $source );
		if ( ! $pro ) {
			$visits = self::rows( $history( 'visit_id, MIN(dt) AS first_dt' )->groupBy( 'visit_id' )->orderBy( 'first_dt ASC, visit_id ASC' )->limit( 2 ) );
			if ( ! $visits ) {
				echo '<p>' . esc_html__( 'No retained pageviews in the 28 days before this order.', 'wp-slimstat' ) . '</p>';
				return;
			}
			$query->where( 'visit_id', 'IN', array_column( $visits, 'visit_id' ) );
			$cursor = null;
		} elseif ( $cursor ) {
			$query->whereRaw( Integration::db()->prepare( '(dt < %d OR (dt = %d AND id < %d))', $cursor[0], $cursor[0], $cursor[1] ) );
		}
		$pages = self::rows( $query->orderBy( $pro ? 'dt DESC, id DESC' : 'dt ASC, id ASC' )->limit( 201 ) );
		if ( ! self::rows( $association ) ) { self::noHistory(); return; }
		if ( ! $pages ) {
			if ( $pro && $cursor ) {
				echo '<p>' . esc_html__( 'No earlier recorded activity is available.', 'wp-slimstat' ) . '</p><p><button type="button" class="button-link" data-cursor="">' . esc_html__( 'Most recent activity', 'wp-slimstat' ) . '</button></p>';
			} else {
				echo '<p>' . esc_html__( 'No retained pageviews in the 28 days before this order.', 'wp-slimstat' ) . '</p>';
			}
			return;
		}
		$more = count( $pages ) > 200;
		if ( $more ) { array_pop( $pages ); }
		$next = $pages ? end( $pages ) : null;
		if ( $pro ) { $pages = array_reverse( $pages ); }
		/* translators: %s: recorded visit count. */
		echo '<p><strong>' . esc_html( sprintf( _n( '%s recorded visit.', '%s recorded visits.', (int) $summary['visits'], 'wp-slimstat' ), number_format_i18n( $summary['visits'] ) ) ) . '</strong> ';
		$days = 1 + (int) floor( (int) $summary['last_dt'] / DAY_IN_SECONDS ) - (int) floor( (int) $summary['first_dt'] / DAY_IN_SECONDS );
		/* translators: %s: number of calendar days spanned by the retained activity. */
		echo esc_html( sprintf( _n( 'Across %s calendar day.', 'Across %s calendar days.', $days, 'wp-slimstat' ), number_format_i18n( $days ) ) ) . '</p>';
		/* translators: 1: first recorded source, 2: last recorded source. */
		echo '<p>' . esc_html( sprintf( __( 'First recorded source: %1$s. Last recorded source: %2$s.', 'wp-slimstat' ), self::source( $first ), self::source( $last ) ) ) . '</p>';
		echo '<p class="slimstat-insight__note">' . esc_html__( 'Available activity in the 28 days before this order. Sources come from SlimStat pageviews. Archived or deleted records are not included. Browser history can be incomplete and does not establish a person’s identity.', 'wp-slimstat' ) . '</p>';
		if ( 'id' === $identity ) {
			echo '<p class="slimstat-insight__note">' . esc_html__( 'Only the linked checkout pageview is available. Review reporting setup to make more retained history available.', 'wp-slimstat' ) . '</p>';
			if ( current_user_can( 'manage_options' ) ) {
				echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=slimstat_migration' ) ) . '">' . esc_html__( 'Review reporting setup', 'wp-slimstat' ) . '</a></p>';
			}
		} elseif ( 'visit_id' === $identity ) {
			echo '<p class="slimstat-insight__note">' . esc_html__( 'Only the verified checkout visit is available; earlier visits cannot be linked with the available records and indexes.', 'wp-slimstat' ) . '</p>';
		}

		$visits = [];
		foreach ( $pages as $page ) {
			$visits[ $page['visit_id'] ][] = $page;
		}
		if ( ! $pro ) {
			echo '<p class="slimstat-insight__note">' . esc_html__( 'Up to the first two recorded visits are shown, limited to 200 pageviews.', 'wp-slimstat' ) . '</p>';
		}
		echo '<ol class="slimstat-insight__journey">';
		foreach ( $visits as $visit ) {
			echo '<li><strong>' . esc_html( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $visit[0]['dt'] ) . ' · ' . self::source( $visit[0] ) ) . '</strong><ul>';
			foreach ( $visit as $page ) { echo '<li>' . esc_html( $page['resource'] ) . '</li>'; }
			echo '</ul></li>';
		}
		echo '</ol>';
		if ( $pro ) {
			if ( $more && $next ) {
				echo '<p class="slimstat-insight__note">' . esc_html__( 'Showing up to 200 pageviews at a time. The most recent activity loads first; each page reads in date order.', 'wp-slimstat' ) . '</p><p><button type="button" class="button" data-cursor="' . esc_attr( $next['dt'] . ':' . $next['id'] ) . '">' . esc_html__( 'Earlier activity', 'wp-slimstat' ) . '</button></p>';
			}
			if ( $cursor ) {
				echo '<p><button type="button" class="button-link" data-cursor="">' . esc_html__( 'Most recent activity', 'wp-slimstat' ) . '</button></p>';
			}
			/* translators: %s: approximate time from the first retained pageview to the order. */
			echo '<p>' . esc_html( sprintf( __( 'Recorded time to order: %s', 'wp-slimstat' ), human_time_diff( (int) $summary['first_dt'], $end ) ) ) . '</p><p><a href="' . esc_url( admin_url( 'admin.php?page=slimview7' ) ) . '">' . esc_html__( 'Explore content and sales in Ecommerce', 'wp-slimstat' ) . '</a></p>';
		} else {
			InsightPanel::preview( 'order-journey', (int) $summary['visits'] > 2 ? __( 'Explore the full recorded journey and content that leads to sales with Pro', 'wp-slimstat' ) : __( 'Measure time to order and explore content that leads to sales with Pro', 'wp-slimstat' ) );
		}
	}
}
