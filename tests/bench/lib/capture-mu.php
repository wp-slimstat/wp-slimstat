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
        $prefix = preg_quote($GLOBALS['wpdb']->prefix, '/');
        $temporary = $prefix . 'slim_funnel_(?:read|write)';
        $statement = trim($sql);
        // Permit only the native session-temporary funnel statements, unchanged.
        // Refuse delimiters/comments in this exception instead of parsing SQL.
        $plain = !preg_match('/[;#]|\/\*|--/', $statement);
        if ($plain && (
            preg_match('/\ACREATE\s+TEMPORARY\s+TABLE\s+' . $temporary
                . '\s+\(KEY\(vid\)\)\s+AS\s+SELECT\s.+\z/is', $statement)
            || preg_match('/\ADROP\s+TEMPORARY\s+TABLE\s+IF\s+EXISTS\s+'
                . $temporary . '\z/i', $statement)
        )) {
            return $sql;
        }
        // Older Funnels rename the session-temporary write table between steps.
        // Inspect the actual connection: remembering an attempted CREATE would
        // also admit a persistent lookalike after a failed CREATE.
        if ($plain && preg_match('/\AALTER\s+TABLE\s+(' . $prefix
            . 'slim_funnel_write)\s+RENAME\s+TO\s+' . $prefix . 'slim_funnel_read\z/i', $statement, $rename)) {
            $definition = $GLOBALS['wpdb']->get_row('SHOW CREATE TABLE `' . $rename[1] . '`', ARRAY_N);
            if (is_array($definition) && count($definition) === 2
                && $definition[0] === $rename[1]
                && preg_match('/\ACREATE\s+TEMPORARY\s+TABLE\s+`'
                    . preg_quote($rename[1], '/') . '`\s/i', $definition[1])) {
                return $sql;
            }
        }
        // Any retained analytics mention still blocks joined/multi-target writes.
        // Include dictionaries/archives and persistent lookalike funnel targets.
        $analytics = preg_match('/\b' . $prefix . 'slim_[a-z0-9_]+\b/i', $sql);
        $mutation = preg_match('/^\s*(?:\/\*.*?\*\/\s*)*'
            . '(?:INSERT|UPDATE|REPLACE|DELETE|TRUNCATE|ALTER|DROP|CREATE|RENAME|LOAD|WITH)\b/is', $sql);
        if ($analytics && ($mutation || strpos($sql, '/*!') !== false)) {
            throw new RuntimeException('Native report capture attempted a corpus write');
        }
        return $sql;
    }, PHP_INT_MAX);
}
