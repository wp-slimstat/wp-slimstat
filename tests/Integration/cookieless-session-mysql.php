<?php
/** Real-database repeat, expiry and consent boundaries for cookie-free client sessions. */
use SlimStat\Tracker\Session;
use SlimStat\Tracker\VisitIdGenerator;

if (!defined('WP_CLI') || !WP_CLI || !preg_match('/^(tests?[-_]|wordpress$)/', DB_NAME)) {
    throw new RuntimeException('Disposable database required.');
}
global $wpdb;
$database = 'test_slimstat_session_' . bin2hex(random_bytes(5));
$original = wp_slimstat::$wpdb;
$settings = wp_slimstat::$settings;
$server = $_SERVER;
$cookies = $_COOKIE;
$options = [];
foreach ([VisitIdGenerator::OPTION_NAME, VisitIdGenerator::REPAIR_MARKER_OPTION, 'slimstat_daily_salt'] as $name) { $options[$name] = get_option($name, null); }
$db = null;
$checks = [];
$check = static function ($condition, $name) use (&$checks) {
    if (!$condition) { throw new RuntimeException('FAILED: ' . $name); }
    $checks[] = $name;
};
$run = static function ($handle, $sql) {
    if (false === $handle->query($sql)) { throw new RuntimeException('Fixture SQL failed: ' . $handle->last_error); }
};
try {
    $run($wpdb, "CREATE DATABASE {$database}");
    $db = new wpdb(DB_USER, DB_PASSWORD, $database, DB_HOST);
    wp_slimstat::$wpdb = $db;
    $table = $wpdb->prefix . 'slim_stats';
    $run($db, "CREATE TABLE {$table} (id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT, visit_id BIGINT UNSIGNED NOT NULL,
        vid_hash BINARY(16), dt BIGINT NOT NULL, KEY idx_vid_hash_dt(vid_hash,dt)) ENGINE=InnoDB");
    wp_slimstat::$settings = array_merge($settings, ['gdpr_enabled' => 'off', 'anonymous_tracking' => 'off',
        'javascript_mode' => 'on', 'set_tracker_cookie' => 'off', 'session_duration' => 1800, 'extend_session' => 'off']);
    $_SERVER['REMOTE_ADDR'] = '192.0.2.19';
    $_SERVER['HTTP_USER_AGENT'] = 'SessionFixture/1.0';
    unset($_COOKIE['slimstat_tracking_code']);
    $base = wp_slimstat::now();
    $hit = static function ($time, string $fingerprint = 'fixture-browser') use ($db, $table, $check) {
        wp_slimstat::set_data_js([]);
        wp_slimstat::set_stat(['dt' => $time, 'fingerprint' => $fingerprint]);
        $optionWrites = 0;
        $spy = static function ($sql) use (&$optionWrites) {
            if (preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql) && false !== strpos($sql, $GLOBALS['wpdb']->options)) { ++$optionWrites; }
            return $sql;
        };
        add_filter('query', $spy);
        $before = $db->num_queries;
        try { $new = Session::ensureVisitId(); } finally { remove_filter('query', $spy); }
        $queries = $db->num_queries - $before;
        $stat = wp_slimstat::get_stat();
        $check(!empty($stat['visit_id']) && !empty($stat['vid_hash']), 'client hit has bounded session identity');
        $check(false === isset($_COOKIE['slimstat_tracking_code']), 'client hit does not create a visit cookie');
        $check(false !== $db->insert($table, ['visit_id' => $stat['visit_id'], 'vid_hash' => hex2bin($stat['vid_hash']), 'dt' => $time]), 'store session fixture hit');
        return [$stat['visit_id'], $stat['vid_hash'], $new, $queries, $optionWrites];
    };
    [$first, $hash, $new] = $hit($base);
    $check($new, 'first cookieless client page starts a visit');
    $before = get_option(VisitIdGenerator::OPTION_NAME);
    [$second, $repeatHash, $new, $queries, $optionWrites] = $hit($base + 1);
    $check($first === $second && $hash === $repeatHash && !$new, 'second page reuses its visit');
    $check(1 === $queries && 0 === $optionWrites && $before === get_option(VisitIdGenerator::OPTION_NAME), 'reuse needs one analytics query and no counter write');
    $check($hash !== Session::generateAnonymousVidHash(['fingerprint' => 'fixture-browser']), 'granted identity is separate from the anonymous identity');
    [$other] = $hit($base + 2, 'other-browser');
    $check($other !== $first, 'another browser keeps its own visit');
    [$beforeExpiry] = $hit($base + 1799);
    $check($beforeExpiry === $first, 'last second of a fixed visit is reused');
    [$expired, , $new] = $hit($base + 1800);
    $check($expired !== $first && $new, 'fixed visit expires at the exact boundary');
    wp_slimstat::$settings['extend_session'] = 'on';
    [$idle, , $new] = $hit($base + 3599);
    $check($idle === $expired && !$new, 'idle expiry extends through a recent hit');
    [$idleExpired, , $new] = $hit($base + 5400);
    $check($idleExpired !== $idle && $new, 'idle visit expires after inactivity');

    wp_slimstat::$settings = array_merge(wp_slimstat::$settings, ['gdpr_enabled' => 'on', 'anonymous_tracking' => 'on',
        'consent_integration' => 'slimstat_banner', 'use_slimstat_banner' => 'on']);
    $_COOKIE['slimstat_gdpr_consent'] = 'denied';
    [$denied, $deniedHash] = $hit($base + 5401, '');
    $_COOKIE['slimstat_gdpr_consent'] = 'accepted';
    [$granted, $grantedHash] = $hit($base + 5402, '');
    $check($denied !== $granted && $deniedHash !== $grantedHash, 'grant does not reuse the anonymous session even without a fingerprint');
    [$grantedAgain] = $hit($base + 5403, '');
    $check($granted === $grantedAgain, 'granted cookieless navigation is stable without a fingerprint');
    $_COOKIE['slimstat_gdpr_consent'] = 'denied';
    [$revoked, $revokedHash] = $hit($base + 5404, '');
    $check($revoked !== $granted && $revokedHash !== $grantedHash, 'withdrawal never reuses a granted session');
    echo wp_json_encode(['result' => 'pass', 'server' => $db->get_var('SELECT VERSION()'), 'checks' => count($checks),
        'repeat_analytics_queries' => $queries, 'repeat_option_writes' => $optionWrites, 'repeat_visit_cookie' => false]) . "\n";
} finally {
    wp_slimstat::$wpdb = $original;
    wp_slimstat::$settings = $settings;
    wp_slimstat::set_stat([]);
    wp_slimstat::set_data_js([]);
    $_SERVER = $server;
    $_COOKIE = $cookies;
    foreach ($options as $name => $value) { null === $value ? delete_option($name) : update_option($name, $value); }
    if ($db) { $db->close(); }
    $wpdb->query("DROP DATABASE IF EXISTS {$database}");
}
