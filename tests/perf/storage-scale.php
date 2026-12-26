<?php
declare(strict_types=1);
// The real conversion engine and retention purge, one command per call, for storage-scale.py and
// storage-rehearsal.py. Run only through those: they start a database server of their own.
//
//   php storage-scale.php preflight|start [standard]
//   php storage-scale.php run <phase,...> <seconds>      advance like the scheduled task until a phase
//   php storage-scale.php rollback|cleanup|cancel|status
//   php storage-scale.php purge <cutoff>                 the plugin's retention, archive on
//   php storage-scale.php repair                         what a person does after a stopped step
//   php storage-scale.php watch <phase> <fraction> [intent [attempts]]   wait until the journal shows it
//   php storage-scale.php hold mdl|journal               hold a lock until a line arrives on stdin
//   php storage-scale.php write <per-second> <seconds> <mirror|-> <first-dt> <old-max-id> <seed>
//   php storage-scale.php read <per-second> <seconds> <from-dt> <to-dt>
//
// SLIMSTAT_SCALE_CLOCK_OFFSET moves the engine clock forward (cleanup after the rollback window).
// SLIMSTAT_SCALE_USER connects as that user (password "disposable") instead of root.
// SLIMSTAT_SCALE_AVAILABLE passes measured free bytes to preflight, as the settings page does.
// SLIMSTAT_SCALE_STOP names a file whose existence ends write/read early.
// SLIMSTAT_SCALE_MARK names the file that holds the "browser texts have a table" option.
require dirname(__DIR__) . '/Integration/compact-migration-lib.php';
define('ABSPATH', __DIR__); // PurgeArchive refuses to load outside WordPress.
require_once dirname(__DIR__, 2) . '/src/Utils/PurgeArchive.php';
use SlimStat\StorageOptimization\MigrationEngine;

/** The four wpdb methods purgeBatch() calls, over PDO; errors land in last_error like wpdb. */
final class ScaleWpdb {
    public $last_error = '';
    private $db;
    private $quiet = false;
    public function __construct(PDO $db) { $this->db = $db; }
    public function prepare(string $sql, ...$args): string {
        return preg_replace_callback('/%d/', static function () use (&$args): string { return (string) (int) array_shift($args); }, $sql);
    }
    public function suppress_errors(bool $quiet = true): bool { $old = $this->quiet; $this->quiet = $quiet; return $old; }
    private function run(string $sql) {
        $this->last_error = '';
        try { return $this->db->query($sql); } catch (PDOException $e) { $this->last_error = $e->getMessage(); return false; }
    }
    public function get_col(string $sql): array { $r = $this->run($sql); return $r ? $r->fetchAll(PDO::FETCH_COLUMN, 0) : []; }
    public function get_var(string $sql) { $r = $this->run($sql); $v = $r ? $r->fetchColumn() : false; return false === $v ? null : $v; }
    public function query(string $sql) { $r = $this->run($sql); return $r ? $r->rowCount() : false; }
}

function out(array $row): void { echo json_encode(['t' => round(microtime(true), 3)] + $row), "\n"; }
function engineNow(): array {
    $offset = (int) getenv('SLIMSTAT_SCALE_CLOCK_OFFSET');
    $db = connect(getenv('SLIMSTAT_SCALE_USER') ?: 'root');
    return [$db, slimstatEngine($db, 'wp_', static function () use ($offset): int { return time() + $offset; })];
}
function stopped(): bool { $f = getenv('SLIMSTAT_SCALE_STOP'); return $f && file_exists($f); }
function percentiles(array $ms): array {
    sort($ms);
    $at = static function (float $p) use ($ms): ?float { return $ms ? round($ms[min(count($ms) - 1, (int) floor($p * count($ms)))], 1) : null; };
    return ['n' => count($ms), 'p50' => $at(.5), 'p95' => $at(.95), 'p99' => $at(.99), 'max' => $ms ? round(end($ms), 1) : null];
}
/**
 * Tracking or report traffic at a fixed rate; one JSON line per 10 s and a summary.
 * $work returns true when it ran; a PDOException ends that unit and is counted by its MySQL code.
 */
function paced(string $role, float $rate, float $seconds, callable $work, array &$totals): int {
    $db = null;
    $end = microtime(true) + $seconds;
    $next = microtime(true);
    $window = [];
    $errors = [];
    $report = microtime(true) + 10;
    while (microtime(true) < $end && !stopped()) {
        $next += 1 / $rate;
        $started = microtime(true);
        try {
            $db = $db ?? connect(getenv('SLIMSTAT_SCALE_USER') ?: 'root');
            $work($db);
            $window[] = (microtime(true) - $started) * 1000;
        } catch (PDOException $e) {
            $code = (string) ($e->errorInfo[1] ?? $e->getCode());
            $errors[$code] = ($errors[$code] ?? 0) + 1;
            $totals['errors'][$code] = ($totals['errors'][$code] ?? 0) + 1;
            try { if ($db && $db->inTransaction()) { $db->rollBack(); } } catch (Throwable $ignored) { $db = null; }
            if (in_array((int) $code, [1053, 1927, 2002, 2006, 2013], true) || !$db) { $db = null; usleep(500000); $next = microtime(true); }
        }
        if (microtime(true) >= $report) {
            out(['role' => $role, 'ok' => count($window), 'errors' => $errors] + percentiles($window));
            $totals['latency'] = array_merge($totals['latency'] ?? [], $window);
            [$window, $errors, $report] = [[], [], $report + 10];
        }
        $sleep = $next - microtime(true);
        if ($sleep > 0) { usleep((int) ($sleep * 1e6)); }
    }
    $totals['latency'] = array_merge($totals['latency'] ?? [], $window);
    $all = $totals['latency'];
    unset($totals['latency']);
    out(['role' => $role, 'summary' => $totals + percentiles($all)]);
    return 0;
}
function brief(array $s): array {
    return array_intersect_key($s, array_flip(['phase', 'attempts', 'intent', 'last_error', 'batch', 'completed_rows', 'verified_rows', 'total_rows', 'cancelled_for']));
}
/** Like SiteStorage::run() under repeated cron ticks: an error ends the tick, the next one reconnects. */
function runUntil(array $phases, float $seconds): int {
    $end = microtime(true) + $seconds;
    $last = null;
    while (microtime(true) < $end) {
        try {
            [, $engine] = engineNow();
            while (microtime(true) < $end) {
                $s = $engine->advance();
                if ($s['phase'] !== $last) { out(['phase' => $s['phase']] + brief($s)); $last = $s['phase']; }
                if (in_array($s['phase'], $phases, true)) { return 0; }
                if (null !== ($s['intent'] ?? null) && $s['attempts'] >= MigrationEngine::ATTEMPTS) { out(['stopped' => brief($s)]); return 3; }
            }
        } catch (Throwable $e) {
            out(['error' => get_class($e) . ': ' . $e->getMessage(), 'code' => $e->getCode()]);
            $last = null;
            sleep(1);
        }
    }
    return 2;
}

$command = $argv[1] ?? '';
switch ($command) {
    case 'preflight':
    case 'start':
        [, $engine] = engineNow();
        $evidence = evidence((($argv[2] ?? '') === 'standard' ? ['standard' => true] : [])
            + (false === getenv('SLIMSTAT_SCALE_AVAILABLE') ? [] : ['available_bytes' => (int) getenv('SLIMSTAT_SCALE_AVAILABLE')]));
        out(['preflight' => $engine->preflight($evidence)]);
        if ('start' === $command) { out(brief($engine->start($evidence))); }
        exit(0);
    case 'run':
        exit(runUntil(explode(',', $argv[2]), (float) $argv[3]));
    case 'rollback':
    case 'cleanup':
    case 'cancel':
        [, $engine] = engineNow();
        out(brief($engine->$command()));
        exit(runUntil(['rolled_back', 'complete', 'cancelled', 'active'], (float) ($argv[2] ?? 86400)));
    case 'status':
    case 'repair':
        [, $engine] = engineNow();
        out(brief($engine->$command()));
        exit(0);
    case 'watch':
        // Polls the journal row every 20 ms, through restarts of the server. Exit 4: the run went past it.
        [$phase, $fraction, $intent, $attempts] = [$argv[2], (float) $argv[3], $argv[4] ?? '', (int) ($argv[5] ?? 0)];
        $forward = ['preparing', 'copying', 'verifying', 'cutting_over', 'active'];
        $db = null;
        for ($end = microtime(true) + 86400; microtime(true) < $end; usleep(20000)) {
            try {
                $db = $db ?? connect();
                $s = json_decode((string) $db->query('SELECT state FROM wp_slim_storage_journal WHERE id=1')->fetchColumn(), true) ?: [];
                $cp = $s['checkpoint'] ?? [];
                $done = (int) ($cp['verifying' === ($s['phase'] ?? '') ? 'verified_rows' : 'completed_rows'] ?? 0);
                if ($phase === ($s['phase'] ?? '') && $done >= $fraction * ($cp['total_rows'] ?? 0)
                    && ('' === $intent || $intent === ($s['intent'] ?? '')) && ($s['attempts'] ?? 0) >= $attempts) {
                    out(['seen' => brief($s), 'rows' => $done, 'total_rows' => $cp['total_rows'] ?? null]);
                    exit(0);
                }
                $at = array_search($s['phase'] ?? '', $forward, true);
                if (in_array($s['phase'] ?? '', ['cancelled', 'complete', 'rolled_back'], true) || (false !== $at && $at > array_search($phase, $forward, true))) {
                    out(['passed' => brief($s)]);
                    exit(4);
                }
            } catch (Throwable $e) {
                $db = null;
                usleep(200000);
            }
        }
        exit(2);
    case 'hold':
        $db = connect();
        $db->beginTransaction();
        $db->query('mdl' === $argv[2] ? 'SELECT id FROM wp_slim_stats LIMIT 1' : 'SELECT state FROM wp_slim_storage_journal WHERE id=1 FOR UPDATE')->fetchAll();
        out(['held' => $argv[2]]);
        fgets(STDIN);
        $db->commit();
        out(['released' => $argv[2]]);
        exit(0);
    case 'write':
        // One tracked pageview per unit, written to the site and to the mirror in one transaction, so
        // the mirror is the pre-run copy plus exactly the committed traffic. Old rows get the updates
        // and privacy erasures (cascading to events and heatmap) that capture must carry. Mirror "-": site only.
        [, , $rate, $seconds, $mirror, $dt, $oldMax, $seed] = $argv;
        mt_srand((int) $seed);
        $dt = (int) $dt;
        $started = time();
        $totals = ['pageviews' => 0, 'events' => 0, 'heatmap' => 0, 'orders' => 0, 'updated' => 0, 'erased' => 0, 'in_doubt' => 0];
        $previous = 0;
        $attempt = 0; // Every attempt its own fingerprint: a commit lost in doubt and then retried shows up twice.
        $cols = 'ip,country,referer,resource,visit_id,browser,browser_version,browser_type,platform,language,fingerprint,user_agent,screen_width,screen_height,content_type,content_id,server_latency,page_performance,dt_out,dt';
        $marks = implode(',', array_fill(0, 20, '?'));
        $targets = '-' === $mirror ? [''] : ['', "`$mirror`."];
        $unit = static function (PDO $db) use (&$totals, &$previous, &$attempt, $mirror, $targets, $dt, $started, $oldMax, $cols, $marks, $seed): void {
            $now = $dt + time() - $started;
            $k = mt_rand(1, 400);
            $row = ['10.' . mt_rand(0, 255) . '.' . mt_rand(0, 255) . '.0', ['us', 'de', 'fr', 'gb', 'jp'][$k % 5], $k % 3 ? null : 'https://www.google.com/',
                '/live/' . $seed . '/page-' . ($k % 37) . '/', 3000000000 + 10000000 * (int) $seed + intdiv($totals['pageviews'], 4), ['Chrome', 'Firefox', 'Safari'][$k % 3], (string) (120 + $k % 20), 0, ['win10', 'macos', 'android'][$k % 3],
                'en-us', md5($seed . ':' . ++$attempt), 'Mozilla/5.0 live ' . $k, 1920, 1080, 'post', $k, mt_rand(40, 900), mt_rand(300, 6000), 0, $now];
            $site = $row; // The mirror always keeps the text in the row.
            $key = ['', ''];
            if ('1' === @file_get_contents((string) getenv('SLIMSTAT_SCALE_MARK'))) { // What Agents::pack() does.
                $known = $db->prepare('SELECT last_used,user_agent FROM wp_slim_stats_agents WHERE hash=UNHEX(LEFT(MD5(?),16))');
                $known->execute([$row[11]]);
                $stored = (bool) $known->fetchAll();
                if (!$stored) {
                    $new = $db->prepare('INSERT IGNORE INTO wp_slim_stats_agents (hash,last_used,user_agent) VALUES (UNHEX(LEFT(MD5(?),16)),?,?)');
                    $new->execute([$row[11], $now, $row[11]]);
                    $stored = 1 === $new->rowCount();
                }
                if ($stored) {
                    $site[11] = '';
                    $key = [',agent_id', ",UNHEX('" . substr(md5($row[11]), 0, 16) . "')"];
                }
            }
            $db->beginTransaction();
            $db->prepare("INSERT INTO wp_slim_stats ($cols{$key[0]}) VALUES ($marks{$key[1]})")->execute($site);
            $id = (int) $db->lastInsertId();
            if ('-' !== $mirror) {
                $db->prepare("INSERT INTO `$mirror`.wp_slim_stats (id,$cols) VALUES (?,$marks)")->execute(array_merge([$id], $row));
            }
            if ($k <= 120) {
                $event = [1, 'click', 'live-' . ($k % 9), (string) $k, $id, $now];
                $db->prepare('INSERT INTO wp_slim_events (type,event_description,notes,position,id,dt) VALUES (?,?,?,?,?,?)')->execute($event);
                if ('-' !== $mirror) {
                    $db->prepare("INSERT INTO `$mirror`.wp_slim_events (event_id,type,event_description,notes,position,id,dt) VALUES (?,?,?,?,?,?,?)")->execute(array_merge([(int) $db->lastInsertId()], $event));
                }
                ++$totals['events'];
            }
            if ($k <= 20) {
                foreach ($targets as $in) {
                    $db->prepare("INSERT INTO {$in}wp_slim_heatmap (id,kind,seq,page,dt,device,vw,vh,dh,x,y) VALUES (?,0,1,UNHEX(LEFT(MD5(?),16)),?,1,1200,800,2000,?,?)")->execute([$id, '/live/' . $k, $now, $k, $k * 3]);
                }
                ++$totals['heatmap'];
            }
            if ($k <= 4) {
                foreach ($targets as $in) {
                    $db->prepare("INSERT INTO {$in}wp_slim_ecommerce (order_id,dt,currency,status,stat_id,net,quantity) VALUES (?,?,'USD','completed',?,50,1)")->execute([$id, $now, $id]);
                }
                ++$totals['orders'];
            }
            $old = mt_rand(1, (int) $oldMax);
            foreach ($targets as $in) {
                if ($previous) {
                    $db->prepare("UPDATE {$in}wp_slim_stats SET dt_out=? WHERE id=?")->execute([$now, $previous]);
                }
                if (0 === $k % 50) {
                    $db->prepare("UPDATE {$in}wp_slim_stats SET notes=CONCAT(IFNULL(notes,''),'+') WHERE id=?")->execute([$old]);
                }
            }
            if (0 === $k % 100) {
                foreach ($targets as $in) {
                    $q = $db->prepare("DELETE FROM {$in}wp_slim_stats WHERE id=?");
                    $q->execute([$old]);
                }
                $totals['erased'] += $q->rowCount();
            }
            try {
                $db->commit();
            } catch (PDOException $e) {
                ++$totals['in_doubt']; // The server may or may not have committed before it went away.
                throw $e;
            }
            $previous = $id;
            ++$totals['pageviews'];
            $totals['updated'] += (int) (0 === $k % 50);
        };
        exit(paced('write', (float) $rate, (float) $seconds, $unit, $totals));
    case 'read':
        // A report screen: totals, top pages, countries, browsers, days, referrers, events, recent rows.
        [, , $rate, $seconds, $from, $to] = $argv;
        $queries = [
            'SELECT COUNT(*),COUNT(DISTINCT visit_id) FROM wp_slim_stats WHERE dt BETWEEN ? AND ?',
            'SELECT resource,COUNT(*) c FROM wp_slim_stats WHERE dt BETWEEN ? AND ? GROUP BY resource ORDER BY c DESC LIMIT 20',
            'SELECT country,COUNT(*) c FROM wp_slim_stats WHERE dt BETWEEN ? AND ? GROUP BY country ORDER BY c DESC LIMIT 20',
            'SELECT browser,browser_version,COUNT(*) c FROM wp_slim_stats WHERE dt BETWEEN ? AND ? GROUP BY browser,browser_version ORDER BY c DESC LIMIT 20',
            'SELECT FLOOR(dt/86400) d,COUNT(*) FROM wp_slim_stats WHERE dt BETWEEN ? AND ? GROUP BY d',
            'SELECT referer,COUNT(*) c FROM wp_slim_stats WHERE dt BETWEEN ? AND ? AND referer IS NOT NULL GROUP BY referer ORDER BY c DESC LIMIT 20',
            'SELECT notes,COUNT(*) c FROM wp_slim_events WHERE dt BETWEEN ? AND ? GROUP BY notes ORDER BY c DESC LIMIT 20',
            'SELECT * FROM wp_slim_stats WHERE dt BETWEEN ? AND ? ORDER BY dt DESC LIMIT 50',
        ];
        $totals = ['screens' => 0];
        $unit = static function (PDO $db) use (&$totals, $queries, $from, $to): void {
            foreach ($queries as $sql) {
                $q = $db->prepare($sql);
                $q->execute([(int) $from, (int) $to]);
                $q->fetchAll();
            }
            ++$totals['screens'];
        };
        exit(paced('read', (float) $rate, (float) $seconds, $unit, $totals));
    case 'purge':
        // wp_slimstat_purge(): day windows from the oldest expired row, halved on lock errors; archive on.
        $db = connect();
        $wpdb = new ScaleWpdb($db);
        $cutoff = (int) $argv[2];
        $columns = [];
        foreach (['slim_events', 'slim_stats'] as $suffix) {
            $live = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='wp_{$suffix}' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
            $kept = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='wp_{$suffix}_archive'")->fetchAll(PDO::FETCH_COLUMN);
            $columns[$suffix] = array_values(array_intersect($live, $kept));
        }
        $db->exec('SET SESSION lock_wait_timeout=5, innodb_lock_wait_timeout=5');
        $from = (int) $db->query("SELECT LEAST(IFNULL((SELECT MIN(dt) FROM wp_slim_stats WHERE dt<{$cutoff}),{$cutoff}),IFNULL((SELECT MIN(dt) FROM wp_slim_events WHERE dt<{$cutoff}),{$cutoff}))")->fetchColumn();
        $width = 86400;
        $total = ['stats' => 0, 'events' => 0, 'batches' => 0];
        while ($from < $cutoff) {
            $to = min($cutoff, $from + $width);
            $batch = \SlimStat\Utils\PurgeArchive::purgeBatch($wpdb, 'wp_', $from, $to, true, $columns['slim_events'], $columns['slim_stats']);
            $total['stats'] += $batch['stats'];
            $total['events'] += $batch['events'];
            ++$total['batches'];
            if ('' !== $batch['error']) {
                if ($width > 3600 && preg_match('/lock wait timeout|deadlock/i', $batch['error'])) { $width = max(3600, intdiv($width, 2)); continue; }
                out(['purge_error' => $batch['error']] + $total);
                exit(1);
            }
            if (0 === $batch['stats'] && 0 === $batch['events']) { $from = $to; }
        }
        out(['purged' => $total]);
        exit(0);
}
fwrite(STDERR, "Unknown command\n");
exit(64);
