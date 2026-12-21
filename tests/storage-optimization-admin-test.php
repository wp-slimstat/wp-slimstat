<?php
/** Isolated admin tests: no WordPress bootstrap, database, network or autoloader writes. */
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') { http_response_code(403); exit(1); }
define('ABSPATH', '/');
$GLOBALS['storage_capability'] = true;
$GLOBALS['storage_nonce'] = true;
$GLOBALS['storage_hooks'] = [];
function __($value, $domain = '') { return $value; }
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_attr($value) { return esc_html($value); }
function esc_url($value) { return esc_html($value); }
function esc_textarea($value) { return esc_html($value); }
function esc_html__($value, $domain = '') { return esc_html($value); }
function esc_html_e($value, $domain = '') { echo esc_html($value); }
function current_user_can($capability) { return $capability === 'manage_options' && $GLOBALS['storage_capability']; }
function is_network_admin() { return !empty($GLOBALS['storage_network']); }
function wp_unslash($value) { return stripslashes($value); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower($value)); }
function wp_verify_nonce($nonce, $action) { return $GLOBALS['storage_nonce'] && $nonce === 'valid' && $action === 'slimstat_storage_optimization'; }
function admin_url($path) { return '/wp-admin/' . $path; }
function number_format_i18n($number, $decimals = 0) { return number_format($number, $decimals); }
function size_format($bytes, $decimals = 0) { return number_format($bytes / 1024, $decimals) . ' KB'; }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function wp_create_nonce($action) { return $action === 'slimstat_storage_optimization' ? 'valid' : 'wrong-action'; }
function add_action($name, $callback, $priority = 10) { $GLOBALS['storage_hooks'][$name] = $callback; }
function add_submenu_page(...$args) { $GLOBALS['storage_menu'] = $args; return 'slimstat_page_slimstat_storage_optimization'; }
function wp_date($format, $time) { return gmdate($format, $time); }
function wp_die($message, $title = '', $args = []) { throw new RuntimeException($message); }
function wp_safe_redirect($url) { $GLOBALS['storage_redirect'] = $url; }
class wp_slimstat_admin { public static $main_menu_slug = 'slimview2'; }

require dirname(__DIR__) . '/src/StorageOptimization/MigrationDriver.php';
require dirname(__DIR__) . '/src/StorageOptimization/Journal.php';
require dirname(__DIR__) . '/src/StorageOptimization/MigrationState.php';
require dirname(__DIR__) . '/src/StorageOptimization/ConnectionBound.php';
require dirname(__DIR__) . '/src/StorageOptimization/MigrationEngine.php';
require dirname(__DIR__) . '/src/Services/Admin/StorageOptimization.php';
use SlimStat\Services\Admin\StorageOptimization;
$checks = 0;
function storage_check($condition, $message) {
    global $checks;
    ++$checks;
    if (!$condition) { fwrite(STDERR, "FAIL: $message\n"); exit(1); }
}
function storage_html($controller) {
    ob_start();
    try { $controller->renderPage(); return ob_get_contents(); }
    finally { ob_end_clean(); }
}

$controller = new StorageOptimization();
$controller->hooks();
$controller->registerPage();
storage_check(isset($GLOBALS['storage_hooks']['admin_menu'], $GLOBALS['storage_hooks']['load-slimstat_page_slimstat_storage_optimization']), 'authenticated screen hooks registered');
storage_check($GLOBALS['storage_menu'][0] === 'slimview2' && $GLOBALS['storage_menu'][3] === 'manage_options', 'existing SlimStat menu and migration capability reused');
storage_check(!isset($GLOBALS['storage_hooks']['admin_post_nopriv_slimstat_storage_optimization']), 'no public mutation handler');
$html = storage_html($controller);
storage_check(strpos($html, 'Storage optimization') !== false, 'screen renders without engine');
storage_check(strpos($html, 'Unknown') !== false, 'unknown capacity is not zero');
storage_check(strpos($html, 'value="start"') === false, 'no start without engine and qualification');
storage_check(strpos($html, 'slimstat-storage-diagnostics') !== false, 'copyable diagnostics');

$GLOBALS['storage_capability'] = false;
try { storage_html($controller); storage_check(false, 'unauthorized render must fail'); }
catch (RuntimeException $error) { storage_check(true, 'unauthorized render blocked'); }
$GLOBALS['storage_capability'] = true;
$GLOBALS['storage_network'] = true;
try { storage_html($controller); storage_check(false, 'network render must fail'); }
catch (RuntimeException $error) { storage_check(true, 'network screen blocked'); }
$GLOBALS['storage_network'] = false;

foreach (['standard', 'available', 'checking', 'ready', 'insufficient', 'unsupported', 'copying', 'paused', 'verifying', 'optimized', 'failed-recoverable', 'rollback', 'restored', 'repair'] as $state) {
    $model = StorageOptimization::presentation(['state' => $state]);
    storage_check($model['state'] === $state && $model['label'] !== '', "$state has accessible status copy");
}
$model = StorageOptimization::presentation(['state' => '<script>secret</script>', 'error' => 'SQL token@example.test', 'completed_rows' => 80, 'total_rows' => 0]);
storage_check($model['state'] === 'unsupported' && $model['percent'] === null, 'invalid state and denominator fail closed');
storage_check(strpos($model['diagnostics'], 'secret') === false && strpos($model['diagnostics'], 'SQL') === false, 'diagnostics do not export arbitrary data');
$model = StorageOptimization::presentation(['state' => 'copying', 'completed_rows' => 3, 'total_rows' => 10]);
storage_check($model['percent'] === 30, 'progress uses completed rows');
$model = StorageOptimization::presentation(['state' => 'copying', 'completed_rows' => 11, 'total_rows' => 10]);
storage_check($model['percent'] === null, 'inconsistent progress does not claim completion');
$model = StorageOptimization::presentation(['state' => 'copying', 'completed_rows' => -1, 'total_rows' => 'invalid']);
storage_check($model['percent'] === null, 'invalid counters stay unknown');

final class StorageAdminJournal implements \SlimStat\StorageOptimization\Journal {
    public $state = [];
    public $reads = 0;
    public $writes = 0;
    public $failRead = false;
    public function lock(): void {}
    public function unlock(): void {}
    public function read(): array { ++$this->reads; if ($this->failRead) { throw new RuntimeException('SELECT private_database.secret'); } return $this->state; }
    public function write(array $state): void { ++$this->writes; $this->state = $state; }
}
final class StorageAdminDriver implements \SlimStat\StorageOptimization\MigrationDriver {
    public $evidence;
    public $checks = 0;
    public $steps = 0;
    public $ready = true;
    public $fail = false;
    public function preflight(array $evidence): array {
        $this->evidence = $evidence;
        ++$this->checks;
        return ['ready' => $this->ready, 'reasons' => ['SELECT visitor@example.test </textarea><script>secret</script>']];
    }
    public function step(string $operation, array $checkpoint, int $rowLimit): array {
        ++$this->steps;
        if ($this->fail) { throw new RuntimeException('SELECT visitor@example.test <script>secret</script>'); }
        return ['done' => true, 'checkpoint' => ['raw_private_value' => 'visitor@example.test']];
    }
    public function recover(array $state): array { return ['phase' => $state['phase'], 'checkpoint' => []]; }
}
$journal = new StorageAdminJournal();
$driver = new StorageAdminDriver();
$engine = new \SlimStat\StorageOptimization\MigrationEngine($driver, $journal);
$evidenceCalls = 0;
$serverEvidence = static function () use (&$evidenceCalls): array {
    ++$evidenceCalls;
    return ['capacity' => ['database' => 'private_db', 'checked_at' => time(), 'available_bytes' => 999], 'backup' => ['database' => 'private_db', 'checked_at' => time(), 'restore_verified' => true, 'reference' => 'private-backup-path']];
};
$controller = new StorageOptimization($engine, true, $serverEvidence);
$request = ['_wpnonce' => 'valid', 'storage_action' => 'start', 'rollback_days' => '30', 'confirm_start' => '1'];
$GLOBALS['storage_capability'] = false;
$reads = $journal->reads;
storage_check($controller->perform($request, 'POST') === 'forbidden' && $journal->reads === $reads && $evidenceCalls === 0, 'authorization precedes reads/evidence/engine');
$GLOBALS['storage_capability'] = true;
$GLOBALS['storage_network'] = true;
storage_check($controller->perform($request, 'POST') === 'forbidden', 'site actions blocked in network admin');
$GLOBALS['storage_network'] = false;
$GLOBALS['storage_nonce'] = false;
storage_check($controller->perform($request, 'POST') === 'invalid_request' && $journal->reads === $reads, 'invalid nonce precedes engine');
$GLOBALS['storage_nonce'] = true;
storage_check($controller->perform($request, 'GET') === 'invalid_request', 'GET cannot mutate');
foreach (['_wpnonce', 'storage_action', 'rollback_days', 'confirm_start'] as $key) {
    $bad = $request; $bad[$key] = ['1'];
    storage_check($controller->perform($bad, 'POST') !== 'updated', "array $key rejected without warning");
}
foreach (['', '0', '-1', '91', '7.5', '7e1', ' 7', '07'] as $days) {
    $bad = $request; $bad['rollback_days'] = $days;
    storage_check($controller->perform($bad, 'POST') === 'invalid_period', "invalid rollback period $days");
}
foreach (['status', 'preflight<script>', '__construct', 'delete', 'START'] as $action) {
    $bad = $request; $bad['storage_action'] = $action;
    storage_check($controller->perform($bad, 'POST') === 'unavailable', "unknown action $action rejected");
}
$bad = $request; unset($bad['confirm_start']);
storage_check($controller->perform($bad, 'POST') === 'confirmation_required' && $journal->writes === 0, 'start requires explicit backup acknowledgement');
foreach ([new StorageOptimization($engine), new StorageOptimization($engine, true), new StorageOptimization(null, true, $serverEvidence)] as $disabled) {
    storage_check($disabled->perform($request, 'POST') === 'unavailable', 'missing qualification dependency fails closed');
}
$preflight = $request; $preflight['storage_action'] = 'preflight'; $preflight['confirm_preflight'] = '1';
$bad = $preflight; unset($bad['confirm_preflight']);
storage_check($controller->perform($bad, 'POST') === 'confirmation_required', 'probe writes need explicit authorization');
storage_check($controller->perform($preflight, 'POST') === 'preflight' && $journal->writes === 0, 'explicit preflight leaves journal unchanged');
$html = storage_html($controller);
storage_check(strpos($html, 'value="start"') !== false && strpos($html, 'value="30"') !== false, 'successful preflight offers start and preserves chosen rollback days');
storage_check(strpos($html, 'visitor@example.test') === false && strpos($html, '<script>') === false, 'raw readiness reasons never rendered');
$driver->ready = false;
storage_check($controller->perform($request, 'POST') === 'operation_failed' && $journal->writes === 0, 'start rechecks readiness and refuses stale ready screen');
$driver->ready = true;
$request['capacity'] = ['available_bytes' => PHP_INT_MAX];
$request['backup'] = ['restore_verified' => true, 'reference' => 'forged'];
storage_check($controller->perform($request, 'POST') === 'updated' && $journal->state['phase'] === 'preparing', 'confirmed start invokes actual engine');
storage_check($driver->evidence['capacity']['available_bytes'] === 999 && $driver->evidence['backup']['reference'] === 'private-backup-path', 'request cannot forge server evidence');
storage_check($driver->evidence['backup_confirmed'] === true && $journal->state['rollback_days'] === 30, 'acknowledgement and bounded period reach engine');
storage_check($controller->perform($request, 'POST') === 'unavailable', 'double start refused using fresh journal');
$base = $journal->state;
$transition = ['_wpnonce' => 'valid'];
$matrix = [
    'preparing' => ['continue', 'pause', 'cancel'], 'copying' => ['continue', 'pause', 'cancel'],
    'verifying' => ['continue', 'pause', 'cancel'], 'cutting_over' => ['continue'],
    'paused' => ['resume', 'cancel'], 'rolling_back' => ['continue'],
    'cancelling' => ['continue'], 'cleaning' => ['continue'],
    'rolled_back' => ['cleanup'], 'cancelled' => [], 'complete' => [], 'bad-phase<script>' => [],
];
foreach ($matrix as $phase => $allowed) {
    $journal->state = array_merge($base, ['phase' => $phase, 'rollback_until' => time() + 60]);
    if ($phase === 'paused') { $journal->state['resume_phase'] = 'copying'; }
    $controller = new StorageOptimization($engine, true, $serverEvidence);
    $html = storage_html($controller);
    foreach (['start', 'continue', 'pause', 'resume', 'cancel', 'rollback', 'cleanup', 'repair'] as $action) {
        storage_check((strpos($html, 'value="' . $action . '"') !== false) === in_array($action, $allowed, true), "$phase offers only legal $action control");
    }
}
$controller = new StorageOptimization($engine, true, $serverEvidence);
$journal->state = array_merge($base, ['phase' => 'rolled_back', 'rollback_until' => time() + 60]);
storage_check($controller->perform($transition + ['storage_action' => 'cleanup', 'confirm_cleanup' => '1'], 'POST') === 'updated', 'restored standard layout offers explicit cleanup');
$html = storage_html($controller);
storage_check(strpos($html, 'Removing recovery copy') !== false, 'cleanup has an accurate state label');
$journal->state['phase'] = 'complete';
$html = storage_html($controller);
storage_check(strpos($html, 'Standard storage restored') !== false && strpos($html, '<h2 id="slimstat-storage-status">Optimized storage') === false, 'cleanup after rollback does not claim optimized storage');
storage_check(strpos($html, 'value="preflight"') !== false, 'completed rollback can check readiness for a new operation');
storage_check($controller->perform($preflight, 'POST') === 'preflight' && strpos(storage_html($controller), 'value="start"') !== false, 'new preflight enables restart after completed rollback');
$journal->state = array_merge($base, ['phase' => 'copying', 'checkpoint' => ['completed_rows' => 123], 'rollback_days' => 30]);
$controller = new StorageOptimization($engine, true, $serverEvidence);
$html = storage_html($controller);
storage_check(strpos($html, '123 rows copied') !== false && strpos($html, '<progress') === false, 'actual completed rows display without inventing a total');
foreach (['cancel', 'rollback', 'cleanup'] as $action) {
    $journal->state = array_merge($base, ['phase' => $action === 'cancel' ? 'copying' : 'active', 'rollback_until' => time() + ($action === 'cleanup' ? -60 : 60)]);
    storage_check($controller->perform($transition + ['storage_action' => $action], 'POST') === 'confirmation_required', "$action requires separate acknowledgement");
    storage_check($controller->perform($transition + ['storage_action' => $action, 'confirm_' . $action => '1'], 'POST') === 'updated', "confirmed $action accepted");
}
$journal->state = array_merge($base, ['phase' => 'active', 'rollback_until' => time() - 60]);
storage_check($controller->perform($transition + ['storage_action' => 'rollback', 'confirm_rollback' => '1'], 'POST') === 'unavailable', 'expired rollback refused');
$journal->state = array_merge($base, ['phase' => 'active', 'rollback_until' => time() + 60]);
storage_check($controller->perform($transition + ['storage_action' => 'cleanup', 'confirm_cleanup' => '1'], 'POST') === 'unavailable', 'early cleanup refused');
$journal->state = array_merge($base, ['phase' => 'copying']);
$driver->fail = true;
storage_check($controller->perform($transition + ['storage_action' => 'continue'], 'POST') === 'operation_failed', 'driver failure returns generic result');
$html = storage_html($controller);
storage_check(strpos($html, 'value="repair"') !== false && strpos($html, 'value="continue"') === false, 'interrupted intent offers repair only');
storage_check(strpos($html, 'visitor@example.test') === false && strpos($html, '<script>') === false && strpos($html, 'private-backup-path') === false, 'failure screen leaks no raw error or evidence');
storage_check($controller->perform($transition + ['storage_action' => 'continue'], 'POST') === 'unavailable', 'retry before repair blocked');
storage_check($controller->perform($transition + ['storage_action' => 'repair'], 'POST') === 'updated', 'repair inspects interrupted state');
$driver->fail = false;
$before = $driver->steps;
storage_check($controller->perform($transition + ['storage_action' => 'continue'], 'POST') === 'updated' && $driver->steps === $before + 1, 'manual continuation executes exactly one driver step');
$writes = $journal->writes;
$controller->hooks(); storage_html($controller); storage_html($controller);
storage_check($journal->writes === $writes, 'hook registration and status reload do not write the journal');
$journal->failRead = true;
$html = storage_html($controller);
storage_check(strpos($html, 'value="start"') === false && strpos($html, 'value="continue"') === false && strpos($html, 'private_database') === false, 'unreadable journal disables all mutations and hides raw errors');
storage_check($controller->perform($request, 'POST') === 'operation_failed' && $journal->writes === $writes, 'unreadable journal cannot start a second operation');
$journal->failRead = false;

// Render the real view for every UI state; inspect native keyboard and labeling contracts.
foreach (['standard', 'available', 'checking', 'ready', 'insufficient', 'unsupported', 'copying', 'paused', 'verifying', 'optimized', 'failed-recoverable', 'rollback', 'restored', 'repair'] as $state) {
    $model = StorageOptimization::presentation(['state' => $state, 'completed_rows' => 3, 'total_rows' => 10]);
    $model += ['actions' => ['preflight', 'start', 'continue', 'pause', 'resume', 'cancel', 'rollback', 'cleanup', 'repair'], 'qualified' => true, 'can_start' => true, 'notice' => 'updated', 'rollback_until' => time(), 'rollback_days' => 7];
    ob_start(); require dirname(__DIR__) . '/admin/view/storage-optimization.php'; $html = ob_get_clean();
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    libxml_clear_errors(); libxml_use_internal_errors($previous);
    $xpath = new DOMXPath($document);
    storage_check($xpath->query('//h1')->length === 1 && strpos($html, esc_html($model['label'])) !== false, "$state has a screen title and translated status heading");
    $ids = [];
    foreach ($xpath->query('//*[@id]') as $node) { $ids[] = $node->getAttribute('id'); }
    storage_check(count($ids) === count(array_unique($ids)), "$state contains no duplicate label targets");
    foreach ($xpath->query('//form') as $form) {
        storage_check($form->getAttribute('method') === 'post' && $form->getAttribute('action') === StorageOptimization::url(), "$state form uses local POST action");
        storage_check($xpath->query('.//input[@name="_wpnonce"]', $form)->length === 1, "$state form includes nonce");
    }
    storage_check($xpath->query('//input[@type="checkbox" and @required and parent::label]')->length === 5, "$state confirmation inputs are native labeled required controls");
    storage_check($xpath->query('//textarea[@readonly and @aria-describedby and @dir="ltr"]')->length === 1 && $xpath->query('//label[@for="slimstat-storage-diagnostics"]')->length === 1, "$state diagnostics are keyboard-copyable and labeled");
    storage_check($xpath->query('//progress[@max="100" and @value="30" and @aria-labelledby]')->length === 1, "$state measured progress has an accessible name");
    storage_check($xpath->query('//*[@tabindex] | //script')->length === 0, "$state retains native tab order with no required JavaScript");
}

echo "PASS: $checks storage optimization admin assertions\n";
