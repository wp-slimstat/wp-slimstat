<?php
// Acquisition reports (slim_p3_03 channels, slim_p3_04 campaigns): the grouped read is bounded
// by the date window's id range. Without it MySQL scanned every stored pageview: 90 days of a
// 2M-pageview site read 2,000,003 rows instead of 493,151 (1.2 s -> 0.19 s standard layout,
// 2.4 s -> 0.20 s compact). The range holds exactly the window's rows, so results are unchanged.
declare(strict_types=1);
require __DIR__ . '/lib/source-scan.php';

$GLOBALS['wpdb'] = (object) ['prefix' => 'wp_'];
$src = file_get_contents(dirname(__DIR__) . '/src/Reports/AcquisitionReport.php');
$methods = '';
foreach (['fields' => 'string $mode', 'where' => 'string $mode', 'queryRows' => 'array $args = []'] as $name => $params) {
    $methods .= "public static function {$name}({$params}) {" . slimstat_function_body($src, $name) . "}\n";
}

eval('namespace AcqTest;
class Acquisition { const UTM_FIELDS = ["utm_source", "utm_medium", "utm_campaign", "utm_content", "utm_term", "utm_id"]; public static function readinessKey() { return "k"; } }
class NetworkMerge { const SUM = "sum"; public static $merging = false; public static function isMerging() { return self::$merging; } public static function groupKeyFor($c) { return $c; } }
class Query {
    public static $last; public $sql = "", $raw = [];
    public static function select($c) { $q = new self(); $q->sql = "SELECT " . $c . " FROM "; return self::$last = $q; }
    public function from($t) { $this->sql .= $t; return $this; }
    public function whereDate($f, $d, $live = false) { $this->sql .= " WHERE " . $f . " BETWEEN " . $d["from"] . " AND " . $d["to"]; return $this; }
    public function whereRaw($c) { $this->raw[] = $c; $this->sql .= " AND (" . $c . ")"; return $this; }
    public function groupBy($g) { return $this; } public function orderBy($o) { return $this; } public function limit($l) { return $this; }
    public function getSqlQuery() { return $this->sql; }
    public function getAll(...$a) { return []; }
}
class R { ' . $methods . ' }');
eval('function get_option($k, $d = false) { return "1"; } function __($t, $d = "") { return $t; }
class wp_slimstat { public static $settings = ["limit_results" => 20]; }
class wp_slimstat_db {
    public static $filters_normalized = ["utime" => ["start" => 100, "end" => 200]];
    public static $ids = "", $reads = null;
    public static function get_combined_where($w = "", $c = "*", $d = true) { return "" === $w ? "1=1" : $w; }
    public static function window_ids(string $sql, $from = null, $to = null): string { self::$reads = $sql; return self::$ids; }
}');

$fail = static function (string $why) { fwrite(STDERR, "FAIL: {$why}\nconditions: " . json_encode(\AcqTest\Query::$last->raw) . "\n"); exit(1); };
$run = static function (string $mode, string $where = '') { \AcqTest\R::queryRows(['mode' => $mode, 'where' => $where]); return \AcqTest\Query::$last->raw; };

foreach (['channels' => 'traffic_channel', 'utm' => 'utm_campaign'] as $mode => $column) {
    foreach (['id >= 10 AND id <= 20', 'id >= 10'] as $range) {
        wp_slimstat_db::$ids = $range;
        $raw = $run($mode, 't1.author = 3');
        if (end($raw) !== $range) {
            $fail("{$mode}: the grouped read must add the window's id range ({$range}) after the report's own conditions");
        }
        if (!in_array('t1.author = 3', $raw, true) || 2 + 1 !== count($raw)) {
            $fail("{$mode}: the filters and the caller's scope must stay, with the range added once");
        }
        // window_ids only answers for queries that read a column no date index holds.
        if (!preg_match('/\b' . $column . '\b/', (string) wp_slimstat_db::$reads)) {
            $fail("{$mode}: window_ids must see the built query, which reads {$column}");
        }
    }
    // No range (whole table, MyISAM, network merge): the 6.1.5 query.
    wp_slimstat_db::$ids = '';
    if (2 !== count($run($mode, 't1.author = 3'))) {
        $fail("{$mode}: without a window range nothing may be added");
    }
}

echo "PASS: Acquisition reports read only the window's pageviews (id range), same conditions\n";
