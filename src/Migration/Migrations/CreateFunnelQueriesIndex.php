<?php
declare(strict_types=1);

namespace SlimStat\Migration\Migrations;

use SlimStat\Migration\AbstractMigration;

/**
 * Retired migration kept as a no-op stub for backwards compatibility.
 *
 * `idx_funnel_queries (fingerprint(20), dt, resource(191))` (145 MB at 1.5M rows) is
 * non-sargable for `wp_slimstat_db::get_funnel_results()`, which joins on
 * `COALESCE(t1.fingerprint, HEX(t1.vid_hash), ...)`. It is retired in
 * `Schema::RETIRED_INDEXES` and dropped online by `OptimizeStatsIndexes`.
 */
class CreateFunnelQueriesIndex extends AbstractMigration
{
    public function getId(): string
    {
        return 'create-funnel-queries-index';
    }

    public function getName(): string
    {
        return __('Create Funnel Queries Index', 'wp-slimstat');
    }

    public function getDescription(): string
    {
        return __('Retired: funnel queries no longer require a separate fingerprint prefix index.', 'wp-slimstat');
    }

    public static function isFeatureInUse(): bool
    {
        return false;
    }

    public function shouldRun(): bool
    {
        return false;
    }

    public function run(): bool
    {
        return true;
    }
}
