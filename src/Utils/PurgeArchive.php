<?php

namespace SlimStat\Utils;

// don't load directly.
if (! defined('ABSPATH')) {
    header('Status: 403 Forbidden');
    header('HTTP/1.1 403 Forbidden');
    exit;
}

/**
 * What the retention purge copies into the archive tables, and how it proves a row already
 * sitting there is the same row rather than a different one reusing its primary key.
 *
 * The purge archives with INSERT IGNORE and then deletes what it archived. IGNORE cannot
 * tell "already archived" — the interrupted-run replay it exists for — from "a DIFFERENT
 * row owns this primary key", because it reports both as a silent no-op. So the purge
 * probes for a mismatch first and refuses to delete through one.
 *
 * These column lists are the single source for the INSERT column list, its SELECT list and
 * that probe alike, so the guard cannot drift from the statement it protects. The drift is
 * not hypothetical: the guard was originally hand-written against three columns while the
 * INSERT copied thirty-three.
 *
 * @since 5.6.0
 */
class PurgeArchive
{
    /**
     * Columns copied into {prefix}slim_events_archive, keyed on event_id.
     *
     * @var string[]
     */
    public const EVENT_COLUMNS = ['event_id', 'type', 'event_description', 'notes', 'position', 'id', 'dt'];

    /**
     * Columns copied into {prefix}slim_stats_archive, keyed on id.
     *
     * @var string[]
     */
    public const STATS_COLUMNS = [
        'id', 'ip', 'other_ip', 'username', 'email', 'country', 'location', 'city', 'referer',
        'resource', 'searchterms', 'notes', 'visit_id', 'server_latency', 'page_performance',
        'browser', 'browser_version', 'browser_type', 'platform', 'language', 'fingerprint',
        'user_agent', 'resolution', 'screen_width', 'screen_height', 'content_type', 'category',
        'author', 'content_id', 'tz_offset', 'outbound_resource', 'dt_out', 'dt',
        // ADR-9 Layer 1's dimension key (F10/G3). Added here in the same change that declared
        // it on slim_stats, because the two lists diverging IS the defect this class guards:
        // the purge deletes the live row and the archive keeps a copy missing the column.
        // Caught by tests/purge-archive-order-test.php rather than by review — which is the
        // schema-diff gate C25 and C36 earned doing exactly what it was built for.
        'ua_id',
        // The cookieless identity (D68/P2), same rule as ua_id: added in the same change
        // that declared it on slim_stats. Retention applies to the identity exactly as it
        // applies to the row that carries it.
        'vid_hash',
        'traffic_channel', 'traffic_source', 'utm_source', 'utm_medium', 'utm_campaign',
        'utm_content', 'utm_term', 'utm_id',
    ];

    /**
     * Live table => the archive it is copied into, the columns copied, and the key they join on.
     *
     * The pairing lived at the call sites as four of six arguments, which made it possible to
     * hand STATS_COLUMNS to slim_events. It is stated once, here, beside the constants whose
     * own docblocks already say which archive they belong to.
     *
     * @var array<string,array{archive:string, columns:string[], key:string}>
     */
    private const ARCHIVE_PAIRS = [
        'slim_events' => [
            'archive' => 'slim_events_archive',
            'columns' => self::EVENT_COLUMNS,
            'key'     => 'event_id',
        ],
        'slim_stats' => [
            'archive' => 'slim_stats_archive',
            'columns' => self::STATS_COLUMNS,
            'key'     => 'id',
        ],
    ];

    /**
     * The declared columns that BOTH tables actually have, and what copying them would lose.
     *
     * THE ARCHIVE IS NOT RECONCILED, AND THAT IS DELIBERATE. `slim_stats_archive` is declared
     * `'like' => 'slim_stats', 'reconcile' => false` (Schema.php), and `Schema::ensure()` skips
     * non-reconciling tables entirely — so the archive is created once, with `CREATE TABLE ...
     * LIKE`, and then frozen at whatever `slim_stats` looked like on the day it was first made.
     * A fresh 6.0.0 install is born correct. An upgraded one is not.
     *
     * WHAT THAT COST. `ua_id` was added to STATS_COLUMNS in the same change that declared it on
     * `slim_stats`, which is the right rule. But the migration that adds the column adds it to
     * `slim_stats` only, and it is OPTIONAL, so `runAll()` skips it — meaning on an upgraded
     * install that took only the required migrations, NEITHER table has the column. The events
     * half of the purge then succeeded (EVENT_COLUMNS has no `ua_id`), the pageview probe raised
     * "Unknown column 'ua_id'", `probeForCollision()` correctly returned null, and the purge
     * refused to delete — every tick, forever. Events aged out. Pageviews never did. And the
     * degradation the admin saw blamed the utf8mb4 conversion, which had nothing to do with it.
     *
     * So the statement is built from what is on the tables at run time, not from what the
     * manifest wishes were there.
     *
     * FAIL-SAFE, NOT FAIL-EMPTY. `Schema::columnState()` reports an unreadable table as having no
     * columns at all — it cannot distinguish "no such table" from "cannot read it" — so
     * intersecting with that would empty the INSERT list and silently copy nothing. Falling back
     * to `$declared` instead reproduces exactly the old behaviour, which `probeForCollision()`
     * then catches as an error and refuses to delete through. The composition is what makes this
     * safe; neither half is safe alone.
     *
     * @param \wpdb  $db
     * @param string $prefix
     * @param string $liveSuffix One of ARCHIVE_PAIRS' keys.
     *
     * @return array{copy:string[], lost:string[], usable:bool}
     *         copy   columns present on both tables, in DECLARED order — the INSERT list and its
     *                SELECT list are built from this same array and must agree positionally
     *         lost   columns the LIVE table has and the archive does not — real fidelity loss.
     *                Absent from BOTH is not loss: there is nothing to copy, which is the
     *                ordinary upgraded-install case and must stay silent.
     *         usable false when the key itself is missing, so there is no statement to build
     *
     * @throws \InvalidArgumentException on a suffix that is not an archived table.
     */
    public static function copyableColumns($db, $prefix, $liveSuffix)
    {
        if (!isset(self::ARCHIVE_PAIRS[$liveSuffix])) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain exception diagnostics, not HTML output; presentation layers escape or JSON-encode caught messages.
            throw new \InvalidArgumentException(sprintf(
                "'%s' is not an archived table — this class knows: %s",
                $liveSuffix,
                implode(', ', array_keys(self::ARCHIVE_PAIRS))
            ));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        $pair     = self::ARCHIVE_PAIRS[$liveSuffix];
        $declared = $pair['columns'];

        $liveTypes    = [];
        $archiveTypes = [];
        $live         = self::presentColumns($db, $liveSuffix, $prefix, $declared, $liveTypes);
        $archive      = self::presentColumns($db, $pair['archive'], $prefix, $declared, $archiveTypes);

        // array_intersect keeps the FIRST array's order, so declared order survives both steps
        // even though the tables report their own.
        $onLive = array_intersect($declared, $live);
        $copy   = array_values(array_intersect($onLive, $archive));

        // Refuse columns where the archive table is strictly narrower than the live table
        // (e.g. a post-Phase-B archive paired with a pre-Phase-B wide live table) BEFORE
        // INSERT IGNORE can write a truncated row that permanently deadlocks sameRow().
        $copy = array_values(array_filter($copy, static function (string $column) use ($liveTypes, $archiveTypes, $pair): bool {
            $key = strtolower($column);
            if (
                isset($liveTypes[$key], $archiveTypes[$key])
                && '' !== $liveTypes[$key]
                && '' !== $archiveTypes[$key]
                && \SlimStat\Schema\Schema::isTypeWider($liveTypes[$key], $archiveTypes[$key], $column === $pair['key'])
            ) {
                return false;
            }
            return true;
        }));

        return [
            'copy'   => $copy,
            // Custom fields are not copied by this manifest and must never be discarded.
            'lost'   => array_values(array_diff($live, $copy)),
            'usable' => in_array($pair['key'], $copy, true),
        ];
    }

    /**
     * Declared columns one table actually has, falling back to the declaration when unreadable.
     *
     * @param string[]             $declared
     * @param array<string,string> $types Populated with lowercased column => MySQL Type when readable.
     *
     * @return string[]
     */
    private static function presentColumns($db, $suffix, $prefix, array $declared, array &$types = [])
    {
        $state = \SlimStat\Schema\Schema::columnState($db, $suffix, $prefix);
        $types = $state['types'] ?? [];

        // [] means "could not read it", not "it has no columns" — a readable table always
        // reports at least its key. Same test fact_column_present() uses.
        if ([] === $state['present']) {
            return $declared;
        }

        return array_merge($state['present'], $state['undeclared']);
    }

    /**
     * Run the collision probe, distinguishing "clean" from "could not tell".
     *
     * `$wpdb->get_var()` answers null both for "the query found nothing" and for "the
     * query failed", and the purge read that null as clean — then archived with
     * INSERT IGNORE and deleted what it believed it had archived.
     *
     * That is reachable today, not hypothetically. ConvertTablesToUtf8mb4 continues
     * past a table it could not convert ("three of four is better than none"), so an
     * install can sit with slim_stats on utf8mb4 and slim_stats_archive on utf8mb3.
     * sameRow() then compares 33 columns ACROSS those two tables, and two IMPLICIT
     * columns of different charsets raise ER_CANT_AGGREGATE_2COLLATIONS. The guard
     * answered "no collision" and the rows went. A half-completed migration
     * reintroducing the silent loss this guard exists to prevent.
     *
     * Errors are suppressed around the probe because it is a question, not a failure:
     * a mid-conversion install should get a recorded degradation and a skipped purge,
     * not a red admin on every page load.
     *
     * @param \wpdb   $db
     * @param string  $sql  Prepared-statement template.
     * @param array   $args Values for the template.
     * @return bool|null true = a different row owns the key, false = clean,
     *                   null = the probe could not run, so nothing may be deleted.
     */
    public static function probeForCollision($db, $sql, array $args = [])
    {
        $suppressed = $db->suppress_errors(true);
        $found      = $db->get_var($args === [] ? $sql : $db->prepare($sql, ...$args));
        $db->suppress_errors($suppressed);

        if ('' !== (string) $db->last_error) {
            return null;
        }

        return !empty($found);
    }

    /**
     * SQL asserting that the archived row aliased `a` IS the live row about to be archived.
     *
     * Byte-exact, NULL-safe equality: collations must not equate a different spelling,
     * accent or trailing space with the source. (`=` is never true for NULL and most of these
     * columns are nullable — `city` is 100% NULL on the reference dataset.) Compare every
     * copied column except the one already joined on.
     *
     * Anything narrower has false negatives, and each false negative is a live row that
     * INSERT IGNORE silently declined to copy and the DELETE then destroyed. Measured on
     * scratch tables: an archive row agreeing on only (id, dt, notes) passed a three-column
     * discriminator, live events went 1 -> 0, the archive kept the stale payload, and
     * nothing was recorded.
     *
     * @param string[] $columns    Every column the archive INSERT copies.
     * @param string   $key        The column already joined on — the only one skipped.
     * @param string   $live_alias Alias of the live table ('e' events, 's' pageviews).
     * @return string
     */
    public static function sameRow($columns, $key, $live_alias)
    {
        $tests = [];

        foreach ($columns as $column) {
            if ($column === $key) {
                continue;
            }

            $tests[] = sprintf('CAST(a.%s AS BINARY) <=> CAST(%s.%s AS BINARY)', $column, $live_alias, $column);
        }

        return implode(' AND ', $tests);
    }

    /**
     * Remove at most 500 events and 500 childless pageviews from one time window.
     * Exact keys bound every write. Equality is checked again inside each DELETE,
     * so a concurrent edit or a newly arrived child cannot be cascaded away unseen.
     * No transaction is opened or committed on the shared WordPress connection.
     *
     * @return array{stats:int,events:int,error:string}
     */
    public static function purgeBatch($db, string $prefix, int $from, int $to, bool $archive, array $eventColumns, array $statsColumns): array
    {
        $result = ['stats' => 0, 'events' => 0, 'error' => ''];
        $stats = $prefix . 'slim_stats';
        $events = $prefix . 'slim_events';
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core-prefix tables; bound dates; database keys validated as decimal strings before interpolation.
        try {
            foreach (['events', 'stats'] as $kind) {
                if ('events' === $kind) {
                    $table = $events; $alias = 'e'; $key = 'event_id'; $columns = $eventColumns;
                    // Bound both indexed age scans separately; OR across the join scanned
                    // retained history on every batch. UNION removes overlapping event keys.
                    $ids = $db->get_col($db->prepare(
                        "(SELECT e.event_id FROM {$events} e WHERE e.dt >= %d AND e.dt < %d LIMIT 500)
                         UNION
                         (SELECT e.event_id FROM {$stats} s STRAIGHT_JOIN {$events} e ON e.id = s.id
                          WHERE s.dt >= %d AND s.dt < %d LIMIT 500)
                         LIMIT 500", $from, $to, $from, $to
                    ));
                    $children = " LEFT JOIN {$stats} p ON p.id = e.id";
                    $childGuard = '';
                    $ageGuard = '(e.dt >= %d AND e.dt < %d) OR (p.dt >= %d AND p.dt < %d)';
                    $dates = [$from, $to, $from, $to];
                } else {
                    $table = $stats; $alias = 's'; $key = 'id'; $columns = $statsColumns;
                    $ids = $db->get_col($db->prepare(
                        "SELECT s.id FROM {$stats} s LEFT JOIN {$events} e ON e.id = s.id
                         WHERE s.dt >= %d AND s.dt < %d AND e.event_id IS NULL
                         LIMIT 500", $from, $to
                    ));
                    $children = " LEFT JOIN {$events} e ON e.id = s.id";
                    $childGuard = ' AND e.event_id IS NULL';
                    $ageGuard = 's.dt >= %d AND s.dt < %d';
                    $dates = [$from, $to];
                }
                if ('' !== (string) $db->last_error || !is_array($ids)) {
                    $result['error'] = 'Could not select retention rows: ' . $db->last_error;
                    return $result;
                }
                if (!$ids) { continue; }
                foreach ($ids as $id) {
                    if (!ctype_digit((string) $id) || strlen((string) $id) > 20) {
                        $result['error'] = 'Retention encountered an invalid primary key; no batch was deleted.';
                        return $result;
                    }
                }
                $keys = implode(', ', $ids);
                $archiveJoin = ''; $archiveGuard = '';
                if ($archive) {
                    $error = self::archiveBatch($db, $table, $alias, $key, $keys, $columns);
                    if ('' !== $error) { $result['error'] = $error; return $result; }
                    $archiveJoin = " INNER JOIN {$table}_archive a ON a.{$key} = {$alias}.{$key}";
                    $archiveGuard = ' AND (' . (self::sameRow($columns, $key, $alias) ?: '1=1') . ')';
                }
                if ('stats' === $kind) {
                    $hmError = self::preDrainHeatmapChildren($db, $prefix, $keys, $from, $to);
                    if ('' !== $hmError) { $result['error'] = $hmError; return $result; }
                }
                $deleted = $db->query($db->prepare("DELETE {$alias} FROM {$table} {$alias}{$archiveJoin}{$children}
                    WHERE {$alias}.{$key} IN ({$keys}){$archiveGuard}{$childGuard} AND ({$ageGuard})", ...$dates));
                if (false !== $deleted) { $result[$kind] += (int) $deleted; }
                if (false === $deleted || (int) $deleted !== count($ids)) {
                    $result['error'] = 'Retention stopped because the selected rows changed or could not be deleted: ' . $db->last_error;
                    return $result;
                }
            }
        } catch (\Throwable $error) {
            $result['error'] = $error->getMessage();
        }
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return $result;
    }

    /**
     * Pre-drain expired slim_heatmap children in bounded chunks so deleting 500 slim_stats
     * parents cannot cascade up to 100k child rows inside one InnoDB lock wait.
     *
     * @param mixed $db
     */
    private static function preDrainHeatmapChildren($db, string $prefix, string $keys, int $from, int $to): string
    {
        if (!class_exists(\SlimStat\Heatmap\Store::class) || !\SlimStat\Heatmap\Store::ready()) {
            return '';
        }

        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core-prefix table; caller validated decimal keys; dates bound via prepare().
        $heatmap    = $prefix . 'slim_heatmap';
        $suppressed = method_exists($db, 'suppress_errors') ? $db->suppress_errors(true) : null;
        $hmIds      = $db->get_col("SELECT DISTINCT id FROM {$heatmap} WHERE id IN ({$keys})");
        $hmError    = self::dbError($db);
        if (null !== $suppressed) {
            $db->suppress_errors($suppressed);
        }
        if ('' !== $hmError) {
            // A stale local slimstat_heatmap_state option (e.g. after switching to an
            // External DB without slim_heatmap) must never wedge slim_stats retention.
            if (!preg_match('/doesn\'t exist|no such table|\b1146\b/i', $hmError)) {
                return 'Could not inspect heatmap children before parent purge: ' . $hmError;
            }
            return '';
        }
        if (!is_array($hmIds) || !$hmIds) {
            return '';
        }

        $validHmIds = [];
        foreach ($hmIds as $hmId) {
            $hmIdStr = (string) $hmId;
            if (!ctype_digit($hmIdStr) || strlen($hmIdStr) > 20) {
                return 'Retention encountered an invalid heatmap parent key; no batch was deleted.';
            }
            $validHmIds[] = $hmIdStr;
        }
        $hmKeys = implode(', ', $validHmIds);
        do {
            $hmDeleted = $db->query($db->prepare("DELETE FROM {$heatmap} WHERE id IN ({$hmKeys}) AND dt >= %d AND dt < %d LIMIT 5000", $from, $to));
            $hmError   = self::dbError($db);
            if (false === $hmDeleted || '' !== $hmError) {
                return 'Could not pre-drain heatmap children before parent purge: ' . $hmError;
            }
        } while ((int) $hmDeleted >= 5000);
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        return '';
    }

    /**
     * Read $db->last_error without PHPStan narrowing across sequential queries.
     *
     * @param mixed $db
     * @phpstan-impure
     */
    private static function dbError($db): string
    {
        return is_object($db) ? (string) ($db->last_error ?? '') : '';
    }

    /** Copy exact keys and prove every copied value, including ignored/truncated writes. */
    private static function archiveBatch($db, string $table, string $alias, string $key, string $keys, array $columns): string
    {
        $same = self::sameRow($columns, $key, $alias) ?: '1=1';
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core-prefix tables and shared manifest-intersected columns; caller validates the database's decimal keys.
        $collision = self::probeForCollision($db,
            "SELECT 1 FROM {$table} {$alias} INNER JOIN {$table}_archive a ON a.{$key} = {$alias}.{$key}
             WHERE {$alias}.{$key} IN ({$keys}) AND NOT ({$same}) LIMIT 1"
        );
        if (null === $collision || $collision) {
            return 'Archive key collision or unreadable archive; original rows retained. ' . $db->last_error;
        }
        if (false === $db->query("INSERT IGNORE INTO {$table}_archive (" . implode(', ', $columns) . ")
            SELECT " . implode(', ', $columns) . " FROM {$table} WHERE {$key} IN ({$keys})")) {
            return 'Archive copy failed; original rows retained. ' . $db->last_error;
        }
        $missing = self::probeForCollision($db,
            "SELECT 1 FROM {$table} {$alias} LEFT JOIN {$table}_archive a ON a.{$key} = {$alias}.{$key}
             WHERE {$alias}.{$key} IN ({$keys}) AND (a.{$key} IS NULL OR NOT ({$same})) LIMIT 1"
        );
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return false === $missing ? '' : 'Archive verification failed; original rows retained. ' . $db->last_error;
    }

}
