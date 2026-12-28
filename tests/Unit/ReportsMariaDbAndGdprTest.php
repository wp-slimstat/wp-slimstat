<?php
declare(strict_types=1);

namespace WpSlimstat\Tests\Unit;

use Brain\Monkey\Functions;
use Mockery;
use SlimStat\Controllers\Rest\HeatmapRestController;
use SlimStat\Ecommerce\Integration;
use SlimStat\Heatmap\Store;
use SlimStat\Services\Privacy\DataEraser;
use SlimStat\Utils\Query;

/**
 * Behavioral regression suite for Wave 6C: report query consolidation,
 * MariaDB temp-table relief, Query pruning/caching, Heatmap & GDPR batch safety.
 */
class ReportsMariaDbAndGdprTest extends WpSlimstatTestCase
{
    /** @var mixed */
    private $originalWpdb;
    /** @var mixed */
    private $originalSlimstatWpdb;
    /** @var array<string,mixed> */
    private $originalSettings;
    /** @var array<string,mixed> */
    private $originalFilters;
    /** @var array<string,mixed> */
    private $originalColumns;

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 2) . '/admin/view/wp-slimstat-db.php';
        require_once dirname(__DIR__, 2) . '/admin/view/wp-slimstat-reports.php';

        $this->originalWpdb         = $GLOBALS['wpdb'] ?? null;
        $this->originalSlimstatWpdb = \wp_slimstat::$wpdb;
        $this->originalSettings     = \wp_slimstat::$settings;
        $this->originalFilters      = \wp_slimstat_db::$filters_normalized;
        $this->originalColumns      = \wp_slimstat_db::$all_columns_names;

        Functions\stubs([
            '__'                       => static fn($t) => $t,
            'esc_html__'               => static fn($t) => $t,
            'esc_html'                 => static fn($t) => (string) $t,
            'number_format_i18n'       => static fn($n, $d = 0) => number_format((float) $n, (int) $d),
            'apply_filters'            => static fn($tag, $val) => $val,
            'get_transient'            => static fn() => false,
            'set_transient'            => static fn() => true,
            'delete_transient'         => static fn() => true,
            'get_option'               => static fn($k, $d = false) => $d,
            'update_option'            => static fn() => true,
            'wp_cache_get'             => static fn() => false,
            'wp_cache_set'             => static fn() => true,
            'wp_using_ext_object_cache'=> static fn() => false,
            'get_current_blog_id'      => static fn() => 1,
            'current_time'             => static fn() => 1770000000,
        ]);

        Query::resetIdRangeCache();
    }

    protected function tearDown(): void
    {
        \wp_slimstat::$wpdb                 = $this->originalSlimstatWpdb;
        \wp_slimstat::$settings             = $this->originalSettings;
        \wp_slimstat_db::$filters_normalized = $this->originalFilters;
        \wp_slimstat_db::$all_columns_names  = $this->originalColumns;
        if (null === $this->originalWpdb) {
            unset($GLOBALS['wpdb']);
        } else {
            $GLOBALS['wpdb'] = $this->originalWpdb;
        }
        Query::resetIdRangeCache();
        parent::tearDown();
    }

    private function makeDb(array &$queries, array $handlers = []): \wpdb
    {
        $db             = Mockery::mock(\wpdb::class);
        $db->prefix     = 'wp_';
        $db->posts      = 'wp_posts';
        $db->comments   = 'wp_comments';
        $db->dbhost     = 'localhost';
        $db->dbname     = 'testdb';
        $db->ready      = true;
        $db->last_error = '';

        $db->shouldReceive('suppress_errors')->andReturn(false);
        $db->shouldReceive('esc_like')->andReturnUsing(static fn($s) => addcslashes((string) $s, '_%\\'));
        $db->shouldReceive('placeholder_escape')->andReturn('{placeholder_escape}');
        $db->shouldReceive('remove_placeholder_escape')->andReturnUsing(static fn($q) => str_replace('{placeholder_escape}', '%', (string) $q));
        $db->shouldReceive('prepare')->andReturnUsing(static function ($sql, ...$args) {
            if (1 === count($args) && is_array($args[0])) {
                $args = $args[0];
            }
            $i = 0;
            return (string) preg_replace_callback('/%%|%[dsf]/', static function ($m) use (&$args, &$i) {
                if ('%%' === $m[0]) {
                    return '%';
                }
                $val = $args[$i++] ?? '';
                if ('%d' === $m[0]) {
                    return (string) (int) $val;
                }
                if ('%f' === $m[0]) {
                    return (string) (float) $val;
                }
                return "'" . addslashes((string) $val) . "'";
            }, (string) $sql);
        });

        foreach (['get_var' => '0', 'get_row' => null, 'get_col' => [], 'get_results' => [], 'query' => 1] as $method => $default) {
            $handler = $handlers[$method] ?? null;
            $db->shouldReceive($method)->byDefault()->andReturnUsing(static function ($sql) use (&$queries, $handler, $default, $db, $method) {
                $clean     = $db->remove_placeholder_escape((string) $sql);
                $queries[] = $clean;
                return is_callable($handler) ? $handler($clean, $method) : $default;
            });
        }

        $GLOBALS['wpdb']    = $db;
        \wp_slimstat::$wpdb = $db;
        return $db;
    }

    public function test_includes_in_set_emits_sargable_in_clause_instead_of_find_in_set(): void
    {
        $queries = [];
        $this->makeDb($queries);

        $sql = \wp_slimstat_db::get_single_where_clause('country', 'includes_in_set', 'us, gb, de');
        $this->assertStringNotContainsString('FIND_IN_SET', $sql);
        $this->assertStringContainsString("country IN ('us', 'gb', 'de')", $sql);

        $empty = \wp_slimstat_db::get_single_where_clause('country', 'includes_in_set', ' , ');
        $this->assertSame('1 = 0', $empty);

        \wp_slimstat_db::$all_columns_names['content_id'] = ['Post ID', 'int'];
        $intSql = \wp_slimstat_db::get_single_where_clause('content_id', 'includes_in_set', '12, abc, 34');
        $this->assertStringContainsString('content_id IN (12, 34)', $intSql);
        $this->assertSame('1 = 0', \wp_slimstat_db::get_single_where_clause('content_id', 'includes_in_set', 'abc, xyz'));
    }

    public function test_get_group_by_runs_bounded_two_step_with_deterministic_username_order(): void
    {
        $queries = [];
        $step    = 0;
        $this->makeDb($queries, [
            'get_results' => static function ($sql) use (&$step) {
                $step++;
                if (1 === $step) {
                    return [
                        ['resource' => '/home/', 'counthits' => '25'],
                        ['resource' => '/blog/', 'counthits' => '10'],
                    ];
                }
                return [
                    ['resource' => '/home/', 'column_group' => 'alice;;;bob'],
                ];
            },
        ]);
        \wp_slimstat_db::$all_columns_names['resource'] = ['Page', 'varchar'];
        \wp_slimstat_db::$filters_normalized = [
            'utime'   => ['start' => 1767000000, 'end' => 1770000000],
            'columns' => [],
            'misc'    => ['limit_results' => 20],
        ];

        $rows = \wp_slimstat_db::get_group_by([
            'group_by'     => 'resource',
            'column_group' => 'username',
        ]);

        $this->assertCount(2, $queries, 'Users by Page must run top-N p1 first, then bounded p2 (no MariaDB BNL LEFT JOIN)');
        $this->assertStringNotContainsString('LEFT JOIN', $queries[0]);
        $this->assertStringContainsString('ORDER BY username ASC', $queries[1]);
        $this->assertStringContainsString("resource IN ('/home/', '/blog/')", $queries[1]);
        $this->assertSame('alice;;;bob', $rows[0]['column_group']);
        $this->assertNull($rows[1]['column_group']);
    }

    public function test_get_recent_honors_explicit_limit_override_to_avoid_overfetching(): void
    {
        $queries = [];
        $this->makeDb($queries);
        \wp_slimstat_db::$filters_normalized = [
            'utime'   => ['start' => 1767000000, 'end' => 1770000000],
            'columns' => [],
            'misc'    => ['limit_results' => 200, 'start_from' => 0],
        ];

        \wp_slimstat_db::get_recent([
            'columns' => 'resource',
            'limit'   => 21,
        ]);

        $this->assertNotEmpty($queries);
        $this->assertStringContainsString('LIMIT 21', end($queries));
        $this->assertStringNotContainsString('LIMIT 200', end($queries));
    }

    public function test_get_goal_results_combines_total_and_uniques_in_single_pass(): void
    {
        $queries = [];
        $this->makeDb($queries, [
            'get_row' => static function ($sql) {
                if (false !== stripos($sql, 'AS uniques') && false !== stripos($sql, 'AS total')) {
                    return ['total' => '55', 'uniques' => '18'];
                }
                return null;
            },
            'get_var' => static fn() => '100',
        ]);
        \wp_slimstat_db::$filters_normalized = [
            'utime'   => ['start' => 1760000000, 'end' => 1761000000],
            'columns' => [],
            'misc'    => ['limit_results' => 20, 'start_from' => 0],
        ];

        $res = \wp_slimstat_db::get_goal_results([
            'id'        => 'g-single-pass',
            'dimension' => 'resource',
            'operator'  => 'equals',
            'value'     => '/checkout/',
        ]);

        $goalQueries = array_values(array_filter($queries, static fn($q) => false !== strpos($q, '/checkout/')));
        $this->assertCount(1, $goalQueries, 'Goal total + uniques must execute in one grouped scan, not two');
        $this->assertSame(55, $res['total']);
        $this->assertSame(18, $res['uniques']);
    }

    public function test_get_visitors_summary_avoids_second_visit_id_count_distinct_tree(): void
    {
        $queries = [];
        $this->makeDb($queries, [
            'get_row' => static fn() => [
                'visits' => '100', 'has_zero_visit' => '1', 'ips' => '80', 'known' => '5', 'bots' => '12',
            ],
            'get_results' => static fn() => [['avghits' => '2.5', 'maxhits' => '9', 'single_page_visits' => '40']],
        ]);
        \wp_slimstat_db::$filters_normalized = [
            'utime'   => ['start' => 1760000000, 'end' => 1761000000],
            'columns' => [],
            'misc'    => ['limit_results' => 20, 'start_from' => 0],
        ];

        \wp_slimstat_db::get_visitors_summary();
        $summarySql = $queries[0] ?? '';
        $this->assertSame(
            1,
            substr_count(strtoupper($summarySql), 'COUNT(DISTINCT CASE WHEN')
                ? substr_count(strtolower($summarySql), 'then visit_id')
                : substr_count(strtolower($summarySql), 'distinct visit_id'),
            'Visitors summary should only compute one COUNT(DISTINCT visit_id) tree: ' . $summarySql
        );
    }

    public function test_get_top_outbound_shares_per_request_memo_between_top_and_recent(): void
    {
        $queries = [];
        $this->makeDb($queries, [
            'get_results' => static fn() => [
                ['outbound_resource' => 'https://a.test;;;https://b.test', 'dt' => '1760000100', 'dt_out' => '1760000105'],
                ['outbound_resource' => 'https://a.test', 'dt' => '1760000200', 'dt_out' => '0'],
            ],
        ]);
        \wp_slimstat_db::$filters_normalized = [
            'utime'   => ['start' => 1760000000, 'end' => 1761000000],
            'columns' => [],
            'misc'    => ['limit_results' => 200, 'start_from' => 0],
        ];

        $top    = \wp_slimstat_db::get_top_outbound(['sort_outbound' => 'counthits']);
        $recent = \wp_slimstat_db::get_top_outbound(['sort_outbound' => 'dt']);

        $this->assertCount(1, $queries, 'Top Outbound and Recent Outbound must share one raw scan per filter window');
        $this->assertSame('https://a.test', $top[0]['outbound_resource']);
        $this->assertSame(2, $top[0]['counthits']);
        $this->assertSame(1760000200, $recent[0]['dt']);
    }

    public function test_get_your_blog_bounds_avg_server_latency_to_last_30_days(): void
    {
        $queries = [];
        $this->makeDb($queries, [
            'get_row' => static fn() => ['items' => 10, 'posts' => 5, 'pages' => 3, 'attachments' => 1, 'revisions' => 1],
            'get_var' => static fn() => '120',
        ]);

        \wp_slimstat_db::get_your_blog();
        $latencySql = array_values(array_filter($queries, static fn($q) => false !== stripos($q, 'AVG(server_latency)')));
        $this->assertCount(1, $latencySql);
        $this->assertStringContainsString('dt >=', $latencySql[0], 'AVG(server_latency) must be bounded by dt >= last 30 days');
    }

    public function test_prune_stats_id_range_handles_aliased_from_and_dt_gte_lt_and_uses_ext_cache(): void
    {
        $objCache = [];
        Functions\when('wp_using_ext_object_cache')->justReturn(true);
        Functions\when('wp_cache_get')->alias(static function ($key, $group = '') use (&$objCache) {
            return $objCache[$group . ':' . $key] ?? false;
        });
        Functions\when('wp_cache_set')->alias(static function ($key, $val, $group = '') use (&$objCache) {
            $objCache[$group . ':' . $key] = $val;
            return true;
        });

        $queries = [];
        $db      = new class($queries) {
            public $prefix     = 'wp_';
            public $dbhost     = 'localhost';
            public $dbname     = 'testdb';
            public $ready      = true;
            public $last_error = '';
            /** @var list<string> */
            public $queries;

            public function __construct(array &$queries)
            {
                $this->queries = &$queries;
            }

            public function suppress_errors($suppress = true): bool
            {
                return false;
            }

            public function get_row($sql)
            {
                $this->queries[] = (string) $sql;
                if (false !== stripos((string) $sql, 'MIN(id)') && false === stripos((string) $sql, 'WHERE')) {
                    return (object) ['min_id' => 1, 'max_id' => 1000000];
                }
                if (false !== stripos((string) $sql, 'MIN(dt)')) {
                    return (object) ['min_dt' => 1700000000, 'max_dt' => 1770000000];
                }
                return (object) ['min_id' => 950000, 'max_id' => 960000];
            }

            public function get_var($sql)
            {
                $this->queries[] = (string) $sql;
                return '42';
            }

            public function get_results($sql, $output = ARRAY_A): array
            {
                $this->queries[] = (string) $sql;
                return [];
            }
        };
        $GLOBALS['wpdb']    = $db;
        \wp_slimstat::$wpdb = $db;

        Query::select('COUNT(*)')
            ->from('wp_slim_stats t1')
            ->whereRaw('t1.dt >= 1765000000 AND t1.dt < 1766000000')
            ->allowCaching(false)
            ->getVar();

        $selectSql = end($queries);
        $this->assertStringContainsString('t1.id BETWEEN 950000 AND 960000', $selectSql, 'aliased FROM + dt >= X AND dt < Y must be PK-pruned');
        $this->assertNotEmpty($objCache, 'resolveStatsIdRange must reuse external object cache across requests');

        // Also verify derived subquery scope stays covered by wp_stats_dt_visit_idx and is NOT degraded by id injection.
        $coveredQueries = [];
        $coveredDb      = new class($coveredQueries) extends \wpdb {
            public $prefix     = 'wp_';
            public $dbhost     = 'localhost';
            public $dbname     = 'testdb_cov';
            public $ready      = true;
            public $last_error = '';
            /** @var list<string> */
            public $queries;

            public function __construct(array &$queries)
            {
                $this->queries = &$queries;
            }

            public function suppress_errors($suppress = true): bool
            {
                return false;
            }

            public function get_results($sql = null, $output = OBJECT)
            {
                $this->queries[] = (string) $sql;
                if (0 === stripos((string) $sql, 'SHOW INDEX')) {
                    return [['Key_name' => 'wp_stats_dt_visit_idx']];
                }
                return [];
            }

            public function get_row($sql = null, $output = OBJECT, $y = 0)
            {
                $this->queries[] = (string) $sql;
                if (false !== stripos((string) $sql, 'MIN(id)') && false === stripos((string) $sql, 'WHERE')) {
                    return (object) ['min_id' => 1, 'max_id' => 1000000];
                }
                if (false !== stripos((string) $sql, 'MIN(dt)')) {
                    return (object) ['min_dt' => 1700000000, 'max_dt' => 1770000000];
                }
                return (object) ['min_id' => 950000, 'max_id' => 960000];
            }
        };
        $GLOBALS['wpdb']    = $coveredDb;
        \wp_slimstat::$wpdb = $coveredDb;
        Query::select('resource, COUNT(*) AS counthits')
            ->from('(SELECT visit_id, MAX(id) AS aggrid FROM wp_slim_stats WHERE visit_id <> 0 AND dt BETWEEN 1765000000 AND 1766000000 GROUP BY visit_id) AS ts1')
            ->join('wp_slim_stats t1', 'ts1.aggrid', 't1.id')
            ->groupBy('resource')
            ->allowCaching(false)
            ->getAll();
        $aggrSql = end($coveredQueries);
        $this->assertStringNotContainsString('id BETWEEN 950000', $aggrSql, 'derived subquery covered by wp_stats_dt_visit_idx must not be degraded with PK id injection');
    }

    public function test_ecommerce_erase_batches_single_update_and_guards_visit_id_gt_zero(): void
    {
        $queries = [];
        $db      = $this->makeDb($queries, [
            'get_col' => static fn() => [101, 102, 103],
        ]);
        $db->shouldNotReceive('update');

        $res = Integration::erase('buyer@example.test', 1, 'email');

        $this->assertTrue($res['items_removed']);
        $this->assertTrue($res['done']);
        $this->assertStringContainsString('s.visit_id > 0', $queries[0], 'erase must guard s.visit_id > 0 to avoid visit_id=0 cross-order fanout');
        $this->assertStringContainsString('UNION', $queries[0], 'erase must match both direct s.email rows (including visit_id=0) and sibling visits');
        $this->assertCount(2, $queries, 'erase must run 1 SELECT + 1 batched UPDATE IN(...), not N updates');
        $this->assertMatchesRegularExpression('/UPDATE\s+wp_slim_ecommerce\s+SET.*WHERE\s+order_id\s+IN\s*\(101,\s*102,\s*103\)/is', $queries[1]);
    }

    public function test_heatmap_rest_range_caps_custom_span_to_3660_days(): void
    {
        require_once __DIR__ . '/Heatmap/rest-stubs.php';
        $req = new \WP_REST_Request(['from' => '1970-01-01', 'to' => '2099-12-31', 'days' => 30]);
        $res = HeatmapRestController::range($req);

        $this->assertInstanceOf(\WP_Error::class, $res);
        $this->assertSame(400, $res->data['status'] ?? null);
    }

    public function test_heatmap_store_uses_5000_purge_batch_and_batched_500_erase(): void
    {
        $this->assertSame(5000, Store::PURGE_BATCH, 'Heatmap purge batch must be 5,000 rows instead of 50,000');

        $queries = [];
        $this->makeDb($queries, [
            'get_col' => static fn() => range(1, 500),
            'query'   => static fn() => 500,
        ]);

        $res = Store::erase('heavy@example.test', 1);
        $this->assertTrue($res['items_removed']);
        $this->assertFalse($res['done'], 'Full 500-ID batch must return done=false so WP privacy eraser continues safely');
        $this->assertStringContainsString('LIMIT 500', $queries[0]);
        $this->assertStringContainsString('DELETE FROM wp_slim_heatmap WHERE id IN (', $queries[1]);
    }

    public function test_data_eraser_skips_trailing_count_under_500_and_uses_limit_1_at_500(): void
    {
        $queries = [];
        $this->makeDb($queries, [
            'get_var' => static fn($sql) => 0 === stripos($sql, 'SHOW TABLES') ? null : '1',
            'query'   => static fn() => 12,
        ]);

        $res = DataEraser::erasePageviews('small@example.test', 1);
        $this->assertTrue($res['done']);
        $countQueries = array_values(array_filter($queries, static fn($q) => false !== stripos($q, 'COUNT(*)')));
        $this->assertSame([], $countQueries, 'Deleting < 500 rows must skip the trailing full-table COUNT(*)');

        $queries = [];
        $this->makeDb($queries, [
            'get_var' => static fn($sql) => 0 === stripos($sql, 'SHOW TABLES') ? null : '1',
            'query'   => static fn() => 500,
        ]);

        $resFull = DataEraser::erasePageviews('large@example.test', 1);
        $this->assertFalse($resFull['done']);
        $limitOne = array_values(array_filter($queries, static fn($q) => false !== stripos($q, 'SELECT 1') && false !== stripos($q, 'LIMIT 1')));
        $this->assertCount(1, $limitOne, 'Deleting 500 rows must probe with SELECT 1 ... LIMIT 1 instead of COUNT(*)');
    }

    public function test_prime_users_by_login_caches_negative_misses(): void
    {
        $getUserByCalls = 0;
        Functions\when('sanitize_user')->alias(static fn($u) => (string) $u);
        Functions\when('get_users')->justReturn([]);
        Functions\when('get_user_by')->alias(static function () use (&$getUserByCalls) {
            $getUserByCalls++;
            return false;
        });

        \wp_slimstat_reports::prime_users_by_login(['guest_commenter_1', 'guest_commenter_2']);
        $this->assertFalse(\wp_slimstat_reports::resolve_user_by_login('guest_commenter_1'));
        $this->assertFalse(\wp_slimstat_reports::resolve_user_by_login('guest_commenter_2'));
        $this->assertSame(0, $getUserByCalls, 'Known-missing logins primed in batch must not trigger repeated get_user_by() calls');
    }

    public function test_prime_users_by_login_preserves_non_ascii_and_case_variant_logins(): void
    {
        $strictFlags = [];
        Functions\when('sanitize_user')->alias(static function ($u, $strict = false) use (&$strictFlags) {
            $strictFlags[] = (bool) $strict;
            return $strict ? (string) preg_replace('/[^a-zA-Z0-9 _.\-@]/', '', (string) $u) : (string) $u;
        });

        $adminUser    = (object) ['ID' => 1, 'user_login' => 'admin'];
        $cyrUser      = (object) ['ID' => 2, 'user_login' => 'пользователь'];
        $capturedArgs = [];

        Functions\when('get_users')->alias(static function ($args) use (&$capturedArgs, $adminUser, $cyrUser) {
            $capturedArgs[] = $args;
            return [$adminUser, $cyrUser];
        });
        Functions\when('get_user_by')->alias(static function ($field, $val) use ($adminUser, $cyrUser) {
            if ('login' === $field && 0 === strcasecmp((string) $val, 'admin')) {
                return $adminUser;
            }
            if ('login' === $field && 'пользователь' === (string) $val) {
                return $cyrUser;
            }
            return false;
        });

        \wp_slimstat_reports::prime_users_by_login(['ADMIN', 'пользователь']);

        $this->assertNotEmpty($capturedArgs);
        $this->assertSame(0, $capturedArgs[0]['blog_id'] ?? null, 'prime_users_by_login must pass blog_id=0 for network-wide multisite user lookup');
        $this->assertSame($adminUser, \wp_slimstat_reports::resolve_user_by_login('ADMIN'), 'Case-variant primed login must not be poisoned as missing');
        $this->assertSame($cyrUser, \wp_slimstat_reports::resolve_user_by_login('пользователь'), 'Non-ASCII WordPress login must not be stripped by strict sanitize_user');
        $this->assertNotContains(true, $strictFlags, 'User login priming/lookup must use non-strict sanitize_user($login, false)');
    }

    public function test_recent_total_count_uses_unmutated_raw_where_on_fallback(): void
    {
        $queries = [];
        $this->makeDb($queries, [
            'get_var' => static fn() => '12',
        ]);
        \wp_slimstat::$settings['limit_results'] = 200;
        \wp_slimstat_db::$filters_normalized     = [
            'utime'   => ['start' => 1767000000, 'end' => 1770000000],
            'columns' => [],
            'misc'    => ['limit_results' => 200, 'start_from' => 400],
        ];

        $total = \wp_slimstat_reports::recent_total_count([], [
            'raw'        => ['wp_slimstat_db', 'get_recent'],
            'where'      => "((searchterms <> '') AND dt BETWEEN 1767000000 AND 1770000000)",
            '_raw_where' => "searchterms <> ''",
        ]);

        $this->assertSame(12, $total);
        $this->assertCount(1, $queries);
        $this->assertSame(1, substr_count($queries[0], 'dt BETWEEN'), 'Fallback count_records must not duplicate dt BETWEEN from mutated $_args[where]');
    }

    public function test_prune_stats_id_range_ignores_inner_subquery_and_scalar_select_subquery(): void
    {
        $queries = [];
        $db      = new class($queries) {
            public $prefix     = 'wp_';
            public $dbhost     = 'localhost';
            public $dbname     = 'testdb_subq';
            public $ready      = true;
            public $last_error = '';
            /** @var list<string> */
            public $queries;

            public function __construct(array &$queries)
            {
                $this->queries = &$queries;
            }

            public function suppress_errors($suppress = true): bool
            {
                return false;
            }

            public function get_row($sql)
            {
                $this->queries[] = (string) $sql;
                if (false !== stripos((string) $sql, 'MIN(id)') && false === stripos((string) $sql, 'WHERE')) {
                    return (object) ['min_id' => 1, 'max_id' => 1000000];
                }
                if (false !== stripos((string) $sql, 'MIN(dt)')) {
                    return (object) ['min_dt' => 1700000000, 'max_dt' => 1770000000];
                }
                return (object) ['min_id' => 950000, 'max_id' => 960000];
            }

            public function get_var($sql)
            {
                $this->queries[] = (string) $sql;
                return '1';
            }

            public function get_results($sql, $output = ARRAY_A): array
            {
                $this->queries[] = (string) $sql;
                return [];
            }
        };
        $GLOBALS['wpdb']    = $db;
        \wp_slimstat::$wpdb = $db;

        // Outer aliased query with an inner unaliased slim_stats subquery: MUST NOT inject t1.id inside inner subquery.
        Query::select('COUNT(*)')
            ->from('wp_slim_stats t1')
            ->whereRaw('(t1.visit_id IN (SELECT visit_id FROM wp_slim_stats WHERE dt BETWEEN 1765000000 AND 1766000000))')
            ->allowCaching(false)
            ->getVar();
        $this->assertStringNotContainsString('t1.id', end($queries), 'Outer table alias must never be injected into a nested WHERE subquery');

        // Scalar subquery in SELECT list before FROM: outer query must still prune cleanly.
        Query::select('(SELECT 1) AS marker, COUNT(*)')
            ->from('wp_slim_stats')
            ->whereRaw('dt BETWEEN 1765000000 AND 1766000000')
            ->allowCaching(false)
            ->getVar();
        $this->assertStringContainsString('id BETWEEN 950000 AND 960000', end($queries), 'Scalar subquery in SELECT list must not break outer query pruning');
    }

    public function test_resolve_stats_id_range_invalidates_ext_cache_on_data_ver_bump_and_persists_scattered(): void
    {
        $objCache = [];
        $dataVer  = '1';
        Functions\when('wp_using_ext_object_cache')->justReturn(true);
        Functions\when('get_option')->alias(static function ($k, $d = false) use (&$dataVer) {
            return 'slimstat_data_ver' === $k ? $dataVer : $d;
        });
        Functions\when('wp_cache_get')->alias(static function ($key, $group = '') use (&$objCache) {
            return $objCache[$group . ':' . $key] ?? false;
        });
        Functions\when('wp_cache_set')->alias(static function ($key, $val, $group = '') use (&$objCache) {
            $objCache[$group . ':' . $key] = $val;
            return true;
        });

        $probeMax = 60000;
        $db       = new class($probeMax) {
            public $prefix     = 'wp_';
            public $dbhost     = 'localhost';
            public $dbname     = 'testdb_ver';
            public $ready      = true;
            public $last_error = '';
            /** @var int */
            public $probeMax;

            public function __construct(int &$probeMax)
            {
                $this->probeMax = &$probeMax;
            }

            public function get_row($sql)
            {
                if (false !== stripos((string) $sql, 'MIN(id)') && false === stripos((string) $sql, 'WHERE')) {
                    return (object) ['min_id' => 1, 'max_id' => 500000];
                }
                if (false !== stripos((string) $sql, 'MIN(dt)')) {
                    return (object) ['min_dt' => 1700000000, 'max_dt' => 1770000000];
                }
                return (object) ['min_id' => 50000, 'max_id' => $this->probeMax];
            }
        };

        $first = Query::resolveStatsIdRange($db, 'wp_slim_stats', 1765000000, 1766000000, 1769900000);
        $this->assertSame(['min_id' => 50000, 'max_id' => 60000], $first);

        // Simulate historical import bumping slimstat_data_ver + expanding max_id; clear static memo like a new HTTP request.
        $probeMax = 120000;
        $dataVer  = '2';
        Query::resetIdRangeCache();

        $second = Query::resolveStatsIdRange($db, 'wp_slim_stats', 1765000000, 1766000000, 1769900000);
        $this->assertSame(['min_id' => 50000, 'max_id' => 120000], $second, 'Bumping slimstat_data_ver must invalidate ext object cache idrng_* bounds');

        // Verify scattered detection persists back to ext object cache.
        $probeMax = 490000; // 440k / 500k = 88% idFraction on ~1.4% timeFraction -> scattered
        $dataVer  = '3';
        Query::resetIdRangeCache();
        $this->assertNull(Query::resolveStatsIdRange($db, 'wp_slim_stats', 1765000000, 1766000000, 1769900000));
        $metaEntries = array_values(array_filter($objCache, static fn($v) => is_array($v) && array_key_exists('scattered', $v)));
        $this->assertNotEmpty($metaEntries);
        $this->assertTrue(end($metaEntries)['scattered'], 'Detected scattered table flag must be persisted back to external object cache');
    }

    public function test_get_group_by_uses_db_collation_field_index_for_locale_independent_stitching(): void
    {
        // Case A: accent-insensitive collation under German locale where p1 picks '/uber/' and p2 picks '/über/'
        // SQL FIELD(resource, '/uber/') returns _p1_idx = 1 using the DB's exact collation (not PHP remove_accents).
        $queries = [];
        $step    = 0;
        $this->makeDb($queries, [
            'get_results' => static function () use (&$step) {
                $step++;
                return 1 === $step
                    ? [['resource' => '/uber/', 'counthits' => '10']]
                    : [['resource' => '/über/', '_p1_idx' => '1', 'column_group' => 'alice']];
            },
        ]);
        \wp_slimstat_db::$all_columns_names['resource'] = ['Page', 'varchar'];
        \wp_slimstat_db::$filters_normalized = [
            'utime'   => ['start' => 1767000000, 'end' => 1770000000],
            'columns' => [],
            'misc'    => ['limit_results' => 20],
        ];
        $rowsA = \wp_slimstat_db::get_group_by(['group_by' => 'resource', 'column_group' => 'username']);
        $this->assertStringContainsString("FIELD(resource, '/uber/') AS _p1_idx", $queries[1], 'Step 2 must use SQL FIELD() to resolve exact DB collation match');
        $this->assertSame('alice', $rowsA[0]['column_group'], 'DB collation _p1_idx=1 must stitch /über/ onto /uber/ regardless of PHP locale');
        $this->assertArrayNotHasKey('_p1_idx', $rowsA[0], 'Internal _p1_idx helper column must not leak into returned rows');

        // Case B: binary collation where both '/uber/' (guest only, idx=1) and '/über/' (alice, idx=2) exist in p1
        $queries = [];
        $step    = 0;
        $this->makeDb($queries, [
            'get_results' => static function () use (&$step) {
                $step++;
                return 1 === $step
                    ? [
                        ['resource' => '/uber/', 'counthits' => '10'],
                        ['resource' => '/über/', 'counthits' => '3'],
                    ]
                    : [['resource' => '/über/', '_p1_idx' => '2', 'column_group' => 'alice']];
            },
        ]);
        $rowsB = \wp_slimstat_db::get_group_by(['group_by' => 'resource', 'column_group' => 'username']);
        $this->assertNull($rowsB[0]['column_group'], 'Binary collation _p1_idx=2 must NOT leak onto guest-only /uber/');
        $this->assertSame('alice', $rowsB[1]['column_group']);
    }
}
