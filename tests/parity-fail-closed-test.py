#!/usr/bin/env python3
"""Execute the real comparator: missing and non-answering evidence must fail."""
import copy
import json
from pathlib import Path
import subprocess
import tempfile

comparator = Path(__file__).parent / 'bench/lib/parity-compare.php'
report = dict(hash='abc', bytes=10, numbers=['12'], pairs={}, error=None)
base = dict(fingerprint_hash='fixture', stats_rows=12, anchor_date='2026-01-01',
            cells={'historical': {'report': report}})
with tempfile.TemporaryDirectory() as directory:
    root = Path(directory)
    def check(before, after, success):
        for name, value in [('before', before), ('after', after)]:
            (root / name).write_text(json.dumps(value))
        result = subprocess.run(['php', '-r',
            'define("ABSPATH", "/"); $args = array_slice($argv, 2); require $argv[1];',
            str(comparator), str(root / 'before'), str(root / 'after')], capture_output=True, text=True)
        assert (result.returncode == 0) == success, result.stdout + result.stderr
        assert ('VERDICT: PASS' in result.stdout) == success, result.stdout
    check(base, base, True)
    for field in ['fingerprint_hash', 'stats_rows', 'anchor_date', 'cells']:
        changed = copy.deepcopy(base)
        del changed[field]
        check(changed, changed, False)
    for field in report:
        changed = copy.deepcopy(base)
        del changed['cells']['historical']['report'][field]
        check(changed, changed, False)
    changed = copy.deepcopy(base)
    changed['cells']['historical']['extra'] = report
    check(base, changed, False)
    check(changed, base, False)
    changed = copy.deepcopy(base)
    changed['cells']['historical']['report']['error'] = 'real failure'
    check(changed, changed, False)
    check(changed, base, False)
    check(base, changed, False)
    changed = copy.deepcopy(base)
    changed['cells']['historical']['report']['bytes'] = 0
    check(changed, changed, False)
    changed = copy.deepcopy(base)
    changed['cells']['historical']['report']['hash'] = 'different'
    check(base, changed, False)
print('PASS: real parity comparator rejects missing reports, incomplete evidence, errors and differences')
# Execute the snapshot's actual extraction closures without booting WordPress.
probe = r'''
function wp_strip_all_tags($s) { return strip_tags($s); }
$s = file_get_contents($argv[1]);
$start = strpos($s, '$normalise =');
$end = strpos($s, '/**', strpos($s, '$extract_numbers ='));
eval(substr($s, $start, $end - $start));
if (count($extract_numbers(implode(' ', range(1, 250)))) !== 250) { exit(1); }
if ($normalise('2026-01-01 12:00:00') === $normalise('2026-01-02 12:00:00')) { exit(2); }
if ($normalise('1700000000') === $normalise('1700000001')) { exit(3); }
if ($extract_numbers('<p>Rank<span>0</span></p>') !== ['0']) { exit(4); }
if (!in_array('12', $extract_numbers('<div data-data="{&quot;totals&quot;:[{&quot;v1&quot;:12}]}"></div>'), true)) { exit(5); }
'''
subprocess.run(['php', '-r', probe, str(comparator.with_name('parity-snapshot.php'))], check=True)
print('PASS: snapshot preserves dates, chart payloads, element boundaries and all numeric values')

# Execute the snapshot's real coverage refusal: it may emit only a separately named,
# explicitly invalid diagnostic and must leave the accepted snapshot path absent.
coverage_probe = r'''
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
$source = file_get_contents($argv[1]);
$start = strpos($source, '$counts =');
$end = strpos($source, 'file_put_contents($out_path', $start);
$fragment = substr($source, $start, $end - $start);
$out_path = $argv[2]; $diagnostic_path = $argv[3];
putenv('SLIMSTAT_PARITY_DIAGNOSTIC=' . $diagnostic_path);
$snapshot = ['cells' => ['historical-filtered' => ['report-x' => [
    'error' => null, 'bytes' => 40, 'numbers' => [], 'pairs' => [],
]]]];
$cell_contexts = ['historical-filtered' => [
    'scope' => 'historical', 'filtered' => true, 'requested_filter' => 'fixture',
    'resolved_filter' => ['browser_type' => ['equals', '0']],
    'resolved_window' => ['start' => 1, 'end' => 2],
]];
register_shutdown_function(static function () use ($out_path, $diagnostic_path) {
    $diagnostic = json_decode((string) @file_get_contents($diagnostic_path), true);
    if (file_exists($out_path) || ($diagnostic['valid'] ?? true) !== false
        || ($diagnostic['verdict'] ?? '') !== 'diagnostic_only'
        || ($diagnostic['cells'][0]['report_id'] ?? '') !== 'report-x'
        || ($diagnostic['cells'][0]['refusal'] ?? '') !== 'render_only') {
        file_put_contents($diagnostic_path . '.failed', 'bad refusal');
    }
});
eval($fragment);
'''
with tempfile.TemporaryDirectory() as directory:
    root = Path(directory)
    result = subprocess.run(['php', '-r', coverage_probe,
        str(comparator.with_name('parity-snapshot.php')), str(root / 'accepted.json'),
        str(root / 'capture.diagnostic.invalid.json')], capture_output=True, text=True)
    assert result.returncode == 1, result.stdout + result.stderr
    assert not (root / 'accepted.json').exists()
    assert not (root / 'capture.diagnostic.invalid.json.failed').exists()
print('PASS: failed snapshot keeps accepted output absent and emits only invalid diagnostics')

bootstrap_probe = r'''
namespace SlimStat\Reports {
    class Bootstrap {
        static function get_instance() { return new self; }
        function init() { throw new \RuntimeException('registry failed'); }
    }
}
namespace {
    function is_user_logged_in() { return true; }
    define('SLIMSTAT_ANALYTICS_DIR', '/definitely-not-used/');
    class wp_slimstat_admin {}
    class wp_slimstat { public static $settings = []; }
    class wp_slimstat_reports { public static $reports = []; static function init() {} }
    require $argv[1];
    try { slimstat_bench_bootstrap_reports(); }
    catch (\RuntimeException $e) { exit($e->getMessage() === 'registry failed' ? 0 : 2); }
    exit(1);
}
'''
subprocess.run(['php', '-r', bootstrap_probe, str(comparator.with_name('reports-bootstrap.php'))], check=True)
print('PASS: report registry initialization failure cannot become a partial snapshot')

# Exercise the real request/window preparation, including consecutive widgets.
context_probe = r'''
function wp_create_nonce($action) { if ($action !== 'meta-box-order') { throw new RuntimeException('wrong nonce action'); } return 'authorized-fixture'; }
class wp_slimstat_db {
    static $filters_normalized = [];
    static $pageviews = 999;
    static function init($filters) {
        self::$filters_normalized = ['utime'=>['start'=>100, 'end'=>500, 'range'=>86400], 'columns'=>['fixture'=>$filters]];
        self::$pageviews = 42;
    }
}
require $argv[1];
slimstat_bench_prepare_report('slim_p8_01', 'browser_type equals 0', 500);
if ($_POST['report_id'] !== 'slim_p8_01'
    || ($_REQUEST['security'] ?? '') !== 'authorized-fixture' || ($_POST['security'] ?? '') !== 'authorized-fixture'
    || wp_slimstat_db::$filters_normalized['utime'] !== ['start'=>100, 'end'=>500, 'range'=>86400]
    || wp_slimstat_db::$pageviews !== 42
    || wp_slimstat_db::$filters_normalized['columns']['fixture'] !== 'browser_type equals 0') { exit(1); }
$reset_keys = ['ecommerce_more', 'ecommerce_expanded', 'ecommerce_sort', 'ecommerce_interval', 'form'];
$_GET = $_REQUEST = array_fill_keys($reset_keys, 'stale');
slimstat_bench_prepare_report('slim_p10_01', '', 0);
if ($_POST['report_id'] !== 'slim_p10_01' || ($_POST['ecommerce_more'] ?? '') !== '1'
    || wp_slimstat_db::$filters_normalized['utime']['end'] !== 500) { exit(2); }
foreach ($reset_keys as $key) {
    if (isset($_GET[$key]) || isset($_REQUEST[$key])) { exit(5); }
}
slimstat_bench_prepare_report('slim_p9_01', '', 500);
if (isset($_POST['ecommerce_more']) || $_POST['report_id'] !== 'slim_p9_01') { exit(4); }
foreach ([99, 499, 501] as $wrong_end) {
    try { slimstat_bench_prepare_report('slim_p8_01', '', $wrong_end); }
    catch (RuntimeException $e) { continue; }
    exit(3);
}
'''
subprocess.run(['php', '-r', context_probe, str(comparator.with_name('reports-bootstrap.php'))], check=True)
print('PASS: report capture preserves native whole-day ranges, checks the clock and resets widget-specific inputs')
assert 'slimstat_bench_prepare_report($report_id, $filters,' in comparator.with_name('parity-snapshot.php').read_text()
assert '-e SLIMSTAT_PARITY_END="$PARITY_END"' in (comparator.parents[2] / 'docker/compare-answers.sh').read_text()

# The registry also contains raw-only reports consumed through the production table renderer.
# Exercise the snapshot's actual dispatch; an absent/broken callback must still be an error.
dispatch_probe = r'''
namespace SlimStat\Shortcodes {
    class Shortcode {
        static function table(array $rows): string {
            if ($rows !== [['value' => 17]]) { throw new \RuntimeException('rows lost'); }
            return '<table><td>17</td></table>';
        }
    }
}
namespace {
    class wp_slimstat_reports { static function callback_wrapper($args) { echo 'ordinary report'; } }
    $source = file_get_contents($argv[1]);
    $start = strpos($source, "        \$html  = '';");
    $end = strpos($source, '        $clean =', $start);
    $fragment = substr($source, $start, $end - $start);
    $run = static function ($report, $report_id = 'fixture') use ($fragment) {
        eval($fragment); return [$html, $error];
    };
    if ($run(['callback' => 'ordinary']) !== ['ordinary report', null]) { exit(1); }
    $raw = static function ($args) {
        if (($args['marker'] ?? '') !== 'preserved' || ($args['is_widget'] ?? false) !== true) { throw new \RuntimeException('args lost'); }
        return [['value' => 17]];
    };
    foreach (['slim_heatmap_01', 'slim_p10_01'] as $id) {
        if ($run(['callback' => '', 'callback_args' => ['raw' => $raw, 'marker' => 'preserved']], $id) !== ['<table><td>17</td></table>', null]) { exit(2); }
    }
    $called = false;
    $unsupported = static function ($args) use (&$called) { $called = true; return [['value' => 17]]; };
    if ($run(['callback' => '', 'callback_args' => ['raw' => $unsupported]])[1] === null || $called) { exit(5); }
    foreach ([[], ['callback' => '', 'callback_args' => ['raw' => 'missing_callback']]] as $report) {
        if ($run($report)[1] === null) { exit(3); }
    }
    $throw = static function ($args) { throw new \RuntimeException('raw failed'); };
    if ($run(['callback' => '', 'callback_args' => ['raw' => $throw]], 'slim_heatmap_01')[1] !== 'raw failed') { exit(4); }
}
'''
subprocess.run(['php', '-r', dispatch_probe, str(comparator.with_name('parity-snapshot.php'))], check=True)
print('PASS: snapshot renders raw-only reports through the production table helper and retains callback failures')

# The optional fixture is bounded, refuses existing definitions and is unavailable on real DB names.
fixture_probe = r'''
define('WP_CLI', true); define('DB_NAME', $argv[2]); define('ARRAY_A', 'ARRAY_A');
putenv('SLIMSTAT_REPORT_FIXTURE=1');
class wp_slimstat { static $wpdb; }
class FixtureDb {
    public $last_error = ''; public $prefix = 'wp_'; public $dt = 1;
    function get_col($sql) { return ['user-1','user-2']; }
    function get_row($sql, $format) { return ($GLOBALS['argv'][3] ?? '') === 'empty' ? null : ['id'=>7, 'dt'=>$this->dt]; }
    function update($table, $values, $where) {
        if (($GLOBALS['argv'][3] ?? '') === 'write') return false;
        if ($where !== ['id'=>7] || $values['dt'] !== $values['dt_out']
            || ($values['content_type'] ?? '') !== 'search' || empty($values['searchterms'])) throw new RuntimeException('Invalid bounded report fixture');
        $this->dt = $values['dt']; return 1;
    }
    function prepare($sql, ...$values) { return sprintf($sql, ...$values); }
    function get_var($sql) { return ($GLOBALS['argv'][3] ?? '') === 'verify' ? 0 : 1; }
}
$GLOBALS['wpdb'] = wp_slimstat::$wpdb = new FixtureDb();
$options = [];
function username_exists($name) { return $name === 'user-1'; }
function wp_generate_password() { return 'fixture-only'; }
function wp_insert_user($user) { if ($user['user_login'] !== 'user-2' || $user['role'] !== 'subscriber') throw new RuntimeException('wrong user'); return 2; }
function is_wp_error($v) { return false; }
function get_option($key) { return $GLOBALS['options'][$key] ?? false; }
function update_option($key, $v) { $GLOBALS['options'][$key] = $v; }
function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags); }
require $argv[1];
if (count($options['slimstat_goals']) !== 1 || count($options['slimstat_funnels'][0]['steps']) !== 2) exit(1);
try { require $argv[1]; } catch (RuntimeException $e) { exit(0); }
exit(2);
'''
for db, mode, expected in [('wordpress', '', True), ('customer', '', False), ('wordpress', 'empty', False), ('wordpress', 'write', False), ('wordpress', 'verify', False)]:
    r = subprocess.run(['php', '-r', fixture_probe, str(comparator.with_name('prepare-report-fixture.php')), db, mode], capture_output=True, text=True)
    assert (r.returncode == 0) == expected, r.stdout + r.stderr
print('PASS: bounded disposable report fixture persists definitions and refuses overwrite or a customer database')

# Separate PHP requests prevent Pro's request-local login totals leaking between windows.
import runpy
merger = runpy.run_path(str(comparator.with_name('merge-snapshots.py')))
parts = []
for i, cell in enumerate(merger['CELLS']):
    parts.append(dict(fingerprint_hash='same-server', stats_rows=10, anchor_date='2026-01-01',
        report_ids=['report'], requested_live_window_end=500, live_window_end=500,
        cells={cell: {'report': dict(report, numbers=[str(i)])}}, cell_contexts={cell: {'marker':i}},
        captured_at=10+i, captured_day='2026-01-03',
        coverage=dict(total=1, errored=0, empty=0, render_only=0, value_compared=1)))
joined = merger['merge'](parts)
assert joined['coverage']['total'] == 4 and len(joined['capture_times']) == 4
assert [joined['cells'][cell]['report']['numbers'] for cell in merger['CELLS']] == [[str(i)] for i in range(4)]
for bad in [parts[:3], [parts[0]] * 4,
            [dict(parts[0], stats_rows=11), *parts[1:]],
            [dict(parts[0], cells={'historical-unfiltered': {}}), *parts[1:]],
            [*parts[:2], dict(parts[2], live_window_end=501), parts[3]]]:
    try:
        merger['merge'](bad)
    except ValueError:
        continue
    raise AssertionError('Invalid cell merge accepted')
assert '/tmp/slimstat-parity.json "$cell"' in (comparator.parents[2] / 'docker/compare-answers.sh').read_text()
print('PASS: fresh-process capture merge preserves every value and refuses missing, duplicated or mismatched cells')

clock = dict(epoch=500, library_sha256='same-library', sql_connections=[{'epoch':500}], monotonic_probe_ms=100)
frozen_parts = [dict(part, capture_clock=dict(clock, monotonic_probe_ms=100+i)) for i, part in enumerate(parts)]
merger['merge'](frozen_parts)
for changed_clock in (None, dict(clock, epoch=501), dict(clock, library_sha256='different'),
                      dict(clock, sql_connections=[{'epoch':501}])):
    try:
        merger['merge']([dict(frozen_parts[0], capture_clock=changed_clock), *frozen_parts[1:]])
    except ValueError:
        continue
    raise AssertionError('Mismatched frozen capture clocks accepted')
print('PASS: cell merge requires the same frozen PHP/SQL epoch and preload identity')
