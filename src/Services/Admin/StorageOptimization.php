<?php
/**
 * Optional storage administration screen and guarded actions.
 *
 * @package SlimStat
 * @license GPL-2.0-or-later
 */

namespace SlimStat\Services\Admin;

use SlimStat\StorageOptimization\MigrationEngine;

/** An explicit, site-scoped screen; registering it does not inspect or change analytics. */
final class StorageOptimization {
	/**
	 * Qualified migration engine, when supplied.
	 *
	 * @var MigrationEngine|null
	 */
	private $engine;
	/**
	 * Whether the integration has verified its engine and evidence provider.
	 *
	 * @var bool
	 */
	private $qualified;
	/**
	 * Server evidence provider; request fields cannot replace its results.
	 *
	 * @var callable|null
	 */
	private $evidence;
	/**
	 * Readiness result for the current request.
	 *
	 * @var array|null
	 */
	private $preflight;
	/**
	 * Selected rollback availability period in days.
	 *
	 * @var int
	 */
	private $rollback_days = 7;
	/**
	 * Allowlisted status notice key.
	 *
	 * @var string
	 */
	private $notice      = '';
	private const ACTION = 'slimstat_storage_optimization';

	/**
	 * Accept qualified server evidence without reading or changing the database.
	 *
	 * @param MigrationEngine|null $engine Qualified migration engine, or null for the informational screen.
	 * @param bool                 $qualified Whether the deployment has qualified this integration.
	 * @param callable|null        $evidence Verified server evidence, or its provider for the admin constructor.
	 */
	public function __construct( ?MigrationEngine $engine = null, bool $qualified = false, ?callable $evidence = null ) {
		$this->engine    = $engine;
		$this->qualified = $qualified && null !== $engine && null !== $evidence;
		$this->evidence  = $evidence;
	}

	/**
	 * Register the site administration menu callback.
	 */
	public function hooks(): void {
		add_action( 'admin_menu', array( $this, 'registerPage' ), 20 );
	}

	/**
	 * Add the optional storage screen for authorized site administrators.
	 */
	public function registerPage(): void {
		if ( ! self::allowed() ) {
			return;
		}
		$parent = empty( \wp_slimstat_admin::$main_menu_slug ) ? 'slimview1' : \wp_slimstat_admin::$main_menu_slug;
		$hook   = add_submenu_page( $parent, __( 'Storage optimization', 'wp-slimstat' ), __( 'Storage optimization', 'wp-slimstat' ), 'manage_options', self::ACTION, array( $this, 'renderPage' ) );
		add_action( 'load-' . $hook, array( $this, 'handleRequest' ) );
	}

	/**
	 * Check the site-scoped administration capability.
	 *
	 * @return bool Whether the requested condition holds.
	 */
	private static function allowed(): bool {
		return current_user_can( 'manage_options' ) && ! is_network_admin();
	}

	/**
	 * Return the storage administration screen URL.
	 *
	 * @return string Validated or constructed text.
	 */
	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::ACTION );
	}

	/**
	 * Dispatch one explicit POST operation and prevent accidental resubmission.
	 */
	public function handleRequest(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			return;
		}
		$result = $this->perform( $_POST, 'POST' );
		if ( 'preflight' === $result ) {
			return;
		}
		wp_safe_redirect( self::url() . '&storage_result=' . rawurlencode( $result ) );
		exit;
	}

	/**
	 * Validate authorization and journal state before dispatching one operation.
	 *
	 * @param array  $request Untrusted request fields to validate before dispatch.
	 * @param string $method HTTP method supplied by the request handler.
	 * @return string Validated or constructed text.
	 */
	public function perform( array $request, string $method ): string {
		if ( ! self::allowed() ) {
			return 'forbidden';
		}
		if ( 'POST' !== $method || ! wp_verify_nonce( self::input( $request, '_wpnonce' ), self::ACTION ) ) {
			return 'invalid_request';
		}
		$action = self::input( $request, 'storage_action' );
		if ( $action !== sanitize_key( $action ) || ! $this->qualified ) {
			return 'unavailable';
		}
		try {
			$status = $this->engine->status();
			if ( ! in_array( $action, $this->actions( $status ), true ) ) {
				return 'unavailable';
			}
			if ( in_array( $action, array( 'preflight', 'start', 'cleanup', 'cancel', 'rollback' ), true ) && '1' !== self::input( $request, 'confirm_' . $action ) ) {
				return 'confirmation_required';
			}
			if ( in_array( $action, array( 'preflight', 'start' ), true ) ) {
				$days = self::input( $request, 'rollback_days' );
				if ( ! preg_match( '/^(?:[1-9]|[1-8][0-9]|90)$/D', $days ) ) {
					return 'invalid_period';
				}
				$evidence = call_user_func( $this->evidence );
				if ( ! is_array( $evidence ) ) {
					return 'unavailable';
				}
				$evidence['backup_confirmed'] = '1' === self::input( $request, 'confirm_start' );
				$evidence['rollback_days']    = (int) $days;
				if ( 'preflight' === $action ) {
					$this->preflight     = $this->engine->preflight( $evidence );
					$this->rollback_days = (int) $days;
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

	/**
	 * Read one scalar request value and remove WordPress slashes.
	 *
	 * @param array  $request Untrusted request fields to validate before dispatch.
	 * @param string $key Requested field name.
	 * @return string Validated or constructed text.
	 */
	private static function input( array $request, string $key ): string {
		return isset( $request[ $key ] ) && is_string( $request[ $key ] ) ? wp_unslash( $request[ $key ] ) : '';
	}

	/**
	 * Determine the actions allowed by the current journal state.
	 *
	 * @param array $status Validated journal state.
	 * @return array Operation result or validated state.
	 */
	private function actions( array $status ): array {
		if ( ! $this->qualified ) {
			return array();
		}
		if ( ! $status ) {
			return array( 'preflight', 'start' );
		}
		if ( ! empty( $status['intent'] ) ) {
			return array( 'repair' );
		}
		switch ( $status['phase'] ?? '' ) {
			case 'preparing':
			case 'copying':
			case 'verifying':
				return array( 'continue', 'pause', 'cancel' );
			case 'paused':
				return array( 'resume', 'cancel' );
			case 'cutting_over':
			case 'rolling_back':
			case 'cancelling':
			case 'cleaning':
				return array( 'continue' );
			case 'rolled_back':
				return array( 'cleanup' );
			case 'cancelled':
				return array( 'preflight', 'start' );
			case 'complete':
				return ! empty( $status['checkpoint']['cleanup_after_rollback'] ) ? array( 'preflight', 'start' ) : array();
			case 'active':
				$until = self::number( $status['rollback_until'] ?? null );
				return null === $until ? array() : ( time() < $until ? array( 'rollback' ) : array( 'cleanup' ) );
			default:
				return array();
		}
	}

	/**
	 * Render the storage screen without exposing raw engine errors.
	 */
	public function renderPage(): void {
		if ( ! self::allowed() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'wp-slimstat' ), '', array( 'response' => 403 ) );
		}
		$status = array();
		try {
			$status = $this->engine ? $this->engine->status() : array(); } catch ( \Throwable $error ) {
			$this->notice = 'operation_failed';
			}
			$actions = '' === $this->notice ? $this->actions( $status ) : array();
			$phases  = array(
				'preparing'    => 'copying',
				'copying'      => 'copying',
				'verifying'    => 'verifying',
				'cutting_over' => 'verifying',
				'active'       => 'optimized',
				'complete'     => empty( $status['checkpoint']['cleanup_after_rollback'] ) ? 'optimized' : 'restored',
				'paused'       => 'paused',
				'rolling_back' => 'rollback',
				'rolled_back'  => 'restored',
				'cancelling'   => 'rollback',
				'cancelled'    => 'restored',
				'cleaning'     => 'cleaning',
			);
			$state   = $status ? ( $phases[ $status['phase'] ?? '' ] ?? 'unsupported' ) : ( $this->qualified ? 'available' : 'unsupported' );
			if ( ! empty( $status['intent'] ) ) {
				$state = 'repair';
			}
			if ( ! empty( $status['last_error'] ) || $this->notice ) {
				$state = 'failed-recoverable';
			}
			if ( null !== $this->preflight && in_array( 'preflight', $actions, true ) ) {
				$state = true === ( $this->preflight['ready'] ?? false ) ? 'ready' : 'unsupported';
			}
			$model               = self::presentation(
				array(
					'state'                    => $state,
					'completed_rows'           => $status['completed_rows'] ?? null,
					'total_rows'               => $status['total_rows'] ?? null,
					'required_headroom_bytes'  => $this->preflight['required_bytes'] ?? null,
					'available_headroom_bytes' => $this->preflight['available_bytes'] ?? null,
				)
			);
		$model['actions']        = $actions;
		$model['qualified']      = $this->qualified;
		$model['can_start']      = 'ready' === $state;
		$model['notice']         = $this->notice ? $this->notice : sanitize_key( self::input( $_GET, 'storage_result' ) );
		$model['rollback_until'] = self::number( $status['rollback_until'] ?? null );
		$model['rollback_days']  = $status['rollback_days'] ?? $this->rollback_days;
		require dirname( __DIR__, 3 ) . '/admin/view/storage-optimization.php';
	}

	/**
	 * Build a display model using only allowlisted diagnostic fields.
	 *
	 * @param array $snapshot Allowlisted metrics and state for presentation.
	 * @return array Operation result or validated state.
	 */
	public static function presentation( array $snapshot ): array {
		$states = array(
			'standard'           => array( __( 'Standard storage', 'wp-slimstat' ), __( 'Your existing storage remains in use. Optimization is optional.', 'wp-slimstat' ) ),
			'available'          => array( __( 'Optimization available', 'wp-slimstat' ), __( 'Review your backup and run the readiness check before starting.', 'wp-slimstat' ) ),
			'checking'           => array( __( 'Checking readiness', 'wp-slimstat' ), __( 'Readiness is being checked. No copy progress is available yet.', 'wp-slimstat' ) ),
			'ready'              => array( __( 'Ready for review', 'wp-slimstat' ), __( 'The readiness check passed. Starting requires your backup confirmation and another server check.', 'wp-slimstat' ) ),
			'insufficient'       => array( __( 'Insufficient space', 'wp-slimstat' ), __( 'Do not start. Ask your host to provide enough database capacity, then check readiness again.', 'wp-slimstat' ) ),
			'unsupported'        => array( __( 'Optimization unavailable', 'wp-slimstat' ), __( 'Required safety or server support could not be confirmed. Keep the existing storage and review diagnostics with support.', 'wp-slimstat' ) ),
			'copying'            => array( __( 'Copying data', 'wp-slimstat' ), __( 'Each continuation performs one bounded step. Copy completion alone does not mean verification or switching is complete.', 'wp-slimstat' ) ),
			'paused'             => array( __( 'Paused', 'wp-slimstat' ), __( 'The operation is paused. Resume only after resolving the reason for the pause.', 'wp-slimstat' ) ),
			'verifying'          => array( __( 'Verifying and switching storage', 'wp-slimstat' ), __( 'Data and storage safety must be verified before optimized storage becomes active.', 'wp-slimstat' ) ),
			'optimized'          => array( __( 'Optimized storage', 'wp-slimstat' ), __( 'Optimized storage is active. Retained recovery data may still use space. Savings depend on this site.', 'wp-slimstat' ) ),
			'cleaning'           => array( __( 'Removing recovery copy', 'wp-slimstat' ), __( 'Only the verified redundant copy is being removed. Current analytics remain in use.', 'wp-slimstat' ) ),
			'failed-recoverable' => array( __( 'Operation needs attention', 'wp-slimstat' ), __( 'The operation or status check failed. Preserve all tables, refresh the status, and use repair if offered. Do not start a second copy.', 'wp-slimstat' ) ),
			'rollback'           => array( __( 'Restoring or cancelling', 'wp-slimstat' ), __( 'Continue the recovery operation until the engine confirms the authoritative storage is safe.', 'wp-slimstat' ) ),
			'restored'           => array( __( 'Standard storage restored', 'wp-slimstat' ), __( 'The recovery operation completed. Review reports and tracking before making further changes.', 'wp-slimstat' ) ),
			'repair'             => array( __( 'Repair required', 'wp-slimstat' ), __( 'A step was interrupted. Repair inspects the actual storage before another step can run. If it cannot confirm safety, contact support.', 'wp-slimstat' ) ),
		);
		$state  = is_string( $snapshot['state'] ?? null ) && isset( $states[ $snapshot['state'] ] ) ? $snapshot['state'] : 'unsupported';
		$model  = array(
			'state'       => $state,
			'label'       => $states[ $state ][0],
			'description' => $states[ $state ][1],
		);
		foreach ( array( 'completed_rows', 'total_rows', 'source_bytes', 'estimated_compact_bytes', 'required_headroom_bytes', 'available_headroom_bytes' ) as $key ) {
			$model[ $key ] = self::number( $snapshot[ $key ] ?? null );
		}
		$model['percent'] = null;
		if ( null !== $model['completed_rows'] && null !== $model['total_rows'] && $model['total_rows'] > 0 && $model['completed_rows'] <= $model['total_rows'] ) {
			$model['percent'] = (int) floor( 100 * ( $model['completed_rows'] / $model['total_rows'] ) );
		}
		$model['diagnostics'] = wp_json_encode(
			array(
				'format'         => 1,
				'state'          => $state,
				'completed_rows' => $model['completed_rows'],
				'total_rows'     => $model['total_rows'],
			),
			JSON_PRETTY_PRINT
		);
		return $model;
	}

	/**
	 * Accept only a nonnegative integer for display metrics.
	 *
	 * @param mixed $value Untrusted metric to validate.
	 * @return int|null Nonnegative integer, or null when unavailable.
	 */
	private static function number( $value ): ?int {
		return is_int( $value ) && $value >= 0 ? $value : null;
	}
}
