<?php
declare(strict_types=1);

namespace SlimStat\Migration\Migrations;

use SlimStat\Migration\AbstractIndexMigration;

class CreateEventsNotesDtIndex extends AbstractIndexMigration
{
    public function getId(): string
    {
        return 'create-events-notes-dt-index';
    }

    public function getName(): string
    {
        return __('Create Events Notes Index', 'wp-slimstat');
    }

    /**
     * Event-notes Goals and Funnels are the only features that filter slim_events.notes by prefix
     * inside a date range. Sites without event_notes goals skip this 34 MB index on demand.
     */
    public static function isFeatureInUse(): bool
    {
        if (!function_exists('get_option')) {
            return false;
        }

        $goals = get_option('slimstat_goals', []);
        if (is_array($goals)) {
            foreach ($goals as $goal) {
                if (is_array($goal) && 'event_notes' === ($goal['dimension'] ?? '')) {
                    return true;
                }
            }
        }

        $funnels = get_option('slimstat_funnels', []);
        if (is_array($funnels)) {
            foreach ($funnels as $funnel) {
                if (!is_array($funnel) || !is_array($funnel['steps'] ?? null)) {
                    continue;
                }
                foreach ($funnel['steps'] as $step) {
                    if (is_array($step) && 'event_notes' === ($step['dimension'] ?? '')) {
                        return true;
                    }
                }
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

    protected function getIndexKey(): string
    {
        return 'idx_events_notes_dt';
    }

    protected function getTableSuffix(): string
    {
        return 'slim_events';
    }
}
