<?php
/** Check delivered rows, age them out of the window, then seed history and two active sessions. */
global $wpdb;
if (!defined('WP_CLI') || !WP_CLI || !defined('SLIMSTAT_HOSTING_DISPOSABLE') || !SLIMSTAT_HOSTING_DISPOSABLE
    || !in_array(DB_NAME, ['tests_hosting_base', 'tests_hosting_head'], true) || 0 !== strpos(DB_HOST, '127.0.0.1:')) {
    throw new RuntimeException('Private hosting database required');
}
if (8 !== (int) $wpdb->get_var("SELECT COUNT(DISTINCT resource) FROM wp_slim_stats WHERE resource LIKE '%hosting=%'")
    || 8 !== (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_slim_stats')) {
    throw new RuntimeException('Expected exactly eight distinct tracked resources');
}
$now = wp_slimstat::now();
$old = $now - DAY_IN_SECONDS;
$digits = '(SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
    UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
if (8 !== $wpdb->query("UPDATE wp_slim_stats SET dt=$old, dt_out=$old")
    || 10000 !== $wpdb->query("INSERT INTO wp_slim_stats (visit_id, dt, resource, browser_type)
        SELECT 9, $old, '/old', 0 FROM $digits a CROSS JOIN $digits b CROSS JOIN $digits c CROSS JOIN $digits d")
    || 2 !== $wpdb->query("INSERT INTO wp_slim_stats (visit_id, dt, dt_out, resource, country, browser_type)
        VALUES (10, $now, $now, '/new', 'ca', 0), (11, $old, $now, '/long', 'gb', 0)")) {
    throw new RuntimeException('Could not seed live report: ' . $wpdb->last_error);
}
$wpdb->query('ANALYZE TABLE wp_slim_stats');
echo 'seeded';
