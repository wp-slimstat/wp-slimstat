<?php
/** @license GPL-2.0-or-later */
declare(strict_types=1);

namespace SlimStat\Migration\Migrations;

use SlimStat\Migration\AbstractIndexMigration;

/**
 * Offered, not owed: export and erasure find rows with a plain read and lock them by primary key,
 * so without this index they are slower but correct and do not hold up tracking. Fresh installs
 * get the index inline; existing sites can build it from the Migration page.
 */
class CreatePrivacyEmailIndex extends AbstractIndexMigration
{
    public function getId(): string
    {
        return 'create-privacy-email-index';
    }

    public function getName(): string
    {
        return __('Index email addresses for personal data requests', 'wp-slimstat');
    }

    public function getDescription(): string
    {
        return __('Optional. Makes personal data exports and erasure faster on sites with many pageviews. Without it, both still work and tracking is not held up. Building the index can take time on large databases; tracking keeps running while it builds.', 'wp-slimstat');
    }

    public function isOptional(): bool
    {
        return true;
    }

    protected function getIndexKey(): string
    {
        return 'idx_privacy_email';
    }

    protected function getTableSuffix(): string
    {
        return 'slim_stats';
    }
}
