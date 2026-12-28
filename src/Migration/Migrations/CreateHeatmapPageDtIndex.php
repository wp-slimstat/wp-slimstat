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

    public function isOnlineSafe(): bool
    {
        return true;
    }

    public function getSummary(): string
    {
        return __('Upgrades the heatmap page index online so date-range lookups stay bounded inside the index.', 'wp-slimstat');
    }

    public function getDescription(): string
    {
        return sprintf(
            /* translators: 1: new index name, 2: table name, 3: legacy index name */
            __('Optional. Builds %1$s on %2$s online without pausing tracking, verifies it, and removes legacy %3$s so unfiltered Heatmap page views stay fast.', 'wp-slimstat'),
            '<code>' . $this->getIndexName() . '</code>',
            '<code>' . $this->getTableName() . '</code>',
            '<code>idx_heatmap_page</code>'
        );
    }

    public function shouldRun(): bool
    {
        if (!Store::ready()) {
            return false;
        }
        $exists = Schema::tableExists($this->wpdb, $this->getTableName());
        if ($this->probeFailed() || !$exists) {
            return false;
        }

        if (parent::shouldRun()) {
            return true;
        }
        if ($this->probeUnavailable()) {
            return false;
        }

        $prefix   = $this->tablePrefix();
        $existing = Schema::existingIndexNames($this->wpdb, 'slim_heatmap', $prefix);
        if (!is_array($existing) || !isset($existing['idx_heatmap_page'])) {
            return false;
        }

        $state = Schema::indexState($this->wpdb, 'slim_heatmap', $prefix, [], true);
        return in_array($this->getIndexName(), $state['present'], true);
    }

    public function run(): bool
    {
        if (!Store::ready()) {
            return true;
        }
        $exists = Schema::tableExists($this->wpdb, $this->getTableName());
        if ($this->probeFailed()) {
            $this->lastOnlineError = (string) $this->wpdb->last_error;
            return false;
        }
        if (!$exists) {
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
        if (isset($existing['idx_heatmap_page'])) {
            if (false === $this->alterOnline(Schema::dropIndexSql('slim_heatmap', 'idx_heatmap_page', $prefix))) {
                return false;
            }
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
