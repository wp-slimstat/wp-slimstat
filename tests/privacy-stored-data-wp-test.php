<?php
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') { http_response_code(403); exit(1); }
if (!defined('DB_NAME') || !preg_match('/^tests?[-_]/', DB_NAME)) { throw new RuntimeException('Disposable test database required'); }
use SlimStat\Services\Privacy\StoredDataScan;
$db = wp_slimstat::$wpdb;
$old_prefix = $GLOBALS['wpdb']->prefix;
$old_user = get_current_user_id();
$options = get_option('slimstat_options');
$prefix = 'scan_' . bin2hex(random_bytes(5)) . '_';
$check = static function ($ok, $message) { if (!$ok) { throw new RuntimeException($message); } };
$key = '';
try {
    wp_set_current_user(get_users(['role' => 'administrator', 'number' => 1])[0]->ID);
    $key = 'slimstat_stored_scan_' . get_current_user_id();
    $saved_state = get_transient($key);
    $check(false !== $db->query("CREATE TABLE {$prefix}slim_stats (id bigint unsigned PRIMARY KEY AUTO_INCREMENT, ip varchar(64), other_ip varchar(64), email varchar(191), username varchar(191), fingerprint varchar(64), vid_hash binary(16), resource text, notes text)"), 'create live fixture');
    $check(false !== $db->query("CREATE TABLE {$prefix}slim_stats_archive (id bigint unsigned PRIMARY KEY AUTO_INCREMENT, ip int unsigned, email varchar(191), resource text)"), 'create legacy archive fixture');
    for ($i = 1; $i <= 251; $i++) {
        $check((bool) $db->insert($prefix . 'slim_stats', ['ip' => str_repeat('a', 39), 'resource' => '/plain?page=2']), 'seed batch boundary');
    }
    $db->update($prefix . 'slim_stats', ['ip' => '203.0.113.9', 'email' => 'stored@example.test', 'username' => '<script>private</script>', 'resource' => '/?token=private&email=old%40example.test', 'notes' => str_repeat('x', 5000) . 'end@example.test'], ['id' => 1]);
    $db->update($prefix . 'slim_stats', ['ip' => '2001:db8::1', 'resource' => '/account/person%2540example.test'], ['id' => 251]);
    $db->insert($prefix . 'slim_stats_archive', ['ip' => sprintf('%u', ip2long('203.0.113.9')), 'email' => 'archived@example.test', 'resource' => '/?password=private']);
    $before = $db->get_results("SELECT * FROM {$prefix}slim_stats ORDER BY id", ARRAY_A);
    $GLOBALS['wpdb']->prefix = $prefix;
    $result = StoredDataScan::advance(true);
    $check(!is_wp_error($result) && !$result['done'], 'first batch remains incomplete');
    $check($result['tables']['slim_stats']['scanned'] === 250, 'bounded first batch');
    $db->insert($prefix . 'slim_stats', ['ip' => '203.0.113.10', 'email' => 'newer@example.test']);
    for ($i = 0; !$result['done'] && $i < 5; $i++) { $result = StoredDataScan::advance(false); $check(!is_wp_error($result), 'resume works'); }
    $check($result['done'], 'scan finishes both tables');
    $check($result['tables']['slim_stats']['scanned'] === 251 && $result['tables']['slim_stats_archive']['scanned'] === 1, 'high-water marks exclude newer visits');
    $check($result['tables']['slim_stats']['counts'] === ['ip' => 2, 'account' => 1, 'identifiers' => 249, 'url' => 1, 'email_text' => 2], 'exact live findings');
    $check($result['tables']['slim_stats']['truncated'] === 1, 'long-field limit is disclosed');
    $check($result['tables']['slim_stats_archive']['counts'] === ['ip' => 1, 'account' => 1, 'identifiers' => 0, 'url' => 1, 'email_text' => 0], 'legacy archive and absent optional columns');
    $check($db->get_results("SELECT * FROM {$prefix}slim_stats WHERE id <= 251 ORDER BY id", ARRAY_A) === $before, 'all pageview bytes preserved');
    $check(strpos(wp_json_encode(get_transient($key)), 'example.test') === false, 'saved evidence contains no personal values');
    $check(StoredDataScan::advance(false) === $result, 'completed scan is idempotent');
    wp_set_current_user(0);
    $check(StoredDataScan::state() === [] && is_wp_error(StoredDataScan::advance(true)), 'anonymous requests cannot inspect or run scan');
    wp_set_current_user((int) substr($key, strlen('slimstat_stored_scan_')));
    $db->query("DROP TABLE {$prefix}slim_stats_archive");
    $result = StoredDataScan::advance(true);
    $check(!is_wp_error($result) && !isset($result['tables']['slim_stats_archive']), 'no archive is supported');
    $break_query = static function ($sql) use ($prefix) { return strpos($sql, "FROM {$prefix}slim_stats WHERE id >") !== false ? 'SELECT * FROM missing_stored_scan_fixture' : $sql; };
    $suppressed = $db->suppress_errors(true);
    add_filter('query', $break_query);
    $previous = get_transient($key);
    $check(is_wp_error(StoredDataScan::advance(false)), 'read failure is an error, not clean evidence');
    $check(get_transient($key) === $previous, 'failure preserves the resumable cursor');
    remove_filter('query', $break_query);
    $db->suppress_errors($suppressed);
    $GLOBALS['wpdb']->prefix = $old_prefix;
    $check(get_option('slimstat_options') === $options, 'all saved settings preserved');
} finally {
    if (isset($break_query)) { remove_filter('query', $break_query); }
    if (isset($suppressed)) { $db->suppress_errors($suppressed); }
    $GLOBALS['wpdb']->prefix = $old_prefix;
    $db->query("DROP TABLE IF EXISTS {$prefix}slim_stats, {$prefix}slim_stats_archive");
    if ($key) { $saved_state === false ? delete_transient($key) : set_transient($key, $saved_state, DAY_IN_SECONDS); }
    wp_set_current_user($old_user);
}
echo "PASS: real MySQL bounded scan, legacy schema, precise counts, personal-value exclusion, failed reads and unchanged history/settings\n";
