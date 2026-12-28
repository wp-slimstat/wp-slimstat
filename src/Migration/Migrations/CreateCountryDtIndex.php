<?php
declare(strict_types=1);

namespace SlimStat\Migration\Migrations;

use SlimStat\Migration\AbstractIndexMigration;
use SlimStat\Schema\Schema;

/**
 * Optional online index migration upgrading inverted idx_country_dt (country, dt) to
 * covering idx_dt_country (dt, country) and dropping the legacy index once verified.
 */
class CreateCountryDtIndex extends AbstractIndexMigration
{
    public function getId(): string
    {
        return 'create-country-dt-index';
    }

    public function getName(): string
    {
        return __('Optimize Country Date Index', 'wp-slimstat');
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
        return __('Upgrades the country index to a covering (dt, country) index online and removes the legacy copy for faster Country and World Map reports.', 'wp-slimstat');
    }

    public function getDescription(): string
    {
        return sprintf(
            /* translators: 1: new index name, 2: table name, 3: legacy index name */
            __('Optional. Builds covering index %1$s on %2$s online without pausing tracking, verifies it, and removes the superseded %3$s index. Speeds up Country and World Map reports while reducing index size.', 'wp-slimstat'),
            '<code>' . $this->getIndexName() . '</code>',
            '<code>' . $this->getTableName() . '</code>',
            '<code>idx_country_dt</code>'
        );
    }

    public function shouldRun(): bool
    {
        if (parent::shouldRun()) {
            return true;
        }
        if ($this->probeUnavailable()) {
            return false;
        }

        $prefix   = $this->tablePrefix();
        $existing = Schema::existingIndexNames($this->wpdb, 'slim_stats', $prefix);
        if (!is_array($existing) || !isset($existing['idx_country_dt'])) {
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
        if (isset($existing['idx_country_dt'])) {
            if (false === $this->alterOnline(Schema::dropIndexSql('slim_stats', 'idx_country_dt', $prefix))) {
                return false;
            }
        }

        return true;
    }

    protected function getIndexKey(): string
    {
        return 'idx_dt_country';
    }

    protected function getTableSuffix(): string
    {
        return 'slim_stats';
    }
}
