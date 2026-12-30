#!/usr/bin/env python3
"""Offline controls of the clock instrument. Actual preload proof runs in each Docker capture."""
from pathlib import Path
import subprocess

root = Path(__file__).resolve().parents[1]
guard = root / 'tests/bench/lib/frozen-clock.php'

# Execute the real guard with deterministic clock/DB doubles; each broken control must fail.
php = r'''
namespace ClockControl;
$epoch = 1798480800;
$mode = $argv[2]; $end = false;
function time() { global $epoch, $mode, $end; return $epoch + ($mode === 'wall' || ($end && $mode === 'end-wall') || ($end && $mode === 'shutdown-drift') ? 1 : 0); }
function microtime($as_float) { global $epoch, $mode, $end; static $ticks = 0; return (float) $epoch + ($mode === 'microtime' || ($end && $mode === 'end-microtime') ? 1.1 : ($mode === 'stalled' ? 0 : ++$ticks / 1000000)); }
function uniqid() { global $mode; return $mode === 'duplicate-id' ? 'same' : \uniqid(); }
function hrtime($as_number) { global $mode; static $n = 0; return $mode === 'monotonic' ? 1 : (++$n * 100000000); }
function usleep($duration) {}
define('ARRAY_A', 'ARRAY_A');
class Db {
    public $last_error = 'fixture rejection'; public $queries = [];
    function query($sql) { global $mode; $this->queries[] = $sql; return $mode !== 'sql-rejected'; }
    function get_row($sql, $format) {
        global $epoch, $mode;
        return ['epoch'=>$epoch + ($mode === 'sql-epoch' ? 1 : 0), 'local_epoch'=>$epoch,
                'utc'=>$mode === 'sql-utc' ? 'wrong' : gmdate('Y-m-d H:i:s', $epoch)];
    }
}
$GLOBALS['wpdb'] = new Db;
putenv('SLIMSTAT_FROZEN_TIME=' . ($epoch + ($mode === 'minute' ? 1 : 0)));
putenv('LD_PRELOAD=' . $argv[1]);
putenv('FAKETIME_DONT_FAKE_MONOTONIC=' . ($mode === 'setting' ? '0' : '1'));
eval('namespace ClockControl; use \\RuntimeException; ' . substr(file_get_contents($argv[1]), 5));
try {
    $result = slimstat_bench_frozen_clock();
    if (in_array($mode, ['end-wall', 'end-microtime', 'shutdown-drift'], true)) {
        $end = true;
        if ($mode !== 'shutdown-drift') {
            slimstat_bench_assert_capture_clock($result);
            echo 'ACCEPTED-CAPTURE';
        }
        exit(0);
    }
    if ($mode !== 'valid') { exit(2); }
    $ids = [];
    for ($i = 0; $i < 1000; ++$i) { $ids[] = uniqid(); }
    if (count(array_unique($ids)) !== 1000) { exit(4); }
    slimstat_bench_assert_capture_clock($result);
    if ($result['epoch'] !== $epoch || $result['monotonic_probe_ms'] !== 100
        || count($result['sql_connections']) !== 1
        || $GLOBALS['wpdb']->queries !== ['SET SESSION timestamp = ' . $epoch]) { exit(3); }
} catch (\RuntimeException $error) { if ($mode === 'valid') { throw $error; } }
'''
for mode in ('valid', 'wall', 'microtime', 'stalled', 'duplicate-id', 'monotonic', 'minute', 'setting', 'sql-rejected', 'sql-epoch', 'sql-utc'):
    result = subprocess.run(['php', '-r', php, str(guard), mode], capture_output=True, text=True, timeout=5)
    assert result.returncode == 0, mode + ': ' + result.stdout + result.stderr
subprocess.run(['php', '-r', 'putenv("SLIMSTAT_FROZEN_TIME"); require $argv[1]; if (slimstat_bench_frozen_clock() !== null) exit(1);', str(guard)], check=True)
print('PASS: ticking clock accepts 1000 unique IDs and rejects stalled microseconds, duplicate IDs and wall/monotonic/SQL drift')
for mode in ('end-wall', 'end-microtime', 'shutdown-drift'):
    result = subprocess.run(['php', '-r', php, str(guard), mode], capture_output=True, text=True, timeout=5)
    assert result.returncode != 0 and 'Capture wall clock crossed' in result.stdout + result.stderr, mode
    assert 'ACCEPTED-CAPTURE' not in result.stdout, mode
print('PASS: capture-end and shutdown checks reject crossed-second results before accepted output')

# Execute the actual shell wrapper with a fake dc transport; no Docker, HTTP or DB is started.
shell = r'''
set -u
source "$1/tests/docker/frozen-clock.sh"
err() { echo "$*" >&2; }
dc() {
  if [ "$4" = sh ]; then echo /usr/lib/example/faketime/libfaketime.so.1; return; fi
  printf '%s\n' "$@"
}
unset SLIMSTAT_FROZEN_TIME
clock_init || exit 4
clock_wpc eval 'echo "unfrozen";'
SLIMSTAT_FROZEN_TIME=1798480800
clock_init || exit 1
clock_wpc eval 'echo time();'
SLIMSTAT_FROZEN_TIME=1798480801
if clock_init; then exit 2; fi
SLIMSTAT_FROZEN_TIME=invalid
if clock_init; then exit 3; fi
'''
result = subprocess.run(['bash', '-c', shell, 'clock-test', str(root)], check=True, capture_output=True, text=True)
assert 'FAKETIME=@2026-12-28 18:00:00 i0.000001' in result.stdout, result.stdout
assert 'FAKETIME_DONT_FAKE_MONOTONIC=1' in result.stdout
assert 'NO_FAKE_STAT=1' in result.stdout
assert 'SLIMSTAT_FROZEN_TIME=1798480800' in result.stdout
assert 'wp\nwp\n--path=/var/www/html\neval\necho time();' in result.stdout
print('PASS: capture launcher preserves argument boundaries and refuses non-minute epochs')

# Missing preload must fail using the real PHP wall clock, not the clock doubles above.
result = subprocess.run(['php', '-r',
    'putenv("SLIMSTAT_FROZEN_TIME=1798480800"); putenv("LD_PRELOAD"); require $argv[1]; slimstat_bench_frozen_clock();',
    str(guard)], capture_output=True, text=True)
assert result.returncode != 0 and 'PHP wall clock is not frozen' in result.stdout + result.stderr
print('PASS: actual PHP refuses a claimed frozen epoch without the preload')
