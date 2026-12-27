<?php
declare(strict_types=1);

namespace SlimStat\Migration\Migrations;

use SlimStat\Heatmap\Store;
use SlimStat\Migration\AbstractIndexMigration;
use SlimStat\Schema\Schema;

/**
 * Optional online index migration upgrading slim_heatmap's page summary index to
 * covering (kind, dt, page, device, flags) so Heatmap pages() avoids table lookups.
 * Fresh installs receive idx_heatmap_list_v2 inline in CREATE TABLE.
 */
class CreateHeatmapListCoveringIndex extends AbstractIndexMigration
{
    public function getId(): string
    {
        return 'create-heatmap-list-covering-index';
    }

    public function getName(): string
    {
        return __('Optimize Heatmap Covering List Index', 'wp-slimstat');
    }

    public function isOptional(): bool
    {
        return true;
    }

    public function shouldRun(): bool
    {
        if (!Store::ready() || !Schema::tableExists($this->wpdb, $this->getTableName())) {
            return false;
        }

        if (parent::shouldRun()) {
            return true;
        }

        $prefix   = $this->tablePrefix();
        $existing = Schema::existingIndexNames($this->wpdb, 'slim_heatmap', $prefix);
        if (!is_array($existing) || !isset($existing['idx_heatmap_list'])) {
            return false;
        }

        $state = Schema::indexState($this->wpdb, 'slim_heatmap', $prefix, [], true);
        return in_array($this->getIndexName(), $state['present'], true);
    }

    public function run(): bool
    {
        if (!Store::ready() || !Schema::tableExists($this->wpdb, $this->getTableName())) {
            return true;
        }

        if (parent::shouldRun() && !parent::run()) {
            return false;
        }

        $prefix = $this->tablePrefix();
        $state  = Schema::indexState($this->wpdb, 'slim_heatmap', $prefix, [], true);
        if (!in_array($this->getIndexName(), $state['present'], true)) {
            return false;
        }

        $existing = Schema::existingIndexNames($this->wpdb, 'slim_heatmap', $prefix);
        if (null === $existing) {
            return false;
        }
        if (isset($existing['idx_heatmap_list'])) {
            if (false === $this->alterOnline(Schema::dropIndexSql('slim_heatmap', 'idx_heatmap_list', $prefix))) {
                return false;
            }
        }

        return true;
    }

    protected function getIndexKey(): string
    {
        return 'idx_heatmap_list_v2';
    }

    protected function getTableSuffix(): string
    {
        return 'slim_heatmap';
    }
}
