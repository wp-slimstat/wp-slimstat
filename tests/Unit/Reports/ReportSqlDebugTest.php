<?php

declare(strict_types=1);

namespace WpSlimstat\Tests\Unit\Reports;

use Brain\Monkey\Functions;
use SlimStat\Utils\NetworkMerge;
use SlimStat\Utils\Query;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

/**
 * Regression (#362): SQL diagnostics must escape HTML and must not change query answers,
 * executed SQL, cache hits, or database error state.
 */
class ReportSqlDebugTest extends WpSlimstatTestCase
{
    /** @var mixed */
    private $savedWpdb;
    /** @var array<string, mixed> */
    private array $savedSettings = [];
    /** @var array<string, mixed> */
    private array $transients = [];
    private bool $merging = false;

    protected function setUp(): void
    {
        parent::setUp();

        require_once dirname(__DIR__, 3) . '/admin/view/wp-slimstat-db.php';

        $this->savedWpdb     = \wp_slimstat::$wpdb;
        $this->savedSettings = \wp_slimstat::$settings;
        $this->transients    = [];
        $this->merging       = false;

        Functions\stubs([
            'apply_filters' => function (string $tag, $value) {
                if ('slimstat_network_merge_active' === $tag) {
                    return $this->merging;
                }
                if ('slimstat_get_results_sql' === $tag && $this->merging) {
                    return $value . ' /* merged network SQL */';
                }
                return $value;
            },
            'esc_html'                 => static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'),
            'wp_json_encode'           => static fn($v, $flags = 0) => json_encode($v, $flags),
            '__'                       => static fn($v, $domain = '') => $v,
            'get_transient'            => fn(string $key) => $this->transients[$key] ?? false,
            'set_transient'            => function (string $key, $value): bool {
                $this->transients[$key] = $value;
                return true;
            },
            'wp_using_ext_object_cache' => false,
        ]);
    }

    protected function tearDown(): void
    {
        \wp_slimstat::$wpdb          = $this->savedWpdb;
        \wp_slimstat::$settings      = $this->savedSettings;
        \wp_slimstat_db::$debug_message = '';
        unset($GLOBALS['wpdb']);
        parent::tearDown();
    }

    private function makeDebugDb(): object
    {
        return new class {
            public string $prefix     = 'wp_';
            public string $last_error = '';
            public string $error      = '';
            /** @var list<string> */
            public array $queries = [];

            public function prepare($sql, ...$args)
            {
                return $sql;
            }

            public function get_results($sql, $format = null)
            {
                $this->queries[]  = (string) $sql;
                $this->last_error = $this->error;
                return [['resource' => '/<script>x</script>', 'counthits' => 7]];
            }

            public function get_var($sql)
            {
                $this->get_results($sql);
                return 7;
            }

            public function get_row($sql)
            {
                return (object) $this->get_results($sql)[0];
            }

            public function get_col($sql)
            {
                $this->get_results($sql);
                return [7];
            }
        };
    }

    public function testSqlDebugToggleEscapingCachingAndNetworkDiagnostics(): void
    {
        $db                = $this->makeDebugDb();
        \wp_slimstat::$wpdb = $db;
        $GLOBALS['wpdb']    = $db;

        foreach (['getAll', 'getVar', 'getRow', 'getCol'] as $method) {
            $answers = [];
            $queries = [];
            foreach (['off', 'on'] as $enabled) {
                \wp_slimstat::$settings['show_sql_debug'] = $enabled;
                \wp_slimstat_db::$debug_message           = '';
                $db->queries                              = [];

                $query = Query::select('resource')
                    ->from('wp_slim_stats')
                    ->whereRaw("resource <> '<script>x</script>'")
                    ->groupBy('resource')
                    ->allowCaching(false);

                $answers[] = $query->$method();
                $queries[] = $db->queries;
                $message   = \wp_slimstat_db::$debug_message;

                if ('on' === $enabled) {
                    $this->assertStringContainsString('GROUP BY', $message, "{$method} debug on");
                } else {
                    $this->assertSame('', $message, "{$method} debug off");
                }
                $this->assertStringNotContainsString('<script>', $message, "{$method} HTML escaped");
            }

            $this->assertEquals($answers[0], $answers[1], "{$method} answers unchanged");
            $this->assertSame($queries[0], $queries[1], "{$method} queries unchanged");
            $this->assertCount(1, $queries[0]);

            $db->error                      = 'Unknown column <img src=x onerror=alert(1)>';
            \wp_slimstat_db::$debug_message = '';
            $query->$method();
            $this->assertStringContainsString('Unknown column &lt;img', \wp_slimstat_db::$debug_message);
            $this->assertSame($db->error, $db->last_error);

            $db->error        = '';
            $this->transients = [];
            $query->allowCaching(true);
            $query->$method();
            $count = count($db->queries);

            $db->last_error                 = 'unrelated stale error';
            \wp_slimstat_db::$debug_message = '';
            $query->$method();
            $this->assertCount($count, $db->queries, "{$method} cache not bypassed for debug");
            $this->assertStringContainsString('GROUP BY', \wp_slimstat_db::$debug_message);
            $this->assertStringNotContainsString('unrelated', \wp_slimstat_db::$debug_message);
        }

        \wp_slimstat_db::$debug_message = '';
        \wp_slimstat_db::get_results("SELECT resource FROM wp_slim_stats WHERE resource = '<script>x</script>'");
        $this->assertStringContainsString('&lt;script&gt;', \wp_slimstat_db::$debug_message);

        $this->merging                  = true;
        \wp_slimstat_db::$debug_message = '';
        Query::select('resource')
            ->from('wp_slim_stats')
            ->getAll(NetworkMerge::SUM, 'resource', 'resource', '', '', 5);
        $this->assertStringContainsString('merged network SQL */ LIMIT 5', \wp_slimstat_db::$debug_message);
    }
}
