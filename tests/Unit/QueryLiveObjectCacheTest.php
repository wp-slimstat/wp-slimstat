<?php
/**
 * Unit tests for persistent-object-cache 60s live query caching and
 * allowCaching(false) split suppression in SlimStat\Utils\Query.
 *
 * @package WpSlimstat
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace WpSlimstat\Tests\Unit;

use Brain\Monkey\Functions;
use Mockery;
use SlimStat\Utils\Query;

class QueryLiveObjectCacheTest extends WpSlimstatTestCase
{
    private $wpdb;

    private $savedWpdb;

    /** @var array<string, mixed> */
    private $objectCache = [];

    /** @var int */
    private $transientWrites = 0;

    /** @var string */
    private $dataVer = '1';

    protected function setUp(): void
    {
        parent::setUp();

        $this->objectCache     = [];
        $this->transientWrites = 0;
        $this->dataVer         = '1';

        $this->wpdb             = Mockery::mock('stdClass');
        $this->wpdb->prefix     = 'wp_';
        $this->wpdb->dbhost     = 'localhost';
        $this->wpdb->dbname     = 'slimstat_test';
        $this->wpdb->last_error = '';

        $this->savedWpdb    = \wp_slimstat::$wpdb;
        $GLOBALS['wpdb']    = $this->wpdb;
        \wp_slimstat::$wpdb = $this->wpdb;

        $this->wpdb->shouldReceive('prepare')
            ->andReturnUsing(function () {
                $args   = func_get_args();
                $format = str_replace(['%s', '%d'], ["'%s'", '%d'], $args[0]);
                $values = array_slice($args, 1);
                if (count($values) === 1 && is_array($values[0])) {
                    $values = $values[0];
                }
                return vsprintf($format, $values);
            });

        Functions\stubs([
            'get_option' => function (string $key, $default = false) {
                return 'slimstat_data_ver' === $key ? $this->dataVer : $default;
            },
            'get_transient'    => false,
            'delete_transient' => true,
            'set_transient'    => function () {
                $this->transientWrites++;
                return true;
            },
            'wp_json_encode' => static fn($data, ...$opts) => json_encode($data),
            'wp_cache_get'   => function (string $key, string $group = '') {
                $composite = $group . ':' . $key;
                return array_key_exists($composite, $this->objectCache) ? $this->objectCache[$composite] : false;
            },
            'wp_cache_set' => function (string $key, $value, string $group = '', int $ttl = 0) {
                $this->objectCache[$group . ':' . $key] = $value;
                return true;
            },
        ]);
    }

    protected function tearDown(): void
    {
        Query::bypassLiveCache(false);
        Query::setProcessingTimestamp(null);
        \wp_slimstat::$wpdb = $this->savedWpdb;
        unset($GLOBALS['wpdb']);
        parent::tearDown();
    }

    public function testLiveQueriesCacheInExternalObjectCacheAcrossBucketWithZeroTransientWrites(): void
    {
        Functions\stubs(['wp_using_ext_object_cache' => true]);

        $baseNow = 1798357200; // exact 60s boundary
        $start   = $baseNow - 30 * 86400;
        Query::setProcessingTimestamp($baseNow + 5);

        $rows = [['resource' => '/home/', 'counthits' => '42']];
        $this->wpdb->shouldReceive('get_results')->once()->andReturn($rows);

        // Request 1 at :05 -> misses object cache, runs SQL, populates slimstat_live group.
        $q1 = Query::select('resource, COUNT(*) AS counthits')
            ->from('wp_slim_stats')
            ->where('dt', 'BETWEEN', [$start, $baseNow + 5])
            ->groupBy('resource')
            ->orderBy('counthits DESC')
            ->limit(20);
        $q1->canUseCacheForDateRange($baseNow + 5);
        $this->assertSame($rows, $q1->getAll());
        $this->assertSame(0, $this->transientWrites, 'Live object-cache path must never write wp_options transients');

        // Request 2 at :22 (same 60s bucket, different end second) -> hits object cache, 0 SQL.
        Query::setProcessingTimestamp($baseNow + 22);
        $q2 = Query::select('resource, COUNT(*) AS counthits')
            ->from('wp_slim_stats')
            ->where('dt', 'BETWEEN', [$start, $baseNow + 22])
            ->groupBy('resource')
            ->orderBy('counthits DESC')
            ->limit(20);
        $q2->canUseCacheForDateRange($baseNow + 22);
        $this->assertSame($rows, $q2->getAll());
        $this->assertSame(0, $this->transientWrites);
    }

    public function testLiveCacheRefreshesOnNextBucketOnDataVersionBumpAndOnBypass(): void
    {
        Functions\stubs(['wp_using_ext_object_cache' => true]);

        $baseNow = 1798357200;
        $start   = $baseNow - 7 * 86400;
        Query::setProcessingTimestamp($baseNow + 10);

        $row1 = (object) ['total' => '10'];
        $row2 = (object) ['total' => '11'];
        $row3 = (object) ['total' => '12'];
        $row4 = (object) ['total' => '13'];
        $this->wpdb->shouldReceive('get_row')->times(4)->andReturn($row1, $row2, $row3, $row4);

        $run = static function (int $end) use ($start) {
            $q = Query::select('COUNT(*) AS total')
                ->from('wp_slim_stats')
                ->where('dt', 'BETWEEN', [$start, $end]);
            $q->canUseCacheForDateRange($end);
            return $q->getRow();
        };

        // Initial fill
        $this->assertEquals($row1, $run($baseNow + 10));
        // Cached hit within same bucket
        $this->assertEquals($row1, $run($baseNow + 30));

        // Manual refresh bypasses read and updates bucket with fresh value ($row2)
        Query::bypassLiveCache(true);
        $this->assertEquals($row2, $run($baseNow + 35));
        Query::bypassLiveCache(false);
        $this->assertEquals($row2, $run($baseNow + 40));

        // Data version bump (purge/erasure) invalidates immediately -> $row3
        $this->dataVer = '2';
        $this->assertEquals($row3, $run($baseNow + 45));

        // Advancing into next 60s bucket misses -> $row4
        Query::setProcessingTimestamp($baseNow + 65);
        $this->assertEquals($row4, $run($baseNow + 65));
        $this->assertSame(0, $this->transientWrites);
    }

    public function testSubqueryFromLiveRangeCachesInExternalObjectCache(): void
    {
        Functions\stubs(['wp_using_ext_object_cache' => true]);

        $baseNow = 1798357200;
        $start   = $baseNow - 7 * 86400;
        Query::setProcessingTimestamp($baseNow + 8);

        $expected = (object) ['total_visits' => '55', 'b0' => '30'];
        $this->wpdb->shouldReceive('get_row')->once()->andReturn($expected);

        foreach ([$baseNow + 8, $baseNow + 44] as $end) {
            $sub = sprintf('SELECT visit_id FROM wp_slim_stats WHERE dt BETWEEN %d AND %d GROUP BY visit_id', $start, $end);
            $q   = Query::select('COUNT(*) AS total_visits')->from("({$sub}) AS ts1");
            $q->canUseCacheForDateRange($end);
            $this->assertEquals($expected, $q->getRow());
        }
        $this->assertSame(0, $this->transientWrites);
    }

    public function testSharedHostingWithoutExternalObjectCacheNeverWritesLiveCache(): void
    {
        Functions\stubs(['wp_using_ext_object_cache' => false]);

        $baseNow = 1798357200;
        $start   = $baseNow - 7 * 86400;
        Query::setProcessingTimestamp($baseNow + 5);

        $this->wpdb->shouldReceive('get_results')->twice()->andReturn(
            [['country' => 'us', 'counthits' => '10']],
            [['country' => 'us', 'counthits' => '11']]
        );

        foreach ([$baseNow + 5, $baseNow + 15] as $end) {
            $q = Query::select('country, COUNT(*) AS counthits')
                ->from('wp_slim_stats')
                ->where('dt', 'BETWEEN', [$start, $end])
                ->groupBy('country');
            $q->canUseCacheForDateRange($end);
            $q->getAll();
        }

        $this->assertSame([], $this->objectCache);
        $this->assertSame(0, $this->transientWrites);
    }

    public function testAllowCachingFalseDisablesSplitAndPreventsTransientWrites(): void
    {
        Functions\stubs(['wp_using_ext_object_cache' => false]);

        $now   = 1798357205;
        $start = $now - 7 * 86400;
        Query::setProcessingTimestamp($now);

        // Uncached get_recent()-shaped query must run ONCE over the full range, never split, never cache.
        $this->wpdb->shouldReceive('get_results')->once()->andReturn([['searchterms' => 'hello', 'dt' => (string) $now]]);

        $q = Query::select('searchterms, dt')
            ->from('wp_slim_stats')
            ->where('dt', 'BETWEEN', [$start, $now])
            ->orderBy('dt DESC')
            ->limit(200)
            ->allowCaching(false);

        $rows = $q->getAll();
        $this->assertCount(1, $rows);
        $this->assertSame(0, $this->transientWrites);
        $this->assertSame([], $this->objectCache);
    }
}
