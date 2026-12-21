<?php
/** @license GPL-2.0-or-later */
namespace SlimStat\Services\Admin;

use SlimStat\StorageOptimization\MigrationEngine;

/** An explicit, site-scoped screen; registering it does not inspect or change analytics. */
final class StorageOptimization {
	private $engine;
	private $qualified;
	private $evidence;
	private $preflight;
	private $rollbackDays = 7;
	private $notice = '';
	private const ACTION = 'slimstat_storage_optimization';

	/** The integrator supplies qualified server evidence, never fields copied from a request. */
	public function __construct( ?MigrationEngine $engine = null, bool $qualified = false, ?callable $evidence = null ) {
		$this->engine = $engine;
		$this->qualified = $qualified && null !== $engine && null !== $evidence;
		$this->evidence = $evidence;
	}

	public function hooks(): void {
		add_action( 'admin_menu', [ $this, 'registerPage' ], 20 );
	}

	public function registerPage(): void {
		if ( ! self::allowed() ) { return; }
		$parent = empty( \wp_slimstat_admin::$main_menu_slug ) ? 'slimview1' : \wp_slimstat_admin::$main_menu_slug;
		$hook = add_submenu_page( $parent, __( 'Storage optimization', 'wp-slimstat' ), __( 'Storage optimization', 'wp-slimstat' ), 'manage_options', self::ACTION, [ $this, 'renderPage' ] );
		add_action( 'load-' . $hook, [ $this, 'handleRequest' ] );
	}

	private static function allowed(): bool {
		return current_user_can( 'manage_options' ) && ! is_network_admin();
	}

	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::ACTION );
	}

	/** Readiness results are request-local. Mutations redirect so a reload cannot repeat them. */
	public function handleRequest(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { return; }
		$result = $this->perform( $_POST, 'POST' );
		if ( 'preflight' === $result ) { return; }
		wp_safe_redirect( self::url() . '&storage_result=' . rawurlencode( $result ) );
		exit;
	}

	/** Validate authorization and the current journal before dispatching one engine operation. */
	public function perform( array $request, string $method ): string {
		if ( ! self::allowed() ) { return 'forbidden'; }
		if ( 'POST' !== $method || ! wp_verify_nonce( self::input( $request, '_wpnonce' ), self::ACTION ) ) { return 'invalid_request'; }
		$action = self::input( $request, 'storage_action' );
		if ( $action !== sanitize_key( $action ) || ! $this->qualified ) { return 'unavailable'; }
		try {
			$status = $this->engine->status();
			if ( ! in_array( $action, $this->actions( $status ), true ) ) { return 'unavailable'; }
			if ( in_array( $action, [ 'preflight', 'start', 'cleanup', 'cancel', 'rollback' ], true ) && '1' !== self::input( $request, 'confirm_' . $action ) ) {
				return 'confirmation_required';
			}
			if ( in_array( $action, [ 'preflight', 'start' ], true ) ) {
				$days = self::input( $request, 'rollback_days' );
				if ( ! preg_match( '/^(?:[1-9]|[1-8][0-9]|90)$/D', $days ) ) { return 'invalid_period'; }
				$evidence = call_user_func( $this->evidence );
				if ( ! is_array( $evidence ) ) { return 'unavailable'; }
				$evidence['backup_confirmed'] = '1' === self::input( $request, 'confirm_start' );
				$evidence['rollback_days'] = (int) $days;
				if ( 'preflight' === $action ) {
					$this->preflight = $this->engine->preflight( $evidence );
					$this->rollbackDays = (int) $days;
					return 'preflight';
				}
				$this->engine->start( $evidence ); // The engine repeats preflight under its operation lock.
			} else {
				$this->engine->$action();
			}
			return 'updated';
		} catch ( \Throwable $error ) {
			// Engine exceptions may contain SQL, credentials or visitor data.
			return 'operation_failed';
		}
	}

	private static function input( array $request, string $key ): string {
		return isset( $request[ $key ] ) && is_string( $request[ $key ] ) ? wp_unslash( $request[ $key ] ) : '';
	}

	/** Mirror the engine's legal transitions; it rechecks them while holding the journal lock. */
	private function actions( array $status ): array {
		if ( ! $this->qualified ) { return []; }
		if ( ! $status ) { return [ 'preflight', 'start' ]; }
		if ( ! empty( $status['intent'] ) ) { return [ 'repair' ]; }
		switch ( $status['phase'] ?? '' ) {
			case 'preparing': case 'copying': case 'verifying': return [ 'continue', 'pause', 'cancel' ];
			case 'paused': return [ 'resume', 'cancel' ];
			case 'cutting_over': case 'rolling_back': case 'cancelling': case 'cleaning': return [ 'continue' ];
			case 'rolled_back': return [ 'cleanup' ];
			case 'cancelled': return [ 'preflight', 'start' ];
			case 'complete': return ! empty( $status['checkpoint']['cleanup_after_rollback'] ) ? [ 'preflight', 'start' ] : [];
			case 'active':
				$until = self::number( $status['rollback_until'] ?? null );
				return null === $until ? [] : ( time() < $until ? [ 'rollback' ] : [ 'cleanup' ] );
			default: return [];
		}
	}

	public function renderPage(): void {
		if ( ! self::allowed() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'wp-slimstat' ), '', [ 'response' => 403 ] );
		}
		$status = [];
		try { $status = $this->engine ? $this->engine->status() : []; }
		catch ( \Throwable $error ) { $this->notice = 'operation_failed'; }
		$actions = '' === $this->notice ? $this->actions( $status ) : [];
		$phases = [ 'preparing' => 'copying', 'copying' => 'copying', 'verifying' => 'verifying', 'cutting_over' => 'verifying', 'active' => 'optimized', 'complete' => empty( $status['checkpoint']['cleanup_after_rollback'] ) ? 'optimized' : 'restored', 'paused' => 'paused', 'rolling_back' => 'rollback', 'rolled_back' => 'restored', 'cancelling' => 'rollback', 'cancelled' => 'restored', 'cleaning' => 'cleaning' ];
		$state = $status ? ( $phases[ $status['phase'] ?? '' ] ?? 'unsupported' ) : ( $this->qualified ? 'available' : 'unsupported' );
		if ( ! empty( $status['intent'] ) ) { $state = 'repair'; }
		if ( ! empty( $status['last_error'] ) || $this->notice ) { $state = 'failed-recoverable'; }
		if ( null !== $this->preflight && in_array( 'preflight', $actions, true ) ) { $state = true === ( $this->preflight['ready'] ?? false ) ? 'ready' : 'unsupported'; }
		$model = self::presentation( [
			'state' => $state,
			'completed_rows' => $status['completed_rows'] ?? null,
			'total_rows' => $status['total_rows'] ?? null,
			'required_headroom_bytes' => $this->preflight['required_bytes'] ?? null,
			'available_headroom_bytes' => $this->preflight['available_bytes'] ?? null,
		] );
		$model['actions'] = $actions;
		$model['qualified'] = $this->qualified;
		$model['can_start'] = 'ready' === $state;
		$model['notice'] = $this->notice ?: sanitize_key( self::input( $_GET, 'storage_result' ) );
		$model['rollback_until'] = self::number( $status['rollback_until'] ?? null );
		$model['rollback_days'] = $status['rollback_days'] ?? $this->rollbackDays;
		require dirname( __DIR__, 3 ) . '/admin/view/storage-optimization.php';
	}

	/** Only allowlisted fields leave the engine boundary, including the copyable diagnostic text. */
	public static function presentation( array $snapshot ): array {
		$states = [
			'standard' => [ __( 'Standard storage', 'wp-slimstat' ), __( 'Your existing storage remains in use. Optimization is optional.', 'wp-slimstat' ) ],
			'available' => [ __( 'Optimization available', 'wp-slimstat' ), __( 'Review your backup and run the readiness check before starting.', 'wp-slimstat' ) ],
			'checking' => [ __( 'Checking readiness', 'wp-slimstat' ), __( 'Readiness is being checked. No copy progress is available yet.', 'wp-slimstat' ) ],
			'ready' => [ __( 'Ready for review', 'wp-slimstat' ), __( 'The readiness check passed. Starting requires your backup confirmation and another server check.', 'wp-slimstat' ) ],
			'insufficient' => [ __( 'Insufficient space', 'wp-slimstat' ), __( 'Do not start. Ask your host to provide enough database capacity, then check readiness again.', 'wp-slimstat' ) ],
			'unsupported' => [ __( 'Optimization unavailable', 'wp-slimstat' ), __( 'Required safety or server support could not be confirmed. Keep the existing storage and review diagnostics with support.', 'wp-slimstat' ) ],
			'copying' => [ __( 'Copying data', 'wp-slimstat' ), __( 'Each continuation performs one bounded step. Copy completion alone does not mean verification or switching is complete.', 'wp-slimstat' ) ],
			'paused' => [ __( 'Paused', 'wp-slimstat' ), __( 'The operation is paused. Resume only after resolving the reason for the pause.', 'wp-slimstat' ) ],
			'verifying' => [ __( 'Verifying and switching storage', 'wp-slimstat' ), __( 'Data and storage safety must be verified before optimized storage becomes active.', 'wp-slimstat' ) ],
			'optimized' => [ __( 'Optimized storage', 'wp-slimstat' ), __( 'Optimized storage is active. Retained recovery data may still use space. Savings depend on this site.', 'wp-slimstat' ) ],
			'cleaning' => [ __( 'Removing recovery copy', 'wp-slimstat' ), __( 'Only the verified redundant copy is being removed. Current analytics remain in use.', 'wp-slimstat' ) ],
			'failed-recoverable' => [ __( 'Operation needs attention', 'wp-slimstat' ), __( 'The operation or status check failed. Preserve all tables, refresh the status, and use repair if offered. Do not start a second copy.', 'wp-slimstat' ) ],
			'rollback' => [ __( 'Restoring or cancelling', 'wp-slimstat' ), __( 'Continue the recovery operation until the engine confirms the authoritative storage is safe.', 'wp-slimstat' ) ],
			'restored' => [ __( 'Standard storage restored', 'wp-slimstat' ), __( 'The recovery operation completed. Review reports and tracking before making further changes.', 'wp-slimstat' ) ],
			'repair' => [ __( 'Repair required', 'wp-slimstat' ), __( 'A step was interrupted. Repair inspects the actual storage before another step can run. If it cannot confirm safety, contact support.', 'wp-slimstat' ) ],
		];
		$state = is_string( $snapshot['state'] ?? null ) && isset( $states[ $snapshot['state'] ] ) ? $snapshot['state'] : 'unsupported';
		$model = [ 'state' => $state, 'label' => $states[ $state ][0], 'description' => $states[ $state ][1] ];
		foreach ( [ 'completed_rows', 'total_rows', 'source_bytes', 'estimated_compact_bytes', 'required_headroom_bytes', 'available_headroom_bytes' ] as $key ) {
			$model[ $key ] = self::number( $snapshot[ $key ] ?? null );
		}
		$model['percent'] = null;
		if ( null !== $model['completed_rows'] && null !== $model['total_rows'] && $model['total_rows'] > 0 && $model['completed_rows'] <= $model['total_rows'] ) {
			$model['percent'] = (int) floor( 100 * ( $model['completed_rows'] / $model['total_rows'] ) );
		}
		$model['diagnostics'] = wp_json_encode( [ 'format' => 1, 'state' => $state, 'completed_rows' => $model['completed_rows'], 'total_rows' => $model['total_rows'] ], JSON_PRETTY_PRINT );
		return $model;
	}

	private static function number( $value ): ?int {
		return is_int( $value ) && $value >= 0 ? $value : null;
	}
}
