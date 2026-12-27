<?php
declare(strict_types=1);

namespace WpSlimstat\Tests\Unit\Modules;

use Brain\Monkey\Functions;
use SlimStat\Modules\Chart;
use SlimStat\Utils\Query;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

class ChartSinglePeriodRollupTest extends WpSlimstatTestCase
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
        $GLOBALS['slimstat_test_options'] = ['start_of_week' => 1];
        if (class_exists('\wp_slimstat_db', false)) {
            \wp_slimstat_db::$filters_normalized = ['columns' => []];
        }

        $wpdb = \Mockery::mock(\wpdb::class);
        $wpdb->prefix     = 'wp_';
        $wpdb->last_error = '';
        $wpdb->shouldReceive('get_var')->andReturn('0');
        $wpdb->shouldReceive('esc_like')->andReturnUsing(static fn($v) => addcslashes((string) $v, '_%\\'));
        $wpdb->shouldReceive('prepare')->andReturnUsing(static function ($sql, ...$args) {
            $flat = isset($args[0]) && is_array($args[0]) ? $args[0] : $args;
            return vsprintf(str_replace(['%s', '%d'], ["'%s'", '%d'], $sql), $flat);
        });
        $GLOBALS['wpdb']    = $wpdb;
        \wp_slimstat::$wpdb = $wpdb;

        Functions\stubs([
            'absint'                    => static fn($v) => abs((int) $v),
            'esc_sql'                   => static fn($v) => (string) $v,
            '__'                        => static fn($t) => $t,
            'home_url'                  => static fn() => 'http://example.com',
            'is_admin'                  => static fn() => true,
            'wp_timezone'               => static fn() => new \DateTimeZone('UTC'),
            'wp_date'                   => static fn($fmt, $ts = null) => gmdate((string) $fmt, (int) ($ts ?? time())),
            'get_transient'             => static fn() => false,
            'set_transient'             => static fn() => true,
            'wp_using_ext_object_cache' => static fn() => false,
        ]);
    }

    protected function tearDown(): void
    {
        $GLOBALS['slimstat_test_options'] = [];
        \wp_slimstat::$settings           = $this->originalSettings;
        \wp_slimstat::$wpdb               = $this->originalWpdb;
        if (null === $this->originalWpdb) {
            unset($GLOBALS['wpdb']);
        } else {
            $GLOBALS['wpdb'] = $this->originalWpdb;
        }
        parent::tearDown();
    }

    private function buildSqlFor(array $chartData, string $comparison = 'on'): array
    {
        \wp_slimstat::$settings['comparison_chart'] = $comparison;
        $chart  = new Chart();
        $method = new \ReflectionMethod(Chart::class, 'sqlFor');
        $method->setAccessible(true);

        $start     = 1780000000;
        $end       = 1787775999;
        $prevStart = $start - ($end - $start + 1);
        $prevEnd   = $start - 1;

        return $method->invoke(
            $chart,
            'WEEK',
            ['start' => $start, 'end' => $end, 'chart_data' => $chartData],
            ['start' => $prevStart, 'end' => $prevEnd]
        );
    }

    private function renderQuery(Query $query): string
    {
        $build   = new \ReflectionMethod(Query::class, 'buildQuery');
        $prepare = new \ReflectionMethod(Query::class, 'prepareQuery');
        $vals    = new \ReflectionProperty(Query::class, 'valuesToPrepare');
        $build->setAccessible(true);
        $prepare->setAccessible(true);
        $vals->setAccessible(true);

        return (string) $prepare->invoke($query, $build->invoke($query), $vals->getValue($query));
    }

    public function test_comparison_chart_splits_into_single_level_rollup_per_period(): void
    {
        $info = $this->buildSqlFor([
            'data1' => 'COUNT( id )',
            'data2' => 'COUNT( DISTINCT ip )',
        ], 'on');

        $this->assertInstanceOf(Query::class, $info['current']);
        $this->assertInstanceOf(Query::class, $info['previous']);

        $curSql  = $this->renderQuery($info['current']);
        $prevSql = $this->renderQuery($info['previous']);

        foreach ([$curSql, $prevSql] as $sql) {
            $this->assertStringNotContainsString('CASE WHEN', $sql, 'no per-row CASE period expression');
            $this->assertStringNotContainsString('GROUP BY period,', $sql, 'no 2-level rollup grand total');
            $this->assertStringContainsString('WITH ROLLUP', $sql, 'retains 1-level per-period ROLLUP total');
            $this->assertStringNotContainsString('IS NOT NULL', $sql, 'must never filter NULL IPs when counting id');
        }

        $this->assertStringContainsString('dt BETWEEN 1780000000 AND 1787775999', $curSql);
        $this->assertStringContainsString('dt BETWEEN 1772224000 AND 1779999999', $prevSql);
    }

    public function test_disabled_comparison_omits_previous_query(): void
    {
        $info = $this->buildSqlFor([
            'data1' => 'COUNT( id )',
            'data2' => 'COUNT( DISTINCT ip )',
        ], 'no');

        $this->assertInstanceOf(Query::class, $info['current']);
        $this->assertNull($info['previous']);
    }

    public function test_sparse_shared_count_column_adds_is_not_null_filter(): void
    {
        foreach (['outbound_resource', 'username'] as $col) {
            $info = $this->buildSqlFor([
                'data1' => "COUNT( {$col} )",
                'data2' => "COUNT( DISTINCT {$col} )",
            ], 'on');

            $curSql  = $this->renderQuery($info['current']);
            $prevSql = $this->renderQuery($info['previous']);

            $this->assertStringContainsString("({$col} IS NOT NULL)", $curSql);
            $this->assertStringContainsString("({$col} IS NOT NULL)", $prevSql);
        }
    }

    public function test_mixed_distinct_columns_do_not_add_is_not_null(): void
    {
        $info = $this->buildSqlFor([
            'data1' => 'COUNT( DISTINCT visit_id )',
            'data2' => 'COUNT( DISTINCT ip )',
        ], 'on');

        $this->assertStringNotContainsString('IS NOT NULL', $this->renderQuery($info['current']));
    }

    public function test_sparse_filter_preserves_or_precedence_and_does_not_duplicate_is_not_null(): void
    {
        if (!class_exists('\wp_slimstat_db', false)) {
            require_once dirname(__DIR__, 3) . '/admin/view/wp-slimstat-db.php';
        }
        $origColumns = \wp_slimstat_db::$filters_normalized['columns'] ?? [];
        try {
            // Filter clause already containing searchterms IS NOT NULL must not duplicate it.
            \wp_slimstat_db::$filters_normalized['columns'] = [
                'searchterms' => ['is_not_empty', ''],
            ];
            $searchInfo = $this->buildSqlFor([
                'data1' => 'COUNT( searchterms )',
                'data2' => 'COUNT( DISTINCT searchterms )',
            ], 'no');
            $searchSql = $this->renderQuery($searchInfo['current']);
            $this->assertSame(1, substr_count(strtoupper($searchSql), 'SEARCHTERMS IS NOT NULL'));

            // Filter clause containing OR stays parenthesized when AND <col> IS NOT NULL is appended.
            \wp_slimstat_db::$filters_normalized['columns'] = [
                'resource' => ['contains', 'a+b'],
            ];
            $orInfo = $this->buildSqlFor([
                'data1' => 'COUNT( outbound_resource )',
                'data2' => 'COUNT( DISTINCT outbound_resource )',
            ], 'no');
            $orSql = $this->renderQuery($orInfo['current']);
            $this->assertStringContainsString('outbound_resource IS NOT NULL', $orSql);
            $this->assertMatchesRegularExpression('/\([^()]*\bOR\b[^()]*\)\s+AND\s+outbound_resource IS NOT NULL/i', $orSql);
        } finally {
            \wp_slimstat_db::$filters_normalized['columns'] = $origColumns;
        }
    }

    public function test_partial_period_query_failure_returns_symmetric_empty_totals(): void
    {
        \wp_slimstat::$settings['comparison_chart'] = 'on';
        $call = 0;
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->shouldReceive('get_results')->andReturnUsing(static function () use (&$call, $wpdb) {
            $call++;
            if (1 === $call) {
                $wpdb->last_error = '';
                return [
                    (object) ['dt' => 1780012800, 'sort_dt' => 1780012800, 'v1' => 100, 'v2' => 40],
                    (object) ['dt' => null, 'sort_dt' => 1780012800, 'v1' => 100, 'v2' => 40],
                ];
            }
            $wpdb->last_error = 'MySQL server has gone away';
            return [];
        });

        $chart = new Chart();
        $fetch = new \ReflectionMethod(Chart::class, 'fetchChartData');
        $fetch->setAccessible(true);

        $data = $fetch->invoke($chart, [
            'start'       => 1780000000,
            'end'         => 1780604799,
            'granularity' => 'daily',
            'chart_data'  => [
                'data1' => 'COUNT( id )',
                'data2' => 'COUNT( DISTINCT ip )',
            ],
        ]);

        $this->assertSame(2, $call);
        $this->assertSame(0, (int) $data['totals'][0]->v1, 'current period must clear when previous period fails');
        $this->assertSame(0, (int) $data['totals'][1]->v1, 'previous period must be zero on failure');
    }
}
