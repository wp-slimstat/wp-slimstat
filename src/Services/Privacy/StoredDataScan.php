<?php
namespace SlimStat\Services\Privacy;

use SlimStat\Tracker\Storage;

/** Administrator-requested checks. Counts only; never edits visitor records or settings. */
final class StoredDataScan
{
    private const FIELDS = ['ip', 'other_ip', 'email', 'username', 'fingerprint', 'vid_hash', 'resource', 'referer', 'outbound_resource', 'notes', 'searchterms', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];
    private const COUNTS = ['ip' => 0, 'account' => 0, 'identifiers' => 0, 'url' => 0, 'email_text' => 0];

    private static function allowed(): bool
    {
        return current_user_can(is_network_admin() ? 'manage_network_options' : 'manage_options');
    }

    private static function key(): string
    {
        return 'slimstat_stored_scan_' . get_current_user_id();
    }

    public static function state(): array
    {
        if (!self::allowed()) { return []; }
        $state = get_transient(self::key());
        return is_array($state) ? $state : [];
    }

    /** One indexed batch per explicit request; the transient contains only counts and cursors. */
    public static function advance(bool $restart)
    {
        if (!self::allowed()) {
            return new \WP_Error('slimstat_scan_denied', __('Insufficient permissions.', 'wp-slimstat'));
        }
        $db = \wp_slimstat::$wpdb ?? $GLOBALS['wpdb'];
        $state = $restart ? [] : self::state();
        if (!$restart && !$state) {
            return new \WP_Error('slimstat_scan_expired', __('Scan progress expired. Start a new scan.', 'wp-slimstat'));
        }
        if (!$restart && $state['done']) { return $state; }
        try {
            if ($restart) {
                $state = ['started' => time(), 'done' => false, 'tables' => []];
                foreach (['slim_stats', 'slim_stats_archive'] as $suffix) {
                    $table = $GLOBALS['wpdb']->prefix . $suffix;
                    $exists = $db->get_var($db->prepare('SHOW TABLES LIKE %s', $db->esc_like($table)));
                    self::checkDatabase($db);
                    if (!$exists) {
                        if ('slim_stats' === $suffix) { throw new \RuntimeException(); }
                        continue;
                    }
                    // Internal table names, read from the same analytics connection as the tracker.
                    $columns = $db->get_results("SHOW COLUMNS FROM {$table}", ARRAY_A);
                    self::checkDatabase($db);
                    $columns = array_column((array) $columns, 'Field');
                    if (!in_array('id', $columns, true)) { throw new \RuntimeException(); }
                    $last = $db->get_var("SELECT MAX(id) FROM {$table}");
                    self::checkDatabase($db);
                    $state['tables'][$suffix] = [
                        'columns' => array_values(array_intersect(self::FIELDS, $columns)),
                        'end' => (int) $last, 'cursor' => 0, 'scanned' => 0, 'truncated' => 0,
                        'counts' => self::COUNTS, 'done' => false,
                    ];
                }
            }
            foreach (['slim_stats', 'slim_stats_archive'] as $suffix) {
                if (!isset($state['tables'][$suffix]) || $state['tables'][$suffix]['done']) { continue; }
                $scan = &$state['tables'][$suffix];
                $table = $GLOBALS['wpdb']->prefix . $suffix;
                $select = ['id'];
                $long = [];
                foreach (array_intersect(self::FIELDS, $scan['columns']) as $field) {
                    $select[] = "LEFT(`{$field}`, 4096) AS `{$field}`";
                    $long[] = "COALESCE(CHAR_LENGTH(`{$field}`), 0) > 4096";
                }
                $select[] = '(' . ($long ? implode(' OR ', $long) : '0') . ') AS truncated';
                // Keyset paging and an initial upper bound avoid OFFSET and chasing new traffic.
                $rows = $db->get_results($db->prepare(
                    'SELECT ' . implode(', ', $select) . " FROM {$table} WHERE id > %d AND id <= %d ORDER BY id LIMIT 250",
                    $scan['cursor'], $scan['end']
                ), ARRAY_A);
                self::checkDatabase($db);
                if (!is_array($rows)) { throw new \RuntimeException(); }
                foreach ($rows as $row) {
                    foreach (self::findings($row) as $kind => $found) { $scan['counts'][$kind] += (int) $found; }
                    $scan['scanned']++;
                    $scan['truncated'] += !empty($row['truncated']) ? 1 : 0;
                    $scan['cursor'] = (int) $row['id'];
                }
                $scan['done'] = count($rows) < 250 || $scan['cursor'] >= $scan['end'];
                unset($scan);
                break;
            }
            $state['done'] = !in_array(false, array_column($state['tables'], 'done'), true);
            $state['updated'] = microtime(true);
            if (!set_transient(self::key(), $state, DAY_IN_SECONDS)) { throw new \RuntimeException(); }
            return $state;
        } catch (\Throwable $error) {
            return new \WP_Error('slimstat_scan_failed', __('The stored-data scan could not finish this batch. No visitor data was changed. Try again.', 'wp-slimstat'));
        }
    }

    private static function checkDatabase($db): void
    {
        if ('' !== (string) $db->last_error) { throw new \RuntimeException(); }
    }

    private static function findings(array $row): array
    {
        $found = self::COUNTS;
        $found['identifiers'] = !empty($row['fingerprint']) || !empty($row['vid_hash']);
        foreach (['ip', 'other_ip'] as $field) {
            $ip = (string) ($row[$field] ?? '');
            if (filter_var($ip, FILTER_VALIDATE_IP) && !in_array($ip, ['0.0.0.0', '::'], true)) { $found['ip'] = 1; }
            // Legacy schemas stored IPv4 as an unsigned integer; hashes are not IP matches.
            if (ctype_digit($ip) && (float) $ip > 0 && (float) $ip <= 4294967295) { $found['ip'] = 1; }
            if (preg_match('/^(?:[a-f0-9]{32,64}|#hash#.+)$/i', $ip)) { $found['identifiers'] = 1; }
        }
        $found['account'] = !empty($row['email']) || !empty($row['username']);
        foreach (['resource', 'referer', 'outbound_resource'] as $field) {
            $value = (string) ($row[$field] ?? '');
            if (Storage::redactSensitiveUrl($value) !== $value) { $found['url'] = 1; }
        }
        foreach (array_diff(self::FIELDS, ['ip', 'other_ip', 'email', 'username', 'fingerprint', 'vid_hash']) as $field) {
            $value = rawurldecode(rawurldecode((string) ($row[$field] ?? '')));
            if (preg_match('/[a-z0-9.!#$%&\x27*+\/=?^_`{|}~-]+@[a-z0-9-]+(?:\.[a-z0-9-]+)+/i', $value)) { $found['email_text'] = 1; }
        }
        return $found;
    }
}
