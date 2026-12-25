<?php
/**
 * Migration journal shape and transition validation.
 *
 * @package SlimStat
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace SlimStat\StorageOptimization;

use RuntimeException;
/** Validates the durable state consumed by the engine and journal. */
final class MigrationState {

	/**
	 * Reject malformed or internally inconsistent migration state.
	 *
	 * @param array $s State or schema being validated.
	 * @param bool  $allowEmpty Whether an empty, uninitialized journal is allowed.
	 * @return array Operation result or validated state.
	 * @throws RuntimeException When operation safety or required state cannot be verified.
	 */
	public static function validate( array $s, bool $allowEmpty = false ): array {
		if ( ! $s && $allowEmpty ) {
			return array();
		}
		$operations = array(
			'preparing'    => 'prepare',
			'copying'      => 'copy',
			'verifying'    => 'verify',
			'cutting_over' => 'cutover',
			'rolling_back' => 'rollback',
			'cancelling'   => 'cancel',
			'cleaning'     => 'cleanup',
		);
		$phases     = array_merge( array_keys( $operations ), array( 'active', 'paused', 'rolled_back', 'cancelled', 'complete' ) );
		$valid      = is_string( $s['phase'] ?? null ) && in_array( $s['phase'], $phases, true ) && is_array( $s['checkpoint'] ?? null ) && is_int( $s['batch'] ?? null ) && $s['batch'] >= 1 && $s['batch'] <= 1000 && is_int( $s['rollback_days'] ?? null ) && $s['rollback_days'] >= 1 && $s['rollback_days'] <= 90 && is_int( $s['attempts'] ?? null ) && $s['attempts'] >= 0 && array_key_exists( 'intent', $s ) && ( null === $s['intent'] || ( isset( $operations[ $s['phase'] ] ) && $s['intent'] === $operations[ $s['phase'] ] ) ) && array_key_exists( 'last_error', $s ) && ( null === $s['last_error'] || is_string( $s['last_error'] ) );
		if ( ! $valid ) {
			throw new RuntimeException( 'Corrupt migration journal; preserve all tables for recovery.' );
		}
		if ( 'paused' === $s['phase'] ) {
			if ( ! in_array( $s['resume_phase'] ?? null, array( 'preparing', 'copying', 'verifying' ), true ) || null !== $s['intent'] ) {
				throw new RuntimeException( 'Invalid paused migration state.' );
			}
		} elseif ( isset( $s['resume_phase'] ) ) {
			throw new RuntimeException( 'Unexpected resume phase.' );
		}
		if ( in_array( $s['phase'], array( 'active', 'rolling_back', 'rolled_back', 'cleaning', 'complete' ), true ) && ( ! is_int( $s['rollback_until'] ?? null ) || $s['rollback_until'] <= 0 ) ) {
			throw new RuntimeException( 'Missing rollback deadline.' );
		}
		if ( isset( $s['rollback_until'] ) && ( ! is_int( $s['rollback_until'] ) || $s['rollback_until'] <= 0 ) ) {
			throw new RuntimeException( 'Invalid rollback deadline.' );
		}
		return $s;
	}
}
