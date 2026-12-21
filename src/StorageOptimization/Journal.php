<?php
/**
 * Durable migration journal contract.
 *
 * @package SlimStat
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace SlimStat\StorageOptimization;

interface Journal {

	/**
	 * Acquire a session-bound lock that releases on disconnection.
	 */
	public function lock(): void;
	/**
	 * Release this journal operation lock.
	 */
	public function unlock(): void;
	/**
	 * Read durable state without creating migration storage.
	 *
	 * @return array Operation result or validated state.
	 */
	public function read(): array;
	/**
	 * Atomically replace durable state while holding the operation lock.
	 *
	 * @param array $state Durable migration state.
	 */
	public function write( array $state ): void;
}
