<?php
// Events report (slim_p4_10): the events read is bounded by the date window's id range.
// Without it the query read every event ever recorded and looked up each one's pageview,
// ~30% slower on the compact layout. Events share their pageview's id (te.id = t1.id), so the
// range keeps exactly the same rows.
declare(strict_types=1);
require __DIR__ . '/lib/source-scan.php';

$GLOBALS['wpdb'] = (object) ['prefix' => 'wp_'];
$src  = file_get_contents(dirname(__DIR__) . '/admin/view/wp-slimstat-db.php');
$body = slimstat_function_body($src, 'get_recent_events');
class Query {
    public static function select($fields) { return new self(); }
    public function __call($method, $args) {
        if ('whereRaw' === $method) { wp_slimstat_db::$sql = $args[0]; }
        return $this;
    }
}
eval('class wp_slimstat_db {
    public static $ids = "", $reads = null, $sql = null, $filters_normalized = ["columns" => []];
    public static function get_combined_where($_where = "", $_column = "*", $_use_date_filters = true, $_alias = "") {
        return $_where . " AND (t1.browser = \'a\' OR t1.browser = \'b\') AND " . $_alias . ".dt BETWEEN 1 AND 2";
    }
    public static function window_ids(string $sql, $from = null, $to = null): string { self::$reads = $sql; return self::$ids; }
    public static function get_results($sql, $select = "", $order = "") { self::$sql = preg_replace("/\s+/", " ", $sql); return []; }
    private static function events_in_window(string $where): string {' . slimstat_function_body($src, 'events_in_window') . '}
    public static function get_recent_events() {' . $body . '}
    protected static function maybe_enable_query_cache($query) {}
    public static function get_top_events() {' . slimstat_function_body($src, 'get_top_events') . '}
}');

$fail = static function (string $why) { fwrite(STDERR, "FAIL: {$why}\nSQL: " . wp_slimstat_db::$sql . "\n"); exit(1); };
$where = 'te.notes NOT LIKE "_ype:click%" AND (t1.browser = \'a\' OR t1.browser = \'b\') AND t1.dt BETWEEN 1 AND 2';

foreach (['id >= 10 AND id <= 20' => 'te.id >= 10 AND te.id <= 20', 'id >= 10' => 'te.id >= 10'] as $range => $bound) {
    wp_slimstat_db::$ids = $range;
    wp_slimstat_db::get_recent_events();
    $sql = (string) wp_slimstat_db::$sql;
    if (false === strpos($sql, '(' . $where . ') AND ' . $bound)) {
        $fail("the events read must keep the report's conditions and add the window range on te.id ({$bound})");
    }
    if (preg_match('/(?<![.\w])id\s*[<>=]/', $sql)) {
        $fail('an unqualified id condition is ambiguous in the events/stats join');
    }
    if (false === strpos($sql, 'INNER JOIN wp_slim_stats t1 ON te.id = t1.id') || false === strpos($sql, 'ORDER BY te.dt DESC')) {
        $fail('join or order changed');
    }
}
// window_ids only bounds queries that read a column no date index holds; this one reads resource.
if (!preg_match('/\bresource\b/', (string) wp_slimstat_db::$reads)) {
    $fail('window_ids must see that the query reads t1.resource, or it never returns a range');
}

// With a filter the join starts from the few pageviews it picks. The range made MariaDB start from every
// event of the window: 1.4 to 2.4 times slower for one IP address, user or language.
$plain = 'WHERE ' . $where . ' ORDER BY te.dt DESC';
wp_slimstat_db::$filters_normalized = ['columns' => ['ip' => ['equals', '192.0.2.1']]];
wp_slimstat_db::get_recent_events();
if (false === strpos((string) wp_slimstat_db::$sql, $plain)) {
    $fail('a filtered Events query must stay the 6.1.5 shape, without the range');
}
// A filter that keeps most pageviews is like no filter: without the range the whole table is read.
foreach (['fingerprint' => ['is_not_empty', ''], 'language' => ['is_not_equal_to', 'fa-ir'], 'resource' => ['does_not_contain', '/a']] as $column => $filter) {
    wp_slimstat_db::$filters_normalized = ['columns' => [$column => $filter]];
    wp_slimstat_db::get_recent_events();
    if (false === strpos((string) wp_slimstat_db::$sql, 'te.id >')) {
        $fail("Events with '{$column} {$filter[0]}' must read only the window's events");
    }
    wp_slimstat_db::$filters_normalized['misc'] = ['limit_results' => 20];
    wp_slimstat_db::get_top_events();
    if ('(' . $where . ') AND te.id >= 10' !== wp_slimstat_db::$sql) {
        $fail("Top Custom Events with '{$column} {$filter[0]}' must keep the original conditions and use the window");
    }
    // Most pageviews have no username, so this one picks few. The date index holds the platform.
    foreach (['ip' => ['equals', '192.0.2.1'], 'username' => ['is_not_empty', ''], 'platform' => ['is_not_equal_to', 'win10']] as $other => $few) {
        wp_slimstat_db::$filters_normalized = ['columns' => [$column => $filter, $other => $few]];
        wp_slimstat_db::get_recent_events();
        if (false === strpos((string) wp_slimstat_db::$sql, $plain)) {
            $fail("'{$other} {$few[0]}' keeps the plain join");
        }
        wp_slimstat_db::$filters_normalized['misc'] = ['limit_results' => 20];
        wp_slimstat_db::get_top_events();
        if ($where !== wp_slimstat_db::$sql) { $fail("Top Custom Events must keep the selective join for {$other}"); }
    }
}
wp_slimstat_db::$filters_normalized = ['columns' => []];

// No range (whole table, merging, MyISAM): the query is the 6.1.5 shape.
wp_slimstat_db::$ids = '';
wp_slimstat_db::get_recent_events();
if (false !== strpos((string) wp_slimstat_db::$sql, 'te.id >') || false === strpos((string) wp_slimstat_db::$sql, $plain)) {
    $fail('without a window range the Events query must stay unchanged');
}

echo "PASS: Events report reads only the window's events (te.id range, none with a filter that picks few), same conditions, join and order\n";
