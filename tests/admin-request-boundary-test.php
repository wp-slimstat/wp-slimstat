<?php
require __DIR__ . '/lib/source-scan.php';
function apply_filters($hook, $value) { return $value; }
function current_user_can($capability) { return $GLOBALS['allowed']; }
function is_network_admin() { return false; }
function wp_verify_nonce($nonce, $action) { return $nonce === 'valid'; }
function wp_unslash($value) { return stripslashes($value); }
class wp_slimstat { public static $bumps = 0; public static function bump_data_version() { ++self::$bumps; } public static $wpdb; public static $settings = ['capability_can_admin' => 'manage_options']; }
$GLOBALS['wpdb'] = new class {
    public $prefix = 'wp_', $queries = [];
    public $bound = [];
    public function esc_like($value) { return addcslashes($value, '_%\\'); }
    public function prepare($sql, $id) { if (is_array($id)) { $this->bound = $id; return $sql; } return str_replace('%d', (string) $id, $sql); }
    public function query($sql) {
        if (empty($GLOBALS['expect_delete']) || $sql !== 'DELETE FROM wp_slim_stats WHERE id = 1' || $this->queries !== []) {
            throw new RuntimeException('Deletion escaped the authorized, exact-id request');
        }
        $this->queries[] = $sql;
        echo "PASS: deletion rejects malformed and unauthorized requests; valid id remains bound\n";
        return 1;
    }
};
$body = slimstat_function_body(file_get_contents(dirname(__DIR__) . '/admin/index.php'), 'delete_pageview');
eval('class AdminRequest { public static function delete_pageview() {' . $body . '} }');
set_error_handler(static function ($severity, $message) { throw new RuntimeException($message); });
$GLOBALS['allowed'] = true;
foreach ([[], ['pageview_id' => ['1'], 'security' => 'valid'], ['pageview_id' => '1', 'security' => ['valid']], ['pageview_id' => '1', 'security' => 'bad'], ['pageview_id' => '1 OR 1=1', 'security' => 'valid']] as $post) {
    $_POST = $post; AdminRequest::delete_pageview();
}
if ($GLOBALS['wpdb']->queries !== []) { throw new RuntimeException('Malformed request deleted a pageview'); }
$GLOBALS['allowed'] = false;
$_POST = ['pageview_id' => '1', 'security' => 'valid']; AdminRequest::delete_pageview();
if ($GLOBALS['wpdb']->queries !== []) { throw new RuntimeException('Unauthorized request deleted a pageview'); }
function get_option($name) { return ['show_on_front' => 'page', 'page_on_front' => 1][$name] ?? false; }
function wp_parse_url($url) { return parse_url($url); }
function get_permalink($id) { return $GLOBALS['column_permalinks'][$id] ?? 'https://example.test/literal_%/post'; }
class wp_slimstat_db {
    public static $filters_normalized = ['misc' => ['limit_results' => 10]];
    public static function init($filters) {}
    public static function get_combined_where($where, ...$args) { return $where; }
    public static function get_results($sql) { return $GLOBALS['column_rows'] ?? []; }
}
$column = slimstat_function_body(file_get_contents(dirname(__DIR__) . '/admin/index.php'), 'init_data_for_column');
eval('class ColumnRequest { public static $data_for_column = []; public static function run() {' . $column . '} }');
$GLOBALS['wp_query'] = (object) ['posts' => [(object) ['ID' => 1]]];
wp_slimstat::$wpdb = $GLOBALS['wpdb'];
wp_slimstat::$settings += ['posts_column_day_interval' => 30, 'posts_column_pageviews' => 'on'];
ColumnRequest::run();
if (array_values($GLOBALS['wpdb']->bound) !== [1, '/literal_%/post', '/literal\\_\\%/post?%', '/literal\\_\\%/post#%', 1]) { throw new RuntimeException('Post column treats literal URL characters as LIKE wildcards'); }
echo "PASS: post-column resource boundaries bind literal URL metacharacters\n";

$GLOBALS['column_permalinks'] = [3 => 'https://example.test/?page_id=3', 3401 => 'https://example.test/?page_id=3401'];
$GLOBALS['wp_query']->posts = [(object) ['ID' => 3], (object) ['ID' => 3401]];
$GLOBALS['column_rows'] = [
    ['resource' => '/?page_id=3401', 'counthits' => 2],
    ['resource' => '/?page_id=3401&campaign=one', 'counthits' => 3],
    ['resource' => '/?page_id=3401#comments', 'counthits' => 4],
    ['resource' => '/?page_id=3401&campaign=one#comments', 'counthits' => 5],
    ['resource' => '/?page_id=34010', 'counthits' => 7],
    ['resource' => '/?page_id=34010#comments', 'counthits' => 11],
];
ColumnRequest::$data_for_column = [];
ColumnRequest::run();
if (array_values($GLOBALS['wpdb']->bound) !== ['/?page_id=3', '/?page\\_id=3&%', '/?page\\_id=3#%', '/?page_id=3401', '/?page\\_id=3401&%', '/?page\\_id=3401#%']) {
    throw new RuntimeException('Plain-permalink SQL includes other IDs before applying the result limit');
}
if (ColumnRequest::$data_for_column['count'] !== [3 => 0, 3401 => 14]) {
    throw new RuntimeException('Plain-permalink counts mix IDs sharing a numeric prefix');
}
echo "PASS: plain-permalink counts respect query-value boundaries and include extra parameters and fragments\n";

// A static front page and parent page must never consume another post's rows (#457).
foreach (['/', '/wordpress/'] as $root) {
    foreach (['?page_id=2', 'about/'] as $path) {
        $GLOBALS['column_permalinks'] = [1 => 'https://example.test' . $root, 2 => 'https://example.test' . $root . $path];
        $GLOBALS['column_rows'] = [
            ['resource' => $root, 'content_id' => 1, 'counthits' => 2],
            ['resource' => $root . '?campaign=one', 'content_id' => 1, 'counthits' => 3],
            ['resource' => $root . '#intro', 'content_id' => 1, 'counthits' => 5],
            ['resource' => $root . $path, 'content_id' => 2, 'counthits' => 7],
            ['resource' => $root . $path . (strpos($path, '?') === false ? '?' : '&') . 'campaign=one', 'content_id' => 2, 'counthits' => 11],
            ['resource' => $root . $path . '#intro', 'content_id' => 2, 'counthits' => 13],
            ['resource' => $root . 'about/team/', 'content_id' => 3, 'counthits' => 17],
            ['resource' => $root . '?page_id=999', 'content_id' => 999, 'counthits' => 19],
            ['resource' => '/other' . $root . $path, 'content_id' => 4, 'counthits' => 23],
        ];
        foreach ($GLOBALS['column_rows'] as &$row) { $row['front_page_hits'] = 1 === $row['content_id'] ? $row['counthits'] : 0; }
        unset($row);
        foreach ([[1, 2], [2, 1]] as $order) {
            $GLOBALS['wp_query']->posts = array_map(static function ($id) { return (object) ['ID' => $id]; }, $order);
            ColumnRequest::$data_for_column = [];
            ColumnRequest::run();
            if (ColumnRequest::$data_for_column['count'][1] !== 10 || ColumnRequest::$data_for_column['count'][2] !== 31) {
                throw new RuntimeException('Front/parent page overlaps another resource: ' . $root . $path . ' order ' . implode(',', $order));
            }
        }
    }
}
echo "PASS: front/parent pages count only their own resources in either order, including subdirectories and query/fragment variants\n";

// Execute real recursive cleanup against an owned tree containing a link to a canary.
$cleanup = slimstat_function_body(file_get_contents(dirname(__DIR__) . '/admin/index.php'), 'rmdir');
eval('class wp_slimstat_admin { public static function rmdir($path) {' . $cleanup . '} }');
$base = sys_get_temp_dir() . '/slimstat-cleanup-' . bin2hex(random_bytes(8));
mkdir($base, 0700); mkdir($base . '/owned'); mkdir($base . '/outside');
file_put_contents($base . '/outside/canary', 'preserve');
symlink($base . '/outside', $base . '/owned/link');
symlink($base . '/missing', $base . '/owned/dangling');
try {
    if (!wp_slimstat_admin::rmdir($base . '/owned') || is_dir($base . '/owned')) { throw new RuntimeException('Owned cleanup incomplete'); }
    if (!is_file($base . '/outside/canary') || file_get_contents($base . '/outside/canary') !== 'preserve') { throw new RuntimeException('Owned cleanup traversed outside symlink'); }
    echo "PASS: owned recursive cleanup preserves symlink targets and removes dangling links\n";
} finally {
    foreach (['owned/link', 'owned/dangling', 'outside/canary'] as $file) { if (is_file($base . '/' . $file) || is_link($base . '/' . $file)) { unlink($base . '/' . $file); } }
    foreach (['owned', 'outside', ''] as $dir) { if (is_dir($base . '/' . $dir)) { rmdir($base . '/' . $dir); } }
}
$GLOBALS['allowed'] = true;
$GLOBALS['expect_delete'] = true;
AdminRequest::delete_pageview();
throw new RuntimeException('Valid deletion did not terminate its AJAX response');
