<?php
// Goals (slim_p9_01) and Funnels (slim_p9_02): an event goal or event step joins events to their
// pageviews and filters on the pageview's date. Without the window's id range the database read
// every event ever recorded (7 days on 2M pageviews: the event goal's unique count 1.0 s on 6.1.5,
// 2.6 s on the compact layout). Events share their pageview's id (te.id = t1.id), so the range
// keeps exactly the same rows. A pageview goal (and the visitor total, the conversion-rate
// denominator) read the visitor columns with a contains-rule no index can serve: without the range
// both scanned the whole table (90 days on 2M pageviews: 1.6x 6.1.5 on the compact layout).
// Runs the real method bodies against a recording database.
declare(strict_types=1);
require __DIR__ . '/lib/source-scan.php';

$GLOBALS['wpdb'] = (object) ['prefix' => 'wp_'];
function get_option($name, $default = false) { return $default; }
function get_transient($key) { return false; }
function set_transient($key, $value, $ttl = 0) { return true; }
function esc_html($s) { return $s; }
const MINUTE_IN_SECONDS = 60, HOUR_IN_SECONDS = 3600, DAY_IN_SECONDS = 86400;
class wp_slimstat
{
    public static $settings = ['show_sql_debug' => 'no'];
    public static $wpdb;
}
wp_slimstat::$wpdb = new class {
    public $sql = [], $last_error = '';
    public function get_var($sql) { $this->sql[] = preg_replace('/\s+/', ' ', $sql); return 3; }
    public function query($sql) { $this->sql[] = preg_replace('/\s+/', ' ', $sql); return 1; }
};

$src  = file_get_contents(dirname(__DIR__) . '/admin/view/wp-slimstat-db.php');
$body = static function (string $name) use ($src): string { return slimstat_function_body($src, $name); };
eval('class wp_slimstat_db {
    public static $ids = "", $debug_message = "";
    private static $n = 0;
    public static function window_ids(string $sql, $from = null, $to = null): string { return preg_match("/\\b(resource|fingerprint)\\b/", $sql) ? self::$ids : ""; }
    private static function where_in_window(string $where, string $reads): string {' . $body('where_in_window') . '}
    protected static function window_is_cacheable() { return false; }
    private static function events_in_window(string $where): string {' . $body('events_in_window') . '}
    private static function and_extra_where($where, $extra_where) {' . $body('and_extra_where') . '}
    private static function build_goal_where($goal, $alias = "") { return "te" === $alias ? "te.notes LIKE \'%e%\'" : $alias . ".resource LIKE \'%p%\'"; }
    public static function get_combined_where($_where = "", $_column = "*", $_use_date_filters = true, $_alias = "") { return "(1=1) AND t1.dt BETWEEN 1 AND 2"; }
    private static function filters_signature() { return (string) ++self::$n; }
    private static function results_cache_key($prefix, $scope, $cache_ver) { return $prefix . ++self::$n; }
    private static function funnel_cache_key($steps, $cache_ver) { return "f" . ++self::$n; }
    private static function visitor_id_expr($alias) { return "COALESCE(" . $alias . ".fingerprint)"; }
    private static function count_unique_visitors($from_clause, $where_clause, $alias = "t1") { wp_slimstat::$wpdb->sql[] = "UNIQUES FROM $from_clause WHERE $where_clause"; return 1; }
    private static function get_total_unique_visitors($extra_where = "") {' . $body('get_total_unique_visitors') . '}
    public static function get_goal_results($goal, $extra_where = "") {' . $body('get_goal_results') . '}
    public static function get_funnel_results($funnel, $extra_where = "") {' . $body('get_funnel_results') . '}
}');

$fail = static function (string $why) { fwrite(STDERR, "FAIL: {$why}\nSQL:\n" . implode("\n", wp_slimstat::$wpdb->sql) . "\n"); exit(1); };
$run  = static function (callable $f): array { wp_slimstat::$wpdb->sql = []; $f(); return wp_slimstat::$wpdb->sql; };
$goal = static function (string $dimension): array { return ['id' => 1, 'name' => 'g', 'dimension' => $dimension, 'operator' => 'contains', 'value' => 'x', 'active' => true]; };
$funnel = ['id' => 1, 'name' => 'f', 'steps' => [$goal('resource'), $goal('event_notes'), $goal('event_notes')]];
$joined = static function (array $sql): array { return array_values(array_filter($sql, static function ($q) { return false !== strpos($q, 'te INNER JOIN'); })); };

$n = 0;
foreach (['id >= 10 AND id <= 20' => 'te.id >= 10 AND te.id <= 20', 'id >= 10' => 'te.id >= 10'] as $range => $bound) {
    wp_slimstat_db::$ids = $range;

    // Event goal: the hit count and the unique count both read the window's events only.
    $sql = $joined($run(static function () use ($goal) { wp_slimstat_db::get_goal_results($goal('event_notes'), 't1.author = 3'); }));
    if (2 !== count($sql)) {
        $fail('an event goal runs two joined reads (hits, uniques)');
    }
    foreach ($sql as $q) {
        if (false === strpos($q, "WHERE (te.notes LIKE '%e%' AND (1=1) AND t1.dt BETWEEN 1 AND 2 AND (t1.author = 3)) AND {$bound}")) {
            $fail("event goal: keep the goal, date and caller conditions, add the window range on te.id ({$bound})");
        }
    }

    // Pageview goal: the hit count, the unique count and the visitor total read the window's rows
    // only. No join, so a plain id range. (A new caller scope each time: the total is memoised per scope.)
    $n++;
    $sql = $run(static function () use ($goal, $n) { wp_slimstat_db::get_goal_results($goal('resource'), "t1.author = {$n}"); });
    if ($joined($sql) || preg_grep('/\bte\.id\s*>=/', $sql)) {
        $fail('a pageview goal must not join events or carry an events range');
    }
    $scope = "(1=1) AND t1.dt BETWEEN 1 AND 2 AND (t1.author = {$n})";
    if ($sql !== [
        "SELECT COUNT(*) FROM wp_slim_stats t1 WHERE (t1.resource LIKE '%p%' AND {$scope}) AND {$range}",
        "UNIQUES FROM wp_slim_stats t1 WHERE (t1.resource LIKE '%p%' AND {$scope}) AND {$range}",
        "UNIQUES FROM wp_slim_stats t1 WHERE ({$scope}) AND {$range}",
    ]) {
        $fail("pageview goal: hits, uniques and the visitor total keep their conditions and add the window range ({$range})");
    }

    // Funnel: pageview and event steps (first-step and later-step shapes) read the window's rows only.
    $sql = $run(static function () use ($funnel) { wp_slimstat_db::get_funnel_results($funnel); });
    $creates = array_values(preg_grep('/^CREATE TEMPORARY TABLE/', $sql));
    if (3 !== count($creates)) {
        $fail('the funnel builds one table per step');
    }
    // Without it a small table is scanned whole (28 days on 2M pageviews: 1.8x 6.1.6).
    if (false === strpos($creates[0], "WHERE t1.resource LIKE '%p%' AND ((1=1) AND t1.dt BETWEEN 1 AND 2) AND {$range} GROUP BY vid")) {
        $fail("funnel pageview step: keep the step and date conditions, add the window range ({$range})");
    }
    foreach ([1, 2] as $i) {
        if (false === strpos($creates[$i], "WHERE te.notes LIKE '%e%' AND ((1=1) AND t1.dt BETWEEN 1 AND 2) AND {$bound} AND te.dt >= r.t")) {
            $fail("funnel event step {$i}: keep the step, date and order conditions, add the window range on te.id ({$bound})");
        }
    }
    // The next step joins the table the last step wrote. A RENAME would copy that whole table.
    $written = array_map(static function ($q) { return explode(' ', $q)[3]; }, $creates);
    if (preg_grep('/RENAME/', $sql) || $written[0] === $written[1] || $written[0] !== $written[2]
        || false === strpos($creates[1], "JOIN {$written[0]} ") || false === strpos($creates[2], "JOIN {$written[1]} ")) {
        $fail('each funnel step reads the table the step before it wrote, without a RENAME');
    }
    foreach ($joined($sql) as $q) {
        if (preg_match('/(?<![.\w])id\s*[<>=]/', $q)) {
            $fail('an unqualified id condition is ambiguous in the events/stats join');
        }
    }
}

// No range (whole table, merging, MyISAM): the 6.1.5 shapes.
wp_slimstat_db::$ids = '';
$sql = $run(static function () use ($goal, $funnel) {
    wp_slimstat_db::get_goal_results($goal('event_notes'));
    wp_slimstat_db::get_funnel_results($funnel);
});
if (preg_grep('/te\.id\s*>=/', $sql) || !preg_grep("/WHERE te\.notes LIKE '%e%' AND \(1=1\) AND t1\.dt BETWEEN 1 AND 2$/", $sql)) {
    $fail('without a window range the goal and funnel reads must stay unchanged');
}
$sql = $run(static function () use ($goal) { wp_slimstat_db::get_goal_results($goal('resource'), 't1.author = 9'); });
if ($sql !== [
    "SELECT COUNT(*) FROM wp_slim_stats t1 WHERE t1.resource LIKE '%p%' AND (1=1) AND t1.dt BETWEEN 1 AND 2 AND (t1.author = 9)",
    "UNIQUES FROM wp_slim_stats t1 WHERE t1.resource LIKE '%p%' AND (1=1) AND t1.dt BETWEEN 1 AND 2 AND (t1.author = 9)",
    "UNIQUES FROM wp_slim_stats t1 WHERE (1=1) AND t1.dt BETWEEN 1 AND 2 AND (t1.author = 9)",
]) {
    $fail('without a window range the pageview goal and the visitor total must stay unchanged');
}

echo "PASS: goals and funnel steps (event and pageview) and the visitor total read only the window's rows, same conditions\n";
