<?php
/**
 * Settings screen of the optional storage conversion.
 *
 * @package SlimStat
 * @license GPL-2.0-or-later
 */

/**
 * Display model supplied by StorageOptimization::renderPage() before this include.
 *
 * @var array $model
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
use SlimStat\Services\Admin\StorageOptimization;
use SlimStat\StorageOptimization\SiteStorage;
$slimstat_storage_notices = array(
	'updated'               => array( 'success', __( 'Done.', 'wp-slimstat' ) ),
	'forbidden'             => array( 'error', __( 'You are not allowed to change this.', 'wp-slimstat' ) ),
	'invalid_request'       => array( 'error', __( 'This page was open for too long. Nothing was changed. Try again.', 'wp-slimstat' ) ),
	'unavailable'           => array( 'warning', __( 'That was not possible any more, because the state changed in the meantime. This page shows the current state.', 'wp-slimstat' ) ),
	'confirmation_required' => array( 'warning', __( 'Nothing was changed. Read the text next to each box and tick it first.', 'wp-slimstat' ) ),
	'invalid_period'        => array( 'warning', __( 'Nothing was changed. Choose between 1 and 90 days.', 'wp-slimstat' ) ),
	'busy'                  => array( 'warning', __( 'SlimStat was in the middle of a step. Try again in a few seconds.', 'wp-slimstat' ) ),
	'unsupported'           => array( 'error', __( 'This is not available on this server. Nothing was changed.', 'wp-slimstat' ) ),
	'failed'                => array( 'error', __( 'That did not work. Your analytics are safe. This page shows the current state. If it happens again, send the details below to support.', 'wp-slimstat' ) ),
);
$slimstat_storage_labels  = array(
	'check'        => $model['compact'] ? __( 'Check if this site can return to the standard layout', 'wp-slimstat' ) : __( 'Check this site', 'wp-slimstat' ),
	'start'        => $model['compact'] ? __( 'Return to the standard layout', 'wp-slimstat' ) : __( 'Start optimization', 'wp-slimstat' ),
	'pause'        => __( 'Pause', 'wp-slimstat' ),
	'resume'       => __( 'Resume', 'wp-slimstat' ),
	'retry'        => __( 'Try again', 'wp-slimstat' ),
	'cancel'       => __( 'Cancel', 'wp-slimstat' ),
	'rollback'     => __( 'Go back to the previous layout', 'wp-slimstat' ),
	'cleanup'      => __( 'Remove the unused copy', 'wp-slimstat' ),
	'forceCleanup' => __( 'Remove the unused copy without comparing', 'wp-slimstat' ),
);
$slimstat_storage_confirm = array(
	'cancel'       => __( 'Stop, and keep the layout that is in use now. The other copy is removed if it was never finished.', 'wp-slimstat' ),
	'rollback'     => __( 'Switch back to the previous layout. Newer visits are kept, and erased data stays erased.', 'wp-slimstat' ),
	'cleanup'      => __( 'Remove the copy that is not in use. After this, going back means converting all data again.', 'wp-slimstat' ),
	'forceCleanup' => __( 'The two copies are different. I made a backup, and I want to remove the copy that is not in use anyway.', 'wp-slimstat' ),
);
$slimstat_storage_check   = $model['check'];
?>
<div class="wrap">
	<h1><?php esc_html_e( 'Storage optimization', 'wp-slimstat' ); ?></h1>
	<?php if ( SiteStorage::offered() ) : ?>
		<p><?php esc_html_e( 'SlimStat can store the same analytics in much less disk space. This is optional. No visits, reports or settings are removed, and you can go back.', 'wp-slimstat' ); ?></p>
	<?php endif; ?>
	<?php if ( isset( $slimstat_storage_notices[ $model['notice'] ] ) ) : ?>
		<div class="notice notice-<?php echo esc_attr( $slimstat_storage_notices[ $model['notice'] ][0] ); ?>" role="status"><p><?php echo esc_html( $slimstat_storage_notices[ $model['notice'] ][1] ); ?></p></div>
	<?php endif; ?>

	<div class="notice inline notice-<?php echo esc_attr( $model['tone'] ); ?>">
		<h2><?php echo esc_html( $model['title'] ); ?></h2>
		<?php if ( '' !== $model['text'] ) : ?>
			<p><?php echo esc_html( $model['text'] ); ?></p>
		<?php endif; ?>
		<?php if ( $model['blocked'] ) : ?>
			<ul class="ul-disc">
				<?php foreach ( $model['blocked'] as $slimstat_storage_reason ) : ?>
					<li><?php echo esc_html( $slimstat_storage_reason ); ?></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php if ( $model['progress'] ) : ?>
			<p id="slimstat-storage-label" aria-live="polite"><?php echo esc_html( $model['progress']['label'] ); ?></p>
			<p>
				<progress id="slimstat-storage-progress" class="large-text" max="100" aria-labelledby="slimstat-storage-label"<?php echo null === $model['progress']['percent'] ? '' : ' value="' . esc_attr( $model['progress']['percent'] ) . '"'; ?><?php echo $model['progress']['running'] ? ' data-running="1"' : ''; ?>></progress>
				<span id="slimstat-storage-rows"><?php echo esc_html( $model['progress']['rows'] ); ?></span>
				<span id="slimstat-storage-left"></span>
			</p>
			<?php if ( $model['progress']['running'] && ! $model['cron'] ) : ?>
				<p><?php esc_html_e( 'WordPress scheduled tasks are switched off on this site. Unless your host runs them in another way, the work goes on only while this page is open.', 'wp-slimstat' ); ?></p>
			<?php endif; ?>
		<?php endif; ?>
		<?php if ( null !== $model['until'] ) : ?>
			<p>
				<?php
				/* translators: %s: date and time. */
				echo esc_html( sprintf( 'success' === $model['tone'] && in_array( 'cleanup', $model['actions'], true ) ? __( 'You planned to keep the other copy until %s. It is never removed without you.', 'wp-slimstat' ) : __( 'You can remove the other copy after %s. It is never removed without you.', 'wp-slimstat' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $model['until'] ) ) );
				?>
			</p>
		<?php endif; ?>
	</div>

	<?php if ( $model['size'] > 0 ) : ?>
		<h2><?php esc_html_e( 'Disk space', 'wp-slimstat' ); ?></h2>
		<p>
			<?php
			echo esc_html(
				sprintf(
					$model['compact']
						/* translators: %s: size such as 1.2 GB. */
						? __( 'The database reports %s for SlimStat, but it does not subtract what compression saves. Your host sees the real size, which is usually smaller.', 'wp-slimstat' )
						/* translators: %s: size such as 1.2 GB. */
						: __( 'SlimStat uses about %s in the database now.', 'wp-slimstat' ),
					size_format( $model['size'], 1 )
				)
			);
			?>
			<?php if ( ! $model['compact'] && in_array( 'start', $model['actions'], true ) ) : ?>
				<?php
				// ponytail: a fixed range from measured data sets; a sample of the site's own rows would narrow it.
				/* translators: 1: smallest expected size, 2: largest expected size. */
				echo esc_html( sprintf( __( 'With the smaller layout, typical sites need about %1$s to %2$s. The real size depends on your data: very small sites save little or nothing, and data that is already compressed or encrypted saves less.', 'wp-slimstat' ), size_format( (int) round( 0.28 * $model['size'] ), 1 ), size_format( (int) round( 0.45 * $model['size'] ), 1 ) ) );
				?>
			<?php endif; ?>
		</p>
		<?php if ( ! empty( $slimstat_storage_check['required_bytes'] ) ) : ?>
			<p>
				<?php
				/* translators: %s: size such as 1.2 GB. */
				echo esc_html( sprintf( __( 'Both copies exist until you remove the old one. That needs up to %s of extra disk space.', 'wp-slimstat' ), size_format( $slimstat_storage_check['required_bytes'], 1 ) ) );
				echo ' ';
				echo esc_html(
					null === $slimstat_storage_check['available_bytes']
						? __( 'SlimStat cannot measure the free space of your database server.', 'wp-slimstat' )
						/* translators: %s: size such as 1.2 GB. */
						: sprintf( __( 'Free space on its disk now: %s.', 'wp-slimstat' ), size_format( $slimstat_storage_check['available_bytes'], 1 ) )
				);
				echo ' ';
				esc_html_e( 'Always keep some space free, also after the switch: with the smaller layout, a completely full disk can stop the whole database server until there is space again.', 'wp-slimstat' );
				?>
			</p>
		<?php endif; ?>
	<?php endif; ?>

	<?php if ( $model['actions'] ) : ?>
		<h2><?php esc_html_e( 'What you can do', 'wp-slimstat' ); ?></h2>
		<?php if ( in_array( 'start', $model['actions'], true ) ) : ?>
			<ul class="ul-disc">
				<li><?php esc_html_e( 'SlimStat copies everything in small steps, compares every row, and only then switches. Visits are recorded the whole time.', 'wp-slimstat' ); ?></li>
				<li><?php esc_html_e( 'Until you remove the old copy, each visit is written twice, which takes slightly longer.', 'wp-slimstat' ); ?></li>
				<?php if ( ! $model['compact'] ) : ?>
					<li><?php esc_html_e( 'Before you install an older SlimStat version, return to the standard layout on this page.', 'wp-slimstat' ); ?></li>
				<?php endif; ?>
			</ul>
		<?php endif; ?>
		<?php foreach ( $model['actions'] as $slimstat_storage_action ) : ?>
			<?php
			if ( 'continue' === $slimstat_storage_action || ( 'check' === $slimstat_storage_action && in_array( 'start', $model['actions'], true ) ) ) {
				continue;
			}
			?>
			<form method="post" action="<?php echo esc_url( StorageOptimization::url() ); ?>">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'slimstat_storage_optimization' ) ); ?>">
				<input type="hidden" name="storage_action" value="<?php echo esc_attr( $slimstat_storage_action ); ?>">
				<?php if ( 'start' === $slimstat_storage_action ) : ?>
					<p>
						<label for="slimstat-storage-days"><?php esc_html_e( 'Days you want to keep the old copy after the switch', 'wp-slimstat' ); ?></label>
						<input id="slimstat-storage-days" name="rollback_days" type="number" class="small-text" min="1" max="90" value="<?php echo esc_attr( $model['days'] ); ?>" required>
					</p>
					<p><label><input type="checkbox" name="confirm_backup" value="1" required> <?php esc_html_e( 'I have a current backup of the database and know how to restore it.', 'wp-slimstat' ); ?></label></p>
					<?php if ( in_array( 'space_unconfirmed', $slimstat_storage_check['reasons'], true ) ) : ?>
						<p><label><input type="checkbox" name="confirm_space" value="<?php echo esc_attr( $slimstat_storage_check['required_bytes'] ); ?>" required>
							<?php
							/* translators: %s: size such as 1.2 GB. */
							echo esc_html( sprintf( __( 'I asked my host or looked it up: the database server has at least %s free.', 'wp-slimstat' ), size_format( $slimstat_storage_check['required_bytes'], 1 ) ) );
							?>
						</label></p>
					<?php endif; ?>
				<?php elseif ( isset( $slimstat_storage_confirm[ $slimstat_storage_action ] ) ) : ?>
					<p><label><input type="checkbox" name="confirm_<?php echo esc_attr( $slimstat_storage_action ); ?>" value="1" required> <?php echo esc_html( $slimstat_storage_confirm[ $slimstat_storage_action ] ); ?></label></p>
				<?php endif; ?>
				<p><button class="button<?php echo in_array( $slimstat_storage_action, array( 'check', 'start', 'resume', 'retry' ), true ) ? ' button-primary' : ''; ?>" type="submit"><?php echo esc_html( $slimstat_storage_labels[ $slimstat_storage_action ] ); ?></button></p>
			</form>
		<?php endforeach; ?>
		<?php if ( in_array( 'continue', $model['actions'], true ) ) : ?>
			<noscript>
				<form method="post" action="<?php echo esc_url( StorageOptimization::url() ); ?>">
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'slimstat_storage_optimization' ) ); ?>">
					<input type="hidden" name="storage_action" value="continue">
					<p><button class="button button-primary" type="submit"><?php esc_html_e( 'Do the next step', 'wp-slimstat' ); ?></button></p>
				</form>
			</noscript>
		<?php endif; ?>
	<?php endif; ?>

	<h2><?php esc_html_e( 'Details for support', 'wp-slimstat' ); ?></h2>
	<p id="slimstat-storage-details-help"><?php esc_html_e( 'Send this text when you ask for help. It contains versions, sizes and the current step. It contains no visitor data, names, addresses or passwords.', 'wp-slimstat' ); ?></p>
	<p>
		<label class="screen-reader-text" for="slimstat-storage-details"><?php esc_html_e( 'Details for support', 'wp-slimstat' ); ?></label>
		<textarea id="slimstat-storage-details" class="large-text code" rows="8" readonly dir="ltr" aria-describedby="slimstat-storage-details-help"><?php echo esc_textarea( $model['details'] ); ?></textarea>
	</p>
	<p><button id="slimstat-storage-copy" class="button hide-if-no-js" type="button"><?php esc_html_e( 'Copy details', 'wp-slimstat' ); ?></button> <span id="slimstat-storage-copied" role="status"></span></p>
</div>
