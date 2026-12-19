<?php
/** @license GPL-2.0-or-later */
namespace SlimStat\Services\Admin;

use SlimStat\Utils\ProLinks;

/** Small, deferred admin panels. No assets or queries on public pages. */
final class InsightPanel {
	/** Load shared assets only on a screen that contains a panel. */
	public static function assets(): void {
		wp_enqueue_style( 'slimstat-insight-panel', plugins_url( 'admin/assets/css/insight-panel.css', SLIMSTAT_FILE ), [], SLIMSTAT_ANALYTICS_VERSION );
		wp_enqueue_script( 'slimstat-insight-panel', plugins_url( 'admin/assets/js/insight-panel.js', SLIMSTAT_FILE ), [], SLIMSTAT_ANALYTICS_VERSION, true );
	}

	/** Render a deferred region; the endpoint must independently authorize access. */
	public static function placeholder( string $action, int $id = 0, bool $refresh = false ): void {
		?>
		<div class="slimstat-insight" data-action="<?php echo esc_attr( $action ); ?>" data-id="<?php echo esc_attr( (string) $id ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( $action ) ); ?>" data-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-refresh="<?php echo $refresh ? '60' : '0'; ?>">
			<div class="slimstat-insight__content" aria-busy="true"><p><?php esc_html_e( 'Loading your stats…', 'wp-slimstat' ); ?></p></div>
			<p class="slimstat-insight__error" role="status" hidden><?php esc_html_e( 'Stats could not be loaded. Please try again.', 'wp-slimstat' ); ?> <button type="button" class="button-link" data-retry><?php esc_html_e( 'Retry', 'wp-slimstat' ); ?></button></p>
			<noscript><p><a href="<?php echo esc_url( admin_url( 'admin.php?page=slimview2' ) ); ?>"><?php esc_html_e( 'Open full report', 'wp-slimstat' ); ?></a></p></noscript>
		</div>
		<?php
	}

	/** A labeled illustration, never real data concealed with CSS. */
	public static function preview( string $placement, string $benefit ): void {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		$recovery = \SlimStat\Services\ProLicense::action();
		$activation = ProLinks::activation();
		if ( $recovery || $activation ) {
			$action = $recovery ?: [ __( 'Activate Pro', 'wp-slimstat' ), $activation ];
			echo '<p class="slimstat-insight__recovery">' . esc_html__( 'Complete Pro setup to use these insights. Your settings and data are kept.', 'wp-slimstat' ) . ' <a href="' . esc_url( $action[1] ) . '">' . esc_html( $action[0] ) . '</a></p>';
			return;
		}
		$key = 'insight-' . $placement;
		$stamp = hash( 'sha256', 'insight-preview' );
		if ( \wp_slimstat::pro_plugin_active() || 'on' !== ( \wp_slimstat::$settings['display_notifications'] ?? 'on' )
			|| \wp_slimstat_admin::notice_is_dismissed( $key, $stamp ) ) { return; }
		$labels = [
			'post-editor' => __( 'Explore Pro page insights', 'wp-slimstat' ),
			'dashboard-home' => __( 'See the Pro live chart', 'wp-slimstat' ),
			'order-journey' => __( 'Explore Pro order insights', 'wp-slimstat' ),
		];
		?>
		<div class="slimstat-insight__pro" data-preview-key="<?php echo esc_attr( $key ); ?>">
			<div class="slimstat-insight__sample" aria-hidden="true"><span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span></div>
			<p><strong><?php echo esc_html( $benefit ); ?></strong><br><span><?php esc_html_e( 'Pro feature preview, not your data', 'wp-slimstat' ); ?></span></p>
			<a class="button" href="<?php echo esc_url( ProLinks::url( 'admin-insights', $placement, true, 'ss-pro-' . $placement ) ); ?>"><?php echo esc_html( $labels[$placement] ?? __( 'Explore Pro', 'wp-slimstat' ) ); ?></a>
			<button type="button" class="button-link" data-dismiss-preview data-stamp="<?php echo esc_attr( $stamp ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'slimstat_dismiss_notice|' . $key . '|' . $stamp . '|0' ) ); ?>"><?php esc_html_e( 'Hide Pro preview', 'wp-slimstat' ); ?></button>
			<p class="slimstat-insight__dismiss-error" role="status" hidden><?php esc_html_e( 'Could not save dismissal. Try again.', 'wp-slimstat' ); ?></p>
		</div>
		<?php
	}

	/** Render real series as lightweight bars with a keyboard-accessible data table. */
	public static function chart( array $values, array $labels, string $title ): void {
		$maximum = max( 1, ...array_values( $values ) );
		?>
		<p><strong><?php echo esc_html( $title ); ?></strong></p>
		<div class="slimstat-insight__chart" aria-hidden="true">
			<?php foreach ( $values as $value ) : ?>
				<span style="height:<?php echo esc_attr( (string) ( 100 * max( 0, (float) $value ) / $maximum ) ); ?>%"></span>
			<?php endforeach; ?>
		</div>
		<details><summary><?php esc_html_e( 'View chart data', 'wp-slimstat' ); ?></summary><table class="widefat striped"><caption class="screen-reader-text"><?php echo esc_html( $title ); ?></caption><tbody>
			<?php foreach ( $values as $index => $value ) : ?>
				<tr><th scope="row"><?php echo esc_html( $labels[ $index ] ?? '' ); ?></th><td><?php echo esc_html( number_format_i18n( $value ) ); ?></td></tr>
			<?php endforeach; ?>
		</tbody></table></details>
		<?php
	}

	/** Tracking settings are only linked for users allowed to manage them. */
	public static function trackingMessage( bool $disabled ): void {
		echo '<p>' . esc_html( $disabled ? __( 'Tracking is turned off.', 'wp-slimstat' ) : __( 'No visits recorded yet today.', 'wp-slimstat' ) ) . '</p>';
		if ( current_user_can( 'manage_options' ) ) {
			echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=slimconfig&tab=1' ) ) . '">' . esc_html__( 'Check tracking settings', 'wp-slimstat' ) . '</a></p>';
		}
	}
}
