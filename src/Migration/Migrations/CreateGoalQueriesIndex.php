<?php
declare(strict_types=1);

namespace SlimStat\Migration\Migrations;

use SlimStat\Migration\AbstractIndexMigration;

class CreateGoalQueriesIndex extends AbstractIndexMigration
{
    public function getId(): string
    {
        return 'create-goal-queries-index';
    }

    public function getName(): string
    {
        return __('Create Goal Queries Index', 'wp-slimstat');
    }

    protected function getIndexKey(): string
    {
        return 'idx_goal_queries';
    }

    protected function getTableSuffix(): string
    {
        return 'slim_stats';
    }

    /**
     * Goals, Funnels, and Heatmaps are the only consumers of idx_goal_queries (170 MB at 1.5M rows).
     * Sites that do not use any of these features skip creating this index on demand.
     */
    public static function isFeatureInUse(): bool
    {
        if (function_exists('get_option')) {
            $goals = get_option('slimstat_goals', []);
            if (is_array($goals) && [] !== $goals) {
                return true;
            }
            $funnels = get_option('slimstat_funnels', []);
            if (is_array($funnels) && [] !== $funnels) {
                return true;
            }
        }

        if (function_exists('has_filter') && has_filter('slimstat_heatmap_row_url')) {
            return true;
        }

        if (class_exists(\SlimStat\Heatmap\Store::class)) {
            if (\SlimStat\Heatmap\Store::capturing() || \SlimStat\Heatmap\Store::ready()) {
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
