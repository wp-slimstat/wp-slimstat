<?php
declare(strict_types=1);

namespace SlimStat\Migration\Migrations;

use SlimStat\Migration\AbstractIndexMigration;
use SlimStat\Schema\Schema;

/**
 * Optional online index migration upgrading idx_dt_browser_browser_version to
 * covering idx_dt_browser_type (dt, browser_type, browser, browser_version) and
 * dropping the legacy index once verified.
 */
class CreateDtBrowserIndex extends AbstractIndexMigration
{
    public function getId(): string
    {
        return 'create-dt-browser-index';
    }

    public function getName(): string
    {
        return __('Optimize Browser Type Index', 'wp-slimstat');
    }

    public function isOptional(): bool
    {
        return true;
    }

    public function shouldRun(): bool
    {
        if (parent::shouldRun()) {
            return true;
        }

        $prefix   = $this->tablePrefix();
        $existing = Schema::existingIndexNames($this->wpdb, 'slim_stats', $prefix);
        if (!is_array($existing) || !isset($existing['idx_dt_browser_browser_version'])) {
            return false;
        }

        $state = Schema::indexState($this->wpdb, 'slim_stats', $prefix, [], true);
        return in_array($this->getIndexName(), $state['present'], true);
    }

    public function run(): bool
    {
        if (parent::shouldRun() && !parent::run()) {
            return false;
        }

        $prefix = $this->tablePrefix();
        $state  = Schema::indexState($this->wpdb, 'slim_stats', $prefix, [], true);
        if (!in_array($this->getIndexName(), $state['present'], true)) {
            return false;
        }

        $existing = Schema::existingIndexNames($this->wpdb, 'slim_stats', $prefix);
        if (null === $existing) {
            return false;
        }
        if (isset($existing['idx_dt_browser_browser_version'])) {
            if (false === $this->alterOnline(Schema::dropIndexSql('slim_stats', 'idx_dt_browser_browser_version', $prefix))) {
                return false;
            }
        }

        return true;
    }

    protected function getIndexKey(): string
    {
        return 'idx_dt_browser_type';
    }

    protected function getTableSuffix(): string
    {
        return 'slim_stats';
    }
}
