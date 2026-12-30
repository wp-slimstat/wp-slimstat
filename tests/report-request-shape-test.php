<?php
// Execute the real shared request parser; isolate date normalization and SQL reads.
require __DIR__ . '/lib/source-scan.php';
require dirname(__DIR__) . '/src/Ecommerce/Report.php';
class wp_slimstat { public static function now() { return 1767227400; } public static $settings = ['geolocation_country' => 'off', 'restrict_authors_view' => 'on']; }
function __($text, $domain) { return $text; }
function apply_filters($hook, $value) { return $value; }
function sanitize_key($value) { return is_scalar($value) ? strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $value)) : ''; }
function sanitize_text_field($value) { return is_scalar($value) ? strip_tags((string) $value) : ''; }
function wp_unslash($value) { return is_string($value) ? stripslashes($value) : $value; }
function current_user_can($capability) { return false; }
function absint($value) { return abs((int) $value); }
$body = slimstat_function_body(file_get_contents(dirname(__DIR__) . '/admin/view/wp-slimstat-db.php'), 'init');
eval('class wp_slimstat_db {
 public static $columns_names, $operator_names, $all_columns_names, $filters_normalized, $pageviews;
 private static $window_ids = [];
 public static function init_filters($raw) { return $raw; }
 public static $queries = []; public static function count_records(...$args) { self::$queries[] = $args; return 7; }
 public static function count_records_having(...$args) { return 1; }
 public static function count_bouncing_pages() { return 1; }
 public static function init($_filters = "", bool $_use_request = true, bool $_load_data = true) {' . $body . '}
}');
$GLOBALS['current_user'] = (object) ['user_login' => 'author-fixture'];
set_error_handler(static function ($severity, $message) { throw new RuntimeException($message); });
$cases = [
 ['post' => ['hour' => ['0']], 'request' => ['page' => ['slimview1']]],
 ['get' => ['type' => ['custom'], 'from' => ['2026-01-01'], 'to' => ['2026-01-02']]],
 ['get' => ['type' => 'custom', 'from' => ['2026-01-01'], 'to' => '2026-01-02']],
 ['post' => ['f' => ['browser'], 'o' => 'equals', 'v' => 'Firefox']],
 ['post' => ['f' => 'browser', 'o' => ['equals'], 'v' => 'Firefox']],
 ['post' => ['f' => 'browser', 'o' => 'equals', 'v' => ['Firefox']]],
 ['request' => ['fs' => ['browser' => ['equals Firefox']]]],
];
foreach ($cases as $case) {
 $_GET = $case['get'] ?? []; $_POST = $case['post'] ?? []; $_REQUEST = $case['request'] ?? [];
 wp_slimstat_db::init();
 if ('author equals author-fixture' !== wp_slimstat_db::$filters_normalized) { throw new RuntimeException('Malformed filter became an unintended constraint'); }
}
$_GET = []; $_POST = ['hour' => '0', 'f' => 'browser', 'o' => 'equals', 'v' => "O\\'Brien"];
$_REQUEST = ['page' => 'slimview1', 'fs' => ['country' => 'equals gb']];
wp_slimstat_db::init('resource contains news');
foreach (['hour equals 0', "browser equals O'Brien", 'country equals gb', 'resource contains news', 'author equals author-fixture'] as $filter) {
 if (false === strpos(wp_slimstat_db::$filters_normalized, $filter)) { throw new RuntimeException('Valid filter lost: ' . $filter); }
}
wp_slimstat_db::init('resource contains news', false);
if ('resource contains news&&&author equals author-fixture' !== wp_slimstat_db::$filters_normalized) { throw new RuntimeException('Explicit-only initialization must ignore request fields but retain author isolation'); }
if (7 !== wp_slimstat_db::$pageviews) { throw new RuntimeException('Report initialization skipped'); }
$query_count = count(wp_slimstat_db::$queries);
wp_slimstat_db::init('resource contains news', false, false);
if ($query_count !== count(wp_slimstat_db::$queries) || 'resource contains news&&&author equals author-fixture' !== wp_slimstat_db::$filters_normalized) {
 throw new RuntimeException('Catalog-only initialization must preserve authorization without querying analytics');
}
// Deferred Dashboard widgets post page=dashboard; without the total every share there read 0%.
foreach (['dashboard' => 7, 'slimview4' => 7, 'slimconfig' => 0] as $page => $expected) {
 $_GET = $_POST = []; $_REQUEST = ['page' => $page]; wp_slimstat_db::$pageviews = 0;
 wp_slimstat_db::init();
 if ($expected !== wp_slimstat_db::$pageviews) { throw new RuntimeException("Pageviews total for page={$page} is " . wp_slimstat_db::$pageviews . ", expected {$expected}"); }
}
echo "PASS: malformed request shapes ignored without fatal errors; valid zero, custom, author and explicit filters preserved\n";

// Run the shared date parser too: valid wall-clock dates survive, malformed dates do not become 1970.
$parse_body = slimstat_function_body(file_get_contents(dirname(__DIR__) . '/admin/view/wp-slimstat-db.php'), 'parse_filters');
eval('class DateParser extends wp_slimstat_db { const NON_COLUMN_FILTER_KEYS = ["strtotime"]; public static $valueless_operators = []; public static function parse_filters($_filters_raw) {' . $parse_body . '} }');
DateParser::$all_columns_names = ['strtotime' => 'Date'];
$original_zone = date_default_timezone_get();
date_default_timezone_set('UTC'); // WordPress core configures UTC; wp_slimstat::now already contains the site offset.
try {
    $valid = DateParser::parse_filters('strtotime equals 2026-01-02 03:04:00');
    if ($valid['date'] !== ['minute' => 4, 'hour' => 3, 'day' => 2, 'month' => 1, 'year' => 2026]) { throw new RuntimeException('Valid wall-clock date changed'); }
    $relative = DateParser::parse_filters('strtotime equals yesterday');
    if ($relative['date']['year'] !== 2025 || $relative['date']['day'] !== 31 || $relative['date']['month'] !== 12) { throw new RuntimeException('Relative year boundary changed'); }
    $invalid = DateParser::parse_filters('strtotime equals invalid-date-fixture');
    if ($invalid['date'] !== []) { throw new RuntimeException('Invalid date became an epoch filter'); }
} finally { date_default_timezone_set($original_zone); }
echo "PASS: date filters preserve legacy site clock and reject unparseable dates\n";

function home_url() { return 'https://canonical.example/site'; }
function wp_parse_url($url, $component) { return parse_url($url, $component); }
function number_format_i18n($number, $decimals = 0) { return number_format($number, $decimals); }
$GLOBALS['wpdb'] = new class { public function esc_like($value) { return addcslashes($value, '_%\\'); } };
function get_option($name, $default = false) { return 'k' === $name && !empty($GLOBALS['slimstat_attribution_ready']) ? '1' : $default; }
eval('namespace SlimStat\\Tracker; class Acquisition { public static function readinessKey(): string { return "k"; } }');
$summary_body = slimstat_function_body(file_get_contents(dirname(__DIR__) . '/admin/view/wp-slimstat-db.php'), 'get_traffic_sources_summary');
eval('class TrafficSummary extends wp_slimstat_db {
    protected static function summary_counts($counts) {
        $out = [];
        foreach ($counts as $key => $spec) { $out[$key] = self::count_records($spec[0], $spec[1] ?? "", true, $spec[2] ?? []); }
        return $out;
    }
    public static function summary() {' . $summary_body . '} }');
unset($_SERVER['SERVER_NAME']);
TrafficSummary::summary();
$referrer_query = array_values(array_filter(wp_slimstat_db::$queries, static function ($args) { return ($args[0] ?? null) === 'referer'; }));
if ($referrer_query[0][3] !== ['%canonical.example%']) { throw new RuntimeException('Referrer report lost canonical hostname in CLI'); }
echo "PASS: referrer summary uses the canonical site host without SERVER_NAME\n";

// Direct and search follow the Channels report once attribution is set up; rows with no channel,
// and installs without the columns, keep the referrer rule. Direct was once `resource IS NULL`.
$where_of = static function () {
    $where = [];
    foreach (wp_slimstat_db::$queries as $args) { if ('id' === ($args[0] ?? null)) { $where[] = $args[1] ?? ''; } }
    return $where;
};
wp_slimstat_db::$queries = [];
TrafficSummary::summary();
$legacy = $where_of();
if (!in_array('referer IS NULL', $legacy, true) || in_array('resource IS NULL', $legacy, true) || false !== strpos(implode(' ', $legacy), 'traffic_channel')) {
    throw new RuntimeException('Without attribution, direct must be the referrer rule and nothing may read traffic_channel: ' . implode(' | ', $legacy));
}
$GLOBALS['slimstat_attribution_ready'] = true;
wp_slimstat_db::$queries = [];
TrafficSummary::summary();
$channelled = implode(' | ', $where_of());
foreach (["(traffic_channel = 'direct' OR (traffic_channel IS NULL AND referer IS NULL))", "(traffic_channel = 'organic_search' OR (traffic_channel IS NULL AND searchterms IS NOT NULL"] as $needle) {
    if (false === strpos($channelled, $needle)) { throw new RuntimeException("Traffic Summary lost the Channels definition {$needle}: {$channelled}"); }
}
if (2 !== substr_count($channelled, "traffic_channel = 'organic_search'")) { throw new RuntimeException('Both search rows (range and last 5 minutes) must use the channel'); }
echo "PASS: Traffic Summary counts direct and search like the Channels report, with the referrer rule for unattributed rows\n";

// The Access Log caps pagination at limit_results. Exercise the view's real count against the query recorder.
class wp_slimstat_reports { public static $reports; }
eval('namespace SlimStat\\Utils; class NetworkMerge {
    public static $active = false;
    public static function isMerging() { return self::$active; }
}');
defined('DAY_IN_SECONDS') || define('DAY_IN_SECONDS', 86400);
$view = file_get_contents(dirname(__DIR__) . '/admin/view/right-now.php');
$count = substr($view, strpos($view, '$count_all_results'), strpos($view, '$count_page_results') - strpos($view, '$count_all_results'));
foreach ([
    // Rows fetched, cap, days, network, date scope, filters, expected total, expected count queries.
    [5, 5, 365, false, true, [], 5, 0],
    [2, 5, 365, false, true, [], 5, 1],
    [0, 9, 365, false, true, [], 7, 1],
    [5, 5, 28, false, true, [], 5, 1],
    [5, 5, 365, true, true, [], 5, 1],
    [5, 5, 365, false, false, [], 5, 1],
    [5, 5, 365, false, true, ['country' => ['equals', 'de']], 5, 1],
] as [$rows, $cap, $days, $network, $dates, $columns, $expected, $queries]) {
    $all_results = array_fill(0, $rows, []);
    wp_slimstat::$settings['limit_results'] = (string) $cap;
    wp_slimstat_reports::$reports['slim_p7_02']['callback_args'] = ['columns' => '*', 'use_date_filters' => $dates];
    wp_slimstat_db::$filters_normalized = ['utime' => ['start' => 1, 'end' => $days * DAY_IN_SECONDS], 'columns' => $columns];
    \SlimStat\Utils\NetworkMerge::$active = $network;
    wp_slimstat_db::$queries = [];
    eval($count);
    if ($expected !== $count_all_results || $queries !== count(wp_slimstat_db::$queries)) {
        throw new RuntimeException("Access Log total or query count changed for {$days} days, {$rows} rows, cap {$cap}");
    }
}
echo "PASS: a full long-range Access Log already proves its capped total, other scopes retain the count\n";
