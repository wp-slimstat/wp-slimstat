<?php
// The id range of a date window is left out when the window holds more than half of the stored ids.
// Then it saves nothing, and it takes away the index a filter has: 182 days of a 2M-pageview site,
// compared with the 182 days before, put 99.7% of the ids in the range and the Search Terms query
// (slim_p1_19_01) went from 674 ms to 1301 ms. Finding the range must not cost much either: over
// half of the table the lookup ends before it reads the window or asks for the storage engine. That
// question alone was 0.6 ms: a report over the whole history of a 10,000-pageview site went from 8.1 to 9.0 ms.
// The range is speed only, so results are the same with and without it.
// Runs the real chart query builder and the real window_ids() body against an in-memory table.
declare(strict_types=1);
namespace SlimStat\Utils {
    class NetworkMerge { public static function isMerging() { return false; } }
    class Query {
        public static $db, $lookups = 0; public $columns, $raw = [], $table;
        public static function select($c) { $q = new self(); $q->columns = $c; return $q; }
        public function from($t) { $this->table = $t; return $this; } public function groupBy($g) { return $this; }
        public function where($c, $o, $v) { $this->raw[] = "{$c} {$o} {$v[0]} AND {$v[1]}"; return $this; }
        public function whereRaw($c, $values = []) { $this->raw[] = $c; return $this; }
        public function getSqlQuery() { return "SELECT {$this->columns} FROM {$this->table}" . ($this->raw ? ' WHERE ' . implode(' AND ', $this->raw) : ''); }
        public function getRow() { ++self::$lookups; return self::$db->query($this->getSqlQuery())->fetch(\PDO::FETCH_OBJ); }
        public function getVar() { ++self::$lookups; return self::$db->query($this->getSqlQuery())->fetchColumn(); }
    }
}
namespace SlimStat\Schema {
    class Schema {
        public static function columns($suffix) { return ['id' => '', 'dt' => '', 'ip' => '', 'resource' => '', 'searchterms' => '']; }
    }
}
namespace {
    use SlimStat\Utils\Query;
    require __DIR__ . '/lib/source-scan.php';
    define('ABSPATH', __DIR__);
    class wpdb {
        public $prefix = 'wp_', $asked = [];
        public function get_var($sql, $x = 0) { $this->asked[] = [$sql, $x]; return "CREATE TABLE `wp_slim_stats` (\n  `id` int unsigned NOT NULL\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"; }
    }
    $GLOBALS['wpdb'] = new wpdb();
    function absint($v) { return abs((int) $v); } function esc_sql($v) { return $v; } function __($t, $d = '') { return $t; }
    function get_option($k, $d = false) { return $d; } function add_query_arg(...$a) { return ''; }
    class wp_slimstat { public static $settings = ['comparison_chart' => 'on'], $wpdb; public static function now() { return 5000; } }
    wp_slimstat::$wpdb = $GLOBALS['wpdb'];
    class wp_slimstat_reports {
        public static $reports = ['r' => ['callback_args' => ['chart_data' => ['where' => 'searchterms IS NOT NULL']]]];
        public static function init() {}
    }
    $body = slimstat_function_body(file_get_contents(dirname(__DIR__) . '/admin/view/wp-slimstat-db.php'), 'window_ids');
    eval('use SlimStat\Schema\Schema; use SlimStat\Utils\NetworkMerge; use SlimStat\Utils\Query;
    class wp_slimstat_db {
        public static $filters_normalized = ["columns" => []], $columns_names = ["ip" => [], "id" => [], "resource" => []], $window_ids = [];
        public static function get_single_where_clause($c, $o, $v) { return "{$c} {$o} \'{$v}\'"; }
        public static function window_ids(string $sql, $from = null, $to = null): string {' . $body . '}
    }');
    require __DIR__ . '/lib/agents-stub.php';
    require dirname(__DIR__) . '/src/Modules/Chart.php';

    // Ids 1001 to 2001 are stored, as after a retention purge: half of them is a span of 500. dt = id.
    Query::$db = new PDO('sqlite::memory:');
    Query::$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    Query::$db->exec('CREATE TABLE wp_slim_stats (id INTEGER PRIMARY KEY, dt INTEGER)');
    Query::$db->exec('WITH RECURSIVE n(i) AS (SELECT 1001 UNION ALL SELECT i + 1 FROM n WHERE i < 2001) INSERT INTO wp_slim_stats SELECT i, i FROM n');

    $sqlFor = new ReflectionMethod(SlimStat\Modules\Chart::class, 'sqlFor'); if (PHP_VERSION_ID < 80100) { $sqlFor->setAccessible(true); }
    $chart  = new SlimStat\Modules\Chart();
    $range  = static function (int $from, int $to, string $where, array $filters = []) use ($sqlFor, $chart): string {
        wp_slimstat_db::$window_ids = [];
        wp_slimstat_db::$filters_normalized['columns'] = $filters;
        $built = $sqlFor->invoke($chart, 'DAY', ['start' => $from + 50, 'end' => $to, 'chart_data' => ['data1' => 'COUNT(resource)', 'data2' => 'COUNT( DISTINCT ip )', 'where' => $where]], ['start' => $from, 'end' => $from + 49]);
        $raw = $built['query']->raw;
        if (('' === $where) === (bool) preg_grep('/searchterms/', $raw) || (bool) $filters !== (bool) preg_grep('/resource contains/', $raw)) {
            fwrite(STDERR, 'FAIL: the chart lost its own conditions: ' . json_encode($raw) . "\n"); exit(1);
        }
        return implode('', preg_grep('/^id >= /', $raw));
    };
    $terms = 'searchterms IS NOT NULL';
    $page  = ['resource' => ['contains', '/a']];
    foreach ([
        ['a filtered chart over most of the table must not get the id range', '', [1004, 2001, $terms]],
        ['the same for a window that has not ended', '', [1004, 6000, $terms]],
        ['the same for a filter the user picked', '', [1004, 2001, '', $page]],
        ['the same for a chart without a filter', '', [1004, 2001, '']],
        ['the same for a window that ended long ago', '', [1001, 1600, '']],
        ['just over half of the ids is most of the table', '', [1500, 2001, $terms]],
        ['the whole table', '', [900, 6000, $terms]],
        ['an empty window', '', [2100, 2200, $terms]],
        ['a filtered chart over half of the table keeps the range', 'id >= 1501 AND id <= 2001', [1501, 2001, $terms]],
        ['an open window over half of the table keeps the range', 'id >= 1501', [1501, 6000, $terms]],
        ['a short window keeps the range', 'id >= 1900 AND id <= 2001', [1900, 2001, '', $page]],
        ['a chart without a filter keeps the range', 'id >= 1501 AND id <= 2001', [1501, 2001, '']],
        ['a short window that ended long ago keeps the range', 'id >= 1100 AND id <= 1300', [1100, 1300, '']],
    ] as [$why, $expected, $args]) {
        Query::$lookups = 0;
        $GLOBALS['wpdb']->asked = [];
        $got = $range(...$args);
        // More than half of the table: one lookup says so and nothing else is asked.
        [$lookups, $asked] = '' === $expected ? [1, []] : [2, [['SHOW CREATE TABLE `wp_slim_stats`', 1]]];
        if ($expected !== $got || $lookups !== Query::$lookups || $asked !== $GLOBALS['wpdb']->asked) {
            fwrite(STDERR, "FAIL: {$why}: got '{$got}' after " . Query::$lookups . ' lookups and ' . json_encode($GLOBALS['wpdb']->asked) . "\n"); exit(1);
        }
    }
    echo "PASS: the id range is left out when the window holds more than half of the table\n";
}
