#!/usr/bin/env python3
"""Non-Docker refusal and wiring checks for immutable C2 capture prep."""
import os
from pathlib import Path
import subprocess

script = Path(__file__).with_name('compare-answers.sh')
env = dict(os.environ, SLIMSTAT_SEED_PROFILE='seed-profile-verify.json',
           SLIMSTAT_RESTORE_DUMP='/definitely/missing/c2.sql.gz', WORK_ROOT='/tmp/c2-unused')
result = subprocess.run(['bash', str(script), 'HEAD', 'HEAD'], env=env,
                        capture_output=True, text=True)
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
putenv('SLIMSTAT_CAPTURE_READONLY=1');
class wp_slimstat { static $settings = []; static $is_programmatic_tracking = false; }
$GLOBALS['wpdb'] = (object) ['prefix'=>'wp_'];
function add_action($name, $callback, $priority) { $callback(); }
function add_filter($name, $callback, $priority) { $GLOBALS['capture_query'] = $callback; }
require $argv[1];
if (wp_slimstat::$settings['is_tracking'] !== 'on' || !wp_slimstat::$is_programmatic_tracking) { exit(1); }
$guard = $GLOBALS['capture_query'];
foreach (['SELECT * FROM wp_slim_stats', 'UPDATE wp_options SET option_value=1'] as $sql) {
    if ($guard($sql) !== $sql) { exit(2); }
}
foreach (['INSERT INTO wp_slim_stats (id) VALUES (1)', 'UPDATE wp_slim_events SET dt=1',
    'DELETE FROM wp_slim_form_events', 'TRUNCATE wp_slim_ecommerce_orders',
    '/* native */ REPLACE INTO wp_slim_heatmap (id) VALUES (1)'] as $sql) {
    try { $guard($sql); } catch (RuntimeException $e) { continue; }
    exit(3);
}
'''
subprocess.run(['php', '-r', probe, str(script.parents[1] / 'bench/lib/capture-mu.php')], check=True)
assert 'SLIMSTAT_CAPTURE_READONLY=1' in source
assert 'bench/lib/capture-mu.php' in script.with_name('report-context.sh').read_text()
print('PASS: capture permits native reads/cache writes and rejects retained analytics writes')
