<?php
/**
 * Unit tests for lossless primary-key (id) range pruning on large chronological
 * wp_slim_stats tables in SlimStat\Utils\Query.
 *
 * @package WpSlimstat
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace WpSlimstat\Tests\Unit;

use Brain\Monkey\Functions;
use SlimStat\Utils\Query;

class QueryIdRangePruningTest extends WpSlimstatTestCase
{
    private $savedWpdb;

    /** @var array<string, mixed> */
    private $transients = [];

    protected function setUp(): void
    {
        parent::setUp();

        Query::resetIdRangeCache();
        Query::setProcessingTimestamp(null);
        $this->transients = [];
        $this->savedWpdb  = \wp_slimstat::$wpdb;

        Functions\stubs([
            'apply_filters'    => static fn(string $tag, $value) => $value,
            'get_option'       => static fn(string $key, $default = false) => 'slimstat_data_ver' === $key ? '1' : $default,
            'wp_json_encode'   => static fn($data, ...$opts) => json_encode($data),
            'delete_transient' => true,
            'get_transient'    => function (string $key) {
                return array_key_exists($key, $this->transients) ? $this->transients[$key] : false;
            },
            'set_transient' => function (string $key, $value) {
                $this->transients[$key] = $value;
                return true;
            },
            'wp_using_ext_object_cache' => false,
        ]);
    }

    protected function tearDown(): void
    {
        Query::resetIdRangeCache();
        Query::setProcessingTimestamp(null);
        \wp_slimstat::$wpdb = $this->savedWpdb;
        unset($GLOBALS['wpdb']);
        parent::tearDown();
    }

    /**
     * Build a minimal connected wpdb-like double that records every SQL statement
     * and answers metadata + id-range probes deterministically.
     */
    private function makeDb(array $meta, array $probeRows = []): object
    {
        return new class($meta, $probeRows) {
            public $prefix     = 'wp_';
            public $dbhost     = 'localhost';
            public $dbname     = 'slimstat_test';
            public $last_error = '';
            public $ready      = true;
            /** @var list<string> */
            public $executed = [];
            /** @var list<string> */
            public $probes = [];
            /** @var array<string, int> */
            private $meta;
            /** @var array<string, object|null> */
            private $probeRows;

            public function __construct(array $meta, array $probeRows)
            {
                $this->meta      = $meta;
                $this->probeRows = $probeRows;
            }

            public function prepare(string $query, ...$args): string
            {
                if (count($args) === 1 && is_array($args[0])) {
                    $args = $args[0];
                }
                $format = str_replace(['%s', '%d'], ["'%s'", '%d'], $query);
                return vsprintf($format, $args);
            }

            public function get_row(string $sql)
            {
                if (false !== strpos($sql, 'SELECT MIN(id) AS min_id, MAX(id) AS max_id FROM `wp_slim_stats`') && false === strpos($sql, 'WHERE')) {
                    $this->probes[] = $sql;
                    return (object) ['min_id' => $this->meta['min_id'], 'max_id' => $this->meta['max_id']];
                }
                if (false !== strpos($sql, 'SELECT MIN(dt) AS min_dt, MAX(dt) AS max_dt FROM `wp_slim_stats`')) {
                    $this->probes[] = $sql;
                    return (object) ['min_dt' => $this->meta['min_dt'], 'max_dt' => $this->meta['max_dt']];
                }
                if (false !== strpos($sql, 'SELECT MIN(id) AS min_id')) {
                    $this->probes[] = $sql;
                    foreach ($this->probeRows as $needle => $result) {
                        if (false !== strpos($sql, $needle)) {
                            return $result;
                        }
                    }
                    return null;
                }
                $this->executed[] = $sql;
                return (object) ['counthits' => '10'];
            }

            public function get_results(string $sql, $output = ARRAY_A): array
            {
                $this->executed[] = $sql;
                return [['resource' => '/home/', 'counthits' => '10']];
            }

            public function get_var(string $sql)
            {
                $this->executed[] = $sql;
                return '42';
            }

            public function get_col(string $sql): array
            {
                $this->executed[] = $sql;
                return ['/home/'];
            }
        };
    }

    public function testLiveWindowPrunesWithOpenEndedLowerBoundAndMemoizesProbe(): void
    {
        $now   = 1798358400; // 2026-12-27 08:00:00 UTC
        $start = $now - 30 * 86400;
        Query::setProcessingTimestamp($now);

        $db = $this->makeDb(
            ['min_id' => 1, 'max_id' => 1500000, 'min_dt' => $now - 365 * 86400, 'max_dt' => $now],
            ['WHERE dt >= ' . $start => (object) ['min_id' => 1360000]]
        );
        $GLOBALS['wpdb']    = $db;
        \wp_slimstat::$wpdb = $db;

        // First query: probes table meta (2x) + live range (1x) and injects open-ended `id >= 1360000`.
        $q1 = Query::select('searchterms, COUNT(*) AS counthits')
            ->from('wp_slim_stats')
            ->where('dt', 'BETWEEN', [$start, $now])
            ->groupBy('searchterms');
        $q1->getAll();

        $this->assertCount(1, $db->executed);
        $this->assertStringContainsString("AND id >= 1360000)", $db->executed[0]);
        $this->assertStringNotContainsString('id BETWEEN', $db->executed[0], 'Live ranges must stay open-ended for concurrent writes');
        $this->assertCount(3, $db->probes);

        // Second query 10s later in same request (same $start, live $end): reuses memo with 0 new probes.
        Query::setProcessingTimestamp($now + 10);
        $q2 = Query::select('resource, COUNT(*) AS counthits')
            ->from('wp_slim_stats')
            ->where('dt', 'BETWEEN', [$start, $now + 10])
            ->groupBy('resource');
        $q2->getAll();

        $this->assertCount(2, $db->executed);
        $this->assertStringContainsString("AND id >= 1360000)", $db->executed[1]);
        $this->assertCount(3, $db->probes, 'Second live query with same start must reuse memoized id bound');
    }

    public function testHistoricalWindowPrunesWithClosedBetweenAndPreservesCacheKey(): void
    {
        $now   = 1798358400;
        $start = $now - 60 * 86400;
        $end   = $now - 31 * 86400;
        Query::setProcessingTimestamp($now);

        $db = $this->makeDb(
            ['min_id' => 1, 'max_id' => 1500000, 'min_dt' => $now - 365 * 86400, 'max_dt' => $now],
            ['WHERE dt BETWEEN ' . $start . ' AND ' . $end => (object) ['min_id' => 1220000, 'max_id' => 1355000]]
        );
        $GLOBALS['wpdb']    = $db;
        \wp_slimstat::$wpdb = $db;

        // Cold historical query: pruned execution SQL, cached under original un-pruned SQL key.
        $q1 = Query::select('resource, COUNT(*) AS counthits')
            ->from('wp_slim_stats')
            ->where('dt', 'BETWEEN', [$start, $end])
            ->groupBy('resource')
            ->allowCaching(true, 3600);
        $q1->getAll();

        $this->assertCount(1, $db->executed);
        $this->assertStringContainsString('AND id BETWEEN 1220000 AND 1355000)', $db->executed[0]);
        $this->assertNotEmpty($this->transients);

        // Warm historical query on fresh id-cache: hits transient BEFORE probing or executing SQL!
        Query::resetIdRangeCache();
        $db->probes = [];
        $q2 = Query::select('resource, COUNT(*) AS counthits')
            ->from('wp_slim_stats')
            ->where('dt', 'BETWEEN', [$start, $end])
            ->groupBy('resource')
            ->allowCaching(true, 3600);
        $q2->getAll();

        $this->assertCount(1, $db->executed, 'Warm historical query must hit transient cache');
        $this->assertCount(0, $db->probes, 'Cache hit must not run any id-range probe');
    }

    public function testSkipsSmallTablesAndScatteredTablesAndWideWindows(): void
    {
        $now   = 1798358400;
        $start = $now - 30 * 86400;
        Query::setProcessingTimestamp($now);

        // 1. Small table (<50k rows): skips after 1 O(1) MIN/MAX id check.
        $smallDb = $this->makeDb(['min_id' => 1, 'max_id' => 10000, 'min_dt' => $now - 365 * 86400, 'max_dt' => $now]);
        $GLOBALS['wpdb']    = $smallDb;
        \wp_slimstat::$wpdb = $smallDb;

        Query::select('COUNT(id)')->from('wp_slim_stats')->where('dt', 'BETWEEN', [$start, $now])->getVar();
        $this->assertStringNotContainsString('id >=', $smallDb->executed[0]);
        $this->assertCount(1, $smallDb->probes);

        // 2. Scattered table (30d time window spans 99% of IDs): skips and marks table scattered.
        Query::resetIdRangeCache();
        $scatteredDb = $this->makeDb(
            ['min_id' => 1, 'max_id' => 500000, 'min_dt' => $now - 365 * 86400, 'max_dt' => $now],
            ['WHERE dt >= ' . $start => (object) ['min_id' => 15]]
        );
        $GLOBALS['wpdb']    = $scatteredDb;
        \wp_slimstat::$wpdb = $scatteredDb;

        Query::select('resource')->from('wp_slim_stats')->where('dt', 'BETWEEN', [$start, $now])->getAll();
        $this->assertStringNotContainsString('id >=', $scatteredDb->executed[0]);
        $probesAfterFirst = count($scatteredDb->probes);

        // Subsequent range on the same scattered table does zero additional probes.
        $start7 = $now - 7 * 86400;
        Query::select('resource')->from('wp_slim_stats')->where('dt', 'BETWEEN', [$start7, $now])->getAll();
        $this->assertCount($probesAfterFirst, $scatteredDb->probes, 'Scattered table must stop probing further windows');

        // 3. Wide time window (>45% of table history): skips probe completely.
        Query::resetIdRangeCache();
        $wideStart = $now - 200 * 86400;
        $wideDb = $this->makeDb(
            ['min_id' => 1, 'max_id' => 1500000, 'min_dt' => $now - 365 * 86400, 'max_dt' => $now],
            ['WHERE dt >= ' . $wideStart => (object) ['min_id' => 600000]]
        );
        $GLOBALS['wpdb']    = $wideDb;
        \wp_slimstat::$wpdb = $wideDb;

        Query::select('resource')->from('wp_slim_stats')->where('dt', 'BETWEEN', [$wideStart, $now])->getAll();
        $this->assertStringNotContainsString('id >=', $wideDb->executed[0]);
        $this->assertCount(2, $wideDb->probes, 'Wide window must skip the dt-range probe');
    }

    public function testChartSelectCaseWhenIsUntouchedWhileWhereClauseIsPruned(): void
    {
        $now       = 1798358400;
        $start     = $now - 30 * 86400;
        $prevStart = $now - 60 * 86400;
        Query::setProcessingTimestamp($now);

        $db = $this->makeDb(
            ['min_id' => 1, 'max_id' => 1500000, 'min_dt' => $now - 365 * 86400, 'max_dt' => $now],
            ['WHERE dt >= ' . $prevStart => (object) ['min_id' => 1230000]]
        );
        $GLOBALS['wpdb']    = $db;
        \wp_slimstat::$wpdb = $db;

        $q = Query::select(sprintf(
            "FLOOR(dt / 604800) * 604800 AS dt, COUNT(id) AS v1, CASE WHEN dt BETWEEN %d AND %d THEN 'current' ELSE 'previous' END AS period",
            $start,
            $now
        ))
            ->from('wp_slim_stats')
            ->whereRaw('(dt BETWEEN %d AND %d)', [$prevStart, $now])
            ->groupBy('period, FLOOR(dt / 604800) * 604800 WITH ROLLUP');
        $q->getAll();

        $sql = $db->executed[0];
        $this->assertStringContainsString("CASE WHEN dt BETWEEN {$start} AND {$now} THEN", $sql, 'SELECT CASE WHEN must never be rewritten');
        $this->assertStringContainsString("(dt BETWEEN {$prevStart} AND {$now} AND id >= 1230000)", $sql, 'WHERE dt BETWEEN must be pruned using prevStart');
    }

    public function testDerivedSubqueryAndSelfJoinArePrunedWhileCrossTableJoinAndNetworkMergeAreSkipped(): void
    {
        $now   = 1798358400;
        $start = $now - 30 * 86400;
        Query::setProcessingTimestamp($now);

        $db = $this->makeDb(
            ['min_id' => 1, 'max_id' => 1500000, 'min_dt' => $now - 365 * 86400, 'max_dt' => $now],
            ['WHERE dt >= ' . $start => (object) ['min_id' => 1360000]]
        );
        $GLOBALS['wpdb']    = $db;
        \wp_slimstat::$wpdb = $db;

        // Derived subquery + self-join (get_top_aggr shape).
        $sub = sprintf('SELECT visit_id, MAX(id) AS aggrid FROM wp_slim_stats WHERE visit_id <> 0 AND dt BETWEEN %d AND %d GROUP BY visit_id', $start, $now);
        Query::select('resource, COUNT(*) AS counthits')
            ->from("({$sub}) AS ts1")
            ->join('wp_slim_stats t1', 'ts1.aggrid', 't1.id')
            ->groupBy('resource')
            ->getAll();
        $this->assertStringContainsString("(dt BETWEEN {$start} AND {$now} AND id >= 1360000)", $db->executed[0]);

        // Cross-table join (slim_events + slim_stats): skipped to prevent ambiguous `id`.
        Query::select('te.notes, COUNT(*) AS counthits')
            ->from('wp_slim_events te')
            ->join('wp_slim_stats t1', 'te.id', 't1.id')
            ->whereRaw("t1.dt BETWEEN {$start} AND {$now}")
            ->groupBy('te.notes')
            ->getAll();
        $this->assertStringNotContainsString('id >=', $db->executed[1]);

        // NetworkMerge active: skipped because blog 1's IDs do not apply to other subsites.
        Functions\stubs([
            'apply_filters' => static fn(string $tag, $value) => 'slimstat_network_merge_active' === $tag ? true : $value,
        ]);
        Query::select('resource')->from('wp_slim_stats')->where('dt', 'BETWEEN', [$start, $now])->getAll();
        $this->assertStringNotContainsString('id >=', $db->executed[2]);
    }

    public function testTrimFromExpressionInSelectDoesNotBlockPruning(): void
    {
        $now   = 1798358400;
        $start = $now - 30 * 86400;
        Query::setProcessingTimestamp($now);

        $db = $this->makeDb(
            ['min_id' => 1, 'max_id' => 1500000, 'min_dt' => $now - 365 * 86400, 'max_dt' => $now],
            ['WHERE dt >= ' . $start => (object) ['min_id' => 1360000]]
        );
        $GLOBALS['wpdb']    = $db;
        \wp_slimstat::$wpdb = $db;

        Query::select('TRIM( TRAILING "/" FROM resource ) AS resource, COUNT(*) AS counthits, MAX(dt) AS dt')
            ->from('wp_slim_stats')
            ->where('dt', 'BETWEEN', [$start, $now])
            ->whereRaw('(content_type = "post")')
            ->groupBy('TRIM( TRAILING "/" FROM resource )')
            ->getAll();

        $this->assertStringContainsString('AND id >= 1360000)', $db->executed[0], 'TRIM(... FROM ...) in SELECT must not be mistaken for a second table');
    }

    public function testStringLiteralsContainingSqlAndDtBetweenAreNeverRewritten(): void
    {
        $now   = 1798358400;
        $start = $now - 30 * 86400;
        Query::setProcessingTimestamp($now);

        $db = $this->makeDb(
            ['min_id' => 1, 'max_id' => 1500000, 'min_dt' => $now - 365 * 86400, 'max_dt' => $now],
            ['WHERE dt >= ' . $start => (object) ['min_id' => 1360000]]
        );
        $GLOBALS['wpdb']    = $db;
        \wp_slimstat::$wpdb = $db;

        // 1. Filter LIKE value containing `dt BETWEEN ...` before the real quoted `dt BETWEEN`:
        // literal must remain untouched and ONLY the real predicate gets pruned.
        $literalFilter = "%dt BETWEEN {$start} AND {$now}%";
        Query::select('resource, COUNT(*) AS counthits')
            ->from('wp_slim_stats')
            ->where('resource', 'LIKE', $literalFilter)
            ->where('dt', 'BETWEEN', [$start, $now])
            ->groupBy('resource')
            ->getAll();

        $sql0 = $db->executed[0];
        $this->assertStringContainsString("resource LIKE '{$literalFilter}'", $sql0, 'LIKE literal containing dt BETWEEN must stay intact');
        $this->assertStringContainsString("(dt BETWEEN '{$start}' AND '{$now}' AND id >= 1360000)", $sql0, 'Real quoted dt BETWEEN predicate must still be pruned');

        // 2. Query with ONLY a string literal containing `dt BETWEEN` and NO real date predicate:
        // must not rewrite the literal or add any id bound.
        Query::select('resource')
            ->from('wp_slim_stats')
            ->where('resource', 'LIKE', $literalFilter)
            ->getAll();

        $sql1 = $db->executed[1];
        $this->assertStringContainsString("resource LIKE '{$literalFilter}'", $sql1);
        $this->assertStringNotContainsString('id >=', $sql1);
        $this->assertStringNotContainsString('id BETWEEN', $sql1);

        // 3. String literals with escaped quotes (\', \\, '') and SQL keywords (FROM wp_posts,
        // GROUP BY, id = 1, UNION) before an unquoted `dt BETWEEN` predicate.
        $trickyRaw = "resource = 'O\\'Brien FROM wp_posts GROUP BY id = 1 UNION dt BETWEEN 1 AND 2' "
            . "AND referer = 'ends-with-backslash\\\\' "
            . "AND searchterms = 'doubled ''dt BETWEEN 3 AND 4'' quote' "
            . "AND dt BETWEEN {$start} AND {$now}";
        Query::select('resource')
            ->from('wp_slim_stats')
            ->whereRaw($trickyRaw)
            ->getAll();

        $sql2 = $db->executed[2];
        $this->assertStringContainsString("O\\'Brien FROM wp_posts GROUP BY id = 1 UNION dt BETWEEN 1 AND 2", $sql2);
        $this->assertStringContainsString("doubled ''dt BETWEEN 3 AND 4'' quote", $sql2);
        $this->assertStringContainsString("(dt BETWEEN {$start} AND {$now} AND id >= 1360000)", $sql2);
        $this->assertSame(1, substr_count($sql2, 'id >= 1360000'));
    }
}
