<?php

declare(strict_types=1);

namespace SlimStat\StorageOptimization;

use RuntimeException;
/** @license GPL-2.0-or-later */
final class MigrationState
{
    public static function validate(array $s, bool $allowEmpty = false): array
    {
        if (!$s && $allowEmpty) {
            return [];
        }
        $operations = ['preparing' => 'prepare', 'copying' => 'copy', 'verifying' => 'verify', 'cutting_over' => 'cutover', 'rolling_back' => 'rollback', 'cancelling' => 'cancel', 'cleaning' => 'cleanup'];
        $phases = array_merge(array_keys($operations), ['active', 'paused', 'rolled_back', 'cancelled', 'complete']);
        $valid = is_string($s['phase'] ?? null) && in_array($s['phase'], $phases, true) && is_array($s['checkpoint'] ?? null) && is_int($s['batch'] ?? null) && $s['batch'] >= 1 && $s['batch'] <= 1000 && is_int($s['rollback_days'] ?? null) && $s['rollback_days'] >= 1 && $s['rollback_days'] <= 90 && array_key_exists('intent', $s) && ($s['intent'] === null || isset($operations[$s['phase']]) && $s['intent'] === $operations[$s['phase']]) && array_key_exists('last_error', $s) && ($s['last_error'] === null || is_string($s['last_error']));
        if (!$valid) {
            throw new RuntimeException('Corrupt migration journal; preserve all tables for recovery.');
        }
        if ($s['phase'] === 'paused') {
            if (!in_array($s['resume_phase'] ?? null, ['preparing', 'copying', 'verifying'], true) || $s['intent'] !== null) {
                throw new RuntimeException('Invalid paused migration state.');
            }
        } elseif (isset($s['resume_phase'])) {
            throw new RuntimeException('Unexpected resume phase.');
        }
        if (in_array($s['phase'], ['active', 'rolling_back', 'rolled_back', 'cleaning', 'complete'], true) && (!is_int($s['rollback_until'] ?? null) || $s['rollback_until'] <= 0)) {
            throw new RuntimeException('Missing rollback deadline.');
        }
        if (isset($s['rollback_until']) && (!is_int($s['rollback_until']) || $s['rollback_until'] <= 0)) {
            throw new RuntimeException('Invalid rollback deadline.');
        }
        return $s;
    }
}
