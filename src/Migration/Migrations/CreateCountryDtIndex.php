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

    public function shouldRun(): bool
    {
        if (parent::shouldRun()) {
            return true;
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
