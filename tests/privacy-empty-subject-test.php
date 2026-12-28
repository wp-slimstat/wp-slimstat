<?php
/** Invalid native privacy subjects must never select or erase anonymous visitors. */
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') { http_response_code(403); exit(1); }
function __($s, $domain = '') { return $s; }
function is_email($s) { return filter_var($s, FILTER_VALIDATE_EMAIL); }
class wp_slimstat { public static $wpdb; }
class WP_Error {}
function is_wp_error($value) { return $value instanceof WP_Error; }
$GLOBALS['wpdb'] = wp_slimstat::$wpdb = new class {
    public $prefix = 'test_';
    public function __call($method, $args) { throw new RuntimeException('Invalid privacy subject reached database: ' . $method); }
};
require __DIR__ . '/../src/Services/Privacy/DataExporter.php';
require __DIR__ . '/../src/Services/Privacy/DataEraser.php';
require __DIR__ . '/../src/Heatmap/Store.php';
require __DIR__ . '/../src/Ecommerce/Integration.php';
$exporters = [
    [\SlimStat\Services\Privacy\DataExporter::class, 'exportPageviews'],
    [\SlimStat\Services\Privacy\DataExporter::class, 'exportEvents'],
    [\SlimStat\Heatmap\Store::class, 'exportPersonalData'],
    [\SlimStat\Ecommerce\Integration::class, 'exportPersonalData'],
];
$erasers = [
    [\SlimStat\Services\Privacy\DataEraser::class, 'erasePageviews'],
    [\SlimStat\Services\Privacy\DataEraser::class, 'eraseEvents'],
    [\SlimStat\Heatmap\Store::class, 'erase'],
    [\SlimStat\Ecommerce\Integration::class, 'erase'],
];
foreach (['', ' ', null, false, 0, [], ['person@example.test'], 'not-an-email'] as $subject) {
    foreach ($exporters as $callback) {
        if ($callback($subject) !== ['data' => [], 'done' => true]) { throw new RuntimeException('Invalid subject exported data'); }
    }
    foreach ($erasers as $callback) {
        if ($callback($subject) !== ['items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true]) { throw new RuntimeException('Invalid subject changed data'); }
    }
}
echo "PASS: all eight Free privacy callbacks refuse invalid email subjects without database access\n";
