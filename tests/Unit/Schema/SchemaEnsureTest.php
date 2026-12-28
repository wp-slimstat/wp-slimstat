<?php
/**
 * Behavioural cover for the reconciler. The source-level gate proves there is exactly one
 * declaration of the schema; this proves that declaration reaches the database correctly.
 *
 * Four properties, each of which was a live defect in one of the nine creators this replaced:
 *
 *   1. A HEALTHY install issues no DDL and no writes. The old code ran fourteen single-index
 *      `SHOW INDEX … WHERE Key_name = 'x'` probes across six call sites and then stamped five
 *      options 'yes' unconditionally, on every activation and every upgrade pass.
 *   2. A MISSING index is created, and only that one. C39's four schema states all arise from
 *      creators that could add but never reconcile.
 *   3. An UNREADABLE table produces neither a build nor a stamp. `SHOW INDEX` against a table
 *      this connection cannot see is an ERROR, and get_col() answers [] for it exactly as it
 *      does for a table with no keys — the conflation that made all eight index migrations
 *      claim they had to run on an install with no tables at all (C41).
 *   4. A DISABLED optional group is not rebuilt. Settings -> Maintenance -> "Database Indexes"
 *      DROPs four indexes; a reconciler that put them straight back would turn a working
 *      toggle into a no-op that silently reverses itself.
 */

declare(strict_types=1);

namespace WpSlimstat\Tests\Unit\Schema;

use SlimStat\Schema\Schema;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

class SchemaEnsureTest extends WpSlimstatTestCase
{
    /** Statements the double was asked to run. */
    private $queries = [];

    /** Read-only probes (SHOW TABLES / SHOW INDEX) the double was asked. */
    private $probes = [];

    /**
     * A $wpdb double that answers SHOW TABLES / SHOW INDEX from a fixture and records the rest.
     *
     * @param string[] $tables  Full table names that exist.
     * @param array<string,string[]> $indexes Table name => key names present.
     * @param string $error     Non-empty to simulate a probe that could not reach the table.
     * @param array<string,array<string,string>> $columns Table name => column => SHOW COLUMNS Type.
     *                                          Absent means "exactly the manifest", which is what
     *                                          every pre-F4 case assumed without saying so.
     */
    private function db(array $tables, array $indexes, string $error = '', array $columns = [])
    {
        $this->queries = [];
        $this->probes  = [];
        $queries       = &$this->queries;
        $probes        = &$this->probes;

        $wpdb             = \Mockery::mock(\wpdb::class);
        $wpdb->last_error = $error;

        $wpdb->shouldReceive('prepare')->andReturnUsing(static function ($sql, ...$args) {
            foreach ($args as $arg) {
                $sql = preg_replace('/%s/', "'" . $arg . "'", $sql, 1);
            }

            return $sql;
        });
        $wpdb->shouldReceive('suppress_errors')->andReturn(false);

        // tableEngine(), asked only before an index build. Counted as a probe, so the budgets
        // below still prove a healthy install never pays for it.
        $wpdb->shouldReceive('esc_like')->andReturnUsing(static fn($text) => addcslashes($text, '_%\\'));
        $wpdb->shouldReceive('get_row')->andReturnUsing(static function ($sql) use (&$probes) {
            $probes[] = $sql;

            return ['Engine' => 'InnoDB'];
        });

        $wpdb->shouldReceive('get_col')->andReturnUsing(
            static function ($sql, $column = 0) use ($tables, $indexes, &$probes) {
                $probes[] = $sql;

                if (preg_match("/SHOW TABLES LIKE '(.+)'/", $sql, $m)) {
                    // Emulate LIKE, because ensure() now asks one patterned question for all
                    // four tables and a separate exact one to verify a CREATE. A double that
                    // only understood exact names would answer "no tables exist" to the bulk
                    // probe and the reconciler would look correct while doing nothing.
                    $like = '/^' . str_replace(
                        ['\\\\_', '%'],
                        ['_', '.*'],
                        preg_quote($m[1], '/')
                    ) . '$/';

                    return array_values(array_filter(
                        $tables,
                        static function ($table) use ($like) {
                            return (bool) preg_match($like, $table);
                        }
                    ));
                }

                return [];
            }
        );

        // SHOW COLUMNS, for columnState(). Defaults to the manifest itself so the existing cases
        // — written before columns were probed at all — keep describing a healthy install rather
        // than suddenly reporting every column missing.
        $wpdb->shouldReceive('get_results')->andReturnUsing(
            static function ($sql, $output = null) use ($tables, $columns, $indexes, &$probes) {
                $probes[] = $sql;

                if (preg_match('/SHOW INDEX FROM `(.+)`/', $sql, $m)) {
                    $rows = [];
                    $suffix = preg_replace('/^wp_/', '', $m[1]);
                    foreach ($indexes[$m[1]] ?? [] as $index) {
                        if (is_array($index)) {
                            $rows[] = $index;
                            continue;
                        }
                        foreach (Schema::indexes($suffix) as $name => $definition) {
                            if (Schema::resolve($name, 'wp_') !== $index) {
                                continue;
                            }
                            foreach (explode(',', $definition) as $position => $part) {
                                preg_match('/^([a-z0-9_]+)(?:\(([0-9]+)\))?$/i', trim($part), $match);
                                $rows[] = ['Key_name' => $index, 'Seq_in_index' => $position + 1,
                                    'Column_name' => $match[1], 'Sub_part' => $match[2] ?? null,
                                    'Non_unique' => 1, 'Index_type' => 'BTREE', 'Collation' => 'A'];
                            }
                        }
                    }
                    return $rows;
                }

                if (!preg_match('/SHOW COLUMNS FROM `(.+)`/', $sql, $m)) {
                    return [];
                }

                $table = $m[1];
                if (!in_array($table, $tables, true)) {
                    return [];
                }

                if (isset($columns[$table])) {
                    $rows = [];
                    foreach ($columns[$table] as $field => $type) {
                        $rows[] = ['Field' => $field, 'Type' => $type];
                    }

                    return $rows;
                }

                $suffix = preg_replace('/^wp_/', '', $table);
                $rows   = [];
                foreach (Schema::columns($suffix) as $field => $definition) {
                    // Lower-cased and stripped to what SHOW COLUMNS actually returns, so the
                    // double cannot make a comparison pass that the server would fail.
                    $rows[] = ['Field' => $field, 'Type' => strtolower(explode(' ', $definition)[0])];
                }

                return $rows;
            }
        );

        $wpdb->shouldReceive('query')->andReturnUsing(static function ($sql) use (&$queries) {
            $queries[] = $sql;

            return 1;
        });

        return $wpdb;
    }

    public function test_malformed_index_is_reported_without_rebuild_or_success_stamp(): void
    {
        [$tables, $indexes] = $this->healthy();
        $indexes['wp_slim_events'] = ['wp_slim_stat_events_idx',
            ['Key_name' => 'idx_events_notes_dt', 'Seq_in_index' => 1, 'Column_name' => 'id',
                'Sub_part' => null, 'Non_unique' => 1, 'Index_type' => 'BTREE', 'Collation' => 'A']];
        $report = Schema::ensure($this->db($tables, $indexes), 'wp_', static fn () => 'utf8mb4_unicode_ci');
        $this->assertSame([], $this->queries);
        $this->assertContains('idx_events_notes_dt', $report['failed']);
        $this->assertNotContains('idx_events_notes_dt', $report['present']);
        $this->assertNotContains('idx_events_notes_dt', $report['indexes']);
    }

    /** Every table present, every manifest index present. */
    private function healthy(): array
    {
        $tables  = [];
        $indexes = [];

        foreach (Schema::tables() as $suffix) {
            $table            = 'wp_' . $suffix;
            $tables[]         = $table;
            $indexes[$table]  = [];

            foreach (array_keys(Schema::indexes($suffix)) as $name) {
                $indexes[$table][] = Schema::resolve($name, 'wp_');
            }
        }

        return [$tables, $indexes];
    }

    public function testHealthyInstallIssuesNoDdl(): void
    {
        [$tables, $indexes] = $this->healthy();

        $report = Schema::ensure($this->db($tables, $indexes), 'wp_', static fn() => 'utf8mb4_unicode_ci');

        $this->assertSame([], $this->queries, 'a fully reconciled install must issue no DDL');
        $this->assertSame([], $report['tables']);
        $this->assertSame([], $report['indexes']);
        $this->assertSame([], $report['failed']);
        // 14 on slim_stats (idx_vid_hash_dt joined for D68) + 2 on slim_events + 2 on
        // slim_events_archive + 2 on slim_user_agents. slim_stats_archive inherits
        // slim_stats' set via `like` but is not reconciled, so it contributes none.
        //
        // Written out, not derived. Deriving it from the manifest would make it true by
        // construction and it would stop catching anything — so a new table is REQUIRED to
        // update this number deliberately, which is the point.
        // Both line lookups must be present exactly once. Keep the existing contract for all other keys.
        $lineKeys = ['idx_ecommerce_item', 'idx_ecommerce_product'];
        $this->assertEqualsCanonicalizing($lineKeys, array_values(array_intersect($report['present'], $lineKeys)));
        // Heatmaps enabled: three capture indexes (including dictionary cleanup); the element dictionary has none.
        // Form Analytics enabled: four cohort indexes and one daily report index.
        $this->assertCount(33, array_diff($report['present'], $lineKeys));

        // One patterned SHOW TABLES for ALL tables, then per RECONCILED table one SHOW INDEX and
        // one SHOW COLUMNS: 1 + 4 + 4 (slim_events, slim_events_archive, slim_stats,
        // slim_user_agents) + 1 (slim_meta's SHOW COLUMNS; it declares no secondary indexes, so
        // indexState answers from the manifest without a SHOW INDEX). The archive of slim_stats
        // carries reconcile => false, so it costs nothing here.
        //
        // RAISED FROM 5 TO 9 DELIBERATELY (F4's column read model), THEN 9 TO 10 (C48's
        // slim_meta — one three-column metadata read on the same non-per-request path). Two
        // things make this affordable where the fourteen probes it replaced were not:
        //
        //   - ensure() is NOT on a per-request path. Its two callers are init_environment()
        //     (activation and the tracker's repair path) and run_schema_upgrade() (version-gated).
        //     The fourteen probes this budget was written against ran on every wp-admin request
        //     whose slimstat_*_indexed option was still unstamped.
        //   - SHOW COLUMNS reads metadata, not rows.
        //
        // The old path also made a separate information_schema lookup for the collation that was
        // always discarded; that is still gone. If this number rises again, ask those same two
        // questions before changing it. 12 to 15 for heatmaps (6.1.2): only on sites that enabled
        // heatmap tracking, on the same two non-per-request paths; ordinary sites keep 10 (below).
        // 16 to 17 for slim_ecommerce_items: only on sites that turned the store reports on.
        // 17 to 18 for slim_stats_agents: only on sites that have the smaller layout.
        // 18 to 22 for the two form tables: only on sites that set up Form Analytics.
        // The two line indexes share a single SHOW INDEX on stores that enabled Ecommerce.
        $lineProbe = 'SHOW INDEX FROM `wp_slim_ecommerce_items`';
        $this->assertSame([$lineProbe], array_values(array_intersect($this->probes, [$lineProbe])));
        $this->assertCount(
            22,
            array_diff($this->probes, [$lineProbe]),
            'a healthy install must cost one table probe plus one index probe and one column '
                . 'probe per reconciled table: ' . implode(' | ', $this->probes)
        );
    }

    public function testCommerceIsNotCreatedOrIndexedBeforeOptIn(): void
    {
        [$tables, $indexes] = $this->healthy();
        $tables = array_values(array_diff($tables, ['wp_slim_ecommerce', 'wp_slim_ecommerce_items', 'wp_slim_heatmap', 'wp_slim_heatmap_elements', 'wp_slim_stats_agents', 'wp_slim_form_sessions', 'wp_slim_form_daily']));
        $indexes['wp_slim_stats'] = array_values(array_diff($indexes['wp_slim_stats'], ['idx_ecommerce_visit']));
        $report = Schema::ensure($this->db($tables, $indexes), 'wp_', static fn() => 'utf8mb4_unicode_ci');
        $this->assertSame([], $this->queries, 'ordinary sites incur no Ecommerce, heatmap or Form Analytics DDL');
        $this->assertSame([], $report['failed']);
        $this->assertCount(21, $report['present']);
        $this->assertCount(11, $this->probes, 'one additional archive metadata probe on activation/upgrade, never per request');
    }

    public function testCollationIsNotResolvedWhenNothingNeedsCreating(): void
    {
        [$tables, $indexes] = $this->healthy();
        $resolved           = 0;

        Schema::ensure(
            $this->db($tables, $indexes),
            'wp_',
            static function () use (&$resolved) {
                $resolved++;

                return 'utf8mb4_unicode_ci';
            }
        );

        // Resolving costs an information_schema.COLUMNS query — the heaviest statement on this
        // path — and it is consumed only by CREATE TABLE. Passed by value it was paid on every
        // healthy install, on each version-gated upgrade pass, each new blog, each repair.
        $this->assertSame(0, $resolved);
    }

    public function testMissingIndexIsCreatedAndOnlyThatOne(): void
    {
        [$tables, $indexes] = $this->healthy();

        $indexes['wp_slim_stats'] = array_values(array_diff(
            $indexes['wp_slim_stats'],
            ['idx_dt_platform']
        ));

        $report = Schema::ensure($this->db($tables, $indexes), 'wp_', static fn() => 'utf8mb4_unicode_ci');

        $this->assertSame(
            ['CREATE INDEX idx_dt_platform ON wp_slim_stats (dt, platform)'],
            $this->queries
        );
        $this->assertSame(['idx_dt_platform'], $report['indexes']);
        $this->assertContains('idx_dt_platform', $report['present']);
    }

    public function testMissingTableIsCreatedAtTheTargetEngineAndCollation(): void
    {
        $report = Schema::ensure($this->db([], []), 'wp_', static fn() => 'utf8mb4_unicode_520_ci');

        // Nothing exists and nothing can be created against the double, so every table is
        // reported failed rather than silently assumed present — the verify-after-create that
        // `CREATE TABLE IF NOT EXISTS` cannot give you, since it answers 0 both for "already
        // there" and for a statement the server refused.
        $this->assertSame([], $report['tables']);
        // Five: slim_events, slim_events_archive, slim_stats, slim_stats_archive and the
        // slim_user_agents dimension. Updated when Layer 1 landed, and again for C48 (slim_meta).
        // Seven: a new site also gets slim_stats_agents, which an existing site does not.
        $this->assertCount(7, $report['failed']);

        $create = implode("\n", $this->queries);
        $this->assertStringContainsString('ENGINE=InnoDB', $create);
        $this->assertStringContainsString('COLLATE utf8mb4_unicode_520_ci', $create);
        $this->assertStringNotContainsString('utf8_general_ci', $create);
    }

    public function testUnreadableTableProducesNeitherBuildNorStamp(): void
    {
        [$tables] = $this->healthy();

        // Tables exist; the index probe errors. Answering "nothing is indexed" here would issue
        // thirteen CREATE INDEX statements against a table this connection cannot read.
        $report = Schema::ensure(
            $this->db($tables, [], 'Table \'x.wp_slim_stats\' doesn\'t exist'),
            'wp_',
            static fn() => 'utf8mb4_unicode_ci'
        );

        $this->assertSame([], $this->queries, 'an unreadable table must not be written to');
        $this->assertSame([], $report['present'], 'and must not be reported as reconciled');
    }

    public function testIndexCleanupRefusesUnreadableMetadata(): void
    {
        $db = $this->db([], ['wp_slim_stats' => [['Column_name' => 'id']]]);
        $db->prefix = 'wp_';
        $migration = new \SlimStat\Migration\Migrations\RemoveRedundantIndexes($db);
        $this->assertFalse($migration->run());
        $this->assertSame([], $this->queries);
    }

    public function testShortKeysAreFallbacksOnlyWithVerifiedLeadingColumns(): void
    {
        $sql = Schema::createTableSql('slim_stats', 'wp_', 'utf8mb4_unicode_ci');
        $this->assertStringNotContainsString('INDEX wp_stats_resource_idx ', $sql);
        $this->assertStringNotContainsString('INDEX wp_stats_fingerprint_idx ', $sql);
        $this->assertStringContainsString('INDEX idx_goal_queries (resource(191), dt, fingerprint(20))', $sql);
        $this->assertStringContainsString('INDEX idx_funnel_queries (fingerprint(20), dt, resource(191))', $sql);
        [$tables, $indexes] = $this->healthy();
        $indexes['wp_slim_stats'] = array_values(array_diff($indexes['wp_slim_stats'], [
            'wp_stats_resource_idx', 'wp_stats_fingerprint_idx',
        ]));
        Schema::ensure($this->db($tables, $indexes), 'wp_', static fn() => '');
        $this->assertSame([], $this->queries);
        $indexes['wp_slim_stats'] = array_values(array_diff($indexes['wp_slim_stats'], [
            'idx_goal_queries', 'idx_funnel_queries',
        ]));
        $indexes['wp_slim_stats'][] = ['Key_name' => 'idx_goal_queries', 'Column_name' => 'id'];
        $state = Schema::indexState($this->db($tables, $indexes), 'slim_stats', 'wp_');
        $this->assertContains('{prefix}stats_resource_idx', $state['missing']);
        $this->assertContains('{prefix}stats_fingerprint_idx', $state['missing']);
        $this->assertContains('idx_goal_queries', $state['malformed']);
    }

    public function testCompactLayoutKeepsEveryColumnAndUnknownParts(): void
    {
        $standard = Schema::createTableSql('slim_stats', 'wp_', 'utf8mb4_unicode_ci');
        $ddl = Schema::compactTableSql('slim_stats', 'wp_', $standard);
        $this->assertStringNotContainsString('COMPRE', $ddl);
        $this->assertStringContainsString('INDEX idx_compact_resource (resource(64), dt)', $ddl);
        $this->assertStringContainsString('INDEX idx_compact_fingerprint (fingerprint(6))', $ddl);
        $this->assertStringContainsString('INDEX idx_compact_report (dt, visit_id, browser, browser_version, platform, screen_width, screen_height)', $ddl);
        foreach (['wp_slim_stats_dt_idx', 'wp_stats_searchterms_idx', 'idx_country_dt', 'idx_dt_out', 'idx_vid_hash_dt', 'idx_privacy_email'] as $kept) {
            $this->assertSame(1, substr_count($ddl, "INDEX $kept "), $kept);
        }
        foreach (['idx_goal_queries', 'idx_funnel_queries', 'idx_dt_platform', 'wp_stats_dt_visit_idx', 'wp_stats_browser_idx'] as $gone) {
            $this->assertStringNotContainsString("INDEX $gone ", $ddl);
        }
        $columns = static fn($sql) => substr($sql, 0, strpos($sql, 'PRIMARY KEY'));
        $this->assertSame($columns($standard), $columns($ddl), 'columns keep their type and place');

        // SHOW CREATE TABLE of a real site: its own types, an extra column, an extra key, an
        // on-demand key and an old row format. Only the row format and SlimStat's own keys change.
        $live = implode("\n", [
            'CREATE TABLE `wp_slim_stats` (',
            '  `id` int unsigned NOT NULL AUTO_INCREMENT,',
            "  `dt` int unsigned DEFAULT '0',",
            '  `email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,',
            "  `my_note` varchar(9) DEFAULT 'a,b' COMMENT 'KEY `x` (y)',",
            '  `country` varchar(16) DEFAULT NULL,',
            '  PRIMARY KEY (`id`),',
            '  KEY `WP_stats_resource_idx` (`resource`(20)),',
            '  KEY `idx_dt_out` (`dt`),',
            '  KEY `my_key` (`my_note`),',
            '  KEY `idx_ecommerce_visit` (`visit_id`,`dt`,`id`)',
            ') ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 ROW_FORMAT=COMPACT KEY_BLOCK_SIZE=8',
        ]);
        $ddl = Schema::compactTableSql('slim_stats', 'wp_', $live);
        $this->assertSame([
            'CREATE TABLE `wp_slim_stats` (',
            '  `id` int unsigned NOT NULL AUTO_INCREMENT,',
            "  `dt` int unsigned DEFAULT '0',",
            '  `email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,',
            "  `my_note` varchar(9) DEFAULT 'a,b' COMMENT 'KEY `x` (y)',",
            '  `country` varchar(16) DEFAULT NULL,',
            '  PRIMARY KEY (`id`),',
            '  KEY `my_key` (`my_note`),',
            '  KEY `idx_ecommerce_visit` (`visit_id`,`dt`,`id`),',
        ], array_slice(explode("\n", $ddl), 0, 9));
        $this->assertStringContainsString("INDEX idx_dt_out (dt_out),\n", $ddl);
        $this->assertStringEndsWith("\n) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4", $ddl);
        $squeezed = str_replace('ROW_FORMAT=COMPACT', 'ROW_FORMAT=COMPRESSED', $live);
        $this->assertStringEndsWith(' ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=8', Schema::compactTableSql('slim_stats', 'wp_', $squeezed), 'compression the owner chose stays');
        $this->assertSame($ddl, Schema::compactTableSql('slim_stats', 'wp_', $ddl), 'converting twice changes nothing');

        $archive = Schema::compactTableSql('slim_stats_archive', 'wp_', str_replace('wp_slim_stats`', 'wp_slim_stats_archive`', $live));
        preg_match_all('/(?:INDEX|KEY) `?(\w+)`? \(/', substr($archive, strpos($archive, 'PRIMARY')), $names);
        $this->assertSame(['my_key', 'wp_slim_stats_dt_idx', 'idx_privacy_email'], $names[1]);
        $this->assertSame($archive, Schema::compactTableSql('slim_stats_archive', 'wp_', $archive), 'converting twice changes nothing');
        $this->assertStringContainsString('INDEX idx_goal_queries ', Schema::standardTableSql('slim_stats_archive', 'wp_', $archive));

        $heatmap = Schema::createTableSql('slim_heatmap', 'wp_', 'utf8mb4_unicode_ci');
        $this->assertSame($heatmap, Schema::compactTableSql('slim_heatmap', 'wp_', $heatmap), 'moves along only for its foreign key');

        $events = Schema::createTableSql('slim_events', 'wp_', 'utf8mb4_unicode_ci');
        $small = Schema::compactTableSql('slim_events', 'wp_', $events);
        $this->assertStringContainsString('INDEX idx_compact_events (dt, notes(64))', $small);
        $this->assertStringNotContainsString('INDEX wp_slim_stat_events_idx ', $small);
        $this->assertStringNotContainsString('INDEX idx_events_notes_dt ', $small);
        $this->assertStringContainsString('CONSTRAINT ', $small);

        // And back: the standard keys return, everything else stays.
        $this->assertSame($live, Schema::standardTableSql('slim_stats', 'wp_', $live), 'a standard table is left alone');
        $lines = static function ($ddl) {
            return array_map(static fn($line) => trim($line, ' ,'), explode("\n", $ddl));
        };
        // Same columns, keys and foreign key; the foreign key is simply listed before the keys.
        $this->assertEqualsCanonicalizing($lines($events), $lines(Schema::standardTableSql('slim_events', 'wp_', $small)));
        $this->assertSame($lines($standard), $lines(Schema::standardTableSql('slim_stats', 'wp_', Schema::compactTableSql('slim_stats', 'wp_', $standard))));
        $back = Schema::standardTableSql('slim_stats', 'wp_', $ddl, ['db_indexes']);
        preg_match_all('/(?:INDEX|KEY) `?(\w+)`? \(/', substr($back, strpos($back, 'PRIMARY')), $names);
        $this->assertContains('my_key', $names[1]);
        $this->assertContains('idx_ecommerce_visit', $names[1]);
        $this->assertContains('idx_goal_queries', $names[1]);
        $this->assertNotContains('wp_stats_browser_idx', $names[1], 'a key group the owner switched off stays off');
        $this->assertStringNotContainsString('idx_compact_', $back);

        $this->expectException(\InvalidArgumentException::class);
        Schema::compactTableSql('slim_meta', 'wp_', Schema::createTableSql('slim_meta', 'wp_', 'utf8mb4_unicode_ci'));
    }

    public function testANewSiteStartsWithTheSmallerLayoutAndAnExistingOneKeepsItsOwn(): void
    {
        [$tables, $indexes] = $this->healthy();
        $made = function (array $missing) use ($tables, $indexes) {
            $this->queries = [];
            Schema::ensure($this->db(array_diff($tables, $missing), $indexes), 'wp_', static fn() => 'utf8mb4_unicode_ci');
            return implode("\n", preg_grep('/^CREATE TABLE/', $this->queries));
        };
        $new = $made(['wp_slim_stats', 'wp_slim_stats_archive', 'wp_slim_events', 'wp_slim_meta']);
        $this->assertStringContainsString('EXISTS `wp_slim_stats` (', $new);
        $this->assertStringContainsString('EXISTS `wp_slim_stats_archive` (', $new);
        $this->assertStringContainsString('EXISTS `wp_slim_meta` (', $new);
        $this->assertSame(1, substr_count($new, 'INDEX idx_compact_report '));
        $this->assertSame(1, substr_count($new, 'INDEX idx_compact_events '));
        $this->assertSame(2, substr_count($new, 'INDEX idx_privacy_email '));
        $this->assertStringNotContainsString('INDEX idx_goal_queries ', $new);

        $this->assertStringContainsString('EXISTS wp_slim_stats_archive LIKE wp_slim_stats', str_replace('`', '', $made(['wp_slim_stats_archive'])));
        $this->assertStringContainsString('INDEX idx_events_notes_dt ', $made(['wp_slim_events']));
    }

    public function testCompactLayoutIsRecognizedOnlyByItsExactKeys(): void
    {
        [$tables, $indexes] = $this->healthy();
        $keys = ['wp_slim_stats_dt_idx', 'idx_country_dt', 'wp_stats_searchterms_idx', 'idx_dt_out', 'idx_vid_hash_dt', 'idx_privacy_email'];
        $compact = [
            'resource'    => [['resource', 64], ['dt', null]],
            'fingerprint' => [['fingerprint', 6]],
            'report'      => array_map(static fn($column) => [$column, null], ['dt', 'visit_id', 'browser', 'browser_version', 'platform', 'screen_width', 'screen_height']),
        ];
        $first = [];
        foreach ($compact as $name => $parts) {
            $first[] = count($keys);
            foreach ($parts as $position => [$column, $length]) {
                $keys[] = ['Key_name' => 'idx_compact_' . $name, 'Seq_in_index' => $position + 1,
                    'Column_name' => $column, 'Sub_part' => $length, 'Non_unique' => 1,
                    'Index_type' => 'BTREE', 'Collation' => 'A'];
            }
        }
        $indexes['wp_slim_stats'] = $keys;
        $indexes['wp_slim_events'] = [];
        foreach ([['dt', null], ['notes', 64]] as $position => [$column, $length]) {
            $indexes['wp_slim_events'][] = ['Key_name' => 'idx_compact_events', 'Seq_in_index' => $position + 1,
                'Column_name' => $column, 'Sub_part' => $length, 'Non_unique' => 1,
                'Index_type' => 'BTREE', 'Collation' => 'A'];
        }
        $report = Schema::ensure($this->db($tables, $indexes), 'wp_', static fn() => '');
        $this->assertSame([], $this->queries);
        $this->assertSame([], $report['indexes_deferred_to_migration']);
        $this->assertNotContains('idx_goal_queries', $report['present']);

        // Apply All also calls run() for indexes that shouldRun() declined.
        $db = $this->db($tables, $indexes);
        $db->prefix = 'wp_';
        foreach ([
            new \SlimStat\Migration\Migrations\CreateDtScreenIndex($db),
            new \SlimStat\Migration\Migrations\CreateDtBrowserIndex($db),
            new \SlimStat\Migration\Migrations\CreateDtPlatformIndex($db),
            new \SlimStat\Migration\Migrations\CreateGoalQueriesIndex($db),
            new \SlimStat\Migration\Migrations\CreateFunnelQueriesIndex($db),
            new \SlimStat\Migration\Migrations\CreateEventsNotesDtIndex($db),
        ] as $migration) {
            $this->assertFalse($migration->shouldRun(), $migration->getId());
            $this->assertTrue($migration->run(), $migration->getId());
            $this->assertFalse($migration->getDiagnostics()[0]['exists'], $migration->getId());
        }
        $this->assertSame([], $this->queries);

        // A restored layout may also have the long keys. Cleanup verifies coverage after a drop.
        $indexes['wp_slim_stats'][] = 'idx_goal_queries';
        $mixed = Schema::indexState($this->db($tables, $indexes), 'slim_stats', 'wp_');
        $this->assertContains('{prefix}stats_resource_idx', $mixed['covered']);
        $this->assertNotContains('{prefix}stats_resource_idx', $mixed['omitted']);
        foreach ([1 => 'idx_country_dt', 2 => '{prefix}stats_searchterms_idx', 5 => 'idx_privacy_email'] as $at => $name) {
            $indexes['wp_slim_stats'] = $keys;
            unset($indexes['wp_slim_stats'][$at]);
            $state = Schema::indexState($this->db($tables, $indexes), 'slim_stats', 'wp_');
            $this->assertSame([$name], $state['missing']);
        }
        foreach ($first as $at) {
            foreach (['Visible' => 'NO', 'Sub_part' => 5, 'Non_unique' => 0, 'Column_name' => 'email'] as $field => $bad) {
                $indexes['wp_slim_stats'] = $keys;
                $indexes['wp_slim_stats'][$at][$field] = $bad;
                $state = Schema::indexState($this->db($tables, $indexes), 'slim_stats', 'wp_');
                $this->assertContains('idx_goal_queries', $state['missing']);
                $this->assertContains('{prefix}stats_dt_visit_idx', $state['missing']);
            }
        }
    }

    public function testDisabledOptionalGroupIsNotRebuilt(): void
    {
        [$tables, $indexes] = $this->healthy();

        $group = [];
        foreach (Schema::optionalGroup('db_indexes') as [$suffix, $index]) {
            $this->assertSame('slim_stats', $suffix);
            $group[] = Schema::resolve($index, 'wp_');
        }

        $indexes['wp_slim_stats'] = array_values(array_diff($indexes['wp_slim_stats'], $group));

        $report = Schema::ensure(
            $this->db($tables, $indexes),
            'wp_',
            static fn() => 'utf8mb4_unicode_ci',
            ['db_indexes']
        );

        $this->assertSame(
            [],
            $this->queries,
            'the Database Indexes toggle DROPs these four; rebuilding them makes the toggle a '
                . 'no-op that reverses itself on the next admin_init'
        );

        foreach ($group as $index) {
            $this->assertNotContains($index, $report['present']);
        }
    }

    public function testReturningDimensionIsQuotedForMariaDbOnFreshAndUpgradedInstalls(): void
    {
        $this->assertStringContainsString('`returning` TINYINT', Schema::createTableSql('slim_ecommerce', 'wp_', 'utf8mb4_unicode_ci'));
        $this->assertStringContainsString('ADD COLUMN `returning` TINYINT', Schema::addColumnSql('slim_ecommerce', 'returning', 'wp_'));
    }

    /** One row per order, and the lines of an order together: every query finds an order by its id alone. */
    public function testShopOrdersAndTheirLinesHaveTheirOwnTables(): void
    {
        $orders = Schema::createTableSql('slim_ecommerce', 'wp_', 'utf8mb4_unicode_ci');
        $lines  = Schema::createTableSql('slim_ecommerce_items', 'wp_', 'utf8mb4_unicode_ci');
        $this->assertMatchesRegularExpression('/PRIMARY KEY \(order_id\)/', $orders);
        $this->assertMatchesRegularExpression('/PRIMARY KEY \(order_id, kind, item_id\)/', $lines);
        $this->assertSame('item_id', Schema::indexes('slim_ecommerce_items')['idx_ecommerce_item'] ?? '');
        $this->assertSame('product_id', Schema::indexes('slim_ecommerce_items')['idx_ecommerce_product'] ?? '');
        $this->assertStringNotContainsString('item_id', $orders);
        $this->assertStringNotContainsString('FOREIGN KEY', $lines, 'the layout change of the visit tables refuses a key that points at slim_ecommerce');
        foreach (['net', 'refund', 'discount'] as $money) {
            $this->assertMatchesRegularExpression('/\b' . $money . ' DECIMAL\(19,6\)/', $orders);
            $this->assertMatchesRegularExpression('/\b' . $money . ' DECIMAL\(19,6\)/', $lines);
        }
    }

    /** The visit and trend queries of the shop report must find every order column in one index, or they read the whole table. */
    public function testTheShopTableHasAnIndexThatAnswersTheTrendQueriesAlone(): void
    {
        $this->assertSame('coupon, currency, dt, status, stat_id, net', Schema::indexes('slim_ecommerce')['idx_ecommerce_sales'] ?? '');
    }

    /**
     * A shop table from 6.1.5 lacks columns that only the shop report's update button adds. The button
     * builds the indexes too, so the first admin request after an update must build none of them, not
     * even one whose own columns are already there. With the columns in place ensure() repairs it.
     */
    public function testAShopTableFromAnOlderReleaseWaitsForItsOwnUpdateButton(): void
    {
        [$tables, $indexes] = $this->healthy();
        $indexes['wp_slim_ecommerce'] = array_values(array_diff($indexes['wp_slim_ecommerce'], ['idx_ecommerce_sales']));
        $columns = array_map(static fn($definition) => strtolower(explode(' ', $definition)[0]), Schema::columns('slim_ecommerce'));
        $older   = array_diff_key($columns, ['base_currency' => 1, 'cohort_id' => 1]);

        $report = Schema::ensure($this->db($tables, $indexes, '', ['wp_slim_ecommerce' => $older]), 'wp_', static fn() => 'utf8mb4_unicode_ci');
        $this->assertSame([], $this->queries);
        $this->assertArrayHasKey('wp_slim_ecommerce.idx_ecommerce_sales', $report['indexes_skipped_missing_column']);

        $report = Schema::ensure($this->db($tables, $indexes, '', ['wp_slim_ecommerce' => $columns]), 'wp_', static fn() => 'utf8mb4_unicode_ci');
        $this->assertSame(['idx_ecommerce_sales'], $report['indexes']);
    }

    /** Orders and lines in one table: nothing is built, and the old meaning of an index name is not reported as damage. */
    public function testAShopTableWithOrdersAndLinesTogetherIsLeftToItsUpdateButton(): void
    {
        [$tables, $indexes] = $this->healthy();
        $tables  = array_values(array_diff($tables, ['wp_slim_ecommerce_items']));
        $columns = array_map(static fn($definition) => strtolower(explode(' ', $definition)[0]), Schema::columns('slim_ecommerce'));
        $columns = array_merge($columns, ['item_id' => 'bigint unsigned', 'kind' => 'tinyint unsigned']);
        $indexes['wp_slim_ecommerce'] = [];
        foreach (['currency', 'kind', 'dt', 'status', 'stat_id', 'net'] as $position => $column) {
            $indexes['wp_slim_ecommerce'][] = ['Key_name' => 'idx_ecommerce_sales', 'Seq_in_index' => $position + 1, 'Column_name' => $column, 'Sub_part' => null, 'Non_unique' => 1, 'Index_type' => 'BTREE', 'Collation' => 'A'];
        }

        $report = Schema::ensure($this->db($tables, $indexes, '', ['wp_slim_ecommerce' => $columns]), 'wp_', static fn() => 'utf8mb4_unicode_ci');
        $this->assertSame([], $this->queries);
        $this->assertSame([], $report['failed']);
        $this->assertSame([], $report['tables'], 'the lines table is made by the update, not here');
    }

    public function testCreationOrderSatisfiesEveryDeclaredDependency(): void
    {
        $created = [];

        foreach (Schema::creationOrder() as $suffix) {
            $sql = Schema::createTableSql($suffix, 'wp_', 'utf8mb4_unicode_ci');

            if (preg_match('/LIKE `wp_(\w+)`/', $sql, $m)) {
                $this->assertContains($m[1], $created, "{$suffix} is created LIKE {$m[1]}, which does not exist yet");
            }

            if (preg_match('/REFERENCES wp_(\w+)\(/', $sql, $m)) {
                $this->assertContains($m[1], $created, "{$suffix} has an FK to {$m[1]}, which does not exist yet");
            }

            $created[] = $suffix;
        }

        // The drop order is the FK-safe one and is NOT the reverse of the above: creating is
        // additionally constrained by LIKE. Pin that they differ, so a future "tidy-up" that
        // makes one array_reverse() of the other fails here instead of on a fresh install.
        $this->assertNotSame(
            array_reverse(Schema::tables()),
            Schema::creationOrder(),
            'creation order is constrained by LIKE as well as by the FK, so it cannot be the '
                . 'reverse of the drop order'
        );
    }

    /**
     * The ADD and the CREATE must render one column identically.
     *
     * This is the single fragment where a fresh install and an upgraded one could disagree about
     * the same column, and the disagreement would be invisible to the source gate: the manifest
     * would still hold exactly one declaration, and the two renderings of it would differ. That
     * is C39 in one line, which is why columnSql() exists rather than two sprintf() calls.
     */
    // ── F4: the column read model ────────────────────────────────────────────

    public function testEnsureSkipsAnIndexWhoseColumnsAreMissing(): void
    {
        // The upgrade gap D68 opens: `idx_vid_hash_dt` is in the manifest the moment the
        // release lands, but `vid_hash` reaches an upgraded install only when the
        // AddVisitIdentity migration runs. In between, ensure() runs on every version-gated
        // admin_init — and a CREATE INDEX naming a missing column fails on EVERY pass,
        // stamping failures for a state that is expected and self-healing. The index must be
        // SKIPPED and the skip reported, then built normally on the pass after the column
        // exists (the healthy() cases cover that half).
        $columns = [];
        foreach (Schema::columns('slim_stats') as $field => $definition) {
            if ('vid_hash' === $field) {
                continue;
            }
            $columns[$field] = strtolower(explode(' ', $definition)[0]);
        }

        [$tables, $indexes] = $this->healthy();
        // The index is absent from the table too — that is the whole situation.
        $indexes['wp_slim_stats'] = array_values(array_diff(
            $indexes['wp_slim_stats'],
            ['idx_vid_hash_dt']
        ));

        $report = Schema::ensure(
            $this->db($tables, $indexes, '', ['wp_slim_stats' => $columns]),
            'wp_',
            static fn() => 'utf8mb4_unicode_ci'
        );

        foreach ($this->queries as $sql) {
            $this->assertStringNotContainsString(
                'idx_vid_hash_dt',
                $sql,
                'ensure() must not try to build an index on a column the table does not have'
            );
        }

        $this->assertSame(
            ['wp_slim_stats.idx_vid_hash_dt' => 'vid_hash'],
            $report['indexes_skipped_missing_column'],
            'the skip must be REPORTED — silent is how a permanently missing index looks healthy'
        );
        $this->assertNotContains(
            'idx_vid_hash_dt',
            $report['failed'],
            'an expected, self-healing state is not a failure'
        );
    }

    public function testEnsureDefersMigrationOwnedIndexes(): void
    {
        // B2 (release review 2026-10-13): these are prefix indexes over the whole fact
        // table, and ensure() runs on admin_init right after the update. Built there, the
        // first admin page after updating sits through them; the Migration page owns them.
        [$tables, $indexes] = $this->healthy();
        $deferred = ['idx_goal_queries', 'idx_funnel_queries', 'idx_privacy_email'];
        $indexes['wp_slim_stats']  = array_values(array_diff($indexes['wp_slim_stats'], $deferred));
        $indexes['wp_slim_events'] = array_values(array_diff($indexes['wp_slim_events'], ['idx_events_notes_dt']));

        $report = Schema::ensure($this->db($tables, $indexes), 'wp_', static fn() => 'utf8mb4_unicode_ci');

        $this->assertSame([], $this->queries, 'ensure() must leave migration-owned indexes to the Migration page');
        $this->assertSame([...$deferred, 'idx_events_notes_dt'], $report['indexes_deferred_to_migration']);
        $this->assertSame([], $report['failed']);
    }

    public function testColumnStateReportsAHealthyTableAsFullyPresent(): void
    {
        [$tables, $indexes] = $this->healthy();

        $state = Schema::columnState($this->db($tables, $indexes), 'slim_stats', 'wp_');

        $this->assertSame([], $state['missing']);
        $this->assertSame([], $state['undeclared']);
        $this->assertSame([], $state['narrow']);
        $this->assertSame(array_keys(Schema::columns('slim_stats')), $state['present']);
    }

    public function testColumnStateNamesAMissingColumn(): void
    {
        // The ua_id shape (PITFALLS 30): declared in the manifest, absent from an install that
        // has not run the optional migration. Reportable now; reportable by nothing before.
        $columns = [];
        foreach (Schema::columns('slim_stats') as $field => $definition) {
            if ('ua_id' === $field) {
                continue;
            }
            $columns[$field] = strtolower(explode(' ', $definition)[0]);
        }

        [$tables, $indexes] = $this->healthy();
        $db = $this->db($tables, $indexes, '', ['wp_slim_stats' => $columns]);

        $this->assertSame(['ua_id'], Schema::columnState($db, 'slim_stats', 'wp_')['missing']);
    }

    public function testColumnStateNamesANarrowColumnButNotAWideOne(): void
    {
        // THE MEASURED CASE. The 4.8.2 upgrade block declared `email VARCHAR(255)` while the
        // manifest declares 256, so every install upgraded from below 4.8.2 is one character
        // short — permanently, because its version stamp means the repaired block never runs
        // again. Narrower truncates; wider is somebody else's ALTER and not a hazard.
        $columns = [];
        foreach (Schema::columns('slim_stats') as $field => $definition) {
            $columns[$field] = strtolower(explode(' ', $definition)[0]);
        }
        $columns['email']    = 'varchar(255)';
        $columns['username'] = 'varchar(512)';

        [$tables, $indexes] = $this->healthy();
        $state = Schema::columnState($this->db($tables, $indexes, '', ['wp_slim_stats' => $columns]), 'slim_stats', 'wp_');

        $this->assertArrayHasKey('email', $state['narrow']);
        $this->assertSame('255, declared 256', $state['narrow']['email']);
        $this->assertArrayNotHasKey('username', $state['narrow'], 'a WIDER column is not drift worth reporting');
    }

    public function testColumnStateIgnoresIntegerWidthsAcrossServerVersions(): void
    {
        // MySQL 8.0.19 REMOVED the display width from integer types. A column declared
        // `INT(10) UNSIGNED` reports as `int unsigned` on 8.x and `int(10) unsigned` on ADR-2's
        // 5.6 floor — so comparing them would flag every integer column on every 8.x install.
        // A normaliser that is right on one server and wrong on the other is a second parser
        // disagreeing with the first, which is this programme's most repeated defect.
        $columns = [];
        foreach (Schema::columns('slim_stats') as $field => $definition) {
            $columns[$field] = strtolower(explode(' ', $definition)[0]);
        }
        // NARROWER display widths, deliberately. `int unsigned` (8.0.19+, no width at all) is
        // skipped by any implementation and so proves nothing — the first version of this test
        // used it and a mutation that compared EVERY parenthesised number SURVIVED. A smaller
        // width is what a naive comparison reports as truncation and what a correct one ignores.
        $columns['dt']           = 'int(8) unsigned';
        $columns['content_id']   = 'bigint(12) unsigned';
        $columns['screen_width'] = 'smallint(4) unsigned';

        [$tables, $indexes] = $this->healthy();
        $state = Schema::columnState($this->db($tables, $indexes, '', ['wp_slim_stats' => $columns]), 'slim_stats', 'wp_');

        $this->assertSame([], $state['narrow'], 'an integer type must never be reported as drift');
        $this->assertSame([], $state['missing']);
    }

    public function testColumnStateReportsNothingWhenTheTableCannotBeRead(): void
    {
        // Same contract as indexState(): a probe that could not look is not an answer in either
        // direction. Reporting `missing` here would make a fresh external-DB install announce
        // its entire schema as absent.
        $state = Schema::columnState($this->db([], []), 'slim_stats', 'wp_');

        $this->assertSame([], $state['missing']);
        $this->assertSame([], $state['present']);
    }

    public function testColumnStateNamesAnUndeclaredColumn(): void
    {
        // `plugins` on an install that never ran the 4.8.4.1 drop. Not a hazard, but the
        // manifest cannot claim to describe a table it has not looked at.
        $columns = ['plugins' => 'varchar(255)'];
        foreach (Schema::columns('slim_stats') as $field => $definition) {
            $columns[$field] = strtolower(explode(' ', $definition)[0]);
        }

        [$tables, $indexes] = $this->healthy();
        $state = Schema::columnState($this->db($tables, $indexes, '', ['wp_slim_stats' => $columns]), 'slim_stats', 'wp_');

        $this->assertSame(['plugins'], $state['undeclared']);
    }

    public function test_optional_column_absence_is_expected_until_completion_but_physical_state_stays_honest(): void
    {
        [$tables, $indexes] = $this->healthy();
        $columns = [];
        foreach (['slim_stats', 'slim_stats_archive'] as $suffix) {
            foreach (Schema::columns($suffix) as $field => $definition) {
                if (!in_array($field, ['ua_id', 'vid_hash'], true)) {
                    $columns['wp_' . $suffix][$field] = strtolower(explode(' ', $definition)[0]);
                }
            }
        }
        $db = $this->db($tables, $indexes, '', $columns);
        $raw = Schema::columnDrift($db, 'wp_');
        $this->assertContains('ua_id', Schema::columnState($db, 'slim_stats', 'wp_')['missing']);
        $this->assertContains('ua_id', Schema::columnState($db, 'slim_stats_archive', 'wp_')['missing']);
        $required = Schema::requiredColumnDrift($raw, []);
        foreach (['slim_stats', 'slim_stats_archive'] as $suffix) {
            $this->assertNotContains($suffix . '.ua_id', $required['missing']);
            $this->assertContains($suffix . '.vid_hash', $required['missing']);
        }
        $this->assertSame($raw, Schema::requiredColumnDrift($raw, ['add-user-agent-dimension']));
        $this->assertSame([], $this->queries);
    }

    public function test_partial_optional_install_does_not_hide_required_or_narrow_columns(): void
    {
        $raw = ['missing' => ['slim_stats_archive.ua_id', 'slim_stats.vid_hash'],
            'narrow' => ['slim_stats.city' => '255, declared 256', 'slim_stats.username' => '254, declared 256']];
        $required = Schema::requiredColumnDrift($raw, []);
        $this->assertSame(['slim_stats.vid_hash'], $required['missing']);
        $this->assertSame($raw['narrow'], $required['narrow']);
        $this->assertSame($raw, Schema::requiredColumnDrift($raw, ['add-user-agent-dimension']));
    }

    public function testEnsureReportsColumnDriftWithoutRepairingIt(): void
    {
        // F4's whole design in one assertion: the drift is REPORTED and no ALTER is issued.
        // ensure() runs on admin_init, and rebuilding a 443k-row fact table there is the hazard
        // S7 removed.
        $columns = [];
        foreach (Schema::columns('slim_stats') as $field => $definition) {
            if ('ua_id' === $field) {
                continue;
            }
            $columns[$field] = strtolower(explode(' ', $definition)[0]);
        }
        $columns['email'] = 'varchar(255)';

        [$tables, $indexes] = $this->healthy();
        $db     = $this->db($tables, $indexes, '', ['wp_slim_stats' => $columns]);
        $report = Schema::ensure($db, 'wp_', static fn() => 'utf8mb4_unicode_ci');

        $this->assertContains('slim_stats.ua_id', $report['columns_missing']);
        $this->assertArrayHasKey('slim_stats.email', $report['columns_narrow']);

        foreach ($this->queries as $sql) {
            $this->assertStringNotContainsStringIgnoringCase(
                'ALTER TABLE',
                $sql,
                'ensure() must REPORT column drift, never repair it — this runs on admin_init'
            );
        }
    }

    public function testAddedColumnMatchesTheCreatedOne(): void
    {
        $created = Schema::createTableSql('slim_stats', 'wp_', 'utf8mb4_unicode_ci');

        foreach (['email', 'fingerprint', 'tz_offset', 'ua_id', 'vid_hash'] as $column) {
            $added = Schema::addColumnSql('slim_stats', $column, 'wp_');

            $this->assertStringStartsWith("ALTER TABLE `wp_slim_stats` ADD COLUMN {$column} ", $added);

            $fragment = substr($added, strlen('ALTER TABLE `wp_slim_stats` ADD COLUMN '));

            $this->assertStringContainsString(
                $fragment,
                $created,
                "the ALTER renders {$column} differently from the CREATE, so an upgraded install "
                    . 'and a fresh one end up with differently shaped tables'
            );
        }
    }

    public function testAfterIsOptionalAndNotDerivedFromDeclarationOrder(): void
    {
        // `tz_offset` is declared AFTER `ua_id` in the manifest and must be added AFTER
        // `outbound_resource` on a 4.8.4.1 upgrade, where `ua_id` does not exist yet. Deriving
        // position from the manifest would emit `AFTER ua_id` and fail on every such install.
        $this->assertSame(
            'ALTER TABLE `wp_slim_stats` ADD COLUMN tz_offset SMALLINT DEFAULT 0 AFTER outbound_resource',
            Schema::addColumnSql('slim_stats', 'tz_offset', 'wp_', 'outbound_resource')
        );

        $this->assertStringNotContainsString(
            'AFTER',
            Schema::addColumnSql('slim_stats', 'tz_offset', 'wp_'),
            'position is a caller\'s argument, not a manifest property'
        );
    }

    public function testTheArchiveFollowsSlimStatsThroughLike(): void
    {
        $this->assertSame(
            str_replace('wp_slim_stats', 'wp_slim_stats_archive', Schema::addColumnSql('slim_stats', 'email', 'wp_')),
            Schema::addColumnSql('slim_stats_archive', 'email', 'wp_'),
            'the archive is declared `like` slim_stats, so one column has one definition across '
                . 'both — the pair that shipped as VARCHAR(256) and VARCHAR(255) in adjacent lines'
        );
    }

    public function testAddingAnUndeclaredColumnIsRefused(): void
    {
        // PITFALLS 30, made unrepresentable. A migration that adds a column the manifest does not
        // know about means a fresh install is born without it and pays a fact-table ALTER to
        // catch up, while an upgraded one already has it.
        $this->expectException(\InvalidArgumentException::class);
        Schema::addColumnSql('slim_stats', 'no_such_column', 'wp_');
    }

    public function test_failed_column_observation_is_not_a_healthy_schema(): void
    {
        $db = $this->db([], [], 'access denied');
        $this->assertTrue(Schema::columnState($db, 'slim_stats', 'wp_')['unavailable'] ?? false);
        $this->assertNotEmpty(Schema::columnDrift($db, 'wp_')['unavailable'] ?? []);
    }

    public function test_archive_only_drift_is_observed_without_reconciling_its_indexes(): void
    {
        [$tables, $indexes] = $this->healthy();
        $columns = [];
        foreach (Schema::columns('slim_stats_archive') as $field => $definition) {
            if ('dt_out' !== $field) { $columns[$field] = strtolower(explode(' ', $definition)[0]); }
        }
        $report = Schema::ensure($this->db($tables, $indexes, '', ['wp_slim_stats_archive' => $columns]), 'wp_', static fn () => '');
        $this->assertContains('slim_stats_archive.dt_out', $report['columns_missing']);
        $this->assertSame([], $this->queries);
    }

}
