<?php

declare(strict_types=1);

namespace SlimStat\StorageOptimization;

use PDO;
/** @license GPL-2.0-or-later */
interface ConnectionBound
{
    public function connection(): PDO;
}
