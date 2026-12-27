<?php
declare(strict_types=1);

namespace SlimStat\Migration\Migrations;

use SlimStat\Migration\AbstractIndexMigration;

class CreateFunnelQueriesIndex extends AbstractIndexMigration
{
    public function getId(): string
    {
        return 'create-funnel-queries-index';
    }

    public function getName(): string
    {
        return __('Create Funnel Queries Index', 'wp-slimstat');
    }

    protected function getIndexKey(): string
    {
        return 'idx_funnel_queries';
    }

    protected function getTableSuffix(): string
    {
        return 'slim_stats';
    }

    /**
     * Funnels (Pro) are the only consumer of idx_funnel_queries (145 MB at 1.5M rows).
     * Sites with no funnels skip creating this index on demand.
     */
    public static function isFeatureInUse(): bool
    {
        if (function_exists('get_option')) {
            $funnels = get_option('slimstat_funnels', []);
            if (is_array($funnels) && [] !== $funnels) {
                return true;
            }
        }

        return false;
    }

    public function shouldRun(): bool
    {
        if (!self::isFeatureInUse()) {
            return false;
        }

        return parent::shouldRun();
    }

    public function run(): bool
    {
        if (!self::isFeatureInUse()) {
            return true;
        }

        return parent::run();
    }
}
