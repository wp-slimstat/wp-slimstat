<?php
declare(strict_types=1);

namespace WpSlimstat\Tests\Unit;

use Brain\Monkey\Functions;
use SlimStat\Migration\Migrations\CreateCountryDtIndex;
use SlimStat\Migration\Migrations\CreateDtBrowserIndex;
use SlimStat\Migration\Migrations\CreateEventsNotesDtIndex;
use SlimStat\Migration\Migrations\OptimizeStatsIndexes;
use SlimStat\Schema\Schema;
use SlimStat\Services\Browscap;
use SlimStat\Tracker\Utils;
use SlimStat\Utils\Query;

class PhaseBSchemaRightsizingTest extends WpSlimstatTestCase
{
    /** @var mixed */
    private $originalWpdb;

    /** @var array<string,mixed> */
    private array $originalSettings = [];

    protected function setUp(): void
    {
        parent::setUp();
        Query::resetIdRangeCache();
        $this->originalWpdb     = $GLOBALS['wpdb'] ?? null;
        $this->originalSettings = \wp_slimstat::$settings;
    }

    protected function tearDown(): void
    {
        Query::resetIdRangeCache();
        \wp_slimstat::$settings = $this->originalSettings;
        \wp_slimstat::$wpdb     = $this->originalWpdb;
        if (null === $this->originalWpdb) {
            unset($GLOBALS['wpdb']);
        } else {
            $GLOBALS['wpdb'] = $this->originalWpdb;
        }
        unset($_SERVER['HTTP_USER_AGENT'], $_SERVER['HTTP_X_DEVICE_USER_AGENT']);
        parent::tearDown();
    }

    public function test_slim_stats_columns_right_sized_and_row_headroom_reclaimed(): void
    {
        $statsCols  = Schema::columns('slim_stats');
        $eventsCols = Schema::columns('slim_events');

        $this->assertSame('VARCHAR(2) DEFAULT NULL', $statsCols['country']);
        $this->assertSame('VARCHAR(255) DEFAULT NULL', $statsCols['searchterms']);
        $this->assertSame('VARCHAR(512) DEFAULT NULL', $statsCols['user_agent']);
        $this->assertSame('SMALLINT UNSIGNED DEFAULT 0', $statsCols['server_latency']);
        $this->assertSame('SMALLINT UNSIGNED DEFAULT 0', $statsCols['page_performance']);
        $this->assertSame('INT UNSIGNED NOT NULL AUTO_INCREMENT', $eventsCols['event_id']);

        $maxBytes = Schema::maxRowBytes('slim_stats', 4);
        $this->assertLessThan(48500, $maxBytes, 'right-sizing must reclaim >13 KB of MySQL 65,535-byte row headroom');
    }

    public function test_write_boundary_clamps_utf8_safely_without_breaking_long_bot_ua_detection(): void
    {
        Functions\stubs([
            'wp_parse_url'        => static fn($u) => parse_url((string) $u),
            'sanitize_text_field' => static fn($s) => trim((string) $s),
            'wp_unslash'          => static fn($s) => is_string($s) ? stripslashes($s) : $s,
        ]);

        // ASCII search terms clamp to 255 chars.
        $longQuery   = str_repeat('a', 400);
        $searchTerms = Utils::getSearchTerms('https://www.google.com/search?q=' . $longQuery);
        $this->assertSame(255, strlen($searchTerms));

        // Multibyte UTF-8 strings that fit in VARCHAR(255) (e.g. 200x 'é' = 400 bytes) must
        // survive intact in both primary and no-mbstring fallback paths; >255 chars must cut
        // cleanly on a character boundary without emitting invalid UTF-8.
        $utf8Fits = str_repeat('é', 200);
        $this->assertSame($utf8Fits, Utils::truncateChars($utf8Fits, 255));
        $this->assertSame($utf8Fits, Utils::truncateUtf8Fallback($utf8Fits, 255));

        $utf8Over = str_repeat('é', 300);
        $cutMain  = Utils::truncateChars($utf8Over, 255);
        $cutFall  = Utils::truncateUtf8Fallback($utf8Over, 255);
        $this->assertSame(str_repeat('é', 255), $cutMain);
        $this->assertSame(str_repeat('é', 255), $cutFall);
        $this->assertSame(1, preg_match('//u', $cutFall), 'no-mbstring fallback must never split a UTF-8 character');

        // Browscap must preserve full UAs past 512 chars so crawler tokens near the end are
        // still detected as bots before Processor clamps at the storage boundary.
        $longBotUa                  = 'Mozilla/5.0 (' . str_repeat('x', 510) . ') Googlebot/2.1';
        $_SERVER['HTTP_USER_AGENT'] = $longBotUa;
        $browser                    = Browscap::get_browser();
        $this->assertSame($longBotUa, $browser['user_agent']);
        $this->assertSame(1, (int) $browser['browser_type'], '536-char UA ending in Googlebot/2.1 must still classify as bot (type 1)');
        $this->assertSame(512, strlen(Utils::truncateChars($browser['user_agent'], 512)));
    }

    public function test_category_filter_uses_exact_find_in_set_preventing_substring_false_positives(): void
    {
        if (!class_exists('wp_slimstat_db', false)) {
            require_once dirname(__DIR__, 2) . '/admin/view/wp-slimstat-db.php';
        }

        $db         = \Mockery::mock(\wpdb::class);
        $db->prefix = 'wp_';
        $db->shouldReceive('prepare')->andReturnUsing(static fn($sql, ...$args) => vsprintf(str_replace('%s', "'%s'", $sql), is_array($args[0] ?? null) ? $args[0] : $args));
        $GLOBALS['wpdb'] = $db;

        $eqSql = \wp_slimstat_db::get_single_where_clause('category', 'equals', '5', 't1');
        $this->assertSame("FIND_IN_SET( '5', t1.category ) > 0", $eqSql);
        $this->assertStringNotContainsString('LIKE', $eqSql);

        $neqSql = \wp_slimstat_db::get_single_where_clause('category', 'is_not_equal_to', '5', 't1');
        $this->assertSame("FIND_IN_SET( '5', COALESCE(t1.category, '') ) = 0", $neqSql);

        // Comma-separated multi-ID category filters (e.g. CPT drilldowns) match every token.
        $multiEq = \wp_slimstat_db::get_single_where_clause('category', 'equals', '5, 12', 't1');
        $this->assertSame("(FIND_IN_SET( '5', t1.category ) > 0 AND FIND_IN_SET( '12', t1.category ) > 0)", $multiEq);

        $multiNeq = \wp_slimstat_db::get_single_where_clause('category', 'is_not_equal_to', '5,12', 't1');
        $this->assertSame("NOT (FIND_IN_SET( '5', COALESCE(t1.category, '') ) > 0 AND FIND_IN_SET( '12', COALESCE(t1.category, '') ) > 0)", $multiNeq);

        // get_combined_where('', 'category') still preserves its `category IS NOT NULL` guard.
        $prevCols    = \wp_slimstat_db::$columns_names;
        $prevFilters = \wp_slimstat_db::$filters_normalized;
        \wp_slimstat_db::$columns_names['category'] = ['Category', 'varchar'];
        \wp_slimstat_db::$filters_normalized['utime'] = ['start' => 1728000000, 'end' => 1730500000];
        try {
            $combined = \wp_slimstat_db::get_combined_where(
                \wp_slimstat_db::get_single_where_clause('category', 'is_not_equal_to', '5'),
                'category'
            );
        } finally {
            \wp_slimstat_db::$columns_names      = $prevCols;
            \wp_slimstat_db::$filters_normalized = $prevFilters;
        }
        $this->assertStringStartsWith('category IS NOT NULL AND (', $combined);
    }

    /**
     * @dataProvider statsIndexUpgradeRetryProvider
     */
    public function test_stats_covering_index_migrations_remain_retryable_when_legacy_drop_fails(
        string $migrationClass,
        string $newKey,
        string $newCols,
        string $legacyKey,
        string $legacyCols
    ): void {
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
        $db->shouldReceive('get_results')->andReturnUsing(static function ($sql) use ($db, &$activeIndexes, $toShowIndex) {
            $db->last_error = '';
            return false !== stripos((string) $sql, 'SHOW INDEX') ? $toShowIndex($activeIndexes) : [];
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

        $first = new $migrationClass($db);
        $this->assertTrue($first->isOptional());
        $this->assertTrue($first->shouldRun());
        $this->assertFalse($first->run(), 'run() must return false when legacy index drop fails');
        $this->assertSame(1, $addCalls);
        $this->assertSame(1, $dropCalls);

        $retry = new $migrationClass($db);
        $this->assertTrue($retry->shouldRun(), 'migration must remain pending while legacy index exists');
        $this->assertTrue($retry->run(), 'retry must drop legacy index without re-running ADD INDEX');
        $this->assertSame(1, $addCalls);
        $this->assertSame(2, $dropCalls);

        $done = new $migrationClass($db);
        $this->assertFalse($done->shouldRun());
    }

    public static function statsIndexUpgradeRetryProvider(): array
    {
        return [
            'country-dt' => [
                CreateCountryDtIndex::class,
                'idx_dt_country',
                'dt, country',
                'idx_country_dt',
                'country, dt',
            ],
            'browser-type' => [
                CreateDtBrowserIndex::class,
                'idx_dt_browser_type',
                'dt, browser_type, browser, browser_version',
                'idx_dt_browser_browser_version',
                'dt, browser, browser_version',
            ],
        ];
    }

    public function test_optimize_stats_indexes_guards_superseded_indexes_until_replacement_exists(): void
    {
        Functions\stubs([
            'get_option' => static fn($k, $d = false) => $d,
            'has_filter' => static fn() => false,
        ]);

        $queries = [];
        $makeDb  = static function (array $statsIdx, array $eventsIdx) use (&$queries) {
            $db             = \Mockery::mock(\wpdb::class);
            $db->prefix     = 'wp_';
            $db->last_error = '';
            $db->shouldReceive('suppress_errors')->andReturn(false);
            $db->shouldReceive('esc_like')->andReturnUsing(static fn($s) => $s);
            $db->shouldReceive('prepare')->andReturnUsing(static fn($sql) => $sql);
            $db->shouldReceive('get_var')->andReturn('30');
            $db->shouldReceive('get_col')->andReturn([]); // no archive table
            $db->shouldReceive('get_results')->andReturnUsing(static function ($sql) use ($statsIdx, $eventsIdx) {
                $list = false !== strpos((string) $sql, 'slim_events') ? $eventsIdx : $statsIdx;
                return array_map(static fn($k) => ['Key_name' => $k], $list);
            });
            $db->shouldReceive('query')->andReturnUsing(static function ($sql) use (&$queries) {
                if (false === stripos((string) $sql, 'SET SESSION')) {
                    $queries[] = (string) $sql;
                }
                return 0;
            });
            return $db;
        };

        // Without replacements (no wp_stats_dt_visit_idx, no idx_dt_country, no idx_dt_browser_type, no wp_slim_stat_events_idx): NONE dropped.
        $migNone = new OptimizeStatsIndexes($makeDb(
            ['PRIMARY', 'wp_slim_stats_dt_idx', 'idx_country_dt', 'idx_dt_browser_browser_version'],
            ['PRIMARY', 'idx_events_notes_dt']
        ));
        $this->assertFalse($migNone->shouldRun(), 'must not drop superseded indexes before their replacements exist');

        // With replacements present and no event_notes goals: all 4 redundant/superseded indexes drop online.
        $queries = [];
        $migAll  = new OptimizeStatsIndexes($makeDb(
            ['PRIMARY', 'wp_slim_stats_dt_idx', 'wp_stats_dt_visit_idx', 'idx_country_dt', 'idx_dt_country', 'idx_dt_browser_browser_version', 'idx_dt_browser_type'],
            ['PRIMARY', 'wp_slim_stat_events_idx', 'idx_events_notes_dt']
        ));
        $this->assertTrue($migAll->shouldRun());
        $this->assertTrue($migAll->run());
        $this->assertSame([
            'ALTER TABLE `wp_slim_stats` DROP INDEX `wp_slim_stats_dt_idx`, ALGORITHM=INPLACE, LOCK=NONE',
            'ALTER TABLE `wp_slim_stats` DROP INDEX `idx_country_dt`, ALGORITHM=INPLACE, LOCK=NONE',
            'ALTER TABLE `wp_slim_stats` DROP INDEX `idx_dt_browser_browser_version`, ALGORITHM=INPLACE, LOCK=NONE',
            'ALTER TABLE `wp_slim_events` DROP INDEX `idx_events_notes_dt`, ALGORITHM=INPLACE, LOCK=NONE',
        ], $queries);
    }

    public function test_query_skips_pk_pruning_for_covering_secondary_index_queries_and_keeps_it_for_non_covered(): void
    {
        Functions\stubs([
            'apply_filters'             => static fn($tag, $val) => $val,
            'get_option'                => static fn($k, $d = false) => 'slimstat_data_ver' === $k ? '1' : $d,
            'get_transient'             => static fn() => false,
            'set_transient'             => static fn() => true,
            'wp_using_ext_object_cache' => static fn() => false,
            'is_multisite'              => static fn() => false,
        ]);

        // Ensure Mockery has loaded the wpdb stub class so our double satisfies `instanceof \wpdb`
        // AND exposes real `get_row`/`get_results` methods for `method_exists()` checks.
        \Mockery::mock(\wpdb::class);

        $executed = [];
        $db       = new class($executed) extends \wpdb {
            public $prefix     = 'wp_';
            public $dbhost     = 'localhost';
            public $dbname     = 'slimstat_test';
            public $ready      = true;
            public $last_error = '';
            private $executed;

            public function __construct(array &$executed)
            {
                $this->executed = &$executed;
            }

            public function suppress_errors($suppress = true)
            {
                return false;
            }

            public function flush()
            {
            }

            public function prepare($sql, ...$args)
            {
                $flat = isset($args[0]) && is_array($args[0]) ? $args[0] : $args;
                return vsprintf(str_replace(['%s', '%d'], ["'%s'", '%d'], (string) $sql), $flat);
            }

            public function get_results($sql = null, $output = 'OBJECT')
            {
                if (false !== stripos((string) $sql, 'SHOW INDEX')) {
                    return [
                        ['Key_name' => 'idx_dt_country'],
                        ['Key_name' => 'idx_dt_browser_type'],
                        ['Key_name' => 'idx_dt_platform'],
                    ];
                }
                $this->executed[] = (string) $sql;
                return [];
            }

            public function get_row($sql = null, $output = 'OBJECT', $y = 0)
            {
                if (false !== strpos((string) $sql, 'MIN(id)')) {
                    return false !== strpos((string) $sql, 'WHERE')
                        ? (object) ['min_id' => 1350000, 'max_id' => 1500000]
                        : (object) ['min_id' => 1, 'max_id' => 1500000];
                }
                if (false !== strpos((string) $sql, 'MIN(dt)')) {
                    return (object) ['min_dt' => 1700000000, 'max_dt' => 1731536000];
                }
                return null;
            }
        };

        $GLOBALS['wpdb']    = $db;
        \wp_slimstat::$wpdb = $db;
        Query::setProcessingTimestamp(1731600000);

        try {
            Query::select('country, COUNT(*) AS counthits')
                ->from('wp_slim_stats')
                ->whereRaw('country IS NOT NULL')
                ->where('dt', 'BETWEEN', [1728000000, 1730500000])
                ->groupBy('country')
                ->allowCaching(false)
                ->getAll();

            Query::select('browser, browser_version, COUNT(*) AS counthits')
                ->from('wp_slim_stats')
                ->where('browser_type', '=', 1)
                ->where('dt', 'BETWEEN', [1728000000, 1730500000])
                ->groupBy('browser, browser_version')
                ->allowCaching(false)
                ->getAll();

            Query::select('resource, COUNT(*) AS counthits')
                ->from('wp_slim_stats')
                ->whereRaw('resource IS NOT NULL')
                ->where('dt', 'BETWEEN', [1728000000, 1730500000])
                ->groupBy('resource')
                ->allowCaching(false)
                ->getAll();

            Query::select('*')
                ->from('wp_slim_stats')
                ->where('dt', 'BETWEEN', [1728000000, 1730500000])
                ->allowCaching(false)
                ->getAll();
        } finally {
            Query::setProcessingTimestamp(null);
        }

        $this->assertCount(4, $executed);
        $this->assertStringNotContainsString('id BETWEEN', $executed[0], 'idx_dt_country covering query must not force PRIMARY scan');
        $this->assertStringNotContainsString('id BETWEEN', $executed[1], 'idx_dt_browser_type covering query must not force PRIMARY scan');
        $this->assertStringContainsString('id BETWEEN 1350000 AND 1500000', $executed[2], 'non-covered resource query must still receive lossless PK pruning');
        $this->assertStringContainsString('id BETWEEN 1350000 AND 1500000', $executed[3], 'SELECT * is never index-covered and must still receive PK pruning');
    }

    public function test_create_events_notes_dt_index_only_activates_for_event_notes_goals_or_funnels(): void
    {
        $opts = [];
        Functions\stubs([
            'get_option' => static function ($k, $d = false) use (&$opts) {
                return $opts[$k] ?? $d;
            },
        ]);

        $this->assertFalse(CreateEventsNotesDtIndex::isFeatureInUse());

        $opts['slimstat_goals'] = [['id' => 1, 'dimension' => 'resource', 'value' => '/pricing']];
        $this->assertFalse(CreateEventsNotesDtIndex::isFeatureInUse(), 'page-URL goals do not need slim_events.idx_events_notes_dt');

        $opts['slimstat_goals'][] = ['id' => 2, 'dimension' => 'event_notes', 'value' => 'signup'];
        $this->assertTrue(CreateEventsNotesDtIndex::isFeatureInUse());
    }

    public function test_query_fires_zero_show_index_on_tracking_and_non_covered_queries(): void
    {
        Functions\stubs([
            'apply_filters'             => static fn($tag, $val) => $val,
            'get_option'                => static fn($k, $d = false) => 'slimstat_data_ver' === $k ? '1' : $d,
            'get_transient'             => static fn() => false,
            'set_transient'             => static fn() => true,
            'wp_using_ext_object_cache' => static fn() => false,
            'is_multisite'              => static fn() => false,
        ]);

        \Mockery::mock(\wpdb::class);

        $showIndexCalls = 0;
        $db             = new class($showIndexCalls) extends \wpdb {
            public $prefix     = 'wp_';
            public $dbhost     = 'localhost';
            public $dbname     = 'slimstat_test';
            public $ready      = true;
            public $last_error = '';
            private $showIndexCalls;

            public function __construct(int &$showIndexCalls)
            {
                $this->showIndexCalls = &$showIndexCalls;
            }

            public function suppress_errors($suppress = true)
            {
                return false;
            }

            public function flush()
            {
            }

            public function prepare($sql, ...$args)
            {
                $flat = isset($args[0]) && is_array($args[0]) ? $args[0] : $args;
                return vsprintf(str_replace(['%s', '%d'], ["'%s'", '%d'], (string) $sql), $flat);
            }

            public function get_results($sql = null, $output = 'OBJECT')
            {
                if (false !== stripos((string) $sql, 'SHOW INDEX')) {
                    $this->showIndexCalls++;
                }
                return [];
            }

            public function get_var($sql = null, $x = 0, $y = 0)
            {
                return null;
            }

            public function get_row($sql = null, $output = 'OBJECT', $y = 0)
            {
                return null;
            }
        };

        $GLOBALS['wpdb']    = $db;
        \wp_slimstat::$wpdb = $db;
        Query::setProcessingTimestamp(1731600000);

        try {
            // Tracking hot-path Session::findExistingAnonymousVisitId() shape (no dt BETWEEN).
            Query::select('visit_id')
                ->from('wp_slim_stats')
                ->where('visit_id', '>', 0)
                ->where('dt', '>=', 1731598200)
                ->where('dt', '<=', 1731600000)
                ->whereRaw("vid_hash = UNHEX('0123456789abcdef0123456789abcdef')")
                ->orderBy('dt DESC')
                ->limit(1)
                ->allowCaching(false)
                ->probeVar();

            // Non-covered report query (resource is not in any covering index).
            Query::select('resource, COUNT(*) AS counthits')
                ->from('wp_slim_stats')
                ->whereRaw('resource IS NOT NULL')
                ->where('dt', 'BETWEEN', [1728000000, 1730500000])
                ->groupBy('resource')
                ->allowCaching(false)
                ->getAll();
        } finally {
            Query::setProcessingTimestamp(null);
        }

        $this->assertSame(0, $showIndexCalls, 'tracking hot-path and non-covered report queries must fire 0 SHOW INDEX probes');
    }

    public function test_archive_table_creation_and_copyable_columns_prevent_narrow_archive_truncation_deadlock(): void
    {
        $wideLiveTypes = [
            'country'          => 'varchar(16)',
            'searchterms'      => 'varchar(2048)',
            'user_agent'       => 'varchar(2048)',
            'server_latency'   => 'int(10) unsigned',
            'page_performance' => 'int(10) unsigned',
        ];

        $archiveSql = Schema::createTableSql('slim_stats_archive', 'wp_', 'utf8mb4_unicode_ci', [], $wideLiveTypes);
        $this->assertStringContainsString('country VARCHAR(16) DEFAULT NULL', $archiveSql);
        $this->assertStringContainsString('searchterms VARCHAR(2048) DEFAULT NULL', $archiveSql);
        $this->assertStringContainsString('user_agent VARCHAR(2048) DEFAULT NULL', $archiveSql);
        $this->assertStringContainsString('server_latency INT UNSIGNED DEFAULT 0', $archiveSql);
        $this->assertStringContainsString('page_performance INT UNSIGNED DEFAULT 0', $archiveSql);
        $this->assertStringContainsString('INDEX wp_slim_stats_archive_dt_idx (dt)', $archiveSql);
        $this->assertStringNotContainsString('idx_dt_country', $archiveSql);

        // If a narrow archive already exists alongside a wide pre-Phase-B live table,
        // PurgeArchive::copyableColumns() must fail closed in `lost` BEFORE INSERT IGNORE truncates.
        $liveRows    = [];
        $archiveRows = [];
        foreach (Schema::columns('slim_stats') as $col => $def) {
            $type          = preg_replace('/\s+(?:DEFAULT|NOT\s+NULL|AUTO_INCREMENT).*$/i', '', $def);
            $liveRows[]    = ['Field' => $col, 'Type' => $wideLiveTypes[$col] ?? strtolower((string) $type)];
            $archiveRows[] = ['Field' => $col, 'Type' => strtolower((string) $type)];
        }

        $db             = \Mockery::mock(\wpdb::class);
        $db->last_error = '';
        $db->shouldReceive('suppress_errors')->andReturn(false);
        $db->shouldReceive('get_results')->andReturnUsing(static function ($sql) use ($liveRows, $archiveRows) {
            return false !== strpos((string) $sql, 'slim_stats_archive') ? $archiveRows : $liveRows;
        });

        $plan = \SlimStat\Utils\PurgeArchive::copyableColumns($db, 'wp_', 'slim_stats');
        foreach (array_keys($wideLiveTypes) as $narrowed) {
            $this->assertContains($narrowed, $plan['lost'], "{$narrowed} must be flagged in lost when archive is narrower than live");
            $this->assertNotContains($narrowed, $plan['copy']);
        }

        // Signed slim_events.event_id -> INT UNSIGNED slim_events_archive.event_id is lossless (non-negative PK).
        $evLiveRows = [];
        $evArchRows = [];
        foreach (Schema::columns('slim_events') as $col => $def) {
            $type         = preg_replace('/\s+(?:DEFAULT|NOT\s+NULL|AUTO_INCREMENT).*$/i', '', $def);
            $evLiveRows[] = ['Field' => $col, 'Type' => 'event_id' === $col ? 'int(10)' : strtolower((string) $type)];
            $evArchRows[] = ['Field' => $col, 'Type' => strtolower((string) $type)];
        }
        $evDb             = \Mockery::mock(\wpdb::class);
        $evDb->last_error = '';
        $evDb->shouldReceive('suppress_errors')->andReturn(false);
        $evDb->shouldReceive('get_results')->andReturnUsing(static function ($sql) use ($evLiveRows, $evArchRows) {
            return false !== strpos((string) $sql, 'slim_events_archive') ? $evArchRows : $evLiveRows;
        });
        $evPlan = \SlimStat\Utils\PurgeArchive::copyableColumns($evDb, 'wp_', 'slim_events');
        $this->assertSame([], $evPlan['lost']);
        $this->assertTrue($evPlan['usable']);
    }
}
