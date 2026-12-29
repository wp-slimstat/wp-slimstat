<?php
/** #361: execute the real dispatcher with a query-producing report callback. */
if (PHP_SAPI !== 'cli') { exit(1); }
require __DIR__ . '/lib/source-scan.php';
require __DIR__ . '/../src/Ecommerce/Report.php';
function check($ok, $message) { if (!$ok) { throw new RuntimeException($message); } }
function current_user_can($capability) { return $GLOBALS['allowed'] && ($capability !== 'manage_options' || ($GLOBALS['forms_owner'] ?? true)); }
function esc_html__($message, $domain) { return $message; }
function wp_die($message = '', $title = '', $args = []) { throw new LogicException('denied:' . ($args['response'] ?? 200)); }
function get_current_screen() { return $GLOBALS['screen']; }
function wp_doing_ajax() { return $GLOBALS['ajax']; }
function check_ajax_referer($action, $key) {
    check($action === 'meta-box-order' && $key === 'security', 'AJAX nonce contract changed');
    if (($_POST[$key] ?? '') !== 'valid') { throw new LogicException('invalid nonce'); }
}
function sanitize_key($value) { return $value; }
function wp_unslash($value) { return $value; }
class wp_slimstat { public static $settings = ['can_view' => '', 'capability_can_view' => 'read', 'rows_to_show' => 20, 'async_load' => 'no']; }
$admin = file_get_contents(__DIR__ . '/../admin/index.php');
check(preg_match('/public const COMPACT_DASHBOARD_REPORTS = (.+);/', $admin, $compact) === 1, 'missing shared compact-widget policy');
eval('class wp_slimstat_admin { public const COMPACT_DASHBOARD_REPORTS = ' . $compact[1] . '; public static $current_screen = "slimview1"; public static function can_view_stats() {' . slimstat_function_body($admin, 'can_view_stats') . '} private static function stats_view_capability() {' . slimstat_function_body($admin, 'stats_view_capability') . '} }');
require __DIR__ . '/../admin/view/wp-slimstat-reports.php';
require __DIR__ . '/../src/Forms/Report.php';
$GLOBALS['current_user'] = (object) ['user_login' => 'admin'];
$GLOBALS['allowed'] = true;
$GLOBALS['ajax'] = false;
$GLOBALS['queries'] = 0;
wp_slimstat_reports::$reports['fixture'] = ['callback' => function ($args) { $GLOBALS['queries']++; echo 'accurate report'; }, 'callback_args' => []];
check(preg_match("/'async_load'\\s*=>\\s*(.+),/", slimstat_function_body($admin, 'wp_slimstat_enqueue_scripts'), $match) === 1, 'missing client async policy');
foreach (['no', 'on'] as $stored) {
    wp_slimstat::$settings['async_load'] = $stored;
    foreach (['dashboard', 'dashboard-network', 'toplevel_page_slimview1', null] as $base) {
        $current_screen = $GLOBALS['screen'] = $base === null ? null : (object) ['id' => $base];
        $GLOBALS['queries'] = 0;
        ob_start(); wp_slimstat_reports::callback_wrapper('', ['id' => 'fixture']); $html = ob_get_clean();
        check($GLOBALS['queries'] === ($base === 'dashboard' ? 0 : 1), 'Dashboard must defer report queries; other contexts must dispatch normally');
        check($html === ($base === 'dashboard' ? '' : 'accurate report'), 'unexpected report output');
        $localized = eval('return ' . $match[1] . ';');
        check($localized === ($base === 'dashboard' ? 'on' : $stored), 'client loading policy does not match server deferral');
        check(wp_slimstat::$settings['async_load'] === $stored, 'saved preference changed');
    }
}
$GLOBALS['screen'] = (object) ['id' => 'dashboard'];
$GLOBALS['ajax'] = true;
$_POST = ['report_id' => 'fixture', 'security' => 'valid'];
ob_start(); wp_slimstat_reports::callback_wrapper([]); $html = ob_get_clean();
check($html === 'accurate report', 'deferred AJAX must dispatch the same report');
foreach (['slim_p9_01', 'slim_p9_02', 'slim_p3_03', 'slim_p3_04'] as $id) {
    wp_slimstat_reports::$reports[$id] = ['callback' => function ($args) { echo !empty($args['is_widget']) ? 'compact' : 'full'; }, 'callback_args' => []];
    $_POST['report_id'] = $id;
    foreach (['dashboard' => 'compact', 'slimview6' => 'full'] as $screen => $expected) {
        wp_slimstat_admin::$current_screen = $screen;
        ob_start(); wp_slimstat_reports::callback_wrapper([]); $html = ob_get_clean();
        check($html === $expected, 'AJAX report presentation changed for ' . $screen);
    }
}
$_POST['security'] = 'invalid';
try { wp_slimstat_reports::callback_wrapper([]); throw new RuntimeException('invalid AJAX nonce accepted'); }
catch (LogicException $error) { check($error->getMessage() === 'invalid nonce', 'wrong nonce rejection'); }
$GLOBALS['allowed'] = false;
$GLOBALS['queries'] = 0;
wp_slimstat_reports::callback_wrapper([]);
check($GLOBALS['queries'] === 0, 'unauthorized report executed');

// Shared layouts must omit owner-only forms without terminating another report screen.
$GLOBALS['allowed'] = true;
$GLOBALS['forms_owner'] = false;
$GLOBALS['screen'] = null;
$GLOBALS['ajax'] = false;
$_POST = [];
wp_slimstat_reports::$reports['slim_forms_01'] = ['callback' => function () { echo 'private forms'; }, 'callback_args' => []];
ob_start();
wp_slimstat_reports::callback_wrapper(['id' => 'slim_forms_01']);
wp_slimstat_reports::callback_wrapper(['id' => 'fixture']);
$html = ob_get_clean();
check($html === 'accurate report', 'restricted shared-layout widget must not dispatch or interrupt other reports');
$GLOBALS['ajax'] = true;
$_POST = ['report_id' => 'slim_forms_01', 'security' => 'valid'];
ob_start(); wp_slimstat_reports::callback_wrapper([]); $html = ob_get_clean();
check($html === '', 'restricted forms must not dispatch through single-report AJAX');
try { \SlimStat\Forms\Report::render(); throw new RuntimeException('direct form access accepted'); }
catch (LogicException $error) { check($error->getMessage() === 'denied:403', 'direct form access must still be denied'); }
$GLOBALS['forms_owner'] = true;
ob_start(); wp_slimstat_reports::callback_wrapper([]); $html = ob_get_clean();
check($html === 'private forms', 'authorized owner must retain form widget access');
echo "Dashboard deferral, saved settings, AJAX dispatch and authorization passed.\n";

eval('namespace SlimStat\\Modules; class Chart { public static function enqueueAssets($args = []) { $GLOBALS["chart_assets"] = true; } public function showChart($args) { throw new \\LogicException("chart reader reached"); } }');
define('ABSPATH', __DIR__ . '/');
require __DIR__ . '/../src/Reports/ReportPrivacy.php';
// Async report HTML must not execute chart or grouped-resource readers before AJAX.
foreach (['show_chart' => [], 'show_group_by' => ['raw' => function () { throw new RuntimeException('group reader ran before AJAX'); }]] as $callback => $args) {
    wp_slimstat::$settings['async_load'] = 'on';
    $GLOBALS['ajax'] = false;
    ob_start();
    wp_slimstat_reports::$callback($args);
    check(ob_get_clean() === '', $callback . ' must defer its HTML report body');
}
check(!empty($GLOBALS['chart_assets']), 'deferred charts must enqueue their browser assets');
// Synchronous reports and explicit widgets must still reach the original reader.
foreach ([['no', []], ['on', ['is_widget' => true]]] as [$mode, $args]) {
    wp_slimstat::$settings['async_load'] = $mode;
    try { wp_slimstat_reports::show_chart($args); throw new RuntimeException('chart reader was suppressed'); }
    catch (LogicException $error) { check($error->getMessage() === 'chart reader reached', 'wrong chart failure'); }
    $args['raw'] = function () { throw new LogicException('reader reached'); };
    try { wp_slimstat_reports::show_group_by($args); throw new RuntimeException('reader was suppressed'); }
    catch (LogicException $error) { check($error->getMessage() === 'reader reached', 'wrong reader failure'); }
}
wp_slimstat::$settings['async_load'] = 'on';
$GLOBALS['ajax'] = true;
try { wp_slimstat_reports::show_chart([]); throw new RuntimeException('AJAX chart reader was suppressed'); }
catch (LogicException $error) { check($error->getMessage() === 'chart reader reached', 'wrong AJAX chart failure'); }
try { wp_slimstat_reports::show_group_by(['raw' => function () { throw new LogicException('AJAX reader reached'); }]); throw new RuntimeException('AJAX reader was suppressed'); }
catch (LogicException $error) { check($error->getMessage() === 'AJAX reader reached', 'wrong AJAX failure'); }
echo "Async chart and grouped report deferral passed.\n";

// #418: Dashboard is a widget context, not a registered admin.php page.
function is_admin() { return true; }
function admin_url($path) { return 'https://example.org/wp-admin/' . $path; }
function esc_url($url) { return $url; }
function absint($value) { return abs((int) $value); }
require __DIR__ . '/../admin/view/wp-slimstat-db.php';
wp_slimstat_db::$all_columns_names = array_fill_keys(['ip', 'username', 'browser', 'day', 'start_from'], []);
foreach (['dashboard' => 'slimview1', 'slimview1' => 'slimview1', 'slimview2' => 'slimview2', 'slimview3' => 'slimview3'] as $screen => $target) {
    wp_slimstat_admin::$current_screen = $screen;
    foreach (['ip' => '192.0.2.18', 'username' => 'Visitor With Spaces', 'browser' => 'Firefox'] as $column => $value) {
        $url = wp_slimstat_reports::fs_url($column . ' equals ' . $value . '&&&day equals 18&&&start_from equals 20');
        parse_str(parse_url(html_entity_decode($url), PHP_URL_QUERY), $query);
        check($query['page'] === $target, $screen . ' filter must open ' . $target . ', got ' . $query['page']);
        check($query['fs'] === [$column => 'equals ' . $value, 'day' => 'equals 18', 'start_from' => 'equals 20'], 'filter values, dates and pagination must survive');
        check(wp_slimstat_admin::$current_screen === $screen, 'link generation must not change the rendering context');
    }
    parse_str(parse_url(wp_slimstat_reports::fs_url(), PHP_URL_QUERY), $query);
    check($query === ['page' => $target], 'unfiltered link must use the same destination');
    parse_str(parse_url(wp_slimstat_reports::fs_url('', 'slimforms'), PHP_URL_QUERY), $query);
    check($query === ['page' => 'slimforms'], 'a report bound to one screen must link there from ' . $screen);
}
echo "Dashboard filter destinations, report screens and filter values passed.\n";
