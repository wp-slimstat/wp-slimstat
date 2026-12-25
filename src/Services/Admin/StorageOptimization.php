<?php
/**
 * Settings screen of the optional storage conversion.
 *
 * @package SlimStat
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace SlimStat\Services\Admin;

use SlimStat\Migration\MigrationService;
use SlimStat\StorageOptimization\MySqlJournal;
use SlimStat\StorageOptimization\SiteStorage;
use Throwable;

/**
 * Shows the state in plain words and passes on what a person asked for.
 *
 * Opening the page only reads. Failures are shown as one of a few fixed sentences, because an
 * exception message can hold SQL, account names or visitor data.
 */
final class StorageOptimization {

	private const ACTION = 'slimstat_storage_optimization';
	/** Seconds of work in one request of the open page. */
	private const BURST = 2;
	/** Actions that need their own ticked box, on the page and here again. */
	private const CONFIRM = array( 'cancel', 'rollback', 'cleanup', 'forceCleanup' );
	/** What a person can confirm. Every other finding of the check blocks the start. */
	private const CONFIRMABLE = array( 'backup', 'space_unconfirmed' );

	/**
	 * This site's conversion.
	 *
	 * @var SiteStorage
	 */
	private $storage;
	/**
	 * Result of the check made by this request.
	 *
	 * @var array|null
	 */
	private $check;
	/**
	 * Days chosen in this request.
	 *
	 * @var int
	 */
	private $days = 7;
	/**
	 * Key of the message to show.
	 *
	 * @var string
	 */
	private $notice = '';

	/**
	 * Keep the site's conversion. Reads nothing.
	 *
	 * @param SiteStorage $storage This site's conversion.
	 */
	public function __construct( SiteStorage $storage ) {
		$this->storage = $storage;
	}
	/**
	 * Register the screen, its request handler and the reminder.
	 */
	public function hooks(): void {
		add_action( 'admin_menu', array( $this, 'registerPage' ), 20 );
		add_action( 'admin_notices', array( $this, 'showReminder' ) );
		add_action( 'wp_ajax_slimstat_storage_continue', array( $this, 'ajaxContinue' ) );
	}
	/**
	 * Add the screen for people who may change settings.
	 */
	public function registerPage(): void {
		// phpcs:ignore WordPress.Security.NonceVerification -- Only compared with the name of this screen.
		if ( ! self::allowed() || ( ! SiteStorage::offered() && self::ACTION !== self::input( $_GET, 'page' ) ) ) {
			return;
		}
		$parent = empty( \wp_slimstat_admin::$main_menu_slug ) ? 'slimview1' : \wp_slimstat_admin::$main_menu_slug;
		$hook   = add_submenu_page( $parent, __( 'Storage optimization', 'wp-slimstat' ), __( 'Storage optimization', 'wp-slimstat' ), 'manage_options', self::ACTION, array( $this, 'renderPage' ) );
		add_action( 'load-' . $hook, array( $this, 'handleRequest' ) );
	}
	/**
	 * Whether this person may use the screen of this site.
	 *
	 * @return bool
	 */
	private static function allowed(): bool {
		return current_user_can( 'manage_options' ) && ! is_network_admin();
	}
	/**
	 * Address of the screen.
	 *
	 * @return string
	 */
	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::ACTION );
	}
	/**
	 * Before the page is printed: load its script, or do what a form asked for.
	 */
	public function handleRequest(): void {
		wp_enqueue_script( self::ACTION, plugins_url( '/admin/assets/js/storage-optimization.js', SLIMSTAT_FILE ), array(), SLIMSTAT_ANALYTICS_VERSION, true );
		wp_localize_script(
			self::ACTION,
			'SlimStatStorage',
			array(
				'url'    => admin_url( 'admin-ajax.php' ),
				'page'   => self::url(),
				'nonce'  => wp_create_nonce( self::ACTION ),
				/* translators: %d: number of minutes. */
				'left'   => __( 'About %d minutes left', 'wp-slimstat' ),
				'soon'   => __( 'Less than two minutes left', 'wp-slimstat' ),
				'retry'  => __( 'The site did not answer. Trying again in 10 seconds.', 'wp-slimstat' ),
				'copied' => __( 'Copied', 'wp-slimstat' ),
			)
		);
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- perform() verifies the nonce; the method and the message key are only compared with fixed values.
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			$this->notice = self::input( $_GET, 'storage_result' );
			return;
		}
		$result = $this->perform( $_POST, 'POST' );
		// phpcs:enable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		if ( null !== $this->check ) {
			$this->notice = $result;
			return;
		}
		wp_safe_redirect( self::url() . '&storage_result=' . $result );
		exit;
	}
	/**
	 * Do one thing a person asked for.
	 *
	 * @param array  $request Fields of the form, not trusted.
	 * @param string $method  HTTP method.
	 * @return string Key of the message to show.
	 */
	public function perform( array $request, string $method ): string {
		if ( ! self::allowed() ) {
			return 'forbidden';
		}
		if ( 'POST' !== $method || ! wp_verify_nonce( self::input( $request, '_wpnonce' ), self::ACTION ) ) {
			return 'invalid_request';
		}
		$action = self::input( $request, 'storage_action' );
		try {
			if ( ! in_array( $action, self::actions( $this->storage->status(), $this->storage->compact() ), true ) ) {
				return 'unavailable';
			}
			if ( in_array( $action, self::CONFIRM, true ) && '1' !== self::input( $request, 'confirm_' . $action ) ) {
				return 'confirmation_required';
			}
			if ( 'check' === $action || 'start' === $action ) {
				return $this->begin( $request, 'start' === $action );
			}
			if ( 'continue' === $action ) {
				$this->storage->run( self::BURST );
			} else {
				$this->storage->act( $action );
			}
			return 'updated';
		} catch ( Throwable $error ) {
			return self::failure( $error );
		}
	}
	/**
	 * Check this site and, when asked and possible, start.
	 *
	 * @param array $request Fields of the form, not trusted.
	 * @param bool  $start   Whether to start when nothing is in the way.
	 * @return string Key of the message to show.
	 */
	private function begin( array $request, bool $start ): string {
		$answers = array( 'standard' => $this->storage->compact() ); // The only other layout there is.
		if ( $start ) {
			$days = self::input( $request, 'rollback_days' );
			if ( ! preg_match( '/^(?:[1-9]|[1-8][0-9]|90)$/D', $days ) ) {
				return 'invalid_period';
			}
			$this->days = (int) $days;
			$space      = self::input( $request, 'confirm_space' );
			$answers   += array(
				'rollback_days'    => $this->days,
				'backup_confirmed' => '1' === self::input( $request, 'confirm_backup' ),
				'space_confirmed'  => preg_match( '/^[1-9][0-9]{0,14}$/D', $space ) ? (int) $space : 0,
			);
		}
		$this->check = $this->storage->check( $answers );
		if ( ! $start ) {
			return 'checked';
		}
		if ( true !== $this->check['ready'] ) {
			return 'confirmation_required';
		}
		$this->storage->start( $answers ); // Checks everything again while nobody else can start.
		$this->check = null;
		return 'updated';
	}
	/**
	 * Do one short piece of work for the open page.
	 */
	public function ajaxContinue(): void {
		if ( ! self::allowed() ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( self::ACTION );
		try {
			$progress = self::progress( $this->storage->run( self::BURST ) );
		} catch ( Throwable $error ) {
			wp_send_json_error( null, 503 );
		}
		wp_send_json_success( $progress );
	}
	/**
	 * What a person can do in this state.
	 *
	 * @param array $state   Engine status.
	 * @param bool  $compact Whether the smaller layout is in use now.
	 * @return string[]
	 */
	private static function actions( array $state, bool $compact ): array {
		$phase = $state['phase'] ?? 'cancelled';
		if ( in_array( $phase, array( 'cancelled', 'complete' ), true ) ) {
			return $compact || SiteStorage::offered() ? array( 'check', 'start' ) : array();
		}
		if ( 'paused' === $phase ) {
			return array( 'resume', 'cancel' );
		}
		if ( 'active' === $phase ) {
			return time() < $state['rollback_until'] ? array( 'rollback' ) : array( 'cleanup', 'rollback' );
		}
		if ( 'rolled_back' === $phase ) {
			return array( 'cleanup' );
		}
		$copying = in_array( $phase, array( 'preparing', 'copying', 'verifying' ), true );
		$actions = $copying || 'rolling_back' === $phase ? array( 'cancel' ) : array();
		if ( SiteStorage::running( $state ) ) {
			return array_merge( array( 'continue' ), $copying ? array( 'pause' ) : array(), $actions );
		}
		if ( 'cutting_over' === $phase ) {
			$actions[] = 'cancel';
		} elseif ( 'cleaning' === $phase && in_array( $state['last_error'], array( 'changed', 'mismatch' ), true ) ) {
			$actions[] = 'forceCleanup';
		}
		return array_merge( array( 'retry' ), $actions );
	}
	/**
	 * How far the work is, as the page shows it.
	 *
	 * @param array $state Engine status.
	 * @return array Keys running, percent (null when unknown), label, rows.
	 */
	public static function progress( array $state ): array {
		$phase  = $state['phase'] ?? '';
		$labels = array(
			'preparing'    => __( 'Preparing the new copy', 'wp-slimstat' ),
			'copying'      => __( 'Step 1 of 2: copying your analytics', 'wp-slimstat' ),
			'verifying'    => __( 'Step 2 of 2: comparing every row with the original', 'wp-slimstat' ),
			'cutting_over' => __( 'Switching to the new copy', 'wp-slimstat' ),
			'rolling_back' => __( 'Comparing both copies before switching back', 'wp-slimstat' ),
			'cancelling'   => __( 'Removing the unfinished copy', 'wp-slimstat' ),
			'cleaning'     => __( 'Comparing both copies before removing the one that is not used', 'wp-slimstat' ),
		);
		$phase  = 'paused' === $phase ? $state['resume_phase'] : $phase;
		$total  = (int) ( $state['total_rows'] ?? 0 ); // An estimate of the database.
		$rows   = (int) ( $state[ 'copying' === $phase ? 'completed_rows' : 'verified_rows' ] ?? 0 );
		$part   = $total > 0 ? min( 1, $rows / $total ) : 0;
		$scale  = array(
			'preparing'    => 0,
			'copying'      => 50 * $part,
			'verifying'    => 50 + 50 * $part,
			'cutting_over' => 99,
			'rolling_back' => 100 * $part,
			'cleaning'     => 100 * $part,
		);
		$text   = '';
		if ( $rows > 0 && in_array( $phase, array( 'copying', 'verifying', 'rolling_back', 'cleaning' ), true ) ) {
			/* translators: 1: rows done, 2: estimated number of rows. */
			$text = $rows < $total ? sprintf( __( '%1$s of about %2$s rows', 'wp-slimstat' ), number_format_i18n( $rows ), number_format_i18n( $total ) )
				/* translators: %s: rows done. */
				: sprintf( __( '%s rows', 'wp-slimstat' ), number_format_i18n( $rows ) );
		}
		return array(
			'running' => SiteStorage::running( $state ),
			'percent' => isset( $scale[ $phase ] ) ? min( 99, round( $scale[ $phase ], 2 ) ) : null,
			'label'   => $labels[ $phase ] ?? '',
			'rows'    => $text,
		);
	}
	/**
	 * Print the screen.
	 */
	public function renderPage(): void {
		if ( ! self::allowed() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'wp-slimstat' ), '', array( 'response' => 403 ) );
		}
		$state   = array();
		$compact = false;
		$size    = 0;
		$failure = '';
		try {
			$compact = $this->storage->compact();
			$size    = $this->storage->size();
			$state   = $this->storage->status();
		} catch ( Throwable $error ) {
			$failure = self::failure( $error );
		}
		$reasons = $this->check['reasons'] ?? array();
		$blocked = array_diff( $reasons, self::CONFIRMABLE );
		$actions = '' === $failure ? self::actions( $state, $compact ) : array();
		if ( null === $this->check || $blocked ) {
			$actions = array_diff( $actions, array( 'start' ) );
		}
		$model            = self::describe( $state, $compact, $failure, $this->check );
		$model['compact'] = $compact;
		$model['notice']  = '' !== $failure || ( 'checked' === $this->notice ) ? '' : $this->notice;
		$model['actions'] = array_values( $actions );
		$model['progress'] = SiteStorage::running( $state ) || 'paused' === ( $state['phase'] ?? '' ) ? self::progress( $state ) : null;
		$model['blocked']  = array_values( array_intersect_key( self::reasons(), array_flip( $blocked ) ) );
		$model['check']    = $this->check;
		$model['size']     = $size;
		$model['days']     = $this->days;
		$model['until']    = in_array( $state['phase'] ?? '', array( 'active', 'rolled_back' ), true ) ? $state['rollback_until'] : null;
		$model['cron']     = ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON );
		$model['details']  = self::details( $state, $compact, $size, $failure, $reasons );
		require dirname( __DIR__, 3 ) . '/admin/view/storage-optimization.php';
	}
	/**
	 * The state in one title and a few sentences.
	 *
	 * @param array      $state   Engine status.
	 * @param bool       $compact Whether the smaller layout is in use now.
	 * @param string     $failure Key of a failure to read the state, or ''.
	 * @param array|null $check   Result of the check made by this request.
	 * @return array Keys title, text and tone.
	 */
	private static function describe( array $state, bool $compact, string $failure, ?array $check ): array {
		$layout   = $compact ? __( 'Smaller layout in use', 'wp-slimstat' ) : __( 'Standard layout in use', 'wp-slimstat' );
		$standard = __( 'The standard layout stays fully supported, so nothing is wrong and there is nothing you need to do.', 'wp-slimstat' );
		if ( ! $compact && ! SiteStorage::offered() && in_array( $failure, array( '', 'unsupported' ), true ) && in_array( $state['phase'] ?? '', array( '', 'cancelled', 'complete' ), true ) ) {
			return self::status( __( 'Not available in this version', 'wp-slimstat' ), $standard );
		}
		if ( 'unsupported' === $failure ) {
			// The engine talks to MySQL through PDO; without it, the server version is not the reason.
			// A converted site is not on the standard layout, so the reassurance would be false there.
			$then = $compact ? __( 'Visits are still recorded and your reports keep working, but this page cannot change the layout until that is fixed.', 'wp-slimstat' ) : $standard;
			return self::status( __( 'Not available on this server', 'wp-slimstat' ), self::reasons()[ extension_loaded( 'pdo_mysql' ) ? 'version' : 'pdo' ] . ' ' . $then );
		}
		if ( '' !== $failure ) {
			return self::status( __( 'The state could not be read', 'wp-slimstat' ), __( 'SlimStat could not read the saved state from the analytics database. Nothing was changed. Reload this page in a few minutes. If this stays, send the details below to support and do not remove any SlimStat table.', 'wp-slimstat' ), 'error' );
		}
		if ( null !== $check ) {
			$reasons = array_diff( $check['reasons'], self::CONFIRMABLE );
			if ( ! $reasons ) {
				return self::status( __( 'Ready to start', 'wp-slimstat' ), $compact ? __( 'This site can return to the standard layout.', 'wp-slimstat' ) : __( 'This site can use the smaller layout.', 'wp-slimstat' ), 'success' );
			}
			if ( array( 'updates' ) === array_values( $reasons ) || array( 'already' ) === array_values( $reasons ) ) {
				return self::status( $layout, '' );
			}
			return in_array( 'space_low', $reasons, true ) && 1 === count( $reasons )
				? self::status( __( 'Not enough disk space', 'wp-slimstat' ), __( 'Nothing was changed.', 'wp-slimstat' ), 'warning' )
				: self::status( __( 'Not available on this site', 'wp-slimstat' ), $compact ? '' : $standard );
		}
		$phase = $state['phase'] ?? '';
		if ( SiteStorage::stopped( $state ) ) {
			return self::status( __( 'Your decision is needed', 'wp-slimstat' ), self::errors()[ $state['last_error'] ] ?? self::errors()['interrupted'], 'error' );
		}
		if ( SiteStorage::running( $state ) ) {
			return self::status(
				! empty( $state['checkpoint']['standard'] ) ? __( 'Returning to the standard layout', 'wp-slimstat' ) : __( 'Optimization in progress', 'wp-slimstat' ),
				__( 'SlimStat keeps recording visits, and your reports keep working. You can leave this page and come back: the work goes on with WordPress scheduled tasks. It is fastest while this page is open.', 'wp-slimstat' )
			);
		}
		switch ( $phase ) {
			case 'paused':
				return self::status( __( 'Paused', 'wp-slimstat' ), __( 'Your analytics are not affected. New visits are recorded, and what was copied so far is kept up to date. The unfinished copy uses disk space until you resume or cancel.', 'wp-slimstat' ), 'warning' );
			case 'active':
				return self::status( $layout, __( 'Every row was compared before the switch. The old copy is kept, so you can still go back without losing newer visits. While it is kept, it uses disk space and recording a visit takes slightly longer.', 'wp-slimstat' ), 'success' );
			case 'rolled_back':
				return self::status( __( 'Previous layout restored', 'wp-slimstat' ), __( 'Visits recorded since the first switch were kept, and data erased since then stayed erased. The other copy is not used any more, but it still uses disk space. Remove it when you are ready.', 'wp-slimstat' ), 'success' );
			case 'cancelled':
				return self::status(
					$layout,
					'space' === ( $state['cancelled_for'] ?? '' )
						? __( 'The disk of the database was almost full during the last run, so SlimStat removed the unfinished copy. Your analytics were not changed. Ask your host for more space before you try again.', 'wp-slimstat' )
						: __( 'The last run was cancelled and its unfinished copy was removed. Your analytics were not changed.', 'wp-slimstat' ),
					'space' === ( $state['cancelled_for'] ?? '' ) ? 'warning' : 'info'
				);
		}
		return self::status( $layout, $compact ? __( 'SlimStat stores the same analytics in less disk space.', 'wp-slimstat' ) : __( 'First check whether this site can use the smaller layout. The check creates a few very small empty test tables and removes them again. It does not change your analytics.', 'wp-slimstat' ) );
	}
	/**
	 * One state for the page.
	 *
	 * @param string $title Title.
	 * @param string $text  Explanation.
	 * @param string $tone  Native notice type.
	 * @return array
	 */
	private static function status( string $title, string $text, string $tone = 'info' ): array {
		return array(
			'title' => $title,
			'text'  => $text,
			'tone'  => $tone,
		);
	}
	/**
	 * Why a check can refuse, in words a site owner can act on or pass on to the host.
	 *
	 * @return array Texts by reason.
	 */
	private static function reasons(): array {
		return array(
			'version'     => __( 'The smaller layout needs MySQL 8.0.13 or newer. MariaDB and older MySQL versions cannot use it.', 'wp-slimstat' ),
			'pdo'         => __( 'The smaller layout needs the PHP extension pdo_mysql, and PHP on this server does not load it. Your host can switch it on.', 'wp-slimstat' ),
			'compression' => __( 'This database server cannot store compressed tables on its disk.', 'wp-slimstat' ),
			'innodb'      => __( 'This database server does not offer the InnoDB storage engine, which this needs.', 'wp-slimstat' ),
			'page_size'   => __( 'This database server stores data in pages larger than 16 KB, so it cannot keep compressed tables.', 'wp-slimstat' ),
			'permissions' => __( 'The database account of this site may not do everything this needs. Ask your host for the rights CREATE, ALTER, DROP, INDEX, REFERENCES, TRIGGER and LOCK TABLES on this database. When the server keeps a binary log, the host also has to switch on "log_bin_trust_function_creators".', 'wp-slimstat' ),
			'engine'      => __( 'At least one SlimStat table does not use the InnoDB engine.', 'wp-slimstat' ),
			'structure'   => __( 'A SlimStat table has columns or keys that SlimStat did not create, so it is left alone.', 'wp-slimstat' ),
			'triggers'    => __( 'Another plugin or tool added triggers to a SlimStat table.', 'wp-slimstat' ),
			'already'     => __( 'All SlimStat tables already use this layout.', 'wp-slimstat' ),
			'leftovers'   => __( 'Tables of an earlier run are still in the database; their names start with "scm_". Send the details below to support before you remove them.', 'wp-slimstat' ),
			'space_low'   => __( 'The disk of the database does not have enough free space. Ask your host for more space first.', 'wp-slimstat' ),
			'updates'     => __( 'SlimStat has a database update waiting. Finish it on the Migration screen first, then come back.', 'wp-slimstat' ),
		);
	}
	/**
	 * Why automatic work stopped, in words a site owner can act on.
	 *
	 * @return array Texts by the engine's error word.
	 */
	private static function errors(): array {
		$safe = ' ' . __( 'Your analytics are safe, and SlimStat still records visits.', 'wp-slimstat' );
		return array(
			'changed'     => __( 'Something outside this screen changed a SlimStat table while the work was going on.', 'wp-slimstat' ) . $safe,
			'mismatch'    => __( 'The two copies are not the same, so SlimStat did not go on.', 'wp-slimstat' ) . $safe,
			'space'       => __( 'The database has no free disk space left. Ask your host for more space, then try again.', 'wp-slimstat' ) . $safe,
			'permissions' => __( 'The database account of this site lost a right that this needs. Ask your host to give it back, then try again.', 'wp-slimstat' ) . $safe,
			'busy'        => __( 'The database was too busy several times in a row. Try again at a quieter time.', 'wp-slimstat' ) . $safe,
			'connection'  => __( 'The connection to the database was lost several times in a row. The database server may have restarted or run out of disk space: ask your host before you try again.', 'wp-slimstat' ) . $safe,
			'interrupted' => __( 'The same step stopped several times in a row.', 'wp-slimstat' ) . $safe,
		);
	}
	/**
	 * Facts for support. No names, addresses, SQL or visitor data.
	 *
	 * @param array    $state   Engine status.
	 * @param bool     $compact Whether the smaller layout is in use.
	 * @param int      $size    Bytes the database reports.
	 * @param string   $failure Key of a failure to read the state, or ''.
	 * @param string[] $reasons Findings of the check made by this request.
	 * @return string
	 */
	private static function details( array $state, bool $compact, int $size, string $failure, array $reasons ): string {
		$details = array(
			'slimstat'       => SLIMSTAT_ANALYTICS_VERSION,
			'wordpress'      => get_bloginfo( 'version' ),
			'php'            => PHP_VERSION,
			'database'       => MigrationService::analyticsConnection()->db_server_info(),
			'layout'         => $compact ? 'compact' : 'standard',
			'reported_bytes' => $size,
			'phase'          => $state['phase'] ?? 'none',
			'direction'      => $state ? ( empty( $state['checkpoint']['standard'] ) ? 'compact' : 'standard' ) : '',
			'check'          => implode( ', ', $reasons ),
			'read_failure'   => $failure,
			'pdo_mysql'      => extension_loaded( 'pdo_mysql' ) ? '' : 'missing',
			'time_limit'     => ini_get( 'max_execution_time' ),
			'memory_limit'   => ini_get( 'memory_limit' ),
			'wp_cron'        => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'off' : 'on',
		);
		foreach ( array( 'last_error', 'cancelled_for', 'attempts', 'batch', 'completed_rows', 'verified_rows', 'total_rows', 'rollback_days', 'rollback_until' ) as $key ) {
			$details[ $key ] = $state[ $key ] ?? '';
		}
		$lines = array();
		foreach ( $details as $key => $value ) {
			if ( '' !== $value ) {
				$lines[] = $key . ': ' . $value;
			}
		}
		return implode( "\n", $lines );
	}
	/**
	 * Remind people on SlimStat's screens when something waits for them. Reads one option.
	 */
	public function showReminder(): void {
		$screen = get_current_screen();
		if ( ! self::allowed() || ! $screen || false === strpos( $screen->id, 'slim' ) || false !== strpos( $screen->id, self::ACTION ) ) {
			return;
		}
		$open = get_option( SiteStorage::OPTION );
		if ( ! is_array( $open ) ) {
			return;
		}
		$stopped = ! empty( $open['stopped'] );
		if ( ! $stopped && in_array( $open['phase'], SiteStorage::WORKING, true ) ) {
			SiteStorage::wake();
			return;
		}
		if ( $stopped ) {
			$text = __( 'SlimStat storage optimization stopped and needs your decision. Your analytics are safe.', 'wp-slimstat' );
		} elseif ( 'rolled_back' === $open['phase'] || ( 'active' === $open['phase'] && time() >= $open['until'] ) ) {
			$text = __( 'SlimStat still keeps a second copy of your analytics from the storage optimization. You can remove it to free disk space.', 'wp-slimstat' );
		} else {
			return;
		}
		\wp_slimstat_admin::show_dismissible_notice(
			'storage',
			hash( 'sha256', $open['phase'] . '|' . $open['until'] . '|' . (int) $stopped ),
			esc_html( $text ),
			array( array( __( 'Open storage optimization', 'wp-slimstat' ), self::url(), false ) ),
			$stopped ? 'error' : 'info',
			7 * DAY_IN_SECONDS
		);
	}
	/**
	 * Read one text field and nothing else.
	 *
	 * @param array  $request Fields, not trusted.
	 * @param string $key     Name of the field.
	 * @return string
	 */
	private static function input( array $request, string $key ): string {
		return isset( $request[ $key ] ) && is_string( $request[ $key ] ) ? wp_unslash( $request[ $key ] ) : '';
	}
	/**
	 * Turn a failure into the key of a message.
	 *
	 * @param Throwable $error Failure.
	 * @return string
	 */
	private static function failure( Throwable $error ): string {
		return array(
			MySqlJournal::BUSY        => 'busy',
			MySqlJournal::UNSUPPORTED => 'unsupported',
		)[ $error->getCode() ] ?? 'failed';
	}
}
