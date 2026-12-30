<?php
declare(strict_types=1);

namespace SlimStat\Migration\Migrations;

use SlimStat\Migration\AbstractMigration;
use SlimStat\Schema\Schema;

final class RemoveRedundantIndexes extends AbstractMigration
{
    public function getId(): string
    {
        return 'remove-redundant-indexes';
    }

    public function getName(): string
    {
        return __('Remove redundant pageview indexes', 'wp-slimstat');
    }

    public function getDescription(): string
    {
        return __('Reduce writes on live and archived pageviews by removing short resource and fingerprint indexes where longer indexes cover them. Existing disk space may be reused without shrinking the database files.', 'wp-slimstat');
    }

    public function isOptional(): bool
    {
        return true;
    }

    public function shouldRun(): bool
    {
        return (bool) $this->redundant('slim_stats') || (bool) $this->redundant('slim_stats_archive');
    }

    /** @return string[]|null Only exact, visible, non-unique manifest matches on this table. */
    private function redundant(string $suffix): ?array
    {
        $prefix = $this->tablePrefix();
        $state = Schema::indexState($this->wpdb, $suffix, $prefix);
        if ($this->probeFailed() || (!$state['present'] && !$state['missing'] && !$state['malformed'])) {
            return null;
        }

        $drop = [];
        foreach (Schema::FALLBACK_INDEXES as $short => $composite) {
            $name = Schema::resolve($short, $prefix);
            if (in_array($name, $state['present'], true) && in_array($composite, $state['present'], true)) {
                $drop[] = $name;
            }
        }
        return $drop;
    }

    public function run(): bool
    {
        foreach (['slim_stats', 'slim_stats_archive'] as $suffix) {
            $drop = $this->redundant($suffix);
            if (null === $drop) {
                return false;
            }
            if (!$drop) {
                continue;
            }

            $sql = Schema::dropFallbackIndexesSql($suffix, $this->tablePrefix(), $drop);
            if (false === $this->alterOnline($sql)) {
                return false;
            }
            $after = Schema::indexState($this->wpdb, $suffix, $this->tablePrefix());
            $covered = array_map(fn($key) => Schema::resolve($key, $this->tablePrefix()), $after['covered'] ?? []);
            if ($this->probeFailed() || array_diff($drop, $covered)) {
                return false;
            }
        }
        return true;
    }
}
