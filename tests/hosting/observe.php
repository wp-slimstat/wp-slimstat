<?php
/** Disposable MySQL 8 fixture. Record counters only, never SQL, headers or option values. */
if (!defined('SLIMSTAT_HOSTING_DISPOSABLE') || true !== SLIMSTAT_HOSTING_DISPOSABLE
    || !defined('SAVEQUERIES') || !SAVEQUERIES || 0 !== strpos(DB_NAME, 'tests_hosting_')
    || 0 !== strpos(DB_HOST, '127.0.0.1:')) {
    return;
}

// Loopback bypasses DB-IP entirely. Use a synthetic benchmark address for the missing-file path.
if ('cli-server' === PHP_SAPI) {
    $_SERVER['REMOTE_ADDR'] = '198.18.0.44';
}

// Run after the WordPress shutdown hooks, including deferred writes.
register_shutdown_function(static function () {
    global $wpdb;
    $connection = $wpdb->dbh;
    // The engine also sees direct mysqli writes and SQL prefixed with comments.
    $row = $connection->query("SELECT SUM(SUM_ROWS_EXAMINED) AS Rows_examined,
        SUM(SUM_CREATED_TMP_DISK_TABLES) AS Created_tmp_disk_tables,
        SUM(IF(EVENT_NAME REGEXP '^statement/sql/(insert|update|delete|replace|alter|create|drop|truncate|rename|load)', COUNT_STAR, 0)) AS writes
        FROM performance_schema.events_statements_summary_by_thread_by_event_name
        WHERE THREAD_ID = PS_CURRENT_THREAD_ID()")->fetch_assoc();
    $metrics = array_map('intval', $row);
    foreach ($connection->query("SHOW SESSION STATUS LIKE 'Handler_read_%'") as $status) {
        $metrics[$status['Variable_name']] = (int) $status['Value'];
    }
    $metrics['queries'] = count($wpdb->queries);
    $metrics['option_writes'] = $metrics['geoip_writes'] = $metrics['inserts'] = 0;
    foreach ($wpdb->queries as [$sql]) {
        if (preg_match('/^\s*(INSERT|REPLACE|UPDATE|DELETE)\b/i', $sql) && false !== stripos($sql, $wpdb->options)) {
            ++$metrics['option_writes'];
            if (false !== strpos($sql, 'slimstat_geoip_error')) {
                ++$metrics['geoip_writes'];
            }
        }
        if (preg_match('/^\s*INSERT\s+(?:IGNORE\s+)?INTO\s+`?wp_slim_stats`?\s/i', $sql)) {
            ++$metrics['inserts'];
        }
    }
    file_put_contents(dirname(ABSPATH) . '/metrics.json', json_encode($metrics), LOCK_EX);
});
