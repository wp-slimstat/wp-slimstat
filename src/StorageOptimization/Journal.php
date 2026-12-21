<?php

declare(strict_types=1);

namespace SlimStat\StorageOptimization;

/** @license GPL-2.0-or-later */
interface Journal
{
    /** Lock must belong to this database session and release on disconnect. */
    public function lock(): void;
    public function unlock(): void;
    public function read(): array;
    /** Atomic durable replacement, called only while holding lock. */
    public function write(array $state): void;
}
