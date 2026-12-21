<?php
/**
 * Explicit migration orchestration with durable checkpoints.
 *
 * @package SlimStat
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace SlimStat\StorageOptimization;

use RuntimeException;
use Throwable;
/** Explicit administrative calls only; no hooks, options, cron or activation work. */
final class MigrationEngine {

	/**
	 * Bounded physical operation driver.
	 *
	 * @var MigrationDriver
	 */
	private MigrationDriver $driver;
	/**
	 * Durable operation journal.
	 *
	 * @var Journal
	 */
	private Journal $journal;
	/**
	 * Clock returning the current Unix timestamp.
	 *
	 * @var callable
	 */
	private $clock;
	private const NEXT = array(
		'preparing'    => 'copying',
		'copying'      => 'verifying',
		'verifying'    => 'cutting_over',
		'cutting_over' => 'active',
		'rolling_back' => 'rolled_back',
		'cancelling'   => 'cancelled',
		'cleaning'     => 'complete',
	);
	private const OP   = array(
		'preparing'    => 'prepare',
		'copying'      => 'copy',
		'verifying'    => 'verify',
		'cutting_over' => 'cutover',
		'rolling_back' => 'rollback',
		'cancelling'   => 'cancel',
		'cleaning'     => 'cleanup',
	);
	/**
	 * Bind the migration driver, durable journal and deadline clock.
	 *
	 * @param MigrationDriver $driver Bounded physical migration driver.
	 * @param Journal         $journal Durable journal for the same database session.
	 * @param callable|null   $clock Unix timestamp provider, or null to use the system clock.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	public function __construct( MigrationDriver $driver, Journal $journal, ?callable $clock = null ) {
		if ( $driver instanceof ConnectionBound || $journal instanceof ConnectionBound ) {
			if ( ! $driver instanceof ConnectionBound || ! $journal instanceof ConnectionBound || $driver->connection() !== $journal->connection() ) {
				throw new RuntimeException( 'The migration driver and journal must share one dedicated database connection.' );
			}
		}
		$this->driver  = $driver;
		$this->journal = $journal;
		$this->clock   = $clock ?? static function (): int {
			return time();
		};
	}
	/**
	 * Read validated state and expose available progress counters.
	 *
	 * @return array Operation result or validated state.
	 */
	public function status(): array {
		$state = $this->read();
		foreach ( array( 'completed_rows', 'total_rows' ) as $metric ) {
			if ( isset( $state['checkpoint'][ $metric ] ) ) {
				$state[ $metric ] = $state['checkpoint'][ $metric ];
			}
		}
		return $state;
	}
	/**
	 * Delegate readiness checks to the configured driver.
	 *
	 * @param array $evidence Verified server-derived capacity, backup and capability evidence.
	 * @return array Operation result or validated state.
	 */
	public function preflight( array $evidence ): array {
		return $this->driver->preflight( $evidence );
	}
	/**
	 * Create a new operation after locked readiness validation.
	 *
	 * @param array $evidence Verified server-derived capacity, backup and capability evidence.
	 * @return array Operation result or validated state.
	 */
	public function start( array $evidence ): array {
		return $this->locked(
			function () use ( $evidence ): array {
				$state = $this->read();
				if ( $state && 'cancelled' !== $state['phase'] && ! ( 'complete' === $state['phase'] && ! empty( $state['checkpoint']['cleanup_after_rollback'] ) ) ) {
					throw new RuntimeException( 'An existing operation must be recovered or completed first.' );
				}
				$check = $this->preflight( $evidence );
				if ( true !== ( $check['ready'] ?? false ) ) {
					throw new RuntimeException( 'Preflight refused; verified readiness is required.' );
				}
				$days = $evidence['rollback_days'] ?? null;
				if ( ! is_int( $days ) || $days < 1 || $days > 90 ) {
					throw new RuntimeException( 'Choose a rollback period of 1–90 days.' );
				}
				return $this->save(
					array(
						'phase'         => 'preparing',
						'checkpoint'    => array(),
						'batch'         => 100,
						'rollback_days' => $days,
						'intent'        => null,
						'last_error'    => null,
					)
				);
			}
		);
	}
	/**
	 * Perform one bounded continuation without requiring scheduled processing.
	 *
	 * @return array Operation result or validated state.
	 */
	public function continue(): array {
		return $this->locked(
			function (): array {
				$s     = $this->read();
				$phase = $s['phase'] ?? 'idle';
				if ( ! isset( self::OP[ $phase ] ) ) {
					return $s;
				}
				if ( null !== $s['intent'] ) {
					throw new RuntimeException( 'Interrupted step: run repair before continuing.' );
				}
				$s['intent'] = self::OP[ $phase ];
				$this->save( $s );
				// Persist intent BEFORE any implicit-commit DDL.
				$started = microtime( true );
				try {
					$result = $this->driver->step( $s['intent'], $s['checkpoint'], $s['batch'] );
					if ( ! isset( $result['done'], $result['checkpoint'] ) || ! is_bool( $result['done'] ) || ! is_array( $result['checkpoint'] ) ) {
						throw new RuntimeException( 'Invalid driver checkpoint.' );
					}
					$s['checkpoint'] = $result['checkpoint'];
					$s['batch']      = self::nextBatch( $s['batch'], microtime( true ) - $started );
					if ( $result['done'] ) {
						$s['phase'] = self::NEXT[ $phase ];
						if ( 'active' === $s['phase'] ) {
							$s['rollback_until'] = ( $this->clock )() + $s['rollback_days'] * 86400;
						}
					}
					$s['intent']     = null;
					$s['last_error'] = null;
					return $this->save( $s );
				} catch ( Throwable $e ) {
					// Do not store SQL or row values in administrative status.
					$s['last_error'] = 'Step interrupted; repair is required before retry.';
					$this->save( $s );
					throw $e;
				}
			}
		);
	}
	/**
	 * Adapt the next row limit using the previous step duration.
	 *
	 * @param int   $current Previous row limit.
	 * @param float $seconds Elapsed duration of the previous step.
	 * @return int Validated or bounded integer value.
	 */
	public static function nextBatch( int $current, float $seconds ): int {
		$factor = $seconds > 0.25 ? 0.5 : ( $seconds < 0.1 ? 1.25 : 1.0 );
		return max( 1, min( 1000, (int) floor( $current * $factor ) ) );
	}
	/**
	 * Pause preparation, copying or verification without disabling capture.
	 *
	 * @return array Operation result or validated state.
	 */
	public function pause(): array {
		return $this->transition( 'paused', array( 'preparing', 'copying', 'verifying' ), true );
	}
	/**
	 * Restore the phase saved by an explicit pause.
	 *
	 * @return array Operation result or validated state.
	 */
	public function resume(): array {
		return $this->locked(
			function (): array {
				$s = $this->read();
				if ( 'paused' !== ( $s['phase'] ?? '' ) ) {
					throw new RuntimeException( 'Operation is not paused.' );
				}
				$s['phase'] = $s['resume_phase'];
				unset( $s['resume_phase'] );
				return $this->save( $s );
			}
		);
	}
	/**
	 * Request safe removal of redundant pre-cutover migration objects.
	 *
	 * @return array Operation result or validated state.
	 */
	public function cancel(): array {
		return $this->transition( 'cancelling', array( 'preparing', 'copying', 'verifying', 'paused' ) );
	}
	/**
	 * Request restoration of current data within the rollback period.
	 *
	 * @return array Operation result or validated state.
	 */
	public function rollback(): array {
		return $this->transition( 'rolling_back', array( 'active' ) );
	}
	/**
	 * Request removal of verified redundant recovery objects.
	 *
	 * @return array Operation result or validated state.
	 */
	public function cleanup(): array {
		return $this->transition( 'cleaning', array( 'active', 'rolled_back' ) );
	}
	/**
	 * Reconcile an interrupted intent with observed physical state.
	 *
	 * @return array Operation result or validated state.
	 */
	public function repair(): array {
		return $this->locked(
			function (): array {
				$s = $this->read();
				if ( ! $s || null === $s['intent'] ) {
					return $s;
				}
				$found   = $this->driver->recover( $s );
				$allowed = array( $s['phase'], self::NEXT[ $s['phase'] ] ?? $s['phase'] );
				if ( 'cutting_over' === $s['phase'] ) {
					$allowed[] = 'verifying';
				}
				if ( ! in_array( $found['phase'] ?? null, $allowed, true ) || ! is_array( $found['checkpoint'] ?? null ) ) {
					throw new RuntimeException( 'Physical state is ambiguous; preserve all tables for manual recovery.' );
				}
				$s['phase']      = $found['phase'];
				$s['checkpoint'] = $found['checkpoint'];
				if ( 'active' === $s['phase'] && ! isset( $s['rollback_until'] ) ) {
					$s['rollback_until'] = ( $this->clock )() + $s['rollback_days'] * 86400;
				}
				$s['intent']     = null;
				$s['last_error'] = null;
				return $this->save( $s );
			}
		);
	}
	/**
	 * Validate and persist an explicit phase transition.
	 *
	 * @param string $to Requested destination phase.
	 * @param array  $from Permitted source phases.
	 * @param bool   $pause Whether to retain the current phase for resumption.
	 * @return array Operation result or validated state.
	 */
	private function transition( string $to, array $from, bool $pause = false ): array {
		return $this->locked(
			function () use ( $to, $from, $pause ): array {
				$s = $this->read();
				if ( ! in_array( $s['phase'] ?? '', $from, true ) || null !== $s['intent'] ) {
					throw new RuntimeException( 'Unsafe transition; inspect or repair the current operation.' );
				}
				$now = ( $this->clock )();
				if ( 'rolling_back' === $to && $now >= $s['rollback_until'] ) {
					throw new RuntimeException( 'Rollback period has expired.' );
				}
				if ( 'cleaning' === $to && 'rolled_back' !== $s['phase'] && $now < $s['rollback_until'] ) {
					throw new RuntimeException( 'Rollback period has not expired.' );
				}
				if ( 'cleaning' === $to && 'rolled_back' === $s['phase'] ) {
					$s['checkpoint']['cleanup_after_rollback'] = true;
				}
				if ( $pause ) {
					$s['resume_phase'] = $s['phase'];
				} else {
					unset( $s['resume_phase'] );
				}
				$s['phase'] = $to;
				return $this->save( $s );
			}
		);
	}
	/**
	 * Read and validate the durable journal.
	 *
	 * @return array Operation result or validated state.
	 */
	private function read(): array {
		return MigrationState::validate( $this->journal->read(), true );
	}
	/**
	 * Validate and durably save the next state.
	 *
	 * @param array $state Durable migration state.
	 * @return array Operation result or validated state.
	 */
	private function save( array $state ): array {
		MigrationState::validate( $state );
		$this->journal->write( $state );
		return $state;
	}
	/**
	 * Run an operation under the journal lock and always release it.
	 *
	 * @param callable $callback Operation to run under the journal lock.
	 * @return array Operation result or validated state.
	 */
	private function locked( callable $callback ): array {
		$this->journal->lock();
		try {
			return $callback();
		} finally {
			$this->journal->unlock();
		}
	}
}
