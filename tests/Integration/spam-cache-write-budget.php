<?php
/** Default spam filtering keeps exclusions without per-visitor option writes. @license GPL-2.0-or-later */
use SlimStat\Tracker\Processor;

if (PHP_SAPI !== 'cli' || !defined('WP_CLI') || !WP_CLI
    || !defined('SLIMSTAT_HOSTING_DISPOSABLE') || !SLIMSTAT_HOSTING_DISPOSABLE
    || !preg_match('/^tests?[_-]/', DB_NAME)) {
    throw new RuntimeException('An explicitly armed disposable WordPress database is required.');
}
if (wp_using_ext_object_cache()) { throw new RuntimeException('This case requires the default nonpersistent cache.'); }
$settings = wp_slimstat::$settings;
$server = $_SERVER; $cookies = $_COOKIE; $get = $_GET; $user = get_current_user_id();
$ids = []; $writes = []; $comment = 0;
$check = static function ($ok, $message) { if (!$ok) { throw new RuntimeException($message); } };
$scans = 0;
$capture = static function ($sql) use (&$writes, &$scans) {
    if (false !== strpos($sql, 'comment_author_IP') && 0 === stripos(ltrim($sql), 'SELECT')) { ++$scans; }
    if (preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql) && false !== strpos($sql, 'slimstat_spam_')) { $writes[] = $sql; }
    return $sql;
};
try {
    wp_set_current_user(0); $_COOKIE = []; $_GET = [];
    foreach (array_keys($_SERVER) as $key) {
        if (false !== strpos($key, 'FORWARDED') || false !== strpos($key, 'CLIENT_IP') || false !== strpos($key, 'REAL_IP')) { unset($_SERVER[$key]); }
    }
    $_SERVER['REQUEST_URI'] = '/spam-cache-budget';
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/130.0.0.0 Safari/537.36';
    $_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'en';
    wp_slimstat::$settings = array_merge($settings, [
        'ignore_spammers' => 'on', 'gdpr_enabled' => 'off', 'anonymous_tracking' => 'off',
        'set_tracker_cookie' => 'off', 'javascript_mode' => 'off', 'enable_browscap' => 'off',
        'hash_ip' => 'off', 'anonymize_ip' => 'off', 'ignore_bots' => 'off',
        'ignore_ip' => '', 'ignore_resources' => '', 'ignore_languages' => '',
        'ignore_content_types' => '', 'ignore_users' => '', 'ignore_wp_users' => 'off',
        'geolocation_provider' => 'disabled',
    ]);
    $comment = wp_insert_comment(['comment_post_ID' => 0, 'comment_author' => 'Synthetic spam fixture',
        'comment_author_IP' => '198.18.1.9', 'comment_approved' => 'spam', 'comment_content' => 'Synthetic test only']);
    $check($comment > 0, 'Cannot seed spam exclusion');
    add_filter('query', $capture);
    // Only visitors with WordPress's comment cookie are looked up; the last ordinary visitor has commented too.
    foreach (['198.18.1.1', '198.18.1.2', '198.18.1.3', '198.18.1.1', '198.18.1.9'] as $i => $ip) {
        $_COOKIE = $i < 3 ? [] : ['comment_author_' . COOKIEHASH => 'Synthetic commenter'];
        $scans = 0;
        wp_cache_flush(); // A new default-cache request cannot reuse the previous request's answer.
        $_SERVER['REMOTE_ADDR'] = $ip;
        wp_slimstat::set_stat(['dt' => time(), 'notes' => [], 'resource' => '/spam-cache-budget', 'content_type' => 'post']);
        wp_slimstat::set_data_js([]);
        $id = Processor::process();
        $check(($i < 3 ? 0 : 1) === $scans, 'Unexpected number of comment scans for visitor ' . $i . ': ' . $scans);
        if ('198.18.1.9' === $ip) { $check(-317 === $id, 'Known spammer was not rejected'); }
        else { $check(is_numeric($id) && $id > 0, 'Ordinary visitor was not accepted: ' . (string) $id); $ids[] = (int) $id; }
    }
    remove_filter('query', $capture);
    $check([] === $writes, 'Spam filtering persisted visitor-specific cache options');
    $check(count(array_unique($ids)) === 4, 'Accepted hits did not receive distinct identifiers');
    $db = wp_slimstat::$wpdb;
    $table = $GLOBALS['wpdb']->prefix . 'slim_stats';
    $persisted = (int) $db->get_var('SELECT COUNT(*) FROM ' . $table . ' WHERE id IN (' . implode(',', $ids) . ')');
    $check(4 === $persisted, 'Accepted tracking requests did not reconcile with stored hits');
    echo wp_json_encode(['result' => 'pass', 'accepted' => 4, 'persisted' => $persisted, 'rejected_spam' => 1, 'spam_cache_option_writes' => count($writes)]) . "\n";
} finally {
    remove_filter('query', $capture);
    foreach ($ids as $id) { wp_slimstat::$wpdb->delete($GLOBALS['wpdb']->prefix . 'slim_stats', ['id' => $id], ['%d']); }
    if ($comment) { wp_delete_comment($comment, true); }
    wp_slimstat::$settings = $settings; $_SERVER = $server; $_COOKIE = $cookies; $_GET = $get; wp_set_current_user($user);
}
