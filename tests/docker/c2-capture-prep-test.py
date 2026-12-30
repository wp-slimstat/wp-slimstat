#!/usr/bin/env python3
"""Non-Docker refusal and wiring checks for immutable C2 capture prep."""
import os
from pathlib import Path
import subprocess

script = Path(__file__).with_name('compare-answers.sh')
env = dict(os.environ, SLIMSTAT_SEED_PROFILE='seed-profile-verify.json',
           SLIMSTAT_RESTORE_DUMP='/definitely/missing/c2.sql.gz', WORK_ROOT='/tmp/c2-unused')
result = subprocess.run(['bash', str(script), 'HEAD', 'HEAD'], env=env,
                        capture_output=True, text=True, timeout=15)
assert result.returncode == 1 and 'restore dump not found' in result.stdout + result.stderr

source = script.read_text()
for required in ('DISABLE_WP_CRON true', '$o["is_tracking"] = "on"',
                 '$o["auto_purge"] = 0', 'SELECT MAX(dt) FROM wp_slim_stats',
                 "data['capture_windows']", 'exports/before/block-$last-fingerprints.json',
                 'SLIMSTAT_PARITY_DIAGNOSTIC=/tmp/slimstat-parity-diagnostic.json',
                 'block-$b-rep-$rep.diagnostic.invalid.json', 'return "$snapshot_rc"'):
    assert required in source, required
print('PASS: C2 capture prep refuses unpinned restore and wires immutable capture controls')

# Native read settings stay enabled while the capture-only guard rejects corpus writes.
probe = r'''
define('WP_CLI', true); define('SLIMSTAT_E2E_TESTING', true); define('DB_NAME', 'wordpress');
define('ARRAY_N', 'ARRAY_N');
putenv('SLIMSTAT_CAPTURE_READONLY=1');
class wp_slimstat { static $settings = []; static $is_programmatic_tracking = false; }
class CaptureDatabase {
    public $prefix = 'wp_';
    public $temporary = true;
    public function get_row($sql, $format) {
        $table = $this->prefix . 'slim_funnel_write';
        if ($sql !== 'SHOW CREATE TABLE `' . $table . '`' || $format !== ARRAY_N) {
            throw new RuntimeException('Unexpected temporary-table inspection');
        }
        return [$table, 'CREATE ' . ($this->temporary ? 'TEMPORARY ' : '') . 'TABLE `' . $table . '` (vid bigint)'];
    }
}
$GLOBALS['wpdb'] = new CaptureDatabase();
function add_action($name, $callback, $priority) { $callback(); }
function add_filter($name, $callback, $priority) { $GLOBALS['capture_query'] = $callback; }
require $argv[1];
if (wp_slimstat::$settings['is_tracking'] !== 'on' || !wp_slimstat::$is_programmatic_tracking) { exit(1); }
$guard = $GLOBALS['capture_query'];
$accepted = 0;
$rejected = 0;
foreach (['wp_', 'wp_2_'] as $prefix) {
    $GLOBALS['wpdb']->prefix = $prefix;
    $write = $prefix . 'slim_funnel_write';
    $read = $prefix . 'slim_funnel_read';
    $stats = $prefix . 'slim_stats';
    $events = $prefix . 'slim_events';
    $select = "SELECT t1.visit_id AS vid, MIN(t1.dt) AS t, MIN(t1.id) AS rid FROM $stats t1 WHERE t1.resource LIKE '/fixture/%' GROUP BY vid";
    $create = "CREATE TEMPORARY TABLE $write (KEY(vid)) AS $select";
    $drop = "DROP TEMPORARY TABLE IF EXISTS $write";
    $positive = [
        "SELECT * FROM $stats",
        "SELECT 'UPDATE $stats SET dt=1' AS literal FROM $stats LIMIT 1",
        "UPDATE {$prefix}options SET option_value=1",
        $create,
        "CREATE TEMPORARY TABLE $read (KEY(vid)) AS $select",
        "CREATE TEMPORARY TABLE $read (KEY(vid)) AS SELECT t1.visit_id AS vid, MIN(te.dt) AS t, MIN(te.event_id) AS rid FROM $events te INNER JOIN $stats t1 ON te.id=t1.id INNER JOIN $write r ON r.vid=t1.visit_id WHERE te.dt >= r.t GROUP BY vid",
        "CREATE TEMPORARY TABLE $write (KEY(vid)) AS SELECT t1.visit_id AS vid, MIN(t1.dt) AS t, MIN(t1.id) AS rid FROM $stats t1 INNER JOIN $read r ON r.vid=t1.visit_id WHERE t1.dt >= r.t GROUP BY vid",
        "ALTER TABLE $write RENAME TO $read",
        $drop,
        "DROP TEMPORARY TABLE IF EXISTS $read",
        " \nCREATE TEMPORARY TABLE $write (KEY(vid)) AS $select\n ",
    ];
    foreach ($positive as $sql) {
        if ($guard($sql) !== $sql) { throw new RuntimeException('Accepted SQL was altered: ' . $sql); }
        ++$accepted;
    }
    $negative = [
        "INSERT INTO $stats (id) VALUES (1)",
        "UPDATE $events SET dt=1",
        "DELETE FROM {$prefix}slim_form_sessions",
        "TRUNCATE {$prefix}slim_ecommerce",
        "ALTER TABLE {$prefix}slim_heatmap ADD COLUMN unexpected INT",
        "DROP TABLE `$stats`",
        "CREATE TABLE {$prefix}slim_stats_archive (id INT)",
        "/* native */ REPLACE INTO {$prefix}slim_heatmap (id) VALUES (1)",
        "UPDATE `{$prefix}slim_agents` SET browser='changed'",
        "RENAME TABLE $stats TO {$prefix}slim_stats_old",
        "LOAD DATA INFILE '/tmp/fixture' INTO TABLE $stats",
        "UPDATE {$prefix}options o JOIN $stats s ON o.option_id=s.id SET s.dt=0",
        "UPDATE $write f JOIN $stats s ON f.vid=s.visit_id SET s.dt=0",
        "DELETE s FROM {$prefix}options o JOIN $stats s ON o.option_id=s.id",
        "INSERT INTO $stats SELECT * FROM $read",
        "CREATE TABLE $write (KEY(vid)) AS $select",
        "CREATE TABLE $read AS SELECT 1",
        "CREATE TEMPORARY TABLE $stats (KEY(vid)) AS $select",
        "CREATE TEMPORARY TABLE {$prefix}slim_funnel_other (KEY(vid)) AS $select",
        "CREATE TEMPORARY TABLE other_slim_funnel_write (KEY(vid)) AS $select",
        "CREATE TEMPORARY TABLE wordpress.$write (KEY(vid)) AS $select",
        "CREATE TEMPORARY TABLE `$write` (KEY(vid)) AS $select",
        $create . "; UPDATE $stats SET dt=0",
        $create . "; CREATE TABLE {$prefix}slim_stats_copy AS SELECT 1",
        $create . ';',
        $create . ' /* ordinary comment */',
        $create . " /*!50000 UPDATE $stats SET dt=0 */",
        $create . ' -- trailing comment',
        $create . ' # trailing comment',
        "CREATE /* TEMPORARY */ TABLE $write (KEY(vid)) AS $select",
        "CREATE /*!32312 TEMPORARY */ TABLE $write (KEY(vid)) AS $select",
        "/* native */ CREATE TEMPORARY TABLE $write (KEY(vid)) AS $select",
        $drop . ", $stats",
        $drop . "; DROP TABLE $stats",
        "DROP TABLE $write",
        "DROP TABLE $read",
        "ALTER TABLE $read RENAME TO $write",
        "ALTER TABLE $write RENAME TO $stats",
        "ALTER TABLE $stats RENAME TO $read",
        "ALTER TABLE $write RENAME TO $read; DROP TABLE $stats",
        "ALTER TABLE $write RENAME TO $read /* comment */",
        "ALTER TABLE `$write` RENAME TO `$read`",
        "WITH c AS (SELECT id FROM $stats) UPDATE $stats SET dt=0",
        "/*!50000 UPDATE $stats SET dt=0 */",
    ];
    foreach ($negative as $sql) {
        try {
            $guard($sql);
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'Native report capture attempted a corpus write') { throw $error; }
            ++$rejected;
            continue;
        }
        throw new RuntimeException('Corpus write/unsupported temporary statement accepted: ' . $sql);
    }
    $GLOBALS['wpdb']->temporary = false;
    try {
        $guard("ALTER TABLE $write RENAME TO $read");
        throw new LogicException('Persistent funnel lookalike rename accepted');
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'Native report capture attempted a corpus write') { throw $error; }
        ++$rejected;
    }
    $GLOBALS['wpdb']->temporary = true;
}
echo json_encode(['php'=>PHP_VERSION, 'prefixes'=>['wp_', 'wp_2_'], 'accepted_unchanged'=>$accepted, 'rejected'=>$rejected]) . "\n";
'''
guard = script.parents[1] / 'bench/lib/capture-mu.php'
subprocess.run(['php', '-r', probe, str(guard)], check=True, timeout=15)
assert 'SLIMSTAT_CAPTURE_READONLY=1' in source
assert 'bench/lib/capture-mu.php' in script.with_name('report-context.sh').read_text()
print('PASS: both prefixes preserve native read/cache/temporary SQL and reject retained writes and temporary-table masquerades')
