<?php
// One country or one page selected: every report leaves the window's id range out. idx_country_dt (country, dt)
// already reads only that country's rows of the window, and the range made MySQL give it up for the
// primary key: 28 days of a 2M-pageview site read 299,424 rows instead of 59,922, and reports ran
// up to 1.45x (standard layout) and 1.57x (compact) of 6.1.5. A page with a fifth of the traffic
// lost its (resource, dt) index the same way at 90 days. MariaDB 10.11 gave up the searchterms index
// too: 7 days of 150,000 pageviews read 38,357 rows instead of 6,620, four reports 1.27x to 1.71x.
// Filters that cannot use an index of their own keep the range.
// Looking the range up reads the window's index entries (28 days of 2M pageviews: 153,425, 26 ms), so a report
// that needs next to no rows must not pay for it: one visitor or visit, or a report of one page type under a
// filter that leaves that type out (Top Downloads for posts only: 4 ms became 30 ms).
// No date index holds the country itself: a report of all countries read the whole (country, dt) index, 1.9 million
// entries for 28 days (254 ms; 61 ms with the range). Up to a third of the table the range is faster.
// Runs the real window_ids() body against a recording database.
declare(strict_types=1);
namespace CountryFilter;
require __DIR__ . '/lib/source-scan.php';

class wpdb { public function get_var($sql, $x = 0) { return ") ENGINE=InnoDB"; } }
class wp_slimstat { public static $wpdb; public static function now() { return 1000; } }
class NetworkMerge { public static function isMerging() { return false; } }
class Schema
{
    public static function columns($suffix) { return ['id' => '', 'dt' => '', 'country' => '', 'resource' => '']; }
}
class Query
{
    public static $reads = 0, $fits = '2';
    public static function select($c) { return new self(); }
    public function from($t) { return $this; }
    public function where(...$a) { return $this; }
    public function whereRaw($c) { return $this; }
    public function getVar() { ++self::$reads; return self::$fits; }
    public static $edges = ['first_id' => 10, 'last_id' => 20];
    public function getRow() { ++self::$reads; return (object) self::$edges; }
}
wp_slimstat::$wpdb = new wpdb();
$GLOBALS['wpdb'] = (object) ['prefix' => 'wp_'];
$body = \slimstat_function_body(file_get_contents(dirname(__DIR__) . '/admin/view/wp-slimstat-db.php'), 'window_ids');
eval('namespace CountryFilter; class Db {
    public static $filters_normalized = [], $window_ids = [];
    public static function window_ids(string $sql, $from = null, $to = null): string {' . str_replace('\wpdb', 'wpdb', $body) . '}
}');

$range = 'id >= 10 AND id <= 20';
foreach ([
    ['one country has its own index', ['country' => ['equals', 'gb']], ''],
    ['the same with a second filter', ['language' => ['equals', 'fa-ir'], 'country' => ['equals', 'gb']], ''],
    ['one page has its own index', ['resource' => ['equals', '/home/']], ''],
    ['the start of an address uses the same index', ['resource' => ['starts_with', '/blog/']], ''],
    ['the start of a country code too', ['country' => ['starts_with', 'g']], ''],
    ['one browser has its own index', ['browser' => ['equals', 'Firefox']], ''],
    ['one search term has its own index', ['searchterms' => ['equals', 'shoes']], ''],
    ['any search term as well', ['searchterms' => ['is_not_empty', '']], ''],
    ['part of a search term uses no index', ['searchterms' => ['contains', 'shoe']], $range],
    ['part of an address uses no index', ['resource' => ['contains', '/blog/']], $range],
    ['one visitor has few rows and an index', ['fingerprint' => ['equals', 'abc']], ''],
    ['one visit as well', ['visit_id' => ['equals', '42']], ''],
    ['one email address as well', ['email' => ['equals', 'a@example.com']], ''],
    ['most rows have a visitor', ['fingerprint' => ['is_not_empty', '']], $range],
    ['most rows have a visit', ['visit_id' => ['is_not_empty', '']], $range],
    ['every country but one is most of the window', ['country' => ['is_not_equal_to', 'gb']], $range],
    ['a filter on a column without a dated index', ['language' => ['equals', 'fa-ir']], $range],
    ['no filter', [], $range],
] as [$why, $columns, $expected]) {
    Db::$window_ids = [];
    Query::$reads = 0;
    Db::$filters_normalized = ['utime' => ['start' => 100, 'end' => 200], 'columns' => $columns];
    $ids = Db::window_ids('SELECT resource FROM t');
    if ($expected !== $ids || ('' === $expected) !== (0 === Query::$reads)) {
        fwrite(STDERR, "FAIL: {$why}: got '{$ids}' after " . Query::$reads . " lookups\n");
        exit(1);
    }
}
Db::$filters_normalized = ['utime' => ['start' => 100, 'end' => 200], 'columns' => []];
foreach ([
    ['rows with a search term have their own index', 'SELECT resource FROM t WHERE searchterms <> "_" AND searchterms <> "" AND searchterms IS NOT NULL', ''],
    ['one choice among others uses no index', 'SELECT resource FROM t WHERE traffic_channel = "x" OR (traffic_channel IS NULL AND searchterms IS NOT NULL)', $range],
] as [$why, $sql, $expected]) {
    if ($expected !== ($ids = Db::window_ids($sql))) {
        fwrite(STDERR, "FAIL: {$why}: got '{$ids}'\n");
        exit(1);
    }
}
foreach ([
    ['countries of a short window', 'SELECT country, COUNT(*) FROM t', '2', $range],
    ['countries of a window of up to half of the table', 'SELECT country, COUNT(*) FROM t', '1', ''],
    ['another column in the same window', 'SELECT country, resource FROM t', '1', $range],
    ['a long window', 'SELECT country, resource FROM t', '0', ''],
    ['a report the date index answers', 'SELECT dt FROM t', '2', ''],
] as [$why, $sql, Query::$fits, $expected]) {
    Db::$window_ids = [];
    // The second time from memory: a page asks for both kinds.
    foreach ([$sql, 'SELECT resource, dt FROM t', $sql] as $asked) {
        $ids = Db::window_ids($asked);
        if ($asked === $sql && $expected !== $ids) {
            fwrite(STDERR, "FAIL: {$why}: got '{$ids}'\n");
            exit(1);
        }
    }
}
Query::$fits = '2';
$downloads = 'SELECT resource FROM t WHERE content_type = "download" AND content_type ';
foreach ([
    ['a report of another page type is empty', ['equals', 'post'], $downloads . "= 'post'", ''],
    ['whichever condition comes first', ['equals', 'post'], "SELECT resource FROM t WHERE content_type = 'post' AND (content_type = \"tag\")", ''],
    ['and so is one of the type left out', ['is_not_equal_to', 'Download'], $downloads . "<> 'Download'", ''],
    ['its own page type has rows to read', ['equals', 'Download'], $downloads . "= 'Download'", $range],
    ['so has any other type left out', ['is_not_equal_to', 'post'], $downloads . "<> 'post'", $range],
    ['a report of all page types reads the filtered type', ['equals', 'post'], "SELECT resource FROM t WHERE content_type = 'post'", $range],
] as [$why, $filter, $sql, $expected]) {
    Db::$window_ids = [];
    Query::$reads = 0;
    Db::$filters_normalized = ['utime' => ['start' => 100, 'end' => 200], 'columns' => ['content_type' => $filter]];
    if ($expected !== ($ids = Db::window_ids($sql)) || ('' === $expected) !== (0 === Query::$reads)) {
        fwrite(STDERR, "FAIL: {$why}: got '{$ids}' after " . Query::$reads . " lookups\n");
        exit(1);
    }
}
// MySQL can return unsigned IDs as decimal strings beyond PHP_INT_MAX.
Db::$filters_normalized = [];
foreach ([
    ['2147483648', '4294967295', 'id >= 2147483648 AND id <= 4294967295'],
    ['10', '20 OR 1=1', ''],
    ['10', null, ''],
] as [$first, $last, $expected]) {
    Db::$window_ids = [];
    Query::$edges = ['first_id' => $first, 'last_id' => $last];
    if ($expected !== Db::window_ids('SELECT resource FROM t', 100, 200)) {
        fwrite(STDERR, "FAIL: preserve unsigned IDs exactly and skip invalid bounds\n");
        exit(1);
    }
}
echo "PASS: one country, page, browser, search term or visitor is read from its own index, an empty report reads nothing, other filters keep the id range\n";
