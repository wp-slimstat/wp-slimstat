<?php
/**
 * Unit tests for Wave 3 report rendering optimizations:
 *  - recent_total_count() avoiding redundant COUNT(id) full scans
 *  - get_resource_title() deferring transient writes until flush_resource_titles()
 *
 * @package WpSlimstat
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace WpSlimstat\Tests\Unit\Reports;

use Brain\Monkey\Functions;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

class ReportRenderOptimizationsTest extends WpSlimstatTestCase
{
    private $savedSettings;
    private $savedFilters;

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 3) . '/admin/view/wp-slimstat-db.php';
        require_once dirname(__DIR__, 3) . '/admin/view/wp-slimstat-reports.php';

        $this->savedSettings = \wp_slimstat::$settings;
        $this->savedFilters  = \wp_slimstat_db::$filters_normalized;

        \wp_slimstat::$settings['limit_results']                   = 200;
        \wp_slimstat::$settings['convert_resource_urls_to_titles'] = 'on';
        \wp_slimstat_db::$filters_normalized                       = [
            'misc' => ['start_from' => 0, 'limit_results' => 200],
        ];
        \wp_slimstat_reports::$resource_titles = [];
    }

    protected function tearDown(): void
    {
        \wp_slimstat::$settings              = $this->savedSettings;
        \wp_slimstat_db::$filters_normalized = $this->savedFilters;
        \wp_slimstat_reports::$resource_titles = [];
        parent::tearDown();
    }

    public function testRecentTotalCountDerivesExactTotalWithoutQueryWhenUnderLimit(): void
    {
        $rows = array_fill(0, 17, ['resource' => '/feed/']);
        $args = ['raw' => ['wp_slimstat_db', 'get_recent']];

        // Page 1 (start_from = 0), 17 < 200 -> exact total is 17 without querying DB.
        $this->assertSame(17, \wp_slimstat_reports::recent_total_count($rows, $args));

        // Page 2 (start_from = 20), 17 < 200 -> exact total is 37 without querying DB.
        \wp_slimstat_db::$filters_normalized['misc']['start_from'] = 20;
        $this->assertSame(37, \wp_slimstat_reports::recent_total_count($rows, $args));
    }

    public function testRecentTotalCountCapsAtSettingsLimitWithoutQueryWhenFullPageFetched(): void
    {
        $rows = array_fill(0, 200, ['searchterms' => 'analytics']);
        $args = ['raw' => ['wp_slimstat_db', 'get_recent']];

        // 200 fetched == limit_results (200) -> min(true_total, 200) is provably 200.
        $this->assertSame(200, \wp_slimstat_reports::recent_total_count($rows, $args));
    }

    public function testGetResourceTitleDefersTransientWriteUntilSingleFlush(): void
    {
        $writes = 0;
        Functions\stubs([
            'get_transient'       => false,
            'url_to_postid'       => static fn(string $url): int => ('/hello/' === $url) ? 42 : 0,
            'the_title_attribute' => static fn(array $args): string => 'Hello World',
            'get_home_url'        => static fn(): string => 'https://example.test',
            'wp_parse_url'        => static fn(string $url, int $component = -1) => parse_url($url, $component),
            'get_terms'           => static fn(): array => [],
            'is_wp_error'         => static fn($v): bool => false,
            'esc_html'            => static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8'),
            'add_action'          => static fn(): bool => true,
            'set_transient'       => static function () use (&$writes): bool {
                $writes++;
                return true;
            },
        ]);

        // Resolve 15 distinct URLs inside a loop -> 0 transient writes during the loop.
        $this->assertSame('Hello World', \wp_slimstat_reports::get_resource_title('/hello/'));
        for ($i = 1; $i <= 14; $i++) {
            $this->assertSame("/page-{$i}/", \wp_slimstat_reports::get_resource_title("/page-{$i}/"));
        }
        $this->assertSame(0, $writes, 'get_resource_title() must not write wp_options inside a row loop');

        // One explicit flush persists all 15 titles in a single write, and a second flush is a no-op.
        \wp_slimstat_reports::flush_resource_titles();
        $this->assertSame(1, $writes, 'flush_resource_titles() must coalesce all misses into one transient write');

        \wp_slimstat_reports::flush_resource_titles();
        $this->assertSame(1, $writes, 'Subsequent flush without new misses must be a no-op');
    }

    public function testGetGroupByUsesSingleSqlLeftJoinForCollationSafeMerging(): void
    {
        $savedWpdb    = \wp_slimstat::$wpdb;
        $savedFilters = \wp_slimstat_db::$filters_normalized;
        $savedCols    = \wp_slimstat_db::$all_columns_names;
        $capturedSql  = [];

        $fakeDb = new class($capturedSql) {
            public string $prefix = 'wp_';
            public string $last_error = '';
            /** @var list<string> */
            public array $queries;

            public function __construct(array &$captured)
            {
                $this->queries = &$captured;
            }

            public function prepare($sql, ...$args)
            {
                return (string) $sql;
            }

            public function get_results($sql, $output = ARRAY_A): array
            {
                $this->queries[] = (string) $sql;
                if (1 === count($this->queries)) {
                    return [['resource' => '/café/', 'counthits' => '5']];
                }
                return [['resource' => '/café/', 'column_group' => 'alice']];
            }
        };

        \wp_slimstat::$wpdb = $fakeDb;
        $GLOBALS['wpdb']    = $fakeDb;

        Functions\stubs([
            'apply_filters'             => static fn($tag, $val) => $val,
            'wp_using_ext_object_cache' => false,
        ]);

        try {
            \wp_slimstat_db::$all_columns_names['resource'] = ['Page', 'varchar'];
            \wp_slimstat_db::$filters_normalized            = [
                'utime'   => ['start' => 1795766400, 'end' => 1798358400],
                'columns' => [],
                'misc'    => ['limit_results' => 200],
            ];

            $rows = \wp_slimstat_db::get_group_by([
                'group_by'     => 'resource',
                'column_group' => 'username',
            ]);

            $this->assertCount(2, $capturedSql, 'get_group_by(resource, username) must run bounded 2-step top-N + IN(...) queries to avoid MariaDB BNL disk temp tables');
            $this->assertStringNotContainsString('LEFT JOIN', $capturedSql[0]);
            $this->assertStringContainsString('GROUP_CONCAT( DISTINCT username ORDER BY username ASC', $capturedSql[1]);
            $this->assertSame([['resource' => '/café/', 'counthits' => '5', 'column_group' => 'alice']], $rows);
        } finally {
            \wp_slimstat::$wpdb                  = $savedWpdb;
            \wp_slimstat_db::$filters_normalized = $savedFilters;
            \wp_slimstat_db::$all_columns_names  = $savedCols;
            unset($GLOBALS['wpdb']);
        }
    }
}
