<?php
/**
 * Dedicated database connection contract for storage operations.
 *
 * @package SlimStat
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace SlimStat\StorageOptimization;

use PDO;
interface ConnectionBound {

	/**
	 * Return the dedicated database session used by this component.
	 *
	 * @return PDO The dedicated database session.
	 */
	public function connection(): PDO;
}
