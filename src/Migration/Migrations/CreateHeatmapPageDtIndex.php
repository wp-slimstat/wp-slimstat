<?php
declare(strict_types=1);

namespace SlimStat\Migration\Migrations;

use SlimStat\Heatmap\Store;
use SlimStat\Migration\AbstractIndexMigration;
use SlimStat\Schema\Schema;

/**
 * Optional online index migration upgrading slim_heatmap's page lookup index to
 * (page, kind, dt, device) so unfiltered device queries bound dt in the index.
 * Fresh installs receive idx_heatmap_page_dt inline in CREATE TABLE.
 */
class CreateHeatmapPageDtIndex extends AbstractIndexMigration
{
    public function getId(): string
    {
        return 'create-heatmap-page-dt-index';
    }

    public function getName(): string
    {
        return __('Optimize Heatmap Page Date Index', 'wp-slimstat');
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

        return parent::shouldRun();
    }

    public function run(): bool
    {
        if (!parent::run()) {
            return false;
        }

        $prefix   = $this->tablePrefix();
        $existing = Schema::existingIndexNames($this->wpdb, 'slim_heatmap', $prefix);
        if (is_array($existing) && isset($existing['idx_heatmap_page'])) {
            $this->alterOnline(Schema::dropIndexSql('slim_heatmap', 'idx_heatmap_page', $prefix));
        }

        return true;
    }

    protected function getIndexKey(): string
    {
        return 'idx_heatmap_page_dt';
    }

    protected function getTableSuffix(): string
    {
        return 'slim_heatmap';
    }
}
