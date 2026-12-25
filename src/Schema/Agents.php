<?php

namespace SlimStat\Schema;

use PDO;
use SlimStat\Utils\NetworkMerge;

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Browser texts, each stored once.
 *
 * The full text a browser sends is about 40 % of a pageview row, and a site sees the same few
 * hundred or thousand texts again and again. On the smaller layout the row holds an 8-byte key in
 * `agent_id` and slim_stats_agents holds the text. Nothing is shortened: `user_agent` stays, and
 * holds every text this table cannot take.
 *
 * Such a row has an empty `user_agent`, and that is what third-party SQL reading the column sees. Not
 * NULL: for each NULL the database copies the full 8 KB width of the column while it scans.
 */
final class Agents
{
    public const SUFFIX = 'slim_stats_agents';

    /** Longest time, in seconds, a text in use goes without a new `last_used`. */
    private const FRESH = 7 * 86400;

    /** @var array<string,array{db:object,usable:bool}> */
    private static $usable = [];

    /** Marks this analytics database, custom ones included, as storing texts this way. */
    public static function optionKey(): string
    {
        $db = self::db();
        return 'slimstat_agents_' . md5(($db->dbhost ?? '') . '|' . ($db->dbname ?? '') . '|' . $GLOBALS['wpdb']->prefix);
    }

    /** Admin path only: does this database have what storing a text once needs? */
    public static function sync(): void
    {
        $db     = self::db();
        $silent = $db->suppress_errors(true);
        $small  = Schema::isCompact($db, $GLOBALS['wpdb']->prefix);
        $db->suppress_errors($silent);
        if (null === $small) {
            return;
        }
        self::$usable = [];
        self::mark($small && self::usable($GLOBALS['wpdb']->prefix));
    }

    /**
     * Swap the browser text of a new pageview for its key.
     *
     * One read by primary key for a known text; a write only for a new text, or once a week for
     * one in use. Whatever goes wrong, the pageview keeps its text.
     *
     * @param array<string,mixed> $data Sanitized row.
     * @return array<string,mixed>
     */
    public static function pack(string $table, array $data): array
    {
        $text = $data['user_agent'] ?? '';
        // Not get_option(): a site without the marker would pay a query for it on every pageview.
        if (!is_string($text) || '' === $text || strlen($text) > 2048 || $table !== $GLOBALS['wpdb']->prefix . 'slim_stats'
            || '1' !== (wp_load_alloptions()[self::optionKey()] ?? '')) {
            return $data;
        }

        $db     = self::db();
        $agents = $GLOBALS['wpdb']->prefix . self::SUFFIX;
        $key    = substr(md5($text), 0, 16);
        $now    = max(time(), (int) ($data['dt'] ?? 0));
        $silent = $db->suppress_errors(true);
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal table name; every value is bound.
        $known  = $db->get_row($db->prepare("SELECT last_used, user_agent FROM `{$agents}` WHERE hash = UNHEX(%s)", $key));
        $error  = (string) $db->last_error;
        if ('' !== $error) {
            $stored = false;
        } elseif (!$known) {
            // Another request may add it first; then this one row keeps its own text.
            $stored = 1 === $db->query($db->prepare("INSERT IGNORE INTO `{$agents}` (hash, last_used, user_agent) VALUES (UNHEX(%s), %d, %s)", $key, $now, $text));
        } elseif ($known->user_agent !== $text) {
            $stored = false; // Two texts with one key.
        } else {
            // The daily clean-up removes old texts. Only a renewal that found its row may rely on it.
            $stored = (int) $known->last_used + self::FRESH >= $now
                || 1 === $db->query($db->prepare("UPDATE `{$agents}` SET last_used = %d WHERE hash = UNHEX(%s)", $now, $key));
        }
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
        $db->suppress_errors($silent);

        if ($stored) {
            $data['user_agent'] = '';
            $data['agent_id']   = $key;
        } elseif (preg_match("/doesn't exist|unknown column/i", $error)) {
            self::mark(false); // A restored older table must not cost a failing read on every pageview.
        }

        return $data;
    }

    /** SQL for the browser text of a pageview, with an alias such as `t1` or none. */
    public static function sql(string $alias = ''): string
    {
        $alias  = '' === $alias ? '' : rtrim($alias, '.') . '.';
        $prefix = $GLOBALS['wpdb']->prefix;
        $merged = NetworkMerge::isMerging();
        if ($merged && !has_filter('query', [self::class, 'resolve'])) {
            // The network view repeats this SQL for every site, and sites can differ.
            add_filter('query', [self::class, 'resolve']);
        }

        // `hash`, not `agent_id`, so an unqualified agent_id can only be the pageview's.
        return $merged || self::usable($prefix)
            ? "IF({$alias}agent_id IS NULL,{$alias}user_agent,(SELECT a.user_agent FROM {$prefix}" . self::SUFFIX . " a WHERE a.hash={$alias}agent_id))"
            : $alias . 'user_agent';
    }

    /** A pageview column as reports read it: the browser text through sql(), any other as it is. */
    public static function column(string $column, string $alias = ''): string
    {
        return 'user_agent' === $column ? self::sql($alias) : ('' === $alias ? '' : $alias . '.') . $column;
    }

    /** The same for a list of columns, where the text keeps its column name. */
    public static function select(string $column): string
    {
        $sql = self::column($column);
        return $sql === $column ? $column : $sql . ' AS ' . $column;
    }

    /**
     * SQL for a condition on the browser text of a pageview.
     *
     * Every stored text is tested once, not again for each pageview that has it. BETWEEN is true for every stored
     * hash: MySQL cannot tell how many rows IN (SELECT) keeps, takes all of them, and may then join the wrong table
     * first. With BETWEEN it guesses one row in nine, the same as for LIKE on the text itself.
     *
     * @param callable $test Gets a text column as SQL and returns the condition on it.
     */
    public static function where(callable $test, string $alias = ''): string
    {
        $prefix = $GLOBALS['wpdb']->prefix;
        if (NetworkMerge::isMerging() || !self::usable($prefix)) { // resolve() only knows sql().
            return $test(self::sql($alias));
        }

        $alias = '' === $alias ? '' : rtrim($alias, '.') . '.';
        return "(({$alias}agent_id IS NULL AND " . $test($alias . 'user_agent') . ") OR ({$alias}agent_id BETWEEN '' AND 0xFFFFFFFFFFFFFFFF"
            . " AND {$alias}agent_id IN (SELECT a.hash FROM {$prefix}" . self::SUFFIX . ' a WHERE ' . $test('a.user_agent') . ')))';
    }

    /** Take the lookup out again for each site in a network query that stores texts in the row. */
    public static function resolve($query)
    {
        if (!is_string($query) || false === strpos($query, self::SUFFIX . ' a WHERE a.hash=')) {
            return $query;
        }

        return preg_replace_callback(
            '/IF\((?:\w+\.)?agent_id IS NULL,((?:\w+\.)?user_agent),\(SELECT a\.user_agent FROM (\w*)' . self::SUFFIX . ' a WHERE a\.hash=(?:\w+\.)?agent_id\)\)/',
            static function (array $match): string {
                return self::usable($match[2]) ? $match[0] : $match[1];
            },
            $query
        ) ?? $query;
    }

    /**
     * Pageviews are deleted on request, so their texts may have no pageview left.
     *
     * Finding out reads every pageview. The clean-up does that later, not this request.
     *
     * With ids, call it before the deletion: only the texts of these pageviews are marked. Without,
     * call it after: every text is, except the ones that wait already. Starting those again would
     * keep an unused text for ever on a site that deletes something between every two clean-ups.
     *
     * @param int[]|string[] $ids Pageviews of $table.
     */
    public static function forget(string $table = '', array $ids = []): void
    {
        if (!self::usable($GLOBALS['wpdb']->prefix)) {
            return;
        }
        $db     = self::db();
        $agents = '`' . $GLOBALS['wpdb']->prefix . self::SUFFIX . '`';
        // phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal table names and integer ids.
        if (!$ids || false === $db->query("UPDATE {$agents} a JOIN `{$table}` s ON s.agent_id = a.hash AND s.id IN (" . implode(',', array_map('intval', $ids)) . ') SET a.last_used = 0')) {
            $db->query("UPDATE {$agents} SET last_used = 0 WHERE last_used > 1");
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    /**
     * Remove texts no pageview uses, live or archived. Runs with the scheduled clean-up.
     *
     * By age first: a text in use is renewed weekly, so one last used more than eight days before
     * the oldest pageview has none left. After a deletion on request (`last_used` 0) the texts wait
     * for the next run as 1, so a pageview being stored meanwhile renews its text, and only then
     * all pageviews are read for the ones still in use.
     */
    public static function purge(): void
    {
        $prefix = $GLOBALS['wpdb']->prefix;
        if (!self::usable($prefix)) {
            return;
        }
        $db     = self::db();
        $agents = '`' . $prefix . self::SUFFIX . '`';
        $rows   = [$prefix . 'slim_stats'];
        // A failed read must never look like a text that nobody uses.
        if ($db->get_var($db->prepare('SHOW TABLES LIKE %s', $db->esc_like($prefix . 'slim_stats_archive')))) {
            $rows[] = $prefix . 'slim_stats_archive';
        } elseif ('' !== (string) $db->last_error) {
            return;
        }

        // phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal table names; every value is bound or a fixed number.
        $oldest = time();
        foreach ($rows as $table) {
            $first = $db->get_var("SELECT COALESCE(MIN(dt), {$oldest}) FROM `{$table}`");
            if (null === $first) {
                return;
            }
            $oldest = min($oldest, (int) $first);
        }
        $db->query($db->prepare("DELETE FROM {$agents} WHERE last_used > 1 AND last_used < %d", max(0, $oldest - self::FRESH - 86400)));

        $waiting = (array) $db->get_col("SELECT HEX(hash) FROM {$agents} WHERE last_used = 1");
        if ($waiting) {
            $used = [];
            foreach ($rows as $table) {
                if (false === $db->query("SELECT DISTINCT HEX(s.agent_id) FROM `{$table}` s JOIN {$agents} a ON a.hash = s.agent_id AND a.last_used = 1")) {
                    return;
                }
                $used = array_merge($used, (array) $db->get_col());
            }
            $renew = $db->prepare("UPDATE {$agents} SET last_used = %d", time());
            foreach ([[$renew, array_intersect($waiting, $used)], ["DELETE FROM {$agents}", array_diff($waiting, $used)]] as [$sql, $keys]) {
                foreach (array_chunk($keys, 500) as $some) {
                    $db->query("{$sql} WHERE hash IN (UNHEX('" . implode("'),UNHEX('", $some) . "')) AND last_used = 1");
                }
            }
        }
        $db->query("UPDATE {$agents} SET last_used = 1 WHERE last_used = 0");
        // phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    /**
     * One step of moving the texts of existing pageviews into the table, or back into the rows.
     *
     * In place, before a layout change copies the tables: the copy is smaller, and every report
     * works between two steps. A row gives up its text only in the statement that finds the same
     * bytes in the other table, so an interruption at any point loses nothing.
     *
     * @param bool  $store Into the table, or back.
     * @param array $at    Progress: table int, after int, rows int, total int. Empty to begin.
     * @return array Progress with `done`.
     */
    public static function move(PDO $db, string $prefix, bool $store, array $at, int $limit): array
    {
        $agents = "`{$prefix}" . self::SUFFIX . '`';
        $exists = $db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $has    = static function (string $suffix, string $column) use ($exists, $prefix): bool {
            $exists->execute([$prefix . $suffix, $column]);
            return $exists->fetchColumn() > 0;
        };
        // The archive first: the clean-up must never find a column there is no place for.
        $tables = array_values(array_filter(['slim_stats_archive', 'slim_stats'], static function (string $suffix) use ($has): bool {
            return $has($suffix, 'user_agent');
        }));

        if (!$at) {
            if ($store) {
                $text = $db->prepare("SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'user_agent'");
                $text->execute([$prefix . 'slim_stats']);
                $db->exec(Schema::createTableSql(self::SUFFIX, $prefix, (string) $text->fetchColumn()));
                foreach ($tables as $suffix) {
                    if (!$has($suffix, 'agent_id')) {
                        $db->exec(Schema::addAgentColumnSql($suffix, $prefix));
                    }
                }
            }
            self::$usable = [];
            self::mark($store);
            $total = 0;
            foreach ($tables as $suffix) {
                $total += (int) $db->query('SELECT TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $db->quote($prefix . $suffix))->fetchColumn();
            }
            // Nothing to bring back on a site that never stored a text this way.
            return ['table' => 0, 'after' => 0, 'rows' => 0, 'total' => $total, 'done' => !$store && !($has(self::SUFFIX, 'hash') && $has('slim_stats', 'agent_id'))];
        }

        $suffix = $tables[$at['table']] ?? null;
        if (null === $suffix || !$has($suffix, 'agent_id')) {
            return ['table' => $at['table'] + 1, 'after' => 0, 'done' => $at['table'] + 1 >= count($tables)] + $at;
        }
        $table = "`{$prefix}{$suffix}`";
        $limit = max(1, $limit);
        [$last, $found] = $db->query("SELECT MAX(id), COUNT(*) FROM (SELECT id FROM {$table} WHERE id > " . (int) $at['after'] . " ORDER BY id LIMIT {$limit}) batch")->fetch(PDO::FETCH_NUM);
        // A part-filled batch is the end: waiting for an empty one would chase new visitors for ever.
        $next = $found < $limit
            ? ['table' => $at['table'] + 1, 'after' => 0, 'done' => $at['table'] + 1 >= count($tables)]
            : ['after' => (int) $last, 'done' => false];
        if (!$found) {
            return $next + $at;
        }
        $range = 's.id > ' . (int) $at['after'] . ' AND s.id <= ' . (int) $last;
        // The key pack() makes in PHP: from the bytes of the text as utf8mb4.
        $key   = 'UNHEX(LEFT(MD5(CONVERT(s.user_agent USING utf8mb4)),16))';
        if ($store) {
            // 0 and 1 mean "in use?" to the clean-up, so a stored text starts at 2.
            $db->exec("INSERT INTO {$agents} (hash, last_used, user_agent)
                SELECT {$key} AS text_key, GREATEST(2, MAX(COALESCE(s.dt, UNIX_TIMESTAMP()))) AS seen, MIN(s.user_agent) FROM {$table} s
                WHERE {$range} AND s.agent_id IS NULL AND s.user_agent <> '' GROUP BY text_key
                ON DUPLICATE KEY UPDATE last_used = GREATEST(last_used, VALUES(last_used))");
            $db->exec("UPDATE {$table} s JOIN {$agents} a ON a.hash = {$key} AND CAST(a.user_agent AS BINARY) = CAST(s.user_agent AS BINARY)
                SET s.agent_id = a.hash, s.user_agent = '' WHERE {$range} AND s.agent_id IS NULL AND s.user_agent <> ''");
        } else {
            $db->exec("UPDATE {$table} s JOIN {$agents} a ON a.hash = s.agent_id SET s.user_agent = a.user_agent, s.agent_id = NULL WHERE {$range}");
        }

        return $next + ['rows' => $at['rows'] + $found] + $at;
    }

    /** Can this site's texts be read from the table? Asked once per request and database. */
    private static function usable(string $prefix): bool
    {
        $db  = self::db();
        $key = spl_object_hash($db) . ':' . $prefix;
        if (!isset(self::$usable[$key])) {
            $silent = $db->suppress_errors(true);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal table names, no values; reads the schema as it is now.
            $usable = false !== $db->query("SELECT s.agent_id FROM `{$prefix}slim_stats` s JOIN `{$prefix}" . self::SUFFIX . '` a ON a.hash = s.agent_id LIMIT 0');
            $db->suppress_errors($silent);
            // The handle is kept so its hash cannot be reused for another connection.
            self::$usable[$key] = ['db' => $db, 'usable' => $usable];
        }

        return self::$usable[$key]['usable'];
    }

    /** Tell the tracker whether to store texts this way. */
    public static function mark(bool $on): void
    {
        update_option(self::optionKey(), $on ? '1' : '0', true);
    }

    private static function db()
    {
        return \wp_slimstat::$wpdb ?? $GLOBALS['wpdb'];
    }
}
