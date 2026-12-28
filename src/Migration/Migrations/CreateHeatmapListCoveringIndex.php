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

    public function isOnlineSafe(): bool
    {
        return true;
    }

    public function getSummary(): string
    {
        return __('Upgrades the heatmap list index to a covering index online so page summaries skip extra table lookups.', 'wp-slimstat');
    }

    public function getDescription(): string
    {
        return sprintf(
            /* translators: 1: new index name, 2: table name, 3: legacy index name */
            __('Optional. Builds covering index %1$s on %2$s online without pausing tracking, verifies it, and removes legacy %3$s.', 'wp-slimstat'),
            '<code>' . $this->getIndexName() . '</code>',
            '<code>' . $this->getTableName() . '</code>',
            '<code>idx_heatmap_list</code>'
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
        if (!is_array($existing) || !isset($existing['idx_heatmap_list'])) {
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
