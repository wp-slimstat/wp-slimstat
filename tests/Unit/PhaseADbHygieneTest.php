<?php
declare(strict_types=1);

namespace WpSlimstat\Tests\Unit;

use Brain\Monkey\Functions;
use SlimStat\Ecommerce\OrderData;
use SlimStat\Heatmap\Query as HeatmapQuery;
use SlimStat\Schema\Schema;

class PhaseADbHygieneTest extends WpSlimstatTestCase
{
    /** @var mixed */
    private $originalWpdb;

    /** @var array<string,mixed> */
    private array $originalSettings = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalWpdb     = $GLOBALS['wpdb'] ?? null;
        $this->originalSettings = \wp_slimstat::$settings;
    }

    protected function tearDown(): void
    {
        \wp_slimstat::$settings = $this->originalSettings;
        \wp_slimstat::$wpdb     = $this->originalWpdb;
        if (null === $this->originalWpdb) {
            unset($GLOBALS['wpdb']);
        } else {
            $GLOBALS['wpdb'] = $this->originalWpdb;
        }
        parent::tearDown();
    }

    public function test_schema_max_row_bytes_includes_varbinary_and_stays_under_mysql_limit(): void
    {
        $charOnly = Schema::declaredCharBytes('slim_stats', 4);
        $fullRow  = Schema::maxRowBytes('slim_stats', 4);

        $this->assertGreaterThan($charOnly + 5000, $fullRow, 'must include 7x VARBINARY(764) + fixed columns + prefixes');
        $this->assertLessThan(65535, $fullRow, 'must stay under MySQL 65,535-byte row limit');
    }

    public function test_archive_tables_have_lean_indexes_and_gdpr_event_id_index(): void
    {
        $statsArchiveSql = Schema::createTableSql('slim_stats_archive', 'wp_', 'utf8mb4_unicode_ci');
        $this->assertStringContainsString('INDEX wp_slim_stats_archive_dt_idx (dt)', $statsArchiveSql);
        $this->assertStringNotContainsString('idx_dt_browser_browser_version', $statsArchiveSql);
        $this->assertStringNotContainsString('idx_goal_queries', $statsArchiveSql);
        $this->assertStringNotContainsString('idx_funnel_queries', $statsArchiveSql);

        $eventsArchiveSql = Schema::createTableSql('slim_events_archive', 'wp_', 'utf8mb4_unicode_ci');
        $this->assertStringContainsString('INDEX idx_events_archive_id (id)', $eventsArchiveSql);
    }

    public function test_heatmap_schema_has_covering_list_index_dt_first_page_index_and_tinyint_seq(): void
    {
        $cols    = Schema::columns('slim_heatmap');
        $indexes = Schema::indexes('slim_heatmap');

        $this->assertStringStartsWith('TINYINT UNSIGNED', $cols['seq']);
        $this->assertStringStartsWith('MEDIUMINT UNSIGNED', $cols['y']);
        $this->assertSame('page, kind, dt, device', $indexes['idx_heatmap_page_dt']);
        $this->assertSame('kind, dt, page, device, flags', $indexes['idx_heatmap_list_v2']);
        $this->assertTrue(Schema::isMigrationIndex('slim_heatmap', 'idx_heatmap_page_dt'));
        $this->assertTrue(Schema::isMigrationIndex('slim_heatmap', 'idx_heatmap_list_v2'));
        $this->assertTrue(Schema::isMigrationIndex('slim_events_archive', 'idx_events_archive_id'));
    }

    public function test_schema_ensure_succeeds_without_admin_ddl_on_upgraded_v615_heatmap_and_events_archive(): void
    {
        $ddlQueries = [];
        $tables     = [
            'wp_slim_stats', 'wp_slim_stats_archive', 'wp_slim_events', 'wp_slim_events_archive',
            'wp_slim_user_agents', 'wp_slim_meta', 'wp_slim_heatmap', 'wp_slim_heatmap_elements',
        ];
        $tableCols = [];
        foreach (['slim_stats', 'slim_stats_archive', 'slim_events', 'slim_events_archive', 'slim_user_agents', 'slim_meta', 'slim_heatmap', 'slim_heatmap_elements'] as $suffix) {
            $rows = [];
            foreach (Schema::columns($suffix) as $name => $def) {
                $rows[] = ['Field' => $name, 'Type' => strtolower(strtok($def, ' '))];
            }
            $tableCols['wp_' . $suffix] = $rows;
        }
        $buildIdxRows = static function (array $defs): array {
            $out = [];
            foreach ($defs as $keyName => $cols) {
                foreach (explode(',', $cols) as $i => $col) {
                    $col = trim($col);
                    $sub = null;
                    if (preg_match('/^(\w+)\((\d+)\)$/', $col, $m)) {
                        $col = $m[1];
                        $sub = $m[2];
                    }
                    $out[] = [
                        'Key_name'     => $keyName,
                        'Seq_in_index' => $i + 1,
                        'Column_name'  => $col,
                        'Sub_part'     => $sub,
                        'Non_unique'   => 1,
                        'Index_type'   => 'BTREE',
                        'Collation'    => 'A',
                    ];
                }
            }
            return $out;
        };
        $tableIdxs = [
            // v6.1.5 upgraded heatmap table: legacy idx_heatmap_page (device, dt) & idx_heatmap_list (without device).
            'wp_slim_heatmap'        => $buildIdxRows([
                'idx_heatmap_page' => 'page, kind, device, dt',
                'idx_heatmap_list' => 'kind, dt, page, flags',
            ]),
            // v6.1.5 upgraded slim_events_archive: only dt index, missing idx_events_archive_id.
            'wp_slim_events_archive' => $buildIdxRows([
                'wp_slim_stat_events_archive_idx' => 'dt',
            ]),
            'wp_slim_events'         => $buildIdxRows([
                'wp_slim_stat_events_idx' => 'dt',
                'idx_events_notes_dt'     => 'dt, notes(64)',
            ]),
            'wp_slim_user_agents'    => $buildIdxRows(Schema::indexes('slim_user_agents')),
            'wp_slim_stats'          => $buildIdxRows(array_combine(
                array_map(static fn($k) => Schema::resolve($k, 'wp_'), array_keys(Schema::indexes('slim_stats'))),
                array_values(Schema::indexes('slim_stats'))
            )),
        ];

        $db             = \Mockery::mock(\wpdb::class);
        $db->prefix     = 'wp_';
        $db->last_error = '';
        $db->shouldReceive('suppress_errors')->andReturn(false);
        $db->shouldReceive('esc_like')->andReturnUsing(static fn($s) => addcslashes((string) $s, '_%\\'));
        $db->shouldReceive('prepare')->andReturnUsing(static fn($sql, ...$args) => vsprintf(str_replace(['%s', '%d'], ["'%s'", '%d'], $sql), is_array($args[0] ?? null) ? $args[0] : $args));
        $db->shouldReceive('get_col')->andReturnUsing(static function ($sql) use ($tables) {
            if (false !== stripos((string) $sql, 'SHOW TABLES')) {
                return $tables;
            }
            return [];
        });
        $db->shouldReceive('get_results')->andReturnUsing(static function ($sql) use ($tableCols, $tableIdxs) {
            if (preg_match('/SHOW COLUMNS FROM `?(\w+)`?/i', (string) $sql, $m)) {
                return $tableCols[$m[1]] ?? [];
            }
            if (preg_match('/SHOW INDEX FROM `?(\w+)`?/i', (string) $sql, $m)) {
                return $tableIdxs[$m[1]] ?? [];
            }
            return [];
        });
        $db->shouldReceive('query')->andReturnUsing(static function ($sql) use (&$ddlQueries) {
            $ddlQueries[] = (string) $sql;
            return true;
        });

        $report = Schema::ensure($db, 'wp_', static fn() => 'utf8mb4_unicode_ci');

        $this->assertSame([], $report['failed'], 'upgraded v6.1.5 heatmap & archive tables must never fail Schema::ensure()');
        $this->assertSame([], $ddlQueries, 'upgraded tables must not execute bare synchronous CREATE INDEX on admin_init');
        $this->assertContains('idx_heatmap_page_dt', $report['indexes_deferred_to_migration']);
        $this->assertContains('idx_heatmap_list_v2', $report['indexes_deferred_to_migration']);
        $this->assertContains('idx_events_archive_id', $report['indexes_deferred_to_migration']);
    }

    public function test_heatmap_joined_queries_use_direct_author_predicate_without_unbounded_subquery(): void
    {
        $queries        = [];
        $db             = \Mockery::mock(\wpdb::class);
        $db->prefix     = 'wp_';
        $db->last_error = '';
        $db->ready      = false;
        $db->shouldReceive('suppress_errors')->andReturn(false);
        $db->shouldReceive('esc_like')->andReturnUsing(static fn($text) => addcslashes((string) $text, '_%\\'));
        $db->shouldReceive('prepare')->andReturnUsing(static function ($sql, ...$args) {
            $flat = isset($args[0]) && is_array($args[0]) ? $args[0] : $args;
            return vsprintf(str_replace(['%s', '%d'], ["'%s'", '%d'], $sql), $flat);
        });
        $db->shouldReceive('get_results')->andReturnUsing(static function ($sql) use (&$queries) {
            $queries[] = (string) $sql;
            return [];
        });
        $GLOBALS['wpdb']    = $db;
        \wp_slimstat::$wpdb = $db;

        try {
            \wp_slimstat::$report_scope_override = [
                'where'  => "author = 'editor_alice'",
                'humans' => "(author = 'editor_alice') AND (browser_type IS NULL OR browser_type <> 1)",
                'cache'  => 'editor-alice',
            ];

            HeatmapQuery::deviceViews('/pricing', 1800000, 1900000);
            HeatmapQuery::legacyPoints('/pricing', '', 't1.dt BETWEEN 1800000 AND 1900000');

            $joinedSql = implode("\n", $queries);
            $this->assertStringContainsString("t1.author = 'editor_alice'", $joinedSql);
            $this->assertStringNotContainsString('t1.id IN (SELECT id FROM', $joinedSql);
        } finally {
            \wp_slimstat::$report_scope_override = null;
        }
    }

    public function test_ecommerce_order_data_zeroes_order_only_fields_on_child_rows(): void
    {
        Functions\stubs([
            'wp_date'               => static fn($fmt, $ts) => gmdate((string) $fmt, (int) $ts),
            'wp_timezone'           => static fn() => new \DateTimeZone('UTC'),
            'wp_check_invalid_utf8' => static fn($s) => (string) $s,
            'wp_strip_all_tags'     => static fn($s) => strip_tags((string) $s),
            'home_url'              => static fn() => 'https://example.com',
        ]);

        $date = new class {
            public function getTimestamp(): int { return 1790000000; }
        };
        $lineItem = new class {
            public function get_variation_id(): int { return 0; }
            public function get_product_id(): int { return 42; }
            public function get_name(): string { return 'Pro Plan'; }
            public function get_total(): string { return '50.00'; }
            public function get_subtotal(): string { return '60.00'; }
            public function get_quantity(): int { return 2; }
        };
        $coupon = new class {
            public function get_code(): string { return 'SAVE10'; }
            public function get_discount(): string { return '10.00'; }
        };
        $order = new class($date, $lineItem, $coupon) {
            private $date;
            private $line;
            private $coupon;
            public function __construct($d, $l, $c) { $this->date = $d; $this->line = $l; $this->coupon = $c; }
            public function get_type(): string { return 'shop_order'; }
            public function get_date_created() { return $this->date; }
            public function get_id(): int { return 1001; }
            public function get_currency(): string { return 'USD'; }
            public function get_status(): string { return 'completed'; }
            public function get_customer_id(): int { return 7; }
            public function get_meta(string $key, bool $single = true): string {
                $map = [
                    '_wc_order_attribution_source_type'  => 'utm',
                    '_wc_order_attribution_utm_source'   => 'google',
                    '_wc_order_attribution_utm_medium'   => 'cpc',
                    '_wc_order_attribution_utm_campaign' => 'spring',
                ];
                return $map[$key] ?? '';
            }
            public function get_refunds(): array { return []; }
            public function get_total(): string { return '65.00'; }
            public function get_total_tax(): string { return '5.00'; }
            public function get_shipping_total(): string { return '10.00'; }
            public function get_discount_total(): string { return '10.00'; }
            public function get_items(string $type): array {
                return 'line_item' === $type ? [11 => $this->line] : [22 => $this->coupon];
            }
        };

        $rows = OrderData::rows($order);
        $this->assertCount(3, $rows);

        // Order summary row (kind=0) preserves tax, shipping, customer, and attribution fallback.
        $this->assertSame(0, $rows[0]['kind']);
        $this->assertSame('5.000000', $rows[0]['tax']);
        $this->assertSame('10.000000', $rows[0]['shipping']);
        $this->assertSame(1, $rows[0]['customer']);
        $this->assertSame('google', $rows[0]['source']);
        $this->assertSame('spring', $rows[0]['campaign']);

        // Line item (kind=1) and coupon (kind=2) rows do not clone order-level fields.
        foreach ([$rows[1], $rows[2]] as $child) {
            $this->assertSame('0.000000', $child['tax']);
            $this->assertSame('0.000000', $child['shipping']);
            $this->assertSame(0, $child['customer']);
            $this->assertSame('', $child['channel']);
            $this->assertSame('', $child['source']);
            $this->assertSame('', $child['campaign']);
        }
    }

    public function test_purge_batch_pre_drains_heatmap_children_in_chunks_when_ready(): void
    {
        Functions\stubs([
            'get_option' => static function ($name, $default = false) {
                return \SlimStat\Heatmap\Store::STATE === $name ? ['schema' => \SlimStat\Heatmap\Store::SCHEMA] : $default;
            },
        ]);

        $queries = [];
        $hmDeletes = 0;
        $db = new class($queries, $hmDeletes) {
            public string $last_error = '';
            private array $queries;
            private int $hmDeletes;
            public function __construct(array &$queries, int &$hmDeletes) {
                $this->queries   = &$queries;
                $this->hmDeletes = &$hmDeletes;
            }
            public function prepare(string $sql, ...$args): string {
                return vsprintf(str_replace('%d', '%d', $sql), $args);
            }
            public function get_col(string $sql): array {
                $this->queries[] = $sql;
                if (false !== strpos($sql, 'slim_events')) {
                    if (false !== strpos($sql, 'UNION')) {
                        return [];
                    }
                    return ['101', '102'];
                }
                if (false !== strpos($sql, 'slim_heatmap')) {
                    return ['101'];
                }
                return [];
            }
            public function query(string $sql) {
                $this->queries[] = $sql;
                if (false !== strpos($sql, 'DELETE FROM wp_slim_heatmap')) {
                    $this->hmDeletes++;
                    return 1 === $this->hmDeletes ? 5000 : 120;
                }
                if (false !== strpos($sql, 'DELETE s FROM wp_slim_stats')) {
                    return 2;
                }
                return 0;
            }
        };

        $res = \SlimStat\Utils\PurgeArchive::purgeBatch($db, 'wp_', 1000, 2000, false, ['event_id', 'id', 'dt'], ['id', 'dt']);

        $this->assertSame('', $res['error']);
        $this->assertSame(2, $res['stats']);
        $this->assertSame(2, $hmDeletes, 'must loop chunked heatmap deletes while rows deleted >= 5000');

        $hmIdx     = null;
        $parentIdx = null;
        foreach ($queries as $i => $sql) {
            if (null === $hmIdx && false !== strpos($sql, 'DELETE FROM wp_slim_heatmap')) {
                $hmIdx = $i;
            }
            if (null === $parentIdx && false !== strpos($sql, 'DELETE s FROM wp_slim_stats')) {
                $parentIdx = $i;
            }
        }
        $this->assertNotNull($hmIdx);
        $this->assertNotNull($parentIdx);
        $this->assertLessThan($parentIdx, $hmIdx, 'heatmap children must be drained before parent slim_stats DELETE');
    }

    public function test_purge_batch_proceeds_when_heatmap_table_missing_despite_stale_ready_state(): void
    {
        Functions\stubs([
            'get_option' => static function ($name, $default = false) {
                return \SlimStat\Heatmap\Store::STATE === $name ? ['schema' => \SlimStat\Heatmap\Store::SCHEMA] : $default;
            },
        ]);

        $db = new class {
            public string $last_error = '';
            public function suppress_errors($suppress = true) { return false; }
            public function prepare(string $sql, ...$args): string {
                return vsprintf($sql, $args);
            }
            public function get_col(string $sql): array {
                $this->last_error = '';
                if (false !== strpos($sql, 'slim_events')) {
                    if (false !== strpos($sql, 'UNION')) {
                        return [];
                    }
                    return ['501', '502'];
                }
                if (false !== strpos($sql, 'slim_heatmap')) {
                    $this->last_error = "Table 'ext_db.wp_slim_heatmap' doesn't exist";
                    return [];
                }
                return [];
            }
            public function query(string $sql) {
                $this->last_error = '';
                if (false !== strpos($sql, 'DELETE s FROM wp_slim_stats')) {
                    return 2;
                }
                return 0;
            }
        };

        $res = \SlimStat\Utils\PurgeArchive::purgeBatch($db, 'wp_', 1000, 2000, false, ['event_id', 'id', 'dt'], ['id', 'dt']);

        $this->assertSame('', $res['error'], 'missing slim_heatmap on external/restored DB must not wedge slim_stats purge');
        $this->assertSame(2, $res['stats']);
    }

    public function test_consent_rest_controller_writes_to_slimstat_wpdb_not_global_wpdb(): void
    {
        $externalWrites = [];
        $globalWrites   = [];

        $makeDb = static function (array &$writes) {
            return new class($writes) {
                public $prefix = 'wp_';
                public $last_error = '';
                private $writes;
                public function __construct(&$writes) { $this->writes = &$writes; }
                public function esc_like($text) { return addcslashes((string) $text, '_%\\'); }
                public function prepare($sql, ...$args) { return $sql; }
                public function update($table, $data, $where, $format = null, $where_format = null) {
                    $this->writes[] = ['op' => 'update', 'table' => $table, 'data' => $data, 'where' => $where];
                    return 1;
                }
                public function get_var($sql = null, $x = 0, $y = 0) { return null; }
                public function query($sql) {
                    $this->writes[] = ['op' => 'query', 'sql' => $sql];
                    return 1;
                }
            };
        };

        $GLOBALS['wpdb']    = $makeDb($globalWrites);
        \wp_slimstat::$wpdb = $makeDb($externalWrites);
        \wp_slimstat::$settings['anonymous_tracking'] = 'on';
        \wp_slimstat::$settings['secret']             = 'unit-test-secret';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.42';

        Functions\stubs([
            'sanitize_text_field' => static fn($s) => trim((string) $s),
            'wp_unslash'          => static fn($s) => is_string($s) ? stripslashes($s) : $s,
            'wp_get_current_user' => static fn() => null,
            'wp_cache_set'        => static fn() => true,
            'do_action'           => static fn() => null,
            'apply_filters'       => static fn($tag, $val) => $val,
        ]);

        $controller = new \SlimStat\Controllers\Rest\ConsentChangeRestController();
        $method     = new \ReflectionMethod($controller, 'upgradeTracking');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $method->invoke($controller, ['statistics' => 'allow'], 'wp_consent_api', 777);

        $this->assertSame([], $globalWrites, 'global $wpdb must not receive external-DB analytics writes');
        $this->assertNotEmpty($externalWrites, 'wp_slimstat::$wpdb must receive consent upgrade update');
        $this->assertSame('wp_slim_stats', $externalWrites[0]['table']);
        $this->assertSame(['id' => 777], $externalWrites[0]['where']);
    }

    public function test_ecommerce_journey_uses_set_based_joins_without_correlated_subqueries(): void
    {
        if (!class_exists('wp_slimstat_db', false)) {
            require_once dirname(__DIR__, 2) . '/admin/view/wp-slimstat-db.php';
        }
        $queries        = [];
        $db             = \Mockery::mock(\wpdb::class);
        $db->prefix     = 'wp_';
        $db->last_error = '';
        $db->shouldReceive('suppress_errors')->andReturn(false);
        $db->shouldReceive('prepare')->andReturnUsing(static function ($sql, ...$args) {
            $flat = isset($args[0]) && is_array($args[0]) ? $args[0] : $args;
            return vsprintf(str_replace(['%s', '%d'], ["'%s'", '%d'], $sql), $flat);
        });
        $db->shouldReceive('get_row')->andReturn(null);
        $db->shouldReceive('get_var')->andReturn(null);
        $db->shouldReceive('get_results')->andReturnUsing(static function ($sql) use (&$queries) {
            $queries[] = (string) $sql;
            return [['sessions' => 10, 'product' => 5, 'cart' => 3, 'checkout' => 2, 'purchase' => 1]];
        });

        $GLOBALS['wpdb']    = $db;
        \wp_slimstat::$wpdb = $db;
        \wp_slimstat::$settings['auto_purge'] = 365;
        \wp_slimstat_db::$filters_normalized = [
            'utime'   => ['start' => 1780000000, 'end' => 1780086400, 'type' => 'custom'],
            'columns' => [],
            'misc'    => ['start_from' => 0, 'limit_results' => 1000, 'filter_op' => 'and'],
        ];

        Functions\stubs([
            'apply_filters'            => static fn($tag, $val) => $val,
            'get_option'               => static fn($k, $d = false) => $d,
            'get_woocommerce_currency' => static fn() => 'USD',
            'is_multisite'             => static fn() => false,
            'wp_date'                  => static fn($fmt, $ts) => gmdate((string) $fmt, (int) $ts),
            'wp_timezone'              => static fn() => new \DateTimeZone('UTC'),
        ]);

        $report = new \SlimStat\Ecommerce\Report();
        $method = new \ReflectionMethod($report, 'journey');
        if (\PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $res = $method->invoke($report);

        $this->assertSame(['sessions' => 10, 'product' => 5, 'cart' => 3, 'checkout' => 2, 'purchase' => 1], $res);
        $this->assertNotEmpty($queries);
        $sql = end($queries);
        $this->assertStringNotContainsString('(SELECT MIN(', $sql, 'must not emit O(V) correlated subqueries');
        $this->assertStringContainsString('LEFT JOIN (SELECT DISTINCT p.visit_id, v.dt', $sql);
        $this->assertStringContainsString('LEFT JOIN (SELECT DISTINCT p.visit_id, p.dt', $sql);
        $this->assertStringContainsString("p.notes LIKE '%[ec:eligible]%' OR p.notes LIKE '%[ec:product]%'", $sql);
    }

    public function test_get_recent_events_emits_limit_on_single_site(): void
    {
        if (!class_exists('wp_slimstat_db', false)) {
            require_once dirname(__DIR__, 2) . '/admin/view/wp-slimstat-db.php';
        }

        if (!defined('ARRAY_A')) {
            define('ARRAY_A', 'ARRAY_A');
        }

        $captured = [];
        $db = new class($captured) {
            public $prefix = 'wp_';
            public $last_error = '';
            private $captured;
            public function __construct(&$captured) { $this->captured = &$captured; }
            public function get_results($sql = null, $output = 'OBJECT') {
                $this->captured[] = (string) $sql;
                return [];
            }
            public function get_var($sql = null, $x = 0, $y = 0) { return null; }
            public function prepare($sql, ...$args) { return $sql; }
        };

        $GLOBALS['wpdb']    = $db;
        \wp_slimstat::$wpdb = $db;
        \wp_slimstat_db::$filters_normalized = [
            'utime'   => ['start' => 1700000000, 'end' => 1700086400, 'type' => 'custom'],
            'columns' => [],
            'misc'    => ['start_from' => 20, 'limit_results' => 50, 'filter_op' => 'and'],
        ];

        Functions\stubs([
            'apply_filters' => static fn($tag, $val) => $val,
            'get_transient' => static fn() => false,
            'set_transient' => static fn() => true,
            'is_multisite'  => static fn() => false,
        ]);

        \wp_slimstat_db::get_recent_events();

        $this->assertNotEmpty($captured);
        $this->assertStringContainsString('ORDER BY te.dt DESC', $captured[0]);
        $this->assertStringContainsString('LIMIT 20, 50', $captured[0]);
    }

    /**
     * @dataProvider heatmapIndexMigrationRetryProvider
     */
    public function test_heatmap_index_migrations_remain_retryable_when_legacy_drop_fails(
        string $migrationClass,
        string $newKey,
        string $newCols,
        string $legacyKey,
        string $legacyCols
    ): void {
        Functions\stubs([
            'get_option' => static function ($name, $default = false) {
                return \SlimStat\Heatmap\Store::STATE === $name ? ['schema' => \SlimStat\Heatmap\Store::SCHEMA] : $default;
            },
        ]);

        $activeIndexes = [$legacyKey => $legacyCols];
        $failDropOnce  = true;
        $addCalls      = 0;
        $dropCalls     = 0;

        $toShowIndex = static function (array $defs): array {
            $rows = [];
            foreach ($defs as $key => $cols) {
                foreach (explode(',', $cols) as $i => $col) {
                    $rows[] = [
                        'Key_name'     => $key,
                        'Seq_in_index' => $i + 1,
                        'Column_name'  => trim($col),
                        'Sub_part'     => null,
                        'Non_unique'   => 1,
                        'Index_type'   => 'BTREE',
                        'Collation'    => 'A',
                    ];
                }
            }
            return $rows;
        };

        $db             = \Mockery::mock(\wpdb::class);
        $db->prefix     = 'wp_';
        $db->last_error = '';
        $db->shouldReceive('suppress_errors')->andReturn(false);
        $db->shouldReceive('prepare')->andReturnUsing(static fn($sql, ...$args) => vsprintf(str_replace(['%s', '%d'], ["'%s'", '%d'], $sql), is_array($args[0] ?? null) ? $args[0] : $args));
        $db->shouldReceive('get_var')->andReturn('30');
        $db->shouldReceive('get_row')->andReturn(['metadata_wait' => 30, 'row_wait' => 50]);
        $db->shouldReceive('get_col')->andReturnUsing(static function ($sql) use ($db) {
            $db->last_error = '';
            if (false !== stripos((string) $sql, 'SHOW TABLES')) {
                return ['wp_slim_heatmap'];
            }
            return [];
        });
        $db->shouldReceive('get_results')->andReturnUsing(static function ($sql) use ($db, &$activeIndexes, $toShowIndex) {
            $db->last_error = '';
            if (false !== stripos((string) $sql, 'SHOW INDEX')) {
                return $toShowIndex($activeIndexes);
            }
            return [];
        });
        $db->shouldReceive('query')->andReturnUsing(static function ($sql) use ($db, &$activeIndexes, &$failDropOnce, &$addCalls, &$dropCalls, $newKey, $newCols, $legacyKey) {
            $db->last_error = '';
            $sqlStr         = (string) $sql;
            if (false !== stripos($sqlStr, 'SET SESSION')) {
                return 0;
            }
            if (false !== stripos($sqlStr, 'ADD INDEX')) {
                $addCalls++;
                $activeIndexes[$newKey] = $newCols;
                return 0;
            }
            if (false !== stripos($sqlStr, 'DROP INDEX')) {
                $dropCalls++;
                if ($failDropOnce) {
                    $failDropOnce   = false;
                    $db->last_error = 'Lock wait timeout exceeded';
                    return false;
                }
                unset($activeIndexes[$legacyKey]);
                return 0;
            }
            return 0;
        });

        // Pass 1: ADD INDEX succeeds, DROP INDEX fails -> run() MUST return false, and shouldRun() MUST stay true.
        $first = new $migrationClass($db);
        $this->assertTrue($first->shouldRun());
        $this->assertFalse($first->run(), 'run() must return false when legacy index drop fails');
        $this->assertSame(1, $addCalls);
        $this->assertSame(1, $dropCalls);

        // Pass 2 (fresh migration instance on retry): shouldRun() stays true, run() skips ADD INDEX and drops legacy cleanly.
        $retry = new $migrationClass($db);
        $this->assertTrue($retry->shouldRun(), 'migration must stay pending while legacy index remains');
        $this->assertTrue($retry->run(), 'retry must succeed once legacy drop completes');
        $this->assertSame(1, $addCalls, 'retry must not re-run ADD INDEX on an already-created replacement');
        $this->assertSame(2, $dropCalls);

        // Pass 3: once legacy index is gone, shouldRun() is false.
        $done = new $migrationClass($db);
        $this->assertFalse($done->shouldRun(), 'migration must report done once replacement exists and legacy is dropped');
    }

    public static function heatmapIndexMigrationRetryProvider(): array
    {
        return [
            'page-dt' => [
                \SlimStat\Migration\Migrations\CreateHeatmapPageDtIndex::class,
                'idx_heatmap_page_dt',
                'page, kind, dt, device',
                'idx_heatmap_page',
                'page, kind, device, dt',
            ],
            'list-covering' => [
                \SlimStat\Migration\Migrations\CreateHeatmapListCoveringIndex::class,
                'idx_heatmap_list_v2',
                'kind, dt, page, device, flags',
                'idx_heatmap_list',
                'kind, dt, page, flags',
            ],
        ];
    }
}
