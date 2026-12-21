<?php
/**
 * Bounded physical migration and recovery contract.
 *
 * @package SlimStat
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace SlimStat\StorageOptimization;

/**
 * A qualified driver must make each step retryable after loss of the connection.
 * No production driver is supplied until live FK/cascade and reverse capture are qualified.
 */
interface MigrationDriver {

	/**
	 * Inspect server and schema readiness using verified host evidence.
	 *
	 * @param array $evidence Verified server-derived capacity, backup and capability evidence.
	 * @return array Operation result or validated state.
	 */
	public function preflight( array $evidence ): array;
	/**
	 * Execute one bounded operation with continuous capture and safe retry.
	 *
	 * Execute ONE bounded operation. Return ['done'=>bool, 'checkpoint'=>array].
	 * prepare: establish capture before reading data; copy: advance a durable cursor;
	 * verify: exact columns, keys, FKs, sequences and values under a write fence;
	 * cutover: atomic group rename with continuous forward AND reverse capture;
	 * rollback: verify and switch including all later writes/erasures;
	 * cancel: remove only redundant objects, preserving authoritative data;
	 * cleanup: end reverse capture and remove only verified redundant objects.
	 * Inspect physical objects on EVERY retry: journal intent precedes implicit-commit DDL.
	 * Pausing must never disable change capture or privacy propagation.
	 *
	 * @param string $operation Physical operation name.
	 * @param array  $checkpoint Opaque checkpoint returned by the driver.
	 * @param int    $rowLimit Maximum rows permitted for this step.
	 * @return array Operation result or validated state.
	 */
	public function step( string $operation, array $checkpoint, int $rowLimit ): array;
	/**
	 * Inspect physical state and return a safe recovery phase and checkpoint.
	 *
	 * @param array $state Durable migration state.
	 * @return array Operation result or validated state.
	 */
	public function recover( array $state ): array;
}
