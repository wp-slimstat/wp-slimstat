<?php
/** Real SQL, archive, external-handle, window and partial-failure checks for #448. */
use SlimStat\Tracker\AutomatedTraffic;

global $wpdb;
if (!defined('WP_CLI') || !WP_CLI || !preg_match('/^(tests?[-_]|wordpress$)/', DB_NAME)) {
    throw new RuntimeException('Disposable database required');
}
$prefix = 'slimstat_auto_' . bin2hex(random_bytes(6)) . '_';
$originalPrefix = $wpdb->prefix;
$originalDb = wp_slimstat::$wpdb;
$settings = wp_slimstat::$settings;
$saved = [];
foreach (['slimstat_data_ver', 'slimstat_goals_cache_ver', 'slimstat_tracker_error', 'slimstat_tracker_error_detail'] as $key) {
    $saved[$key] = get_option($key, null);
}
$analytics = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$check = static function ($condition, $message) { if (!$condition) { throw new RuntimeException($message); } };
$run = static function ($sql) use ($analytics, $check) { $result = $analytics->query($sql); $check(false !== $result, $analytics->last_error); return $result; };
$type = static function ($id, $archive = false) use ($analytics, $prefix) {
    return (int) $analytics->get_var('SELECT browser_type FROM ' . $prefix . ($archive ? 'slim_stats_archive' : 'slim_stats') . ' WHERE id=' . (int) $id);
};
$stateKey = static function ($visit) {
    return 'slimstat_automated_visit_' . md5(AutomatedTraffic::readinessKey() . ':' . $visit);
};
try {
    foreach (['slim_stats', 'slim_stats_archive'] as $suffix) {
        $run("CREATE TABLE {$prefix}{$suffix} (id BIGINT PRIMARY KEY, visit_id BIGINT, dt BIGINT, browser_type TINYINT DEFAULT 0) ENGINE=InnoDB");
    }
    $wpdb->prefix = $prefix;
    wp_slimstat::$wpdb = $analytics;
    $check(AutomatedTraffic::prepare(), 'Admin setup creates both visit indexes on the analytics handle');
    $check(AutomatedTraffic::prepare(), 'Index setup is idempotent');
    wp_slimstat::$settings = array_merge($settings, ['automated_paths' => '/.env', 'automated_errors' => 'off']);
    $run("INSERT INTO {$prefix}slim_stats VALUES (1,100,100,0),(2,100,200,0),(3,101,200,0)");
    $run("INSERT INTO {$prefix}slim_stats_archive VALUES (4,100,50,0),(5,101,50,0)");
    $version = get_option('slimstat_data_ver', '0');
    $goals = get_option('slimstat_goals_cache_ver', '0');
    AutomatedTraffic::observe(2, '/.env', 404, 1000);
    $check($type(1) === 1 && $type(2) === 1 && $type(4, true) === 1, 'Whole visit includes old and archived pageviews');
    $check($type(3) === 0 && $type(5, true) === 0, 'Unrelated visit is untouched');
    $check(get_option('slimstat_data_ver') !== $version && get_option('slimstat_goals_cache_ver') !== $goals, 'Report and goal caches are invalidated');
    $run("INSERT INTO {$prefix}slim_stats VALUES (6,100,300,0)");
    delete_transient($stateKey(100));
    wp_slimstat::$settings['automated_paths'] = '';
    AutomatedTraffic::observe(6, '/', 200, 3000);
    $check($type(6) === 1, 'Classification survives transient loss and disabling new detections');
    echo "PASS: archived history, external handle, cache invalidation and sticky classification\n";

    wp_slimstat::$settings = array_merge($settings, [
        'automated_paths' => '', 'automated_errors' => 'on', 'automated_error_codes' => '404,500',
        'automated_error_count' => '3', 'automated_error_window' => '10',
    ]);
    $run("INSERT INTO {$prefix}slim_stats VALUES (7,200,400,0)");
    AutomatedTraffic::observe(7, '/missing', 404, 1000);
    AutomatedTraffic::observe(7, '/missing', 404, 1011);
    AutomatedTraffic::observe(7, '/missing', 403, 1012);
    AutomatedTraffic::observe(7, '/missing', 500, 1013);
    $check($type(7) === 0, 'Expired responses and unselected status do not reach the threshold');
    AutomatedTraffic::observe(7, '/missing', 404, 1014);
    $check($type(7) === 1, 'Repeated requests to one deduplicated pageview still count');

    $run("INSERT INTO {$prefix}slim_stats VALUES (8,201,400,0)");
    AutomatedTraffic::observe(8, '/missing', 404, 1000);
    wp_slimstat::$settings['automated_error_codes'] = '500';
    AutomatedTraffic::observe(8, '/', 200, 1001);
    AutomatedTraffic::observe(8, '/missing', 500, 1002);
    AutomatedTraffic::observe(8, '/missing', 500, 1003);
    $check($type(8) === 0, 'Changing rules discards counters from the previous configuration');
    AutomatedTraffic::observe(8, '/missing', 500, 1004);
    $check($type(8) === 1, 'New configuration counts its own responses');
    echo "PASS: rolling window, mixed statuses, deduplicated requests and configuration changes\n";

    wp_slimstat::$settings['automated_paths'] = '/.env';
    $run("INSERT INTO {$prefix}slim_stats VALUES (9,300,400,0)");
    $run("INSERT INTO {$prefix}slim_stats_archive VALUES (10,300,50,0)");
    $run("ALTER TABLE {$prefix}slim_stats_archive DROP INDEX idx_ecommerce_visit");
    $oldSuppress = $analytics->suppress_errors(true);
    AutomatedTraffic::observe(9, '/.env', 404, 1000);
    $analytics->suppress_errors($oldSuppress);
    $state = get_transient($stateKey(300));
    $check(!empty($state['automated']) && empty($state['complete']), 'Partial archive failure preserves an incomplete decision');
    $check($type(9) === 1 && $type(10, true) === 0, 'Failure is not falsely reported as fully reclassified');
    $check(AutomatedTraffic::prepare(), 'Admin can repair the missing index');
    AutomatedTraffic::observe(9, '/', 200, 1001);
    $check($type(10, true) === 1 && !empty(get_transient($stateKey(300))['complete']), 'Next observation completes the archive repair');
    echo "PASS: partial failure remains retryable, without frontend schema changes\n";

    $run("INSERT INTO {$prefix}slim_stats VALUES (11,300,500,0)");
    $key = $stateKey(300);
    $check('1' === (string) $analytics->get_var($analytics->prepare('SELECT GET_LOCK(%s, 0)', $key)), 'Second connection holds the counter lock');
    try {
        AutomatedTraffic::observe(11, '/', 200, 1002);
        $check($type(11) === 1, 'Lock timeout still inherits a completed automated classification');
    } finally {
        $analytics->get_var($analytics->prepare('SELECT RELEASE_LOCK(%s)', $key));
    }
    echo "PASS: counter lock contention cannot resurrect an already automated visit\n";
} finally {
    foreach ([100, 101, 200, 201, 300] as $visit) { delete_transient($stateKey($visit)); }
    delete_option(AutomatedTraffic::readinessKey());
    $wpdb->prefix = $originalPrefix;
    wp_slimstat::$wpdb = $originalDb;
    wp_slimstat::$settings = $settings;
    foreach (['slim_stats', 'slim_stats_archive'] as $suffix) { $analytics->query("DROP TABLE IF EXISTS {$prefix}{$suffix}"); }
    foreach ($saved as $key => $value) { if ($value === null) { delete_option($key); } else { update_option($key, $value); } }
}
