<?php
/** Sample only the disposable k6 target; copied to mu-plugins by the nightly lane. */
if (!isset($_GET['k6_marker']) || mt_rand(1, 20) !== 1) { return; }

$slimstat_perf_start = $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true);
$slimstat_perf_phases = ['mu_plugins' => microtime(true) - $slimstat_perf_start];
$GLOBALS['slimstat_perf_spans'] = [];
if (!defined('SAVEQUERIES')) { define('SAVEQUERIES', true); }
foreach (['plugins_loaded', 'init', 'wp', 'template_redirect', 'wp_footer'] as $slimstat_perf_hook) {
    foreach ([0, PHP_INT_MAX] as $slimstat_perf_priority) {
        add_action($slimstat_perf_hook, static function () use (&$slimstat_perf_phases, $slimstat_perf_start, $slimstat_perf_hook, $slimstat_perf_priority) {
            $slimstat_perf_phases[$slimstat_perf_hook . ':' . $slimstat_perf_priority] = microtime(true) - $slimstat_perf_start;
        }, $slimstat_perf_priority);
    }
}
register_shutdown_function(static function () use (&$slimstat_perf_phases, $slimstat_perf_start) {
    $opcache = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
    $active = class_exists('wp_slimstat', false);
    $sample = [
        'time' => gmdate('c'), 'seconds' => microtime(true) - $slimstat_perf_start,
        'phases' => $slimstat_perf_phases, 'queries' => get_num_queries(),
        'spans' => $GLOBALS['slimstat_perf_spans'],
        'query_seconds' => array_sum(array_column($GLOBALS['wpdb']->queries ?? [], 1)),
        'peak_bytes' => memory_get_peak_usage(true), 'php' => PHP_VERSION,
        'wordpress' => $GLOBALS['wp_version'], 'theme' => get_stylesheet(),
        'slimstat_active' => $active,
        'browscap_database' => $active && is_readable(wp_slimstat::$upload_dir . '/browscap-cache-master/version.txt'),
        'opcache_enabled' => is_array($opcache) && !empty($opcache['opcache_enabled']),
        'opcache_full' => is_array($opcache) ? $opcache['cache_full'] : null,
    ];
    file_put_contents('/tmp/slimstat-runtime-profile.jsonl', json_encode($sample) . "\n", FILE_APPEND | LOCK_EX);
});
