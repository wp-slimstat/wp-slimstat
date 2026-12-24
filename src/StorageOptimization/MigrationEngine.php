<?php
/**
 * Explicit migration orchestration with durable checkpoints.
 *
 * @package SlimStat
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace SlimStat\StorageOptimization;

use PDOException;
use RuntimeException;
use Throwable;
/**
 * Explicit administrative calls only; no hooks, options, cron or activation work.
 *
 * `last_error` holds one of these words: changed, mismatch, space, permissions, busy,
 * connection, interrupted. SQL and row values never reach the administrative status.
 */
final class MigrationEngine {

	/** Automatic work gives up after this many failures of one step in a row. */
	public const ATTEMPTS = 5;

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
	/**
	 * Free bytes on the database's disk, or null when they cannot be measured.
	 *
	 * @var callable|null
	 */
	private $space;
	/**
	 * Free space a copy never uses. MySQL itself stops when a compressed table meets a full disk.
	 */
	public const RESERVE = 67108864;
	private const NEXT    = array(
		'preparing'    => 'copying',
		'copying'      => 'verifying',
		'verifying'    => 'cutting_over',
		'cutting_over' => 'active',
		'rolling_back' => 'rolled_back',
		'cancelling'   => 'cancelled',
		'cleaning'     => 'complete',
	);
	private const COPYING = array( 'preparing', 'copying', 'verifying' );
	private const OP      = array(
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
	 * @param callable|null   $space Free bytes on the database's disk, or null for each time it cannot measure them.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	public function __construct( MigrationDriver $driver, Journal $journal, ?callable $clock = null, ?callable $space = null ) {
		if ( $driver instanceof ConnectionBound || $journal instanceof ConnectionBound ) {
			if ( ! $driver instanceof ConnectionBound || ! $journal instanceof ConnectionBound || $driver->connection() !== $journal->connection() ) {
				throw new RuntimeException( 'The migration driver and journal must share one dedicated database connection.' );
			}
		}
		$this->driver  = $driver;
		$this->journal = $journal;
		$this->space   = $space;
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
		foreach ( array( 'completed_rows', 'verified_rows', 'total_rows' ) as $metric ) {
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
				if ( $state && ! in_array( $state['phase'], array( 'cancelled', 'complete' ), true ) ) {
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
						'checkpoint'    => empty( $evidence['standard'] ) ? array() : array( 'standard' => true ),
						'batch'         => 100,
						'attempts'      => 0,
						'rollback_days' => $days,
						'intent'        => null,
						'last_error'    => null,
					)
				);
			}
		);
	}
	/**
	 * Perform one bounded step for automatic work: also recovers from an interrupted one.
	 *
	 * @return array Operation result or validated state.
	 */
	public function advance(): array {
		$s = $this->read();
		if ( null !== ( $s['intent'] ?? null ) ) {
			if ( ( $s['attempts'] ?? 0 ) >= self::ATTEMPTS ) {
				return $this->status();
			}
			$this->repair( true );
		}
		return $this->continue();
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
				$free = $this->space && in_array( $phase, self::COPYING, true ) ? ( $this->space )() : null;
				if ( null !== $free && $free < self::RESERVE ) {
					return $this->giveSpaceBack( $s );
				}
				$s['intent']   = self::OP[ $phase ];
				$s['attempts'] = ( $s['attempts'] ?? 0 ) + 1;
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
					$s['attempts']   = 0;
					$s['last_error'] = null;
					return $this->save( $s );
				} catch ( Throwable $e ) {
					$s['last_error'] = self::reason( $e );
					if ( 'space' === $s['last_error'] && in_array( $phase, self::COPYING, true ) ) {
						return $this->giveSpaceBack( $s );
					}
					if ( in_array( $s['last_error'], array( 'changed', 'mismatch' ), true ) ) {
						$s['attempts'] = self::ATTEMPTS; // Trying again cannot help; a person decides.
					}
					$this->save( $s );
					throw $e;
				}
			}
		);
	}
	/**
	 * Drop the unfinished copy at once: a full disk stops the whole site, and nothing was switched.
	 *
	 * @param array $s Current state.
	 * @return array Saved state.
	 */
	private function giveSpaceBack( array $s ): array {
		return $this->save(
			array(
				'phase'         => 'cancelling',
				'cancelled_for' => 'space',
				'last_error'    => 'space',
				'intent'        => null,
				'attempts'      => 0,
			) + $s
		);
	}
	/**
	 * Name the cause of a failure without keeping the message, which can hold visitor data.
	 *
	 * @param Throwable $e Failure of one step.
	 * @return string One of the words listed on this class.
	 */
	public static function reason( Throwable $e ): string {
		if ( ! $e instanceof PDOException ) {
			return array(
				MigrationDriver::CHANGED  => 'changed',
				MigrationDriver::MISMATCH => 'mismatch',
			)[ $e->getCode() ] ?? 'interrupted';
		}
		$code = (int) ( $e->errorInfo[1] ?? 0 );
		// 3, 1026 and 1030 pass on an error of the operating system; 28 is "no space left".
		if ( in_array( $code, array( 1021, 1114, 3675 ), true ) || ( in_array( $code, array( 3, 1026, 1030 ), true ) && preg_match( '/\b28\b/', $e->getMessage() ) ) ) {
			return 'space';
		}
		foreach ( array(
			'permissions' => array( 1044, 1142, 1143, 1227, 1370, 1419 ),
			'busy'        => array( 1205, 1213, 3572 ),
			'connection'  => array( 1053, 1927, 2002, 2006, 2013 ),
		) as $reason => $codes ) {
			if ( in_array( $code, $codes, true ) ) {
				return $reason;
			}
		}
		return 'interrupted';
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
		// Round up: rounding down left a batch of 1-3 stuck there, as 3 * 1.25 still rounds to 3.
		return max( 1, min( 1000, (int) ceil( $current * $factor ) ) );
	}
	/**
	 * Pause preparation, copying or verification without disabling capture.
	 *
	 * @return array Operation result or validated state.
	 */
	public function pause(): array {
		return $this->transition( 'paused', self::COPYING, true );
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
	 * Request safe removal of redundant pre-cutover migration objects, or stop a rollback.
	 *
	 * @return array Operation result or validated state.
	 */
	public function cancel(): array {
		if ( 'rolling_back' === ( $this->read()['phase'] ?? '' ) ) {
			return $this->transition( 'active', array( 'rolling_back' ) );
		}
		return $this->transition( 'cancelling', array( 'preparing', 'copying', 'verifying', 'cutting_over', 'paused' ) );
	}
	/**
	 * Request restoration of current data. Possible for as long as the old copy exists.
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
	 * Remove an old copy that could not be compared with the live tables. Only after a person,
	 * who was told so, asked for it: without this they could never free the space.
	 *
	 * @return array Operation result or validated state.
	 * @throws RuntimeException When cleanup did not stop for that reason.
	 */
	public function forceCleanup(): array {
		return $this->locked(
			function (): array {
				$s = $this->read();
				if ( 'cleaning' !== ( $s['phase'] ?? '' ) || ! in_array( $s['last_error'], array( 'changed', 'mismatch' ), true ) ) {
					throw new RuntimeException( 'Unsafe transition; inspect or repair the current operation.' );
				}
				$s['checkpoint']['cleanup_verified'] = true;
				$s['intent']                         = null;
				$s['attempts']                       = 0;
				return $this->save( $s );
			}
		);
	}
	/**
	 * Reconcile an interrupted intent with observed physical state.
	 *
	 * @param bool $automatic Whether to keep counting failures of this step.
	 * @return array Operation result or validated state.
	 */
	public function repair( bool $automatic = false ): array {
		return $this->locked(
			function () use ( $automatic ): array {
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
				$moved           = $found['phase'] !== $s['phase'];
				$s['phase']      = $found['phase'];
				$s['checkpoint'] = $found['checkpoint'];
				if ( 'active' === $s['phase'] && ! isset( $s['rollback_until'] ) ) {
					$s['rollback_until'] = ( $this->clock )() + $s['rollback_days'] * 86400;
				}
				$s['intent'] = null;
				// The step may have died on a time or memory limit that left no message.
				$s['batch'] = max( 1, intdiv( $s['batch'], 2 ) );
				if ( ! $automatic || $moved ) {
					$s['attempts']   = 0;
					$s['last_error'] = null;
				}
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
