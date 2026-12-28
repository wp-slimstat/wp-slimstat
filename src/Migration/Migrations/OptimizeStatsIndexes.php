<?php
declare(strict_types=1);

namespace SlimStat\Migration\Migrations;

use SlimStat\Migration\AbstractMigration;
use SlimStat\Schema\Schema;

/**
 * Optional online cleanup of retired and unused secondary indexes on slim_stats and
 * slim_stats_archive.
 *
 * Never part of activation, admin_init, or Apply All: site owners choose when to reclaim
 * index storage from the Migration screen. Every DROP INDEX runs through Schema::alterOnline()
 * with $allowCopy = false (ALGORITHM=INPLACE, LOCK=NONE, bounded metadata-lock timeout) so
 * live tracking writes are never blocked.
 */
class OptimizeStatsIndexes extends AbstractMigration
{
    /** @var array<int,array{suffix:string,index:string,resolved:string}>|null */
    private $pendingCache;

    public function getId(): string
    {
        return 'optimize-stats-indexes';
    }

    public function getName(): string
    {
        return __('Remove redundant and unused analytics indexes', 'wp-slimstat');
    }

    public function isOptional(): bool
    {
        return true;
    }

    public function isOnlineSafe(): bool
    {
        return true;
    }

    public function getSummary(): string
    {
        $items = $this->pending();
        $count = count($items);
        if ($count > 0) {
            return sprintf(
                /* translators: %d: number of redundant or unused indexes detected on this site */
                _n(
                    'Drops %d redundant or unused secondary index online to free database space and speed up pageview writes.',
                    'Drops %d redundant or unused secondary indexes online to free database space and speed up pageview writes.',
                    $count,
                    'wp-slimstat'
                ),
                $count
            );
        }

        return __('Drops retired and unused secondary indexes online to free database space and speed up pageview writes.', 'wp-slimstat');
    }

    public function getDescription(): string
    {
        $base = __(
            'Optional. Removes legacy redundant indexes and unused Goal/Funnel or archive indexes online without blocking pageview writes. If you enable Goals, Funnels, or Heatmaps later, SlimStat restores any needed feature index automatically.',
            'wp-slimstat'
        );

        $items = $this->pending();
        if ([] === $items) {
            return $base;
        }

        $prefix = $this->tablePrefix();
        $listed = [];
        foreach (array_slice($items, 0, 10) as $item) {
            $listed[] = '<code>' . htmlspecialchars($prefix . $item['suffix'] . '.' . $item['resolved'], ENT_QUOTES, 'UTF-8') . '</code>';
        }
        $extra = count($items) > 10 ? sprintf(' (+%d)', count($items) - 10) : '';

        return $base . ' ' . sprintf(
            /* translators: %s: comma-separated list of table.index names */
            __('Detected on your database: %s.', 'wp-slimstat'),
            implode(', ', $listed) . $extra
        );
    }

    /**
     * Candidate [suffix, index key] pairs eligible for removal given current feature usage.
     *
     * @return array<string,string[]>
     */
    private function eligibleIndexes(): array
    {
        $stats = Schema::retiredIndexes('slim_stats');
        if (!CreateGoalQueriesIndex::isFeatureInUse()) {
            $stats[] = 'idx_goal_queries';
        }

        $events = [];
        if (!CreateEventsNotesDtIndex::isFeatureInUse()) {
            $events[] = 'idx_events_notes_dt';
        }

        return [
            'slim_stats'         => $stats,
            'slim_events'        => $events,
            'slim_stats_archive' => Schema::retiredIndexes('slim_stats_archive'),
        ];
    }

    /**
     * Indexes on live tables that must NOT be dropped unless their replacement index is already present.
     *
     * @return array<string,array<string,string>>
     */
    private static function requiredReplacements(): array
    {
        return [
            'slim_stats' => [
                '{prefix}slim_stats_dt_idx'      => '{prefix}stats_dt_visit_idx',
                'idx_country_dt'                 => 'idx_dt_country',
                'idx_dt_browser_browser_version' => 'idx_dt_browser_type',
            ],
            'slim_events' => [
                'idx_events_notes_dt'            => '{prefix}slim_stat_events_idx',
            ],
        ];
    }

    /**
     * @return array<int,array{suffix:string,index:string,resolved:string}>
     */
    private function pending(): array
    {
        if (null !== $this->pendingCache) {
            return $this->pendingCache;
        }

        $prefix       = $this->tablePrefix();
        $replacements = self::requiredReplacements();
        $pending      = [];

        foreach ($this->eligibleIndexes() as $suffix => $keys) {
            if ([] === $keys) {
                continue;
            }

            if ('slim_stats_archive' === $suffix && !$this->archiveExists($prefix)) {
                continue;
            }

            $existing = Schema::existingIndexNames($this->wpdb, $suffix, $prefix);
            if (null === $existing) {
                if ('slim_stats' === $suffix) {
                    // Fail-closed: record degradation on unreadable live fact table.
                    $this->probeFailed();
                    return $this->pendingCache = [];
                }
                continue;
            }

            foreach ($keys as $key) {
                $resolved = Schema::resolve($key, $prefix);
                if (!isset($existing[strtolower($resolved)])) {
                    continue;
                }
                if (isset($replacements[$suffix][$key])) {
                    $needed = strtolower(Schema::resolve($replacements[$suffix][$key], $prefix));
                    if (!isset($existing[$needed])) {
                        continue;
                    }
                }
                $pending[] = [
                    'suffix'   => $suffix,
                    'index'    => $key,
                    'resolved' => $resolved,
                ];
            }
        }

        return $this->pendingCache = $pending;
    }

    private function archiveExists(string $prefix): bool
    {
        $table      = Schema::tableName('slim_stats_archive', $prefix);
        $suppressed = $this->wpdb->suppress_errors(true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema existence probe during explicit admin migration inspection.
        $found = $this->wpdb->get_col($this->wpdb->prepare('SHOW TABLES LIKE %s', $this->wpdb->esc_like($table)));
        $error = (string) $this->wpdb->last_error;
        $this->wpdb->suppress_errors($suppressed);

        if ('' !== $error || !is_array($found)) {
            return false;
        }

        return in_array(strtolower($table), array_map('strtolower', array_map('strval', $found)), true);
    }

    public function shouldRun(): bool
    {
        return [] !== $this->pending();
    }

    public function run(): bool
    {
        // Re-probe live indexes in case an earlier migration in the same process
        // (e.g. wp slimstat migrate run --online) already dropped a superseded index.
        $this->pendingCache = null;
        $items = $this->pending();
        if ($this->probeUnavailable()) {
            return false;
        }
        if ([] === $items) {
            \wp_slimstat::clear_degradation('optimize-stats-indexes');
            return true;
        }

        $prefix = $this->tablePrefix();
        $ok     = true;

        foreach ($items as $item) {
            $sql = Schema::dropIndexSql($item['suffix'], $item['index'], $prefix);
            if (false === $this->alterOnline($sql)) {
                \wp_slimstat::record_degradation(
                    'optimize-stats-indexes',
                    sprintf(
                        'could not drop redundant index %s on %s online: %s',
                        $item['resolved'],
                        $prefix . $item['suffix'],
                        (string) $this->wpdb->last_error
                    ),
                    \wp_slimstat::DEGRADATION_OPERATIONAL
                );
                $ok = false;
                break;
            }
        }

        $this->pendingCache = null;

        if ($ok) {
            \wp_slimstat::clear_degradation('optimize-stats-indexes');
        }

        return $ok;
    }

    public function getDiagnostics(): array
    {
        $prefix = $this->tablePrefix();
        $rows   = [];

        foreach ($this->pending() as $item) {
            $rows[] = [
                'key'     => $item['resolved'],
                'exists'  => true,
                'table'   => $prefix . $item['suffix'],
                'columns' => __('Redundant or unused index (safe to remove)', 'wp-slimstat'),
            ];
        }

        return $rows;
    }
}
