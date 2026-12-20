<?php
/** Bounded, read-only historical checks; no WordPress or visitor values persisted. */
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') { http_response_code(403); exit(1); }
function check($ok, $message) { if (!$ok) { throw new RuntimeException($message); } }
function __($s, $domain = '') { return $s; }
function apply_filters($hook, $value) { return $value; }
function current_user_can($cap) { return $GLOBALS['allowed']; }
function is_network_admin() { return false; }
function get_current_user_id() { return $GLOBALS['user']; }
function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient($key, $value, $ttl) { check($ttl > 0, 'state must expire'); $GLOBALS['transients'][$key] = $value; return true; }
class WP_Error { public function __construct(...$args) {} }
function is_wp_error($v) { return $v instanceof WP_Error; }
define('ARRAY_A', 'ARRAY_A');
define('DAY_IN_SECONDS', 86400);
class wp_slimstat { public static $wpdb; public static $settings = ['gdpr_enabled' => 'off']; }
require __DIR__ . '/../src/Tracker/Storage.php';
require __DIR__ . '/../src/Services/Privacy/StoredDataScan.php';
use SlimStat\Services\Privacy\StoredDataScan;
$GLOBALS['allowed'] = true;
$GLOBALS['user'] = 1;
$GLOBALS['transients'] = [];
$db = new class {
    public $prefix = 'site_';
    public $last_error = '';
    public $queries = [];
    public $fail = false;
    public $rows = [];
    public function esc_like($s) { return addcslashes($s, '_%\\'); }
    public function prepare($sql, ...$args) {
        foreach ($args as $v) { $sql = preg_replace('/%[ds]/', is_int($v) ? (string) $v : "'" . addslashes($v) . "'", $sql, 1); }
        return $sql;
    }
    public function get_var($sql) {
        $this->queries[] = $sql;
        if (strpos($sql, 'SHOW TABLES') === 0) { return strpos($sql, 'archive') === false ? 'site_slim_stats' : 'site_slim_stats_archive'; }
        preg_match('/FROM (\w+)/', $sql, $m);
        return max(array_merge([0], array_column($this->rows[$m[1]] ?? [], 'id')));
    }
    public function get_results($sql, $format) {
        $this->queries[] = $sql;
        $this->last_error = $this->fail ? 'sensitive database failure' : '';
        if ($this->fail) { return null; }
        if (strpos($sql, 'SHOW COLUMNS') === 0) {
            return array_map(static function ($f) { return ['Field' => $f]; }, ['id', 'ip', 'email', 'username', 'fingerprint', 'vid_hash', 'resource', 'notes']);
        }
        check(preg_match('/FROM (\w+) WHERE id > (\d+) AND id <= (\d+) ORDER BY id LIMIT 250/', $sql, $m), 'bounded indexed cursor query required');
        return array_slice(array_values(array_filter($this->rows[$m[1]], static function ($r) use ($m) { return $r['id'] > $m[2] && $r['id'] <= $m[3]; })), 0, 250);
    }
};
$GLOBALS['wpdb'] = wp_slimstat::$wpdb = $db;
$db->rows = ['site_slim_stats' => [], 'site_slim_stats_archive' => [
    ['id' => 3, 'ip' => '3405803785', 'email' => 'archive@example.test', 'resource' => '/?token=old-secret'],
]];
for ($i = 1; $i <= 251; $i++) {
    $db->rows['site_slim_stats'][] = ['id' => $i, 'ip' => '#hash#anonymous', 'email' => '', 'resource' => '/ordinary?page=2'];
}
$db->rows['site_slim_stats'][0] += ['username' => 'visitor', 'fingerprint' => 'browser-id', 'notes' => 'contact: person%2540example.test'];
$db->rows['site_slim_stats'][0]['ip'] = '203.0.113.9';
$db->rows['site_slim_stats'][1]['resource'] = '/?utm_campaign=person%40example.test';
$settings = wp_slimstat::$settings;
$rows = $db->rows;
check(StoredDataScan::state() === [], 'viewing the page must not start a scan');
$GLOBALS['allowed'] = false;
check(is_wp_error(StoredDataScan::advance(true)), 'report-only users must be denied');
check($db->queries === [] && $GLOBALS['transients'] === [], 'denial must not read or write');
$GLOBALS['allowed'] = true;
$first = StoredDataScan::advance(true);
check(!is_wp_error($first) && !$first['done'] && $first['tables']['slim_stats']['scanned'] === 250, 'first batch stops at 250');
$db->rows['site_slim_stats'][] = ['id' => 999, 'email' => 'later@example.test'];
$next = StoredDataScan::advance(false);
check($next['tables']['slim_stats']['scanned'] === 251, 'resume does not skip or duplicate records or chase new traffic');
for ($i = 0; !$next['done'] && $i < 5; $i++) { $next = StoredDataScan::advance(false); }
check($next['done'], 'both tables finish');
check($next['tables']['slim_stats_archive']['scanned'] === 1, 'archive included');
check($next['tables']['slim_stats']['counts'] === ['ip' => 1, 'account' => 1, 'identifiers' => 251, 'url' => 0, 'email_text' => 2], 'findings distinguish IPs, accounts, identifiers, URL keys and encoded emails');
check($next['tables']['slim_stats_archive']['counts']['url'] === 1, 'old sensitive URL found');
check($next['tables']['slim_stats_archive']['counts']['ip'] === 1, 'legacy integer IP recognized');
check(strpos(json_encode($GLOBALS['transients']), 'example.test') === false, 'no personal values in saved progress');
check(wp_slimstat::$settings === $settings && array_slice($db->rows['site_slim_stats'], 0, 251) === $rows['site_slim_stats'], 'scan changes neither tracking nor stored history');
$GLOBALS['user'] = 2;
check(StoredDataScan::state() === [], 'scan progress is private to the administrator');
check(is_wp_error(StoredDataScan::advance(false)), 'expired or absent progress must not pretend completion');
$GLOBALS['user'] = 1;
$db->fail = true;
$before = $GLOBALS['transients'];
check(is_wp_error(StoredDataScan::advance(true)), 'database failure must not report a clean scan');
check($before === $GLOBALS['transients'], 'failed restart keeps previous evidence');
echo "PASS: bounded stored-data scan, archive coverage, privacy, authorization, errors and unchanged settings/history\n";
