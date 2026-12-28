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

    public function isOnlineSafe(): bool
    {
        return true;
    }

    public function getSummary(): string
    {
        return __('Adds an id index to the events archive table online to avoid full table scans during GDPR erasure.', 'wp-slimstat');
    }

    public function getDescription(): string
    {
        return sprintf(
            /* translators: 1: index name, 2: table name */
            __('Optional. Adds %1$s on %2$s online without pausing tracking so archive cleanup and personal-data erasure do not scan the entire archive table.', 'wp-slimstat'),
            '<code>' . $this->getIndexName() . '</code>',
            '<code>' . $this->getTableName() . '</code>'
        );
    }

    public function shouldRun(): bool
    {
        $exists = Schema::tableExists($this->wpdb, $this->getTableName());
        if ($this->probeFailed() || !$exists) {
            return false;
        }

        return parent::shouldRun();
    }

    public function run(): bool
    {
        $exists = Schema::tableExists($this->wpdb, $this->getTableName());
        if ($this->probeFailed()) {
            $this->lastOnlineError = (string) $this->wpdb->last_error;
            return false;
        }
        if (!$exists) {
            return true;
        }

        return parent::run();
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
