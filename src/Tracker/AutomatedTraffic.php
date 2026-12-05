<?php
namespace SlimStat\Tracker;

use SlimStat\Migration\MigrationService;
use SlimStat\Schema\Schema;

/** Opt-in rules for completed, automatically tracked server requests. */
final class AutomatedTraffic
{
    public const SETTINGS = ['automated_paths', 'automated_errors', 'automated_error_codes', 'automated_error_count', 'automated_error_window'];

    public static function readinessKey(): string
    {
        return 'slimstat_automated_' . md5(Acquisition::readinessKey());
    }

    public static function enabled(array $settings): bool
    {
        return '' !== trim((string) ($settings['automated_paths'] ?? '')) || 'on' === ($settings['automated_errors'] ?? 'off');
    }

    /** Bound both storage and work even when settings are supplied by an add-on. */
    public static function rules(array $settings): array
    {
        $paths = array_map('trim', preg_split('/[\r\n,]+/', (string) ($settings['automated_paths'] ?? ''), -1, PREG_SPLIT_NO_EMPTY));
        $paths = array_filter($paths, static function ($path) {
            return '' !== $path && '/' === $path[0] && strlen($path) <= 512;
        });
        $codes = preg_split('/[\s,]+/', (string) ($settings['automated_error_codes'] ?? '404'), -1, PREG_SPLIT_NO_EMPTY);
        $codes = array_values(array_unique(array_filter($codes, static function ($code) {
            return (bool) preg_match('/^[45][0-9]{2}$/D', $code);
        })));
        return [
            'paths' => implode(',', array_slice($paths, 0, 100)),
            'errors' => 'on' === ($settings['automated_errors'] ?? 'off'),
            'codes' => array_map('intval', $codes),
            'count' => max(2, min(1000, (int) ($settings['automated_error_count'] ?? 10))),
            'window' => max(1, min(3600, (int) ($settings['automated_error_window'] ?? 60))),
        ];
    }

    public static function matchesPath(string $uri, string $patterns): bool
    {
        $path = rawurldecode(explode('?', $uri, 2)[0]);
        foreach (explode(',', $patterns) as $pattern) {
            $pattern = trim($pattern);
            // Pass one parsed pattern: a decoded %2c is path data, not a list separator.
            if ('' !== $pattern && '/' === $pattern[0] && strlen($pattern) <= 512
                && Utils::isBlacklisted($path, [rawurldecode($pattern)])) {
                return true;
            }
        }
        return false;
    }

    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema identifiers come from the manifest/core prefix; all request values are bound. Locks and classification require current database state.
    /** Called only by the nonce/capability-protected settings save, never by tracking. */
    public static function prepare(): bool
    {
        if (MigrationService::migrationsDisabled()) {
            return false;
        }
        $db = \wp_slimstat::$wpdb ?? $GLOBALS['wpdb'];
        foreach (['slim_stats', 'slim_stats_archive'] as $suffix) {
            $table = Schema::tableName($suffix, $GLOBALS['wpdb']->prefix);
            if ('slim_stats_archive' === $suffix) {
                $exists = $db->get_var($db->prepare('SHOW TABLES LIKE %s', $db->esc_like($table)));
                if ($db->last_error) { return false; }
                if (!$exists) { continue; }
            }
            $index = $db->get_results("SHOW INDEX FROM {$table} WHERE Key_name = 'idx_ecommerce_visit'", ARRAY_A);
            if (!is_array($index) || $db->last_error || ($index && !Schema::indexMatches($index, 'visit_id, dt, id'))) {
                return false;
            }
            if (!$index && false === Schema::alterOnline($db, Schema::addIndexSql($suffix, 'idx_ecommerce_visit', $GLOBALS['wpdb']->prefix), false)) {
                return false;
            }
        }
        update_option(self::readinessKey(), '1', true);
        return true;
    }

    public static function schedule(int $id): void
    {
        // The marker is autoloaded; a never-enabled site must not query a missing option per pageview.
        if ('1' !== (wp_load_alloptions()[self::readinessKey()] ?? '0')) {
            return;
        }
        // The legacy resource helper already decodes URLs and converts literal plus signs to spaces.
        $uri = isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI'])
            ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        // Capture the server response after templates/redirects have set the final status.
        add_action('shutdown', static function () use ($id, $uri) {
            self::observe($id, $uri, (int) http_response_code(), time());
        }, PHP_INT_MAX);
    }

    /** Public for runtime qualification; IDs come from storage, never request parameters. */
    public static function observe(int $id, string $uri, int $status, int $now): void
    {
        $db = \wp_slimstat::$wpdb ?? $GLOBALS['wpdb'];
        $local = $GLOBALS['wpdb'];
        $table = Schema::tableName('slim_stats', $GLOBALS['wpdb']->prefix);
        $visit = (int) $db->get_var($db->prepare("SELECT visit_id FROM {$table} WHERE id = %d", $id));
        if (self::queryFailed($db)) { return; }
        if ($visit <= 0) { return; }

        $key = 'slimstat_automated_visit_' . md5(self::readinessKey() . ':' . $visit);
        // Serialize only the short counter/update section; normal page rendering stays parallel.
        if ('1' !== (string) $local->get_var($local->prepare('SELECT GET_LOCK(%s, 2)', $key))) {
            // A contended counter must not turn an already classified visit human again.
            $known = !empty(get_transient($key)['automated']);
            if (!$known) {
                $known = (bool) $db->get_var($db->prepare("SELECT id FROM {$table} FORCE INDEX (idx_ecommerce_visit) WHERE visit_id = %d AND browser_type = 1 LIMIT 1", $visit));
                if (self::queryFailed($db)) { return; }
            }
            if ($known) {
                $changed = $db->query($db->prepare("UPDATE {$table} SET browser_type = 1 WHERE id = %d AND visit_id = %d AND browser_type <> 1", $id, $visit));
                if (self::queryFailed($db)) { return; }
                if ($changed > 0) { \wp_slimstat::bump_data_version(); }
            }
            self::failure('Could not lock automated-traffic observations.');
            return;
        }
        try {
            $rules = self::rules(\wp_slimstat::$settings);
            $signature = md5(serialize($rules));
            $state = get_transient($key);
            $hadState = is_array($state);
            $state = is_array($state) ? $state : [];
            if (($state['rules'] ?? '') !== $signature) { $state['events'] = []; }
            if (empty($state['automated'])) {
                $automated = $db->get_var($db->prepare("SELECT id FROM {$table} FORCE INDEX (idx_ecommerce_visit) WHERE visit_id = %d AND browser_type = 1 LIMIT 1", $visit));
                if (self::queryFailed($db)) { return; }
                $state['automated'] = (bool) $automated || self::matchesPath($uri, $rules['paths']);
            }
            if (!$state['automated'] && $rules['errors'] && in_array($status, $rules['codes'], true)) {
                $events = ($state['rules'] ?? '') === $signature ? ($state['events'] ?? []) : [];
                // Observation time, not pageview time: concurrent responses can finish out of order.
                $events = array_values(array_filter($events, static function ($timestamp) use ($now, $rules) {
                    return $timestamp >= $now - $rules['window'];
                }));
                $events[] = $now;
                $state['events'] = array_slice($events, -$rules['count']);
                $state['automated'] = count($state['events']) >= $rules['count'];
            }
            $state['rules'] = $signature;
            if ($state['automated']) {
                $state['events'] = [];
                // Persist the decision before writes so a partial failure retries the entire visit.
                self::saveState($key, $state, $rules['window']);
                $tables = [$table];
                if (empty($state['complete'])) {
                    $archive = Schema::tableName('slim_stats_archive', $GLOBALS['wpdb']->prefix);
                    $exists = $db->get_var($db->prepare('SHOW TABLES LIKE %s', $db->esc_like($archive)));
                    if (self::queryFailed($db)) { return; }
                    if ($exists) { $tables[] = $archive; }
                }
                $changed = false;
                foreach ($tables as $target) {
                    $sql = empty($state['complete'])
                        ? $db->prepare("UPDATE {$target} FORCE INDEX (idx_ecommerce_visit) SET browser_type = 1 WHERE visit_id = %d AND browser_type <> 1", $visit)
                        : $db->prepare("UPDATE {$target} SET browser_type = 1 WHERE id = %d AND visit_id = %d AND browser_type <> 1", $id, $visit);
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both branches above bind all values with wpdb::prepare.
                    $result = $db->query($sql);
                    if (false === $result) {
                        if ($changed) { \wp_slimstat::bump_data_version(); }
                        self::failure($db->last_error);
                        return;
                    }
                    $changed = $changed || $result > 0;
                }
                if ($changed) { \wp_slimstat::bump_data_version(); }
                $state['complete'] = true;
            }
            if ($state['automated'] || !empty($state['events'])) {
                self::saveState($key, $state, $rules['window']);
            } elseif ($hadState) {
                delete_transient($key);
            }
        } finally {
            $local->get_var($local->prepare('SELECT RELEASE_LOCK(%s)', $key));
        }
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter

    private static function saveState(string $key, array $state, int $window): void
    {
        $ttl = max($window, (int) (\wp_slimstat::$settings['session_duration'] ?? 1800), 60);
        set_transient($key, $state, $ttl);
    }

    private static function failure(string $error): void
    {
        Utils::recordErrorDetail($error);
        Utils::logError(200);
    }

    /** @phpstan-impure Reads wpdb's error from the most recent query. */
    private static function queryFailed(\wpdb $db): bool
    {
        if ('' !== $db->last_error) {
            self::failure($db->last_error);
            return true;
        }
        return false;
    }
}
