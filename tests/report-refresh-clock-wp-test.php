<?php
/** Issue #450: real WordPress hooks, report rendering and MySQL predicates. GPL-2.0-or-later. */
if (!defined('WP_CLI') || !WP_CLI) { exit("Run with wp eval-file.\n"); }
require_once ABSPATH . 'wp-admin/includes/screen.php';
require_once dirname(__DIR__) . '/admin/index.php';
require_once dirname(__DIR__) . '/admin/view/wp-slimstat-reports.php';
require_once dirname(__DIR__) . '/admin/view/wp-slimstat-db.php';

$settings = wp_slimstat::$settings;
$reports = wp_slimstat_reports::$reports;
$filters = wp_slimstat_db::$filters_normalized;
$screen = $GLOBALS['current_screen'] ?? null;
$post = $_POST;
$range_method = new ReflectionMethod('wp_slimstat_admin', 'resolve_requested_date_range');
$range_method->setAccessible(true);
$db = $GLOBALS['wpdb'];
$table = 'refresh_clock_' . bin2hex(random_bytes(6));
$checks = 0;
$failures = [];
$check = static function ($ok, $message) use (&$checks, &$failures) {
    ++$checks;
    if (!$ok) { $failures[] = $message; }
};
$offset = 0;
$timezone = '';
$mode = 'none';
$offset_filter = static function () use (&$offset) { return $offset; };
$timezone_filter = static function () use (&$timezone) { return $timezone; };
$date_filter = static function ($date, $format) use (&$mode) {
    if ('U' !== $format) { return $date; }
    if ('utc' === $mode) { return time(); }
    if ('ahead' === $mode) { return (string) ($date + DAY_IN_SECONDS); }
    if ('behind' === $mode) { return $date - DAY_IN_SECONDS; }
    return $date;
};
$header = static function ($id) {
    ob_start();
    try { wp_slimstat_reports::report_header($id); return ob_get_contents(); }
    finally { ob_end_clean(); }
};
$modern_report = new class extends \SlimStat\Reports\Abstracts\AbstractReport {
    protected function init(): void { $this->id = 'clock-fixture'; $this->title = 'Clock fixture'; }
    public function get_data(): array { return []; }
    public function get_renderer(): string { return ''; }
    public function buttons(): string { return $this->get_header_buttons(); }
};
add_filter('pre_option_gmt_offset', $offset_filter);
add_filter('pre_option_timezone_string', $timezone_filter);
try {
    if (false === $db->query("CREATE TEMPORARY TABLE `$table` (id int, dt bigint, dt_out bigint, username varchar(30))")) {
        throw new RuntimeException('Cannot create isolated clock fixture');
    }
    set_current_screen('dashboard');
    wp_slimstat::$settings['refresh_interval'] = 5;
    wp_slimstat::$settings['use_current_month_timespan'] = 'off';
    foreach ([['', -12], ['', -5], ['', 0], ['', 5.75], ['', 14], ['America/New_York', -5], ['Asia/Kathmandu', 5.75]] as [$timezone, $offset]) {
        foreach (['none', 'utc', 'ahead', 'behind'] as $mode) {
            if ('none' !== $mode) { add_filter('date_i18n', $date_filter, 19, 2); }
            $callbacks = isset($GLOBALS['wp_filter']['date_i18n']) ? $GLOBALS['wp_filter']['date_i18n']->callbacks : [];
            $label = ($timezone ?: "UTC$offset") . "/$mode";
            wp_slimstat_reports::$reports = [];
            wp_slimstat_reports::init(false, false);
            $now = wp_slimstat::now();
            $today = gmdate('Y-m-d', $now);
            wp_slimstat_db::$filters_normalized = wp_slimstat_db::init_filters('strtotime equals ' . $today . '&&&interval equals -1');
            $_POST = ['time_range_type' => 'custom', 'time_range_from' => '2000-01-01', 'time_range_to' => '2100-01-01'];
            $range = $range_method->invoke(null);
            $check($now <= $range[1] && $range[1] <= wp_slimstat::now(), "$label: AJAX report window clamps to the storage clock");
            $check(abs(wp_slimstat_db::$filters_normalized['utime']['end'] - $now) < 3, "$label: today ends at the storage clock");
            foreach (['slim_p7_02', 'slim_p1_01', 'slim_p1_04', 'slim_p1_18'] as $id) {
                $check(false !== strpos($header($id), 'class="noslimstat refresh"'), "$label/$id: live refresh visible");
            }
            $check(false !== strpos($modern_report->buttons(), 'class="noslimstat refresh"'), "$label: class-based live refresh visible");
            $check(false !== strpos(wp_slimstat_reports::report_pagination(1, 1, true), 'refresh-countdown'), "$label: live countdown visible");
            $check(false !== strpos(wp_slimstat_reports::report_pagination(0, 0, true), 'refresh-countdown'), "$label: empty live countdown visible");
            $check(false === strpos(wp_slimstat_reports::report_pagination(1, 1, false), 'refresh-countdown'), "$label: countdown opt-out");
            wp_slimstat::$settings['refresh_interval'] = 0;
            $check(false === strpos(wp_slimstat_reports::report_pagination(1, 1, true), 'refresh-countdown'), "$label: auto-refresh disabled");
            $check(false !== strpos($header('slim_p7_02'), 'class="noslimstat refresh"'), "$label: manual refresh remains enabled");
            wp_slimstat::$settings['refresh_interval'] = 5;
            foreach ([299 => true, 301 => false, 86400 => false] as $age => $live) {
                wp_slimstat_db::$filters_normalized['utime']['end'] = wp_slimstat::now() - $age;
                $check($live === (false !== strpos($header('slim_p7_02'), 'class="noslimstat refresh"')), "$label: header at age $age");
                $check($live === (false !== strpos($modern_report->buttons(), 'class="noslimstat refresh"')), "$label: class-based header at age $age");
                $check($live === (false !== strpos(wp_slimstat_reports::report_pagination(1, 1, true), 'refresh-countdown')), "$label: countdown at age $age");
            }
            $db->query("DELETE FROM `$table`");
            foreach ([[1, -60, 0, 'alice'], [2, -900, -30, 'bob'], [3, -900, -600, 'old'], [4, -60, 0, ''], [5, -60, 0, null]] as [$id, $age, $exit_age, $username]) {
                if (false === $db->insert($table, ['id' => $id, 'dt' => $now + $age, 'dt_out' => $exit_age ? $now + $exit_age : 0, 'username' => $username])) {
                    throw new RuntimeException('Cannot insert clock fixture');
                }
            }
            foreach (['slim_p1_04' => [1, 2, 4, 5], 'slim_p1_18' => [1, 2]] as $id => $expected) {
                $where = wp_slimstat_reports::$reports[$id]['callback_args']['where'];
                $actual = array_map('intval', $db->get_col("SELECT id FROM `$table` WHERE $where ORDER BY id"));
                $check($expected === $actual, "$label/$id: recent arrival or exit, excluding stale/anonymous users as appropriate");
            }
            $actual_callbacks = isset($GLOBALS['wp_filter']['date_i18n']) ? $GLOBALS['wp_filter']['date_i18n']->callbacks : [];
            $check($callbacks === $actual_callbacks, "$label: third-party callbacks remain registered");
            $before = (int) $date_filter(current_time('timestamp'), 'U');
            $filtered_clock = (int) date_i18n('U');
            $after = (int) $date_filter(current_time('timestamp'), 'U');
            $check('none' === $mode || ($before <= $filtered_clock && $filtered_clock <= $after), "$label: third-party clock still applies outside SlimStat");
            remove_filter('date_i18n', $date_filter, 19);
        }
    }
    wp_slimstat_db::$filters_normalized['utime']['end'] = wp_slimstat::now();
    wp_slimstat_reports::$reports['slim_p7_02']['postbox_config']['hide_header'] = true;
    $check(false === strpos($header('slim_p7_02'), 'class="noslimstat refresh"'), 'hidden headers stay hidden');
    unset(wp_slimstat_reports::$reports['slim_p7_02']['postbox_config']['hide_header']);
    $_POST = ['time_range_type' => 'custom', 'time_range_from' => '2000-01-01', 'time_range_to' => '2000-01-02'];
    $range = $range_method->invoke(null);
    $check(strtotime('2000-01-02 23:59:59') === $range[1], 'AJAX historical report window stays historical');
    unset(wp_slimstat_db::$filters_normalized['utime']['end']);
    $check(false === strpos($modern_report->buttons(), 'class="noslimstat refresh"'), 'class-based header tolerates an unset range');
    wp_slimstat_db::$filters_normalized['utime']['end'] = wp_slimstat::now();
    set_current_screen('front');
    $check(false === strpos($header('slim_p7_02'), 'class="noslimstat refresh"'), 'frontend has no admin refresh controls');
    $check('' === wp_slimstat_reports::report_pagination(1, 1, true), 'frontend has no pagination controls');
    $check('' === $modern_report->buttons(), 'class-based frontend has no admin refresh controls');
} finally {
    remove_filter('date_i18n', $date_filter, 19);
    remove_filter('pre_option_gmt_offset', $offset_filter);
    remove_filter('pre_option_timezone_string', $timezone_filter);
    $db->query("DROP TEMPORARY TABLE IF EXISTS `$table`");
    wp_slimstat::$settings = $settings;
    wp_slimstat_reports::$reports = $reports;
    wp_slimstat_db::$filters_normalized = $filters;
    $GLOBALS['current_screen'] = $screen;
    $_POST = $post;
}
foreach ($failures as $failure) { fwrite(STDERR, "FAIL: $failure\n"); }
if ($failures) { WP_CLI::error(count($failures) . " failures / $checks checks"); }
WP_CLI::success("$checks report clock checks passed");
