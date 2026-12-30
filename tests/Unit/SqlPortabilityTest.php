<?php
declare(strict_types=1);

namespace WpSlimstat\Tests\Unit;

use Brain\Monkey\Functions;
use Mockery;
use SlimStat\Schema\Meta;
use SlimStat\Utils\Query;

/**
 * SQL correctness regressions adapted from Navid Kashani’s portability tests.
 * Keeps the lossless storage and privacy contracts of the integrated implementation.
 */
class SqlPortabilityTest extends WpSlimstatTestCase
{
    /** @var mixed */
    private $originalWpdb;

    /** @var mixed */
    private $originalSlimstatWpdb;

    /** @var array<string,mixed> */
    private $originalSettings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalWpdb         = $GLOBALS['wpdb'] ?? null;
        $this->originalSlimstatWpdb = \wp_slimstat::$wpdb;
        $this->originalSettings     = \wp_slimstat::$settings;

        Functions\stubs([
            '__'               => static fn($t) => $t,
            'esc_html__'       => static fn($t) => $t,
            'esc_html'         => static fn($t) => (string) $t,
            'esc_sql'          => static fn($s) => addslashes((string) $s),
            'number_format_i18n' => static fn($n, $d = 0) => number_format((float) $n, (int) $d),
            'apply_filters'    => static fn($tag, $val) => $val,
            'get_transient'    => static fn() => false,
            'set_transient'    => static fn() => true,
            'delete_transient' => static fn() => true,
            'get_option'       => static fn($k, $d = false) => $d,
            'update_option'    => static fn() => true,
            'wp_cache_get'     => static fn() => false,
            'wp_cache_set'     => static fn() => true,
            'wp_cache_delete'  => static fn() => true,
            'wp_using_ext_object_cache' => static fn() => false,
            'get_current_blog_id'       => static fn() => 1,
            'current_time'              => static fn() => 1770000000,
            'home_url'                  => static fn() => 'https://example.test',
            'wp_parse_url'              => static fn($u, $c = -1) => parse_url((string) $u, $c),
        ]);

        require_once dirname(__DIR__, 2) . '/admin/view/wp-slimstat-db.php';
    }

    protected function tearDown(): void
    {
        \wp_slimstat::$wpdb     = $this->originalSlimstatWpdb;
        \wp_slimstat::$settings = $this->originalSettings;
        if (null === $this->originalWpdb) {
            unset($GLOBALS['wpdb']);
        } else {
            $GLOBALS['wpdb'] = $this->originalWpdb;
        }
        parent::tearDown();
    }

    private function captureDb(array &$queries, $varReturn = '42', array $resultsReturn = []): \wpdb
    {
        $db             = Mockery::mock(\wpdb::class);
        $db->prefix     = 'wp_';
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
        $db->shouldReceive('get_var')->byDefault()->andReturnUsing(static function ($sql) use (&$queries, $varReturn, $db) {
            $queries[] = $db->remove_placeholder_escape((string) $sql);
            return is_callable($varReturn) ? $varReturn((string) $sql) : $varReturn;
        });
        $db->shouldReceive('get_results')->andReturnUsing(static function ($sql) use (&$queries, $resultsReturn, $db) {
            $queries[] = $db->remove_placeholder_escape((string) $sql);
            return $resultsReturn;
        });
        $db->shouldReceive('get_row')->andReturnUsing(static function ($sql) use (&$queries, $db) {
            $queries[] = $db->remove_placeholder_escape((string) $sql);
            return null;
        });
        $db->shouldReceive('query')->andReturnUsing(static function ($sql) use (&$queries, $db) {
            $queries[] = $db->remove_placeholder_escape((string) $sql);
            return 1;
        });

        $GLOBALS['wpdb']    = $db;
        \wp_slimstat::$wpdb = $db;
        return $db;
    }

    public function test_get_var_preserves_count_aggregate_instead_of_running_select_star(): void
    {
        $queries = [];
        $this->captureDb($queries, '123');

        $val = \wp_slimstat_db::get_var('SELECT COUNT(*) AS counthits FROM wp_slim_stats WHERE dt >= 100');
        $this->assertSame('123', $val);
        $this->assertNotEmpty($queries);
        $this->assertStringContainsString('SELECT COUNT(*) AS counthits FROM wp_slim_stats', $queries[0], 'get_var() must retain the aggregate inside its caching wrapper');
    }

    public function test_get_top_aggr_is_only_full_group_by_compliant(): void
    {
        $queries = [];
        $this->captureDb($queries);
        \wp_slimstat_db::$filters_normalized = [
            'columns' => [],
            'utime'   => ['start' => 1767000000, 'end' => 1770000000, 'type' => 'custom'],
            'misc'    => ['limit_results' => 20, 'start_from' => 0, 'direction' => 'desc', 'filter_op' => 'and'],
        ];

        \wp_slimstat_db::get_top_aggr([
            'columns' => 'visit_id',
            'outer_select_column' => 'resource',
            'aggr_function' => 'MAX',
            'where' => 'visit_id <> 0',
        ]);

        $this->assertNotEmpty($queries);
        $sql = end($queries);
        $this->assertStringNotContainsString('ts1.aggrid as visit_id', strtolower($sql), 'non-aggregated ts1.aggrid violates ONLY_FULL_GROUP_BY');
    }

    public function test_empty_regexp_filter_does_not_emit_empty_pattern(): void
    {
        $queries = [];
        $this->captureDb($queries);

        $clause = \wp_slimstat_db::get_single_where_clause('resource', 'matches', '');
        $this->assertStringNotContainsString("REGEXP ''", $clause, 'REGEXP "" errors on MySQL 8.4 and matches all rows on MariaDB');
    }

    public function test_query_prepare_preserves_placeholders_when_where_raw_has_literal_percent_tokens(): void
    {
        $queries = [];
        $db = $this->captureDb($queries, '5');

        Query::select('COUNT(*)')
            ->on($db)
            ->from('wp_slim_stats')
            ->where('dt', 'BETWEEN', [1767000000, 1770000000])
            ->whereRaw("resource LIKE '%shop%' AND notes NOT LIKE '%downloads%'")
            ->allowCaching(false)
            ->getVar();

        $this->assertNotEmpty($queries);
        $sql = $queries[0];
        $this->assertStringNotContainsString('dt BETWEEN %s AND %s', $sql, 'literal %s/%d inside whereRaw must not leave dt BETWEEN unprepared');
        $this->assertStringContainsString('1767000000', $sql);
        $this->assertStringContainsString("'%shop%'", $sql);
    }

    public function test_query_join_values_stay_aligned_when_where_called_before_join(): void
    {
        $queries = [];
        $db = $this->captureDb($queries);

        Query::select('t1.id')
            ->on($db)
            ->from('wp_slim_stats t1')
            ->where('t1.country', '=', 'us')
            ->join('wp_slim_events te', ['te.id', 't1.id'], [['te.notes', '=', 'click']], 'INNER')
            ->allowCaching(false)
            ->getAll();

        $this->assertNotEmpty($queries);
        $sql = $queries[0];
        $this->assertStringContainsString("te.notes = 'click'", $sql, 'JOIN bound parameter must bind to JOIN, not swap with WHERE');
        $this->assertStringContainsString("t1.country = 'us'", $sql);
    }

    public function test_meta_claim_lease_and_put_are_simultaneous_assignment_safe_and_free_of_values_func(): void
    {
        $queries = [];
        $db = $this->captureDb($queries);

        Meta::put($db, 'wp_', 'owner_site_url', 'https://example.test');
        Meta::claimLease($db, 'wp_', 'schema', 'holder-1', 60, 1770000000);

        $joined = implode("\n", $queries);
        $this->assertStringNotContainsString('VALUES(', $joined, 'VALUES() emits Warning 1287 on MySQL 8.4; re-bind scalars instead');
        $this->assertStringNotContainsString('dt = VALUES(dt)', $joined, 'dt = VALUES(dt) causes same-second lease steal and MariaDB SIMULTANEOUS_ASSIGNMENT wedge');
        $this->assertLessThan(
            strpos($queries[1], 'dt         = IF(') ?: strpos($queries[1], 'dt = IF('),
            strpos($queries[1], 'meta_value = IF('),
            'meta_value must be assigned before dt with identical steal predicate'
        );
    }

    public function test_total_unique_visitors_static_memo_respects_date_range_changes(): void
    {
        $queries = [];
        $call = 0;
        $this->captureDb($queries, static function () use (&$call) {
            $call++;
            return (string) ($call * 10);
        });

        $ref = new \ReflectionMethod(\wp_slimstat_db::class, 'get_total_unique_visitors');
        if (\PHP_VERSION_ID < 80100) {
            $ref->setAccessible(true);
        }

        \wp_slimstat_db::$filters_normalized = [
            'columns' => [],
            'utime'   => ['start' => 1760000000, 'end' => 1761000000, 'type' => 'custom'],
            'misc'    => ['limit_results' => 20, 'start_from' => 0, 'direction' => 'desc', 'filter_op' => 'and'],
        ];
        $first = $ref->invoke(null);

        \wp_slimstat_db::$filters_normalized['utime'] = ['start' => 1765000000, 'end' => 1766000000, 'type' => 'custom'];
        $second = $ref->invoke(null);

        $this->assertNotSame($first, $second, 'changing date range must not return stale static memo from previous window');
    }

    public function test_get_var_does_not_rewrite_archive_table_to_live_stats_table(): void
    {
        $queries = [];
        $this->captureDb($queries, '7');

        $val = \wp_slimstat_db::get_var('SELECT COUNT(*) AS counthits FROM wp_slim_stats_archive WHERE dt >= 100');
        $this->assertSame('7', $val);
        $this->assertNotEmpty($queries);
        $this->assertStringContainsString('wp_slim_stats_archive', $queries[0], 'get_var must not rewrite wp_slim_stats_archive to wp_slim_stats');
    }

    public function test_query_prepare_handles_pre_escaped_double_percent_and_derived_subquery_percent(): void
    {
        $queries = [];
        $db = $this->captureDb($queries, '3');

        Query::select('id')
            ->on($db)
            ->from("(SELECT id FROM wp_slim_stats WHERE resource LIKE '%shop%') AS sub")
            ->where('id', '>', 10)
            ->whereRaw("id IN (SELECT id FROM wp_slim_stats WHERE resource LIKE '%%sale%%')")
            ->allowCaching(false)
            ->getVar();

        $this->assertNotEmpty($queries);
        $sql = $queries[0];
        $this->assertStringNotContainsString('id > %s', $sql, 'bound WHERE placeholder must still be prepared');
        $this->assertStringContainsString("id > '10'", $sql);
        $this->assertStringContainsString("'%shop%'", $sql);
    }

}
