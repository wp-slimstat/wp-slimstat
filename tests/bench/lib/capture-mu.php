<?php
// Installed only in the explicitly disposable benchmark. Preserve native read settings.
if (defined('WP_CLI') && WP_CLI && getenv('SLIMSTAT_CAPTURE_READONLY') === '1') {
    if (!defined('SLIMSTAT_E2E_TESTING') || !SLIMSTAT_E2E_TESTING || DB_NAME !== 'wordpress') {
        throw new RuntimeException('Capture guard requires disposable WordPress');
    }
    add_action('plugins_loaded', static function () {
        wp_slimstat::$settings['is_tracking'] = 'on';
        wp_slimstat::$is_programmatic_tracking = true;
    }, -10000);
    // Transient/cache writes remain native; writes to any retained analytics/projection row fail.
    add_filter('query', static function ($sql) {
        if (preg_match('/^\s*(?:\/\*.*?\*\/\s*)*(?:INSERT|UPDATE|REPLACE|DELETE|TRUNCATE|ALTER|DROP|CREATE)\b/is', $sql)
            && preg_match('/\b' . preg_quote($GLOBALS['wpdb']->prefix, '/') . 'slim_(?:stats|events|heatmap|form|ecommerce)[a-z_]*\b/i', $sql)) {
            throw new RuntimeException('Native report capture attempted a corpus write');
        }
        return $sql;
    }, PHP_INT_MAX);
}
