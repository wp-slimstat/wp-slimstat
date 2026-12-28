<?php
/** @license GPL-2.0-or-later */
namespace SlimStat\Services\Admin;

use SlimStat\Tracker\Acquisition;
use SlimStat\Tracker\Processor;
use SlimStat\Tracker\Utils;
use SlimStat\Utils\Query;

/** Read-only analytics for the URL currently published by the editor. */
final class PostStats {
	public static function boot(): void {
		add_action( 'add_meta_boxes', [ self::class, 'register' ], 10, 2 );
		add_action( 'enqueue_block_editor_assets', [ self::class, 'editor' ] );
		add_action( 'wp_ajax_slimstat_post_insights', [ self::class, 'ajax' ] );
	}

	/** Match the tracker’s normalization and final storage escaping. */
	public static function resource( string $url ): string {
		return esc_url_raw( Utils::normalizeResourceParameters( Processor::sanitizeResource( self::relativeUrl( $url ) ) ) );
	}

	private static function relativeUrl( string $url ): string {
		$parts = wp_parse_url( $url );
		return ( $parts['path'] ?? '/' ) . ( empty( $parts['query'] ) ? '' : '?' . $parts['query'] );
	}

	private static function allowed( $post ): bool {
		return $post instanceof \WP_Post && in_array( $post->post_type, [ 'post', 'page' ], true )
			&& ! is_network_admin() && \wp_slimstat_admin::can_view_stats() && current_user_can( 'edit_post', $post->ID )
			&& 'on' === ( \wp_slimstat::$settings['editor_insights'] ?? 'on' )
			&& ! Utils::isBlacklisted( $post->post_type, \wp_slimstat::$settings['ignore_content_types'] ?? '' )
			&& ! Utils::isBlacklisted( Processor::sanitizeResource( self::relativeUrl( (string) get_permalink( $post ) ) ), \wp_slimstat::$settings['ignore_resources'] ?? '' );
	}

	/** Classic Editor uses native metabox preferences; Blocks uses its sidebar slot. */
	public static function register( string $type, $post ): void {
		if ( self::allowed( $post ) && ! use_block_editor_for_post( $post ) ) {
			add_meta_box( 'slimstat_post_insights', __( 'This post’s stats', 'wp-slimstat' ), [ self::class, 'render' ], $type, 'side' );
			InsightPanel::assets();
		}
	}

	public static function render( \WP_Post $post ): void {
		InsightPanel::placeholder( 'slimstat_post_insights', $post->ID );
	}

	public static function editor(): void {
		$post = get_post();
		if ( ! self::allowed( $post ) ) {
			return;
		}
		InsightPanel::assets();
		wp_enqueue_script( 'slimstat-editor-insights', plugins_url( 'admin/assets/js/editor-insights.js', SLIMSTAT_FILE ), [ 'wp-plugins', 'wp-element', 'wp-data', 'wp-editor', 'wp-edit-post', 'slimstat-insight-panel' ], SLIMSTAT_ANALYTICS_VERSION, true );
		ob_start();
		self::render( $post );
		$html = ob_get_clean();
		wp_localize_script( 'slimstat-editor-insights', 'slimstatEditorInsights', [
			'html' => $html,
			'title' => __( 'This post’s stats', 'wp-slimstat' ),
			'published' => in_array( $post->post_status, [ 'publish', 'private' ], true ),
			'publishLabel' => __( 'Watch the first visitors to this post live', 'wp-slimstat' ),
			'liveUrl' => add_query_arg( [ 'page' => 'slimview1', 'fs' => [ 'content_id' => rawurlencode( 'equals ' . $post->ID ) ] ], admin_url( 'admin.php' ) ),
		] );
	}

	public static function ajax(): void {
		check_ajax_referer( 'slimstat_post_insights', 'security' );
		$id = isset( $_POST['id'] ) && is_scalar( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$post = get_post( $id );
		if ( ! $id || ! self::allowed( $post ) ) {
			wp_send_json_error( null, 403 );
		}
		$suppressed = \wp_slimstat::$wpdb->suppress_errors( true );
		ob_start();
		try {
			self::content( $post );
			$html = ob_get_clean();
		} catch ( \Throwable $error ) {
			ob_end_clean();
			wp_send_json_error( null, 503 );
		} finally {
			\wp_slimstat::$wpdb->suppress_errors( $suppressed );
		}
		wp_send_json_success( [ 'html' => $html ] );
	}

	/** Indexed URL seek (with lossless PK pruning when resource index is absent) bounded to 28 calendar days. */
	private static function query( string $select, string $resource, int $start, int $end ): Query {
		$table = $GLOBALS['wpdb']->prefix . 'slim_stats';
		$endInclusive = max( $start, $end - 1 );
		$query = Query::select( $select )->from( $table )
			->where( 'resource', '=', $resource )
			->whereRaw( \wp_slimstat::$wpdb->prepare( 'CAST(resource AS BINARY) = CAST(%s AS BINARY)', $resource ) )
			->whereRaw( 'dt BETWEEN %d AND %d', [ $start, $endInclusive ] )
			->whereRaw( \wp_slimstat::report_scope()['where'] )
			->allowCaching( false );

		$today = intdiv( (int) \wp_slimstat::now(), DAY_IN_SECONDS ) * DAY_IN_SECONDS;
		$range = Query::resolveStatsIdRange( \wp_slimstat::$wpdb, $table, $start, $endInclusive, $today );
		if ( is_array( $range ) ) {
			if ( null === $range['max_id'] ) {
				$query->whereRaw( 'id >= %d', [ $range['min_id'] ] );
			} else {
				$query->whereRaw( 'id BETWEEN %d AND %d', [ $range['min_id'], $range['max_id'] ] );
			}
		}

		return $query;
	}

	private static function content( \WP_Post $post ): void {
		// Discard errors from earlier plugin callbacks.
		\wp_slimstat::$wpdb->flush();
		if ( ! in_array( $post->post_status, [ 'publish', 'private' ], true ) ) {
			echo '<p>' . esc_html__( 'Stats appear after you publish.', 'wp-slimstat' ) . '</p>';
			return;
		}
		if ( 'on' !== ( \wp_slimstat::$settings['is_tracking'] ?? 'on' ) ) {
			InsightPanel::trackingMessage( true );
			return;
		}
		$resource = self::resource( (string) get_permalink( $post ) );
		$now = \wp_slimstat::now();
		$today = (int) strtotime( 'today', $now );
		// Fresh bounded reads follow clock corrections without writing per-second cache entries.
		$end = $now + 1;
		$start = $today - 27 * DAY_IN_SECONDS;
		$pro = \wp_slimstat::pro_is_installed();
		$select = 'FLOOR(dt / 86400) AS day, COUNT(*) AS views, NULL AS source';
		if ( $pro ) {
			$select .= ', SUM(CASE WHEN dt_out > dt THEN dt_out - dt ELSE 0 END) AS seconds, SUM(CASE WHEN dt_out > dt THEN 1 ELSE 0 END) AS timed';
		}
		$daily = self::query( $select, $resource, $start, $end )->groupBy( 'day' )->orderBy( 'day' );
		$ready = '1' === get_option( Acquisition::readinessKey(), '0' );
		$query = $daily;
		if ( $ready ) {
			$source_select = "NULL AS day, COUNT(*) AS views, COALESCE(NULLIF(traffic_source,''), 'unassigned') AS source" . ( $pro ? ', 0 AS seconds, 0 AS timed' : '' );
			$source_query = self::query( $source_select, $resource, $start, $end )->groupBy( 'source' )->orderBy( 'views DESC, source ASC' )->limit( 1 );
			// One statement keeps the source share and daily totals on the same snapshot.
			$query = Query::union( [ '(' . $daily->getSqlQuery() . ')', '(' . $source_query->getSqlQuery() . ')' ] )->allowCaching( false );
		}
		$result = $query->getAll();
		if ( ! is_array( $result ) || ! empty( \wp_slimstat::$wpdb->last_error ) ) {
			throw new \RuntimeException( 'Post stats unavailable.' );
		}
		$rows = [];
		$source = null;
		foreach ( $result as $row ) {
			if ( null === $row['day'] ) { $source = (object) $row; }
			else { $rows[] = $row; }
		}

		$total = array_sum( array_column( $rows, 'views' ) );
		$scope_note = '<p class="slimstat-insight__note">' . esc_html__( 'Current URL only. Earlier URLs and query-string variants are not included. Last 28 days includes today.', 'wp-slimstat' ) . '</p>';
		if ( ! $total ) {
			echo '<p>' . esc_html__( 'No visits recorded for this URL in the last 28 days.', 'wp-slimstat' ) . '</p>';
			echo $scope_note; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup above.
			return;
		}
		$by_day = array_column( $rows, 'views', 'day' );
		$today_views = $by_day[ (int) floor( $today / DAY_IN_SECONDS ) ] ?? 0;
		?>
		<dl class="slimstat-insight__metrics"><div><dt><?php esc_html_e( 'Pageviews today', 'wp-slimstat' ); ?></dt><dd><strong><?php echo esc_html( number_format_i18n( $today_views ) ); ?></strong></dd></div><div><dt><?php esc_html_e( 'Pageviews, last 28 days', 'wp-slimstat' ); ?></dt><dd><strong><?php echo esc_html( number_format_i18n( $total ) ); ?></strong></dd></div></dl>
		<?php
		if ( $source ) {
			$label = 'unassigned' === $source->source ? __( 'Unassigned', 'wp-slimstat' ) : $source->source;
			/* translators: 1: recorded traffic source, 2: percentage of pageviews. */
			echo '<p>' . esc_html( sprintf( __( 'Main source, last 28 days: %1$s (%2$s%% of pageviews)', 'wp-slimstat' ), $label, number_format_i18n( 100 * (int) $source->views / $total ) ) ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Source breakdown is unavailable for this reporting schema.', 'wp-slimstat' ) . '</p>';
		}
		$url = add_query_arg( [ 'page' => 'slimview2', 'fs' => [ 'resource' => rawurlencode( 'matches (?-i)^' . preg_quote( $resource ) . '$' ), 'interval' => 'equals -28' ] ], admin_url( 'admin.php' ) );
		echo '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Full report for this post', 'wp-slimstat' ) . '</a></p>';
		echo $scope_note; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped markup above.
		if ( $pro ) {
			$values = $labels = [];
			for ( $day = $start; $day <= $today; $day += DAY_IN_SECONDS ) {
				$values[] = (int) ( $by_day[ (int) floor( $day / DAY_IN_SECONDS ) ] ?? 0 );
				$labels[] = date_i18n( get_option( 'date_format' ), $day );
			}
			InsightPanel::chart( $values, $labels, __( 'Pageviews, last 28 days', 'wp-slimstat' ) );
			$timed = array_sum( array_column( $rows, 'timed' ) );
			if ( $timed ) {
				/* translators: %s: average measured seconds. */
				echo '<p>' . esc_html( sprintf( __( 'Average measured time on page: %s seconds', 'wp-slimstat' ), number_format_i18n( array_sum( array_column( $rows, 'seconds' ) ) / $timed ) ) ) . '</p><p class="slimstat-insight__note">' . esc_html__( 'Only pageviews with recorded follow-up activity are included.', 'wp-slimstat' ) . '</p>';
			} else {
				echo '<p>' . esc_html__( 'Not enough recorded activity to measure time on page.', 'wp-slimstat' ) . '</p>';
			}
			$heatmap = apply_filters( 'slimstat_heatmap_row_url', '', $resource );
			if ( is_string( $heatmap ) && '' !== $heatmap ) {
				echo '<p><a href="' . esc_url( $heatmap ) . '">' . esc_html__( 'Heatmap of this page', 'wp-slimstat' ) . '</a></p>';
			}
		} else {
			InsightPanel::preview( 'post-editor', __( 'See how this page’s traffic changes over 28 days. Pro adds the daily trend, measured time on page and a link to its heatmap.', 'wp-slimstat' ) );
		}
	}
}
