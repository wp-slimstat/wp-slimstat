<?php

declare(strict_types=1);

namespace SlimStat\StorageOptimization;

/**
 * A qualified driver must make each step retryable after loss of the connection.
 * No production driver is supplied until live FK/cascade and reverse capture are qualified.
 */
/** @license GPL-2.0-or-later */
interface MigrationDriver
{
    /** Read actual server/schema state. Return ['ready'=>bool, 'reasons'=>string[]]. */
    public function preflight(array $evidence): array;
    /**
     * Execute ONE bounded operation. Return ['done'=>bool, 'checkpoint'=>array].
     * prepare: establish capture before reading data; copy: advance a durable cursor;
     * verify: exact columns, keys, FKs, sequences and values under a write fence;
     * cutover: atomic group rename with continuous forward AND reverse capture;
     * rollback: verify and switch including all later writes/erasures;
     * cancel: remove only redundant objects, preserving authoritative data;
     * cleanup: end reverse capture and remove only verified redundant objects.
     * Inspect physical objects on EVERY retry: journal intent precedes implicit-commit DDL.
     * Pausing must never disable change capture or privacy propagation.
     */
    public function step(string $operation, array $checkpoint, int $rowLimit): array;
    /** Inspect, never guess after DDL failure. Return a durable safe phase/checkpoint. */
    public function recover(array $state): array;
}
