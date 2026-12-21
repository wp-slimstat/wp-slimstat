<?php
/**
 * Native WordPress view for optional storage optimization.
 *
 * @package SlimStat
 * @license GPL-2.0-or-later
 */

/**
 * Display model supplied by StorageOptimization::render() before this include.
 *
 * @var array $model
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
use SlimStat\Services\Admin\StorageOptimization;
$slimstat_storage_notices       = array(
	'updated'               => __( 'The step was recorded. Review the current status below.', 'wp-slimstat' ),
	'forbidden'             => __( 'You do not have permission to change storage.', 'wp-slimstat' ),
	'invalid_request'       => __( 'This request expired or was invalid. Refresh this page and try again.', 'wp-slimstat' ),
	'unavailable'           => __( 'That action is not available in the current state. Refresh the status.', 'wp-slimstat' ),
	'confirmation_required' => __( 'The action was not run. Review and explicitly confirm it first.', 'wp-slimstat' ),
	'invalid_period'        => __( 'Choose a rollback period between 1 and 90 days.', 'wp-slimstat' ),
	'operation_failed'      => __( 'The operation or status check failed. No raw database details are shown here. Refresh the status and use repair if offered, or share the diagnostics with support.', 'wp-slimstat' ),
);
$slimstat_storage_labels        = array(
	'preflight' => __( 'Check readiness', 'wp-slimstat' ),
	'start'     => __( 'Start optional optimization', 'wp-slimstat' ),
	'continue'  => __( 'Continue one step', 'wp-slimstat' ),
	'pause'     => __( 'Pause', 'wp-slimstat' ),
	'resume'    => __( 'Resume', 'wp-slimstat' ),
	'cancel'    => __( 'Cancel safely', 'wp-slimstat' ),
	'rollback'  => __( 'Restore standard storage', 'wp-slimstat' ),
	'cleanup'   => __( 'Remove recovery copy', 'wp-slimstat' ),
	'repair'    => __( 'Inspect and repair', 'wp-slimstat' ),
);
$slimstat_storage_confirmations = array(
	'preflight' => __( 'I authorize a readiness check, including temporary database probe objects if required. My verified backup and database capacity evidence must be current.', 'wp-slimstat' ),
	'start'     => __( 'I have a current database backup, have verified that it can be restored, and have reviewed the capacity check.', 'wp-slimstat' ),
	'cancel'    => __( 'I want to cancel this operation. Only redundant migration objects may be removed; authoritative analytics data must be preserved.', 'wp-slimstat' ),
	'rollback'  => __( 'I want to restore standard storage, including writes and erasures since optimization. An old backup must not overwrite newer data.', 'wp-slimstat' ),
	'cleanup'   => __( 'I have verified the current analytics data and a restorable backup. I understand that removing the recovery copy permanently ends this rollback path.', 'wp-slimstat' ),
);
?>
<div class="wrap">
	<h1><?php esc_html_e( 'Storage optimization', 'wp-slimstat' ); ?></h1>
	<p><?php esc_html_e( 'Compact storage is optional. Keeping standard storage is a valid choice. Optimization is intended to preserve analytics data, reports, retention choices and privacy settings; it is not a request to delete history.', 'wp-slimstat' ); ?></p>
	<?php if ( isset( $slimstat_storage_notices[ $model['notice'] ] ) ) : ?>
		<div class="notice notice-info" role="status"><p><?php echo esc_html( $slimstat_storage_notices[ $model['notice'] ] ); ?></p></div>
	<?php endif; ?>
	<?php if ( ! $model['qualified'] ) : ?>
		<div class="notice notice-warning"><p><?php esc_html_e( 'Optimization actions are not enabled for this installation. A qualified migration driver and verified server evidence are required. No migration starts from this screen.', 'wp-slimstat' ); ?></p></div>
	<?php endif; ?>
	<section aria-labelledby="slimstat-storage-status">
		<h2 id="slimstat-storage-status"><?php echo esc_html( $model['label'] ); ?></h2>
		<p><?php echo esc_html( $model['description'] ); ?></p>
		<p><?php esc_html_e( 'Do not assume tracking is uninterrupted during a storage operation. Confirm the tracking and maintenance requirements for this installation before starting. Leaving this page does not itself cancel or roll back an operation.', 'wp-slimstat' ); ?></p>
		<h3 id="slimstat-storage-progress"><?php esc_html_e( 'Copy progress', 'wp-slimstat' ); ?></h3>
		<?php if ( null !== $model['percent'] ) : ?>
			<progress max="100" value="<?php echo esc_attr( $model['percent'] ); ?>" aria-labelledby="slimstat-storage-progress"><?php echo esc_html( $model['percent'] ); ?>%</progress>
			<p><?php /* translators: 1: completed copied rows, 2: total rows, 3: percent copied. */ echo esc_html( sprintf( __( '%1$s of %2$s rows copied (%3$s%%). Verification and switching are separate steps.', 'wp-slimstat' ), number_format_i18n( $model['completed_rows'] ), number_format_i18n( $model['total_rows'] ), number_format_i18n( $model['percent'] ) ) ); ?></p>
		<?php elseif ( null !== $model['completed_rows'] && null === $model['total_rows'] ) : ?>
			<p><?php /* translators: %s: completed copied rows. */ echo esc_html( sprintf( __( '%s rows copied. The total and completion time are not yet known.', 'wp-slimstat' ), number_format_i18n( $model['completed_rows'] ) ) ); ?></p>
		<?php else : ?>
			<p><?php esc_html_e( 'Unknown. Completed row counts are not available. No percentage or finish time can be estimated.', 'wp-slimstat' ); ?></p>
		<?php endif; ?>
		<p><?php esc_html_e( 'You can leave and return to review the saved status. When Continue one step is available, each click performs one bounded step. Repeat until the status changes; no reliable cron or open browser tab is required for manual continuation. After an interrupted request, refresh before retrying and use repair if offered.', 'wp-slimstat' ); ?></p>
		<p><a class="button" href="<?php echo esc_url( StorageOptimization::url() ); ?>"><?php esc_html_e( 'Refresh status', 'wp-slimstat' ); ?></a></p>
	</section>
	<section aria-labelledby="slimstat-storage-capacity">
		<h2 id="slimstat-storage-capacity"><?php esc_html_e( 'Storage and temporary capacity', 'wp-slimstat' ); ?></h2>
		<dl>
			<?php
			foreach ( array(
				'source_bytes'             => __( 'Current analytics storage', 'wp-slimstat' ),
				'estimated_compact_bytes'  => __( 'Estimated compact storage', 'wp-slimstat' ),
				'required_headroom_bytes'  => __( 'Required additional database capacity', 'wp-slimstat' ),
				'available_headroom_bytes' => __( 'Verified available database capacity', 'wp-slimstat' ),
			) as $slimstat_storage_key => $slimstat_storage_label ) :
				?>
				<dt><strong><?php echo esc_html( $slimstat_storage_label ); ?></strong></dt>
				<dd><?php echo esc_html( null === $model[ $slimstat_storage_key ] ? __( 'Unknown', 'wp-slimstat' ) : size_format( $model[ $slimstat_storage_key ], 2 ) ); ?></dd>
			<?php endforeach; ?>
		</dl>
		<p><?php esc_html_e( 'Copies, indexes, logs, temporary work and retained recovery data need extra database space. Free space on the web server does not prove capacity on the database server. Unknown capacity is not a passed check. Savings and immediate filesystem space reclamation are not guaranteed.', 'wp-slimstat' ); ?></p>
		<?php if ( null !== $model['rollback_until'] ) : ?>
			<p><?php /* translators: %s: localized date and timezone. */ echo esc_html( sprintf( __( 'Rollback deadline: %s. After this deadline, cleanup still requires explicit confirmation.', 'wp-slimstat' ), wp_date( 'Y-m-d H:i T', $model['rollback_until'] ) ) ); ?></p>
		<?php endif; ?>
	</section>
	<?php if ( $model['actions'] ) : ?>
	<section aria-labelledby="slimstat-storage-actions">
		<h2 id="slimstat-storage-actions"><?php esc_html_e( 'Available actions', 'wp-slimstat' ); ?></h2>
		<?php foreach ( $model['actions'] as $slimstat_storage_action ) : ?>
			<?php
			if ( 'start' === $slimstat_storage_action && ! $model['can_start'] ) {
				continue;
			}
			?>
			<form method="post" action="<?php echo esc_url( StorageOptimization::url() ); ?>">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'slimstat_storage_optimization' ) ); ?>">
				<input type="hidden" name="storage_action" value="<?php echo esc_attr( $slimstat_storage_action ); ?>">
				<?php if ( in_array( $slimstat_storage_action, array( 'preflight', 'start' ), true ) ) : ?>
					<p><label for="slimstat-rollback-days-<?php echo esc_attr( $slimstat_storage_action ); ?>"><?php esc_html_e( 'Keep the recovery copy for this many days after switching', 'wp-slimstat' ); ?></label>
					<input id="slimstat-rollback-days-<?php echo esc_attr( $slimstat_storage_action ); ?>" name="rollback_days" type="number" min="1" max="90" value="<?php echo esc_attr( $model['rollback_days'] ); ?>" required></p>
					<p><?php esc_html_e( 'Choose 1–90 days. Keeping a recovery copy uses additional space. Cleanup is never requested automatically by this screen.', 'wp-slimstat' ); ?></p>
				<?php endif; ?>
				<?php if ( isset( $slimstat_storage_confirmations[ $slimstat_storage_action ] ) ) : ?>
					<p><label><input type="checkbox" name="confirm_<?php echo esc_attr( $slimstat_storage_action ); ?>" value="1" required> <?php echo esc_html( $slimstat_storage_confirmations[ $slimstat_storage_action ] ); ?></label></p>
				<?php endif; ?>
				<p><button class="button <?php echo 'start' === $slimstat_storage_action ? 'button-primary' : 'button-secondary'; ?>" type="submit"><?php echo esc_html( $slimstat_storage_labels[ $slimstat_storage_action ] ); ?></button></p>
			</form>
		<?php endforeach; ?>
	</section>
	<?php endif; ?>
	<section aria-labelledby="slimstat-storage-support">
		<h2 id="slimstat-storage-support"><?php esc_html_e( 'Support diagnostics', 'wp-slimstat' ); ?></h2>
		<p id="slimstat-storage-copy-help"><?php esc_html_e( 'Select and copy this text for support. It contains only the status and numeric progress fields, without visitor data, database names, backup references, SQL or stack traces.', 'wp-slimstat' ); ?></p>
		<label class="screen-reader-text" for="slimstat-storage-diagnostics"><?php esc_html_e( 'Storage optimization diagnostics', 'wp-slimstat' ); ?></label>
		<textarea id="slimstat-storage-diagnostics" class="large-text code" rows="8" readonly aria-describedby="slimstat-storage-copy-help" dir="ltr"><?php echo esc_textarea( $model['diagnostics'] ); ?></textarea>
	</section>
</div>
