<?php

declare(strict_types=1);

namespace SlimStat\StorageOptimization;

use RuntimeException;
use Throwable;
/** Explicit administrative calls only; no hooks, options, cron or activation work. */
/** @license GPL-2.0-or-later */
final class MigrationEngine
{
    private MigrationDriver $driver;
    private Journal $journal;
    private $clock;
    private const NEXT = ['preparing' => 'copying', 'copying' => 'verifying', 'verifying' => 'cutting_over', 'cutting_over' => 'active', 'rolling_back' => 'rolled_back', 'cancelling' => 'cancelled', 'cleaning' => 'complete'];
    private const OP = ['preparing' => 'prepare', 'copying' => 'copy', 'verifying' => 'verify', 'cutting_over' => 'cutover', 'rolling_back' => 'rollback', 'cancelling' => 'cancel', 'cleaning' => 'cleanup'];
    public function __construct(MigrationDriver $driver, Journal $journal, ?callable $clock = null)
    {
        if ($driver instanceof ConnectionBound || $journal instanceof ConnectionBound) {
            if (!$driver instanceof ConnectionBound || !$journal instanceof ConnectionBound || $driver->connection() !== $journal->connection()) {
                throw new RuntimeException('The migration driver and journal must share one dedicated database connection.');
            }
        }
        $this->driver = $driver;
        $this->journal = $journal;
        $this->clock = $clock ?? static function (): int {
            return time();
        };
    }
    public function status(): array
    {
        $state = $this->read();
        foreach (['completed_rows', 'total_rows'] as $metric) {
            if (isset($state['checkpoint'][$metric])) {
                $state[$metric] = $state['checkpoint'][$metric];
            }
        }
        return $state;
    }
    public function preflight(array $evidence): array
    {
        return $this->driver->preflight($evidence);
    }
    public function start(array $evidence): array
    {
        return $this->locked(function () use ($evidence): array {
            $state = $this->read();
            if ($state && $state['phase'] !== 'cancelled' && !($state['phase'] === 'complete' && !empty($state['checkpoint']['cleanup_after_rollback']))) {
                throw new RuntimeException('An existing operation must be recovered or completed first.');
            }
            $check = $this->preflight($evidence);
            if (($check['ready'] ?? false) !== true) {
                throw new RuntimeException('Preflight refused: ' . implode('; ', $check['reasons'] ?? ['Unknown readiness']));
            }
            $days = $evidence['rollback_days'] ?? null;
            if (!is_int($days) || $days < 1 || $days > 90) {
                throw new RuntimeException('Choose a rollback period of 1–90 days.');
            }
            return $this->save(['phase' => 'preparing', 'checkpoint' => [], 'batch' => 100, 'rollback_days' => $days, 'intent' => null, 'last_error' => null]);
        });
    }
    /** One manual continuation; cron may call this but is never necessary. */
    public function continue(): array
    {
        return $this->locked(function (): array {
            $s = $this->read();
            $phase = $s['phase'] ?? 'idle';
            if (!isset(self::OP[$phase])) {
                return $s;
            }
            if ($s['intent'] !== null) {
                throw new RuntimeException('Interrupted step: run repair before continuing.');
            }
            $s['intent'] = self::OP[$phase];
            $this->save($s);
            // Persist intent BEFORE any implicit-commit DDL.
            $started = microtime(true);
            try {
                $result = $this->driver->step($s['intent'], $s['checkpoint'], $s['batch']);
                if (!isset($result['done'], $result['checkpoint']) || !is_bool($result['done']) || !is_array($result['checkpoint'])) {
                    throw new RuntimeException('Invalid driver checkpoint.');
                }
                $s['checkpoint'] = $result['checkpoint'];
                $s['batch'] = self::nextBatch($s['batch'], microtime(true) - $started);
                if ($result['done']) {
                    $s['phase'] = self::NEXT[$phase];
                    if ($s['phase'] === 'active') {
                        $s['rollback_until'] = ($this->clock)() + $s['rollback_days'] * 86400;
                    }
                }
                $s['intent'] = null;
                $s['last_error'] = null;
                return $this->save($s);
            } catch (Throwable $e) {
                // Do not store SQL or row values in administrative status.
                $s['last_error'] = 'Step interrupted; repair is required before retry.';
                $this->save($s);
                throw $e;
            }
        });
    }
    public static function nextBatch(int $current, float $seconds): int
    {
        $factor = $seconds > 0.25 ? 0.5 : ($seconds < 0.1 ? 1.25 : 1.0);
        return max(1, min(1000, (int) floor($current * $factor)));
    }
    public function pause(): array
    {
        return $this->transition('paused', ['preparing', 'copying', 'verifying'], true);
    }
    public function resume(): array
    {
        return $this->locked(function (): array {
            $s = $this->read();
            if (($s['phase'] ?? '') !== 'paused') {
                throw new RuntimeException('Operation is not paused.');
            }
            $s['phase'] = $s['resume_phase'];
            unset($s['resume_phase']);
            return $this->save($s);
        });
    }
    public function cancel(): array
    {
        return $this->transition('cancelling', ['preparing', 'copying', 'verifying', 'paused']);
    }
    public function rollback(): array
    {
        return $this->transition('rolling_back', ['active']);
    }
    public function cleanup(): array
    {
        return $this->transition('cleaning', ['active', 'rolled_back']);
    }
    public function repair(): array
    {
        return $this->locked(function (): array {
            $s = $this->read();
            if (!$s || $s['intent'] === null) {
                return $s;
            }
            $found = $this->driver->recover($s);
            $allowed = [$s['phase'], self::NEXT[$s['phase']] ?? $s['phase']];
            if ($s['phase'] === 'cutting_over') {
                $allowed[] = 'verifying';
            }
            if (!in_array($found['phase'] ?? null, $allowed, true) || !is_array($found['checkpoint'] ?? null)) {
                throw new RuntimeException('Physical state is ambiguous; preserve all tables for manual recovery.');
            }
            $s['phase'] = $found['phase'];
            $s['checkpoint'] = $found['checkpoint'];
            if ($s['phase'] === 'active' && !isset($s['rollback_until'])) {
                $s['rollback_until'] = ($this->clock)() + $s['rollback_days'] * 86400;
            }
            $s['intent'] = null;
            $s['last_error'] = null;
            return $this->save($s);
        });
    }
    private function transition(string $to, array $from, bool $pause = false): array
    {
        return $this->locked(function () use ($to, $from, $pause): array {
            $s = $this->read();
            if (!in_array($s['phase'] ?? '', $from, true) || $s['intent'] !== null) {
                throw new RuntimeException('Unsafe transition; inspect or repair the current operation.');
            }
            $now = ($this->clock)();
            if ($to === 'rolling_back' && $now >= $s['rollback_until']) {
                throw new RuntimeException('Rollback period has expired.');
            }
            if ($to === 'cleaning' && $s['phase'] !== 'rolled_back' && $now < $s['rollback_until']) {
                throw new RuntimeException('Rollback period has not expired.');
            }
            if ($to === 'cleaning' && $s['phase'] === 'rolled_back') {
                $s['checkpoint']['cleanup_after_rollback'] = true;
            }
            if ($pause) {
                $s['resume_phase'] = $s['phase'];
            } else {
                unset($s['resume_phase']);
            }
            $s['phase'] = $to;
            return $this->save($s);
        });
    }
    private function read(): array
    {
        return MigrationState::validate($this->journal->read(), true);
    }
    private function save(array $state): array
    {
        MigrationState::validate($state);
        $this->journal->write($state);
        return $state;
    }
    private function locked(callable $fn): array
    {
        $this->journal->lock();
        try {
            return $fn();
        } finally {
            $this->journal->unlock();
        }
    }
}
