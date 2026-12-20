<?php
/** @license GPL-2.0-or-later */
namespace SlimStat\Services\Admin;

use SlimStat\Reports\Types\Analytics\LiveAnalyticsReport;
use SlimStat\Utils\Query;

/** A site-scoped summary that reuses the existing minute-cached report counters. */
final class DashboardWidget {
	/** Register admin hooks without reading analytics. */
	public static function boot(): void {
		add_action( 'wp_dashboard_setup', [ self::class, 'register' ] );
		add_action( 'wp_ajax_slimstat_dashboard_insights', [ self::class, 'ajax' ] );
	}

	/** Preserve the site's existing Dashboard opt-out as well as the new placement switch. */
	public static function allowed(): bool {
		return ! is_network_admin() && \wp_slimstat_admin::can_view_stats()
			&& 'on' === ( \wp_slimstat::$settings['add_dashboard_widgets'] ?? 'on' )
			&& 'on' === ( \wp_slimstat::$settings['dashboard_summary'] ?? 'on' );
	}

	/** WordPress owns sorting, collapse state and Screen Options visibility. */
	public static function register(): void {
		if ( ! self::allowed() ) {
			return;
		}
		wp_add_dashboard_widget( 'slimstat_dashboard_insights', __( 'SlimStat: today at a glance', 'wp-slimstat' ), [ self::class, 'render' ], null, null, 'normal', 'high' );
		// Start the default first column here; WordPress applies saved user ordering afterward.
		global $wp_meta_boxes;
		$widgets = &$wp_meta_boxes['dashboard']['normal']['high'];
		$widgets = [ 'slimstat_dashboard_insights' => $widgets['slimstat_dashboard_insights'] ] + $widgets;
		InsightPanel::assets();
	}

	/** Render no analytics on the blocking dashboard request. */
	public static function render(): void {
		InsightPanel::placeholder( 'slimstat_dashboard_insights', 0, true );
	}

	/** Difference from a measured nonzero baseline; no infinity or invented 0%. */
	public static function change( int $current, int $previous ): ?float {
		return $previous > 0 ? round( 100 * ( $current - $previous ) / $previous, 1 ) : null;
	}

	/** Build a clean drilldown without parsing a resource as the filter-string grammar. */
	public static function reportUrl( string $resource = '' ): string {
		$args = [ 'page' => 'slimview2', 'fs' => [ 'interval' => 'equals -1' ] ];
		if ( '' !== $resource ) {
			$args['fs']['resource'] = rawurlencode( 'equals ' . $resource );
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/** Fetch only after a visible widget asks; entitlement and capabilities are rechecked. */
	public static function ajax(): void {
		check_ajax_referer( 'slimstat_dashboard_insights', 'security' );
		if ( ! self::allowed() ) {
			wp_send_json_error( null, 403 );
		}
		ob_start();
		$suppressed = \wp_slimstat::$wpdb->suppress_errors( true );
		try {
			self::content();
			$html = ob_get_clean();
		} catch ( \Throwable $error ) {
			ob_end_clean();
			wp_send_json_error( null, 503 );
		} finally {
			\wp_slimstat::$wpdb->suppress_errors( $suppressed );
		}
		wp_send_json_success( [ 'html' => $html ] );
	}

	/** Reuse cached totals; at most three page titles and one bounded top-page result. */
	private static function content(): void {
		// Cached reads may execute no SQL; discard errors from earlier plugin callbacks.
		\wp_slimstat::$wpdb->flush();
		if ( 'on' !== ( \wp_slimstat::$settings['is_tracking'] ?? 'on' ) ) {
			InsightPanel::trackingMessage( true );
			return;
		}
		$stats = \wp_slimstat_admin::adminbar_today_stats( true, false );
		if ( ! empty( \wp_slimstat::$wpdb->last_error ) ) {
			throw new \RuntimeException( 'Stats unavailable.' );
		}
		if ( 0 === $stats['views'] ) {
			InsightPanel::trackingMessage( false );
		}
		$today = strtotime( 'today', \wp_slimstat::now() );
		$pages = [];
		if ( $stats['views'] > 0 ) {
			$pages = Query::select( 'resource, MAX(content_id) AS content_id, COUNT(*) AS views' )
				->from( $GLOBALS['wpdb']->prefix . 'slim_stats' )
				->where( 'dt', '>=', $today )->where( 'dt', '<', $today + DAY_IN_SECONDS )
				->whereRaw( \wp_slimstat::report_scope()['where'] )
				->whereRaw( "resource IS NOT NULL AND resource <> ''" )
				->groupBy( 'resource' )->orderBy( 'views DESC, resource ASC' )->limit( 3 )->allowCaching( true, 60 )->getAll();
			if ( ! is_array( $pages ) || ! empty( \wp_slimstat::$wpdb->last_error ) ) {
				throw new \RuntimeException( 'Pages unavailable.' );
			}
		}
		?>
		<p class="slimstat-insight__period"><?php esc_html_e( 'Today, in your site’s timezone', 'wp-slimstat' ); ?></p>
		<dl class="slimstat-insight__metrics">
			<?php foreach ( [ 'sessions' => __( 'Visits', 'wp-slimstat' ), 'views' => __( 'Pageviews', 'wp-slimstat' ) ] as $key => $label ) : ?>
				<div><dt><?php echo esc_html( $label ); ?></dt><dd><strong><?php echo esc_html( number_format_i18n( $stats[ $key ] ) ); ?></strong>
				<?php $change = self::change( $stats[ $key ], $stats[ $key . '_yesterday' ] ); ?>
				<?php if ( null !== $change ) : ?>
					<small><?php /* translators: %s: signed percentage change. */ echo esc_html( sprintf( __( '%s%% vs. yesterday', 'wp-slimstat' ), ( $change > 0 ? '+' : '' ) . number_format_i18n( $change, 1 ) ) ); ?></small>
				<?php endif; ?></dd></div>
			<?php endforeach; ?>
		</dl>
		<p class="slimstat-insight__note"><?php echo esc_html( $stats['views_yesterday'] > 0
			? __( 'Visits count sessions, including return visits. Today is compared with all of yesterday.', 'wp-slimstat' )
			: __( 'Visits count sessions, including return visits. No pageviews were recorded yesterday.', 'wp-slimstat' ) ); ?></p>
		<p><strong><?php echo esc_html( number_format_i18n( \wp_slimstat_admin::online_count( true ) ) ); ?></strong> <?php esc_html_e( 'online now', 'wp-slimstat' ); ?> <span class="slimstat-insight__note"><?php esc_html_e( '(active in the last 30 minutes)', 'wp-slimstat' ); ?></span></p>
		<?php if ( $pages ) : ?>
			<h3><?php esc_html_e( 'Top pages today', 'wp-slimstat' ); ?></h3><ol class="slimstat-insight__pages">
			<?php foreach ( $pages as $page ) : ?>
				<?php $title = 'on' === ( \wp_slimstat::$settings['convert_resource_urls_to_titles'] ?? 'on' ) && $page['content_id'] ? get_the_title( (int) $page['content_id'] ) : ''; ?>
				<li><a href="<?php echo esc_url( self::reportUrl( $page['resource'] ) ); ?>"><?php echo esc_html( '' !== $title ? $title : $page['resource'] ); ?></a><span><?php echo esc_html( number_format_i18n( $page['views'] ) ); ?><span class="screen-reader-text"> <?php echo esc_html( _n( 'pageview', 'pageviews', (int) $page['views'], 'wp-slimstat' ) ); ?></span></span></li>
			<?php endforeach; ?></ol>
		<?php endif; ?>
		<?php
		if ( \wp_slimstat::pro_is_installed() ) {
			$chart = ( new LiveAnalyticsReport() )->get_users_chart_data( true );
			if ( array_sum( $chart['data'] ) > 0 ) {
				InsightPanel::chart( $chart['data'], $chart['labels'], __( 'Visitors online, last 30 minutes', 'wp-slimstat' ) );
			} else {
				echo '<p>' . esc_html__( 'No activity recorded in the last 30 minutes.', 'wp-slimstat' ) . '</p>';
			}
		} elseif ( $stats['views'] > 0 ) {
			InsightPanel::preview( 'dashboard-home', __( 'See activity over the last 30 minutes as a live chart, right here on your Dashboard.', 'wp-slimstat' ) );
		}
		?>
		<p class="slimstat-insight__footer"><a href="<?php echo esc_url( self::reportUrl() ); ?>"><?php esc_html_e( 'Open Overview', 'wp-slimstat' ); ?></a><span><?php esc_html_e( 'Updates every minute', 'wp-slimstat' ); ?></span></p>
		<?php
	}
}
