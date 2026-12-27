<?php
declare(strict_types=1);

namespace SlimStat\Migration\Migrations;

use SlimStat\Migration\AbstractIndexMigration;
use SlimStat\Schema\Schema;

/**
 * Optional online index migration adding idx_events_archive_id (id) to upgraded
 * slim_events_archive tables so GDPR erasure and archive lookups avoid full scans.
 * Fresh installs receive this index inline in CREATE TABLE.
 */
class CreateEventsArchiveIdIndex extends AbstractIndexMigration
{
    public function getId(): string
    {
        return 'create-events-archive-id-index';
    }

    public function getName(): string
    {
        return __('Create Events Archive ID Index', 'wp-slimstat');
    }

    public function isOptional(): bool
    {
        return true;
    }

    public function shouldRun(): bool
    {
        if (!Schema::tableExists($this->wpdb, $this->getTableName())) {
            return false;
        }

        return parent::shouldRun();
    }

    protected function getIndexKey(): string
    {
        return 'idx_events_archive_id';
    }

    protected function getTableSuffix(): string
    {
        return 'slim_events_archive';
    }
}
