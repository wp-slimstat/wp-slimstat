<?php
declare(strict_types=1);

namespace SlimStat\Migration\Cli;

use SlimStat\Migration\MigrationInterface;
use SlimStat\Migration\MigrationManager;
use SlimStat\Migration\MigrationService;

/**
 * WP-CLI driver for WP SlimStat database migrations (`wp slimstat migrate`).
 *
 * Uses the exact same MigrationManager, single-flight MySQL GET_LOCK, kill switch
 * (`SLIMSTAT_DISABLE_MIGRATIONS`), and online DDL (`Schema::alterOnline()`) as the
 * wp-admin Migration screen — without browser/Cloudflare/PHP-FPM HTTP timeouts.
 */
class MigrateCommand
{
    private const MAX_PASSES = 120;

    /** @var MigrationManager|null */
    private $managerOverride;

    public function __construct(?MigrationManager $manager = null)
    {
        $this->managerOverride = $manager;
    }

    /**
     * Show pending WP SlimStat database migrations.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : Render output in a particular format (table, json, csv, yaml).
     * ---
     * default: table
     * options:
     *   - table
     *   - json
     *   - csv
     *   - yaml
     * ---
     *
     * ## EXAMPLES
     *
     *     wp slimstat migrate status
     *     wp slimstat migrate status --format=json
     *
     * @param array<int,string>   $args
     * @param array<string,mixed> $assocArgs
     */
    public function status(array $args = [], array $assocArgs = []): void
    {
        if (MigrationService::migrationsDisabled()) {
            \WP_CLI::error('Migrations are disabled by SLIMSTAT_DISABLE_MIGRATIONS in wp-config.php.');
            return;
        }

        $manager = $this->manager();
        $manager->forgetProbe();

        $rows = self::collectStatusRows($manager);
        $format = isset($assocArgs['format']) && is_string($assocArgs['format']) ? $assocArgs['format'] : 'table';

        if ([] === $rows) {
            if ('json' === $format) {
                \WP_CLI::line('[]');
            } else {
                \WP_CLI::success('Database is up to date (0 pending migrations).');
            }
            return;
        }

        \WP_CLI\Utils\format_items($format, $rows, ['id', 'group', 'name', 'summary']);
    }

    /**
     * Run pending WP SlimStat database migrations.
     *
     * ## OPTIONS
     *
     * [--required]
     * : Run required migrations (default when no scope flag is passed).
     *
     * [--online]
     * : Run safe zero-downtime online optimizations (covering index swaps and redundant index cleanup).
     *
     * [--optional]
     * : Run all optional migrations (both online optimizations and heavy maintenance rebuilds).
     *
     * [--step=<id>]
     * : Run a single migration by its ID (e.g. optimize-stats-indexes).
     *
     * ## EXAMPLES
     *
     *     wp slimstat migrate run
     *     wp slimstat migrate run --online
     *     wp slimstat migrate run --step=optimize-stats-indexes
     *
     * @param array<int,string>   $args
     * @param array<string,mixed> $assocArgs
     */
    public function run(array $args = [], array $assocArgs = []): void
    {
        if (MigrationService::migrationsDisabled()) {
            \WP_CLI::error('Migrations are disabled by SLIMSTAT_DISABLE_MIGRATIONS in wp-config.php.');
            return;
        }

        $manager = $this->manager();
        $manager->forgetProbe();

        $hasStep = array_key_exists('step', $assocArgs);
        $rawStep = $hasStep && is_string($assocArgs['step']) ? $assocArgs['step'] : '';
        $targets = self::selectTargets($manager, $assocArgs);

        if ($hasStep && [] === $targets) {
            \WP_CLI::error(sprintf('Unknown migration ID "%s". Run `wp slimstat migrate status` to see pending IDs.', $rawStep));
            return;
        }

        if ([] === $targets) {
            \WP_CLI::success('Nothing to run — matching migrations are already complete.');
            return;
        }

        $outcome = self::executeTargets($manager, $targets, static function (string $msg): void {
            \WP_CLI::log($msg);
        });

        if (!$outcome['ok']) {
            \WP_CLI::error($outcome['error']);
            return;
        }

        \WP_CLI::success(sprintf('Completed %d migration step(s).', $outcome['completed']));
    }

    /**
     * Pure status collector (unit-testable without WP-CLI process exit).
     *
     * @return array<int,array{id:string,group:string,name:string,summary:string}>
     */
    public static function collectStatusRows(MigrationManager $manager): array
    {
        $rows = [];

        foreach ($manager->getRequiredMigrations() as $migration) {
            $rows[] = self::formatRow($migration, 'required');
        }
        foreach ($manager->getOfferedMigrations() as $migration) {
            $group  = (method_exists($migration, 'isOnlineSafe') && $migration->isOnlineSafe()) ? 'online-optional' : 'advanced-optional';
            $rows[] = self::formatRow($migration, $group);
        }

        return $rows;
    }

    /**
     * Select target migrations based on CLI flags (unit-testable without WP-CLI).
     *
     * @param array<string,mixed> $assocArgs
     * @return array<int,MigrationInterface>
     */
    public static function selectTargets(MigrationManager $manager, array $assocArgs): array
    {
        if (array_key_exists('step', $assocArgs)) {
            $stepId = is_string($assocArgs['step']) ? sanitize_key($assocArgs['step']) : '';
            if ('' === $stepId) {
                return [];
            }
            foreach ($manager->getMigrations() as $migration) {
                if ($migration->getId() === $stepId) {
                    return [$migration];
                }
            }
            return [];
        }

        $wantRequired = !empty($assocArgs['required']);
        $wantOnline   = !empty($assocArgs['online']);
        $wantOptional = !empty($assocArgs['optional']);

        if (!$wantRequired && !$wantOnline && !$wantOptional) {
            $wantRequired = true;
        }

        $selected = [];
        if ($wantRequired) {
            foreach ($manager->getRequiredMigrations() as $migration) {
                $selected[$migration->getId()] = $migration;
            }
        }
        if ($wantOnline || $wantOptional) {
            foreach ($manager->getOfferedMigrations() as $migration) {
                $isOnline = method_exists($migration, 'isOnlineSafe') && $migration->isOnlineSafe();
                if ($wantOptional || $isOnline) {
                    $selected[$migration->getId()] = $migration;
                }
            }
        }

        return array_values($selected);
    }

    /**
     * Execute selected migrations sequentially under MigrationManager::runOne() with bounded multi-pass retries.
     *
     * @param array<int,MigrationInterface> $targets
     * @param callable(string):void|null    $log
     * @return array{ok:bool,completed:int,error:string}
     */
    public static function executeTargets(MigrationManager $manager, array $targets, ?callable $log = null): array
    {
        if (MigrationService::migrationsDisabled()) {
            return [
                'ok'        => false,
                'completed' => 0,
                'error'     => 'Migrations are disabled by SLIMSTAT_DISABLE_MIGRATIONS in wp-config.php.',
            ];
        }

        $completed = 0;

        foreach ($targets as $migration) {
            $id = $migration->getId();
            if ($log) {
                $log(sprintf('Running %s (%s)...', $id, $migration->getName()));
            }

            $pass = 0;
            do {
                $pass++;
                $ok = $manager->runOne($id);
                if (null === $ok) {
                    $err = $manager->getRunRefusal() ?: sprintf('Migration "%s" could not acquire lock or was not found.', $id);
                    return ['ok' => false, 'completed' => $completed, 'error' => $err];
                }
                if (!$ok) {
                    $detail = (method_exists($migration, 'getFailureMessage') && '' !== $migration->getFailureMessage())
                        ? $migration->getFailureMessage()
                        : ($manager->getRunRefusal() ?: 'Step returned false.');
                    return ['ok' => false, 'completed' => $completed, 'error' => sprintf('Migration "%s" failed: %s', $id, $detail)];
                }
                $remaining = $migration->shouldRun();
                if ($remaining && $log) {
                    $log(sprintf('  %s pass %d complete, continuing...', $id, $pass));
                }
            } while ($remaining && $pass < self::MAX_PASSES);

            if ($remaining) {
                return [
                    'ok'        => false,
                    'completed' => $completed,
                    'error'     => sprintf('Migration "%s" did not finish after %d passes.', $id, self::MAX_PASSES),
                ];
            }

            $completed++;
            if ($log) {
                $log(sprintf('  Done: %s', $id));
            }
        }

        return ['ok' => true, 'completed' => $completed, 'error' => ''];
    }

    /**
     * @return array{id:string,group:string,name:string,summary:string}
     */
    private static function formatRow(MigrationInterface $migration, string $group): array
    {
        $summary = method_exists($migration, 'getSummary') ? (string) $migration->getSummary() : '';
        if ('' === $summary) {
            $summary = trim(strip_tags($migration->getDescription()));
        }

        return [
            'id'      => $migration->getId(),
            'group'   => $group,
            'name'    => $migration->getName(),
            'summary' => $summary,
        ];
    }

    private function manager(): MigrationManager
    {
        return $this->managerOverride ?? MigrationService::createManager();
    }
}
