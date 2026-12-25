<?php
/** Storage optimization screen: no WordPress, database or network. The engine is real; its driver and journal are not. */
namespace SlimStat\Migration {
    final class MigrationService {
        public static $db;
        public static $pending = false;
        public static function analyticsConnection() { return self::$db; }
        public static function migrationsDisabled() { return false; }
        public static function manager() { return new class { public function needsMigration() { return MigrationService::$pending; } }; }
    }
}

namespace SlimStat\Services\Admin {
    /** Whether PHP loads pdo_mysql is up to the test. */
    function extension_loaded($name) { return 'pdo_mysql' === $name ? \Site::$pdo : \extension_loaded($name); }
}

namespace {
    use SlimStat\Migration\MigrationService;
    use SlimStat\Services\Admin\StorageOptimization;
    use SlimStat\StorageOptimization\MigrationDriver;
    use SlimStat\StorageOptimization\MigrationEngine;
    use SlimStat\StorageOptimization\MySqlJournal;
    use SlimStat\StorageOptimization\SiteStorage;

    if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') { http_response_code(403); exit(1); }
    require_once __DIR__ . '/lib/source-scan.php';
    define('ABSPATH', '/');
    define('SLIMSTAT_ANALYTICS_VERSION', '9.9.9');
    define('SLIMSTAT_FILE', '/plugin/wp-slimstat.php');
    define('DAY_IN_SECONDS', 86400);
    define('MINUTE_IN_SECONDS', 60);

    /** What the page saw, sent and stored. */
    final class Site {
        public static $can = true;
        public static $pdo = true;
        public static $network = false;
        public static $hooks = [];
        public static $menu = [];
        public static $options = [];
        public static $scheduled = 0;
        public static $scripts = [];
        public static $notices = [];
        public static $screen = 'slimstat_page_slimview2';
        public static $writes = 0;
    }
    final class Answer extends Exception {
        public $body;
        public function __construct($ok, $body, $code) { parent::__construct($ok ? 'ok' : 'error', (int) $code); $this->body = $body; }
    }
    function __($value, $domain = '') { return $value; }
    function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
    function esc_attr($value) { return esc_html($value); }
    function esc_url($value) { return esc_html($value); }
    function esc_textarea($value) { return esc_html($value); }
    function esc_html__($value, $domain = '') { return esc_html($value); }
    function esc_html_e($value, $domain = '') { echo esc_html($value); }
    function current_user_can($capability) { return $capability === 'manage_options' && Site::$can; }
    function is_network_admin() { return Site::$network; }
    function wp_unslash($value) { return stripslashes($value); }
    function wp_verify_nonce($nonce, $action) { return $nonce === 'valid' && $action === 'slimstat_storage_optimization'; }
    function check_ajax_referer($action) { if (!wp_verify_nonce($_REQUEST['_ajax_nonce'] ?? '', $action)) { throw new Answer(false, null, 403); } }
    function wp_send_json_error($body = null, $code = 200) { throw new Answer(false, $body, $code); }
    function wp_send_json_success($body = null) { throw new Answer(true, $body, 200); }
    function admin_url($path) { return '/wp-admin/' . $path; }
    function plugins_url($path, $file) { return '/plugin' . $path; }
    function wp_enqueue_script($handle, ...$more) { Site::$scripts[$handle] = $more; }
    function wp_localize_script($handle, $name, $data) { Site::$scripts[$name] = $data; }
    function number_format_i18n($number, $decimals = 0) { return number_format($number, $decimals); }
    function size_format($bytes, $decimals = 0) { return number_format($bytes / 1048576, $decimals) . ' MB'; }
    function wp_create_nonce($action) { return $action === 'slimstat_storage_optimization' ? 'valid' : 'wrong-action'; }
    function add_action($name, $callback, $priority = 10) { Site::$hooks[$name] = $callback; }
    function add_submenu_page(...$args) { Site::$menu = $args; return 'slimstat_page_slimstat_storage_optimization'; }
    function wp_date($format, $time) { return gmdate($format, $time); }
    function wp_die($message, $title = '', $args = []) { throw new RuntimeException($message, $args['response'] ?? 500); }
    function get_bloginfo($what) { return '6.9'; }
    function get_current_screen() { return (object) ['id' => Site::$screen]; }
    function get_option($name, $default = false) { return Site::$options[$name] ?? (['date_format' => 'Y-m-d', 'time_format' => 'H:i'][$name] ?? $default); }
    function update_option($name, $value, $autoload = null) { ++Site::$writes; Site::$options[$name] = $value; }
    function delete_option($name) { ++Site::$writes; unset(Site::$options[$name]); }
    function wp_next_scheduled($hook) { return Site::$scheduled; }
    function wp_schedule_single_event($time, $hook) { ++Site::$writes; Site::$scheduled = $time; }
    function wp_clear_scheduled_hook($hook) { ++Site::$writes; Site::$scheduled = 0; }
    class wp_slimstat { public static $settings = ['version' => SLIMSTAT_ANALYTICS_VERSION]; }
    class wp_slimstat_admin {
        public static $main_menu_slug = 'slimview2';
        public static function show_dismissible_notice(...$args) { Site::$notices[] = $args; }
    }
    /** Only what the page asks the database for. */
    class wpdb {
        public $prefix = 'wp_';
        public $dbhost = 'db.example.test';
        public function __get($name) { return $this->$name; }
        public $options = 'row_format=DYNAMIC';
        public $fail = false;
        public function prepare($sql, ...$args) { return $sql; }
        public function suppress_errors($suppress = true) { return false; }
        public function query($sql) { check('SET SESSION information_schema_stats_expiry=0' === $sql, 'the page itself runs no other statement'); }
        public function parse_db_host($host) { return [$host, null, null, false]; }
        public function db_server_info() { return '8.0.46'; }
        public function get_var($sql) {
            if ($this->fail) { throw new RuntimeException('SELECT secret_table visitor@example.test'); }
            return false !== strpos($sql, 'CREATE_OPTIONS') ? $this->options : '1048576000';
        }
    }
    $GLOBALS['wpdb'] = MigrationService::$db = new wpdb();

    $root = dirname(__DIR__) . '/src/';
    foreach (['Schema/Schema', 'StorageOptimization/ConnectionBound', 'StorageOptimization/MigrationState', 'StorageOptimization/Journal', 'StorageOptimization/MigrationDriver', 'StorageOptimization/MigrationEngine', 'StorageOptimization/MySqlPrimitives', 'StorageOptimization/MySqlJournal', 'StorageOptimization/SiteStorage', 'Services/Admin/StorageOptimization'] as $file) { require $root . $file . '.php'; }

    final class PageJournal implements \SlimStat\StorageOptimization\Journal {
        public $state = [];
        public $writes = 0;
        /** @var Throwable|null */
        public $error;
        public function lock(): void {}
        public function unlock(): void {}
        public function read(): array { if ($this->error) { throw $this->error; } return $this->state; }
        public function write(array $state): void { ++$this->writes; $this->state = $state; }
    }
    final class PageDriver implements MigrationDriver {
        public $reasons = [];
        public $answers = [];
        public $steps = [];
        /** @var Throwable|null */
        public $error;
        public function preflight(array $answers): array {
            $this->answers = $answers;
            $reasons = $this->reasons;
            if (empty($answers['backup_confirmed'])) { $reasons[] = 'backup'; }
            if (($answers['space_confirmed'] ?? 0) < 900) { $reasons[] = 'space_unconfirmed'; }
            return ['ready' => !$reasons, 'reasons' => $reasons, 'required_bytes' => 1000, 'current_bytes' => 5000, 'available_bytes' => $answers['available_bytes'] ?? null];
        }
        public function step(string $operation, array $checkpoint, int $rowLimit): array {
            $this->steps[] = $operation;
            if ($this->error) { throw $this->error; }
            return ['done' => false, 'checkpoint' => ['completed_rows' => 40, 'total_rows' => 100] + $checkpoint];
        }
        public function recover(array $state): array { return ['phase' => $state['phase'], 'checkpoint' => $state['checkpoint']]; }
    }

    $checks = 0;
    function check($ok, $message) {
        global $checks;
        ++$checks;
        if (!$ok) { fwrite(STDERR, "FAIL: $message\n"); exit(1); }
    }
    function state($phase, array $more = []) {
        return $more + ['phase' => $phase, 'checkpoint' => [], 'batch' => 100, 'attempts' => 0, 'rollback_days' => 7, 'intent' => null, 'last_error' => null]
            + ($phase === 'paused' ? ['resume_phase' => 'copying'] : [])
            + (in_array($phase, ['active', 'rolling_back', 'rolled_back', 'cleaning', 'complete'], true) ? ['rollback_until' => time() + 86400] : []);
    }
    /** A page in one state, as one request sees it. */
    function page(array $state = []) {
        global $journal, $driver;
        $journal = new PageJournal();
        $journal->state = $state;
        $driver = new PageDriver();
        return new StorageOptimization(new SiteStorage(new MigrationEngine($driver, $journal)));
    }
    function html($page) {
        ob_start();
        try { $page->renderPage(); return ob_get_contents(); }
        finally { ob_end_clean(); }
    }
    function xpath($html) {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        return new DOMXPath($dom);
    }
    /** Actions a person sees, with scripts on or off. */
    function offered($html) {
        $out = [];
        foreach (xpath($html)->query('//form//input[@name="storage_action"]') as $input) { $out[] = $input->getAttribute('value'); }
        sort($out);
        return $out;
    }
    function ask($action, array $more = []) { return $more + ['storage_action' => $action, '_wpnonce' => 'valid']; }
    function ajax($page, $nonce = 'valid') {
        $_REQUEST = ['_ajax_nonce' => $nonce];
        try { $page->ajaxContinue(); } catch (Answer $answer) { return $answer; }
        throw new RuntimeException('no answer');
    }
    $stuck = ['attempts' => MigrationEngine::ATTEMPTS];

    // ── This release: no site can start a conversion ──────────────────────────
    // Must run first: the constant below switches the start on for the rest of this file.
    $compactOption = 'row_format=DYNAMIC COMPRESSION="zlib"';
    $yes = ['rollback_days' => '7', 'confirm_backup' => '1', 'confirm_space' => '1000'];
    foreach (['none' => [], 'cancelled' => state('cancelled'), 'complete' => state('complete')] as $name => $state) {
        $page = page($state);
        $html = html($page);
        check(offered($html) === [], "release, $name: the page offers no check and no start");
        check(strpos($html, 'Not available in this version') !== false && strpos($html, 'nothing you need to do') !== false, "release, $name: and says so in plain words");
        check(strpos($html, 'much less disk space') === false, "release, $name: without promising savings");
        foreach (['check', 'start'] as $action) {
            check($page->perform(ask($action, $yes), 'POST') === 'unavailable' && $journal->writes === 0 && $driver->answers === [], "release, $name: a direct '$action' request is refused before the server is tested");
        }
        foreach ([[], ['standard' => false]] as $answers) {
            $refused = '';
            try { (new SiteStorage(new MigrationEngine($driver, $journal)))->start($answers + ['rollback_days' => 7, 'backup_confirmed' => true, 'space_confirmed' => 1000]); } catch (RuntimeException $error) { $refused = $error->getMessage(); }
            check($refused === 'The smaller layout is not available in this version.' && $journal->writes === 0, "release, $name: no other caller can start it either");
        }
    }
    $page = page();
    foreach (['', 'slimview1', ['slimstat_storage_optimization']] as $asked) {
        $_GET = ['page' => $asked]; Site::$menu = [];
        $page->registerPage();
        check(Site::$menu === [], 'release: no menu entry');
    }
    $_GET = ['page' => 'slimstat_storage_optimization'];
    $page->registerPage();
    check(Site::$menu !== [], 'release: a reminder link or a typed address still opens the page');
    $_GET = []; Site::$menu = [];
    $journal->error = new RuntimeException('no PDO', MySqlJournal::UNSUPPORTED);
    check(strpos(html($page), 'Not available in this version') !== false && strpos(html($page), 'MySQL 8.0.13') === false, 'release: a server that could not convert is not told to change its database');
    $journal->error = new RuntimeException('gone');
    check(strpos(html($page), 'The state could not be read') !== false, 'release: a state that cannot be read is not hidden');
    // A site that is already converted, or half way, keeps every way out.
    MigrationService::$db->options = $compactOption;
    $page = page(state('complete'));
    check(offered(html($page)) === ['check'], 'release: a converted site can check the way back');
    check($page->perform(ask('check'), 'POST') === 'checked' && $driver->answers['standard'] === true && offered(html($page)) === ['start'], 'release: and gets the form');
    $page = page(state('complete'));
    check($page->perform(ask('start', $yes), 'POST') === 'updated' && $journal->state['phase'] === 'preparing' && $driver->answers['standard'] === true, 'release: and can return to the standard layout');
    MigrationService::$db->options = '';
    foreach ([['copying', ['cancel', 'continue', 'pause']], ['paused', ['cancel', 'resume']], ['active', ['rollback']], ['rolled_back', ['cleanup']]] as [$phase, $ways]) {
        check(offered(html(page(state($phase)))) === $ways, "release, $phase: open work keeps its actions");
    }
    check(ajax(page(state('copying')))->getMessage() === 'ok' && $driver->steps !== [], 'release: and goes on');
    Site::$options = []; Site::$scheduled = 0; Site::$writes = 0;
    define('SLIMSTAT_COMPACT_STORAGE', true);

    // ── Registration ──────────────────────────────────────────────────────────
    $page = page();
    $page->hooks();
    $page->registerPage();
    check(isset(Site::$hooks['admin_menu'], Site::$hooks['load-slimstat_page_slimstat_storage_optimization'], Site::$hooks['wp_ajax_slimstat_storage_continue']), 'screen and its request handlers are registered');
    check(!preg_grep('/nopriv/', array_keys(Site::$hooks)), 'nothing is registered for visitors');
    check(Site::$menu[0] === 'slimview2' && Site::$menu[3] === 'manage_options', 'sits in the SlimStat menu for people who manage settings');
    Site::$can = false; Site::$menu = [];
    $page->registerPage();
    check(Site::$menu === [], 'other people do not get the menu entry');
    Site::$can = true;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $page->handleRequest();
    check(Site::$scripts['slimstat_storage_optimization'][0] === '/plugin/admin/assets/js/storage-optimization.js' && Site::$scripts['SlimStatStorage']['nonce'] === 'valid', 'the page loads its own script');
    check(is_file(dirname(__DIR__) . '/admin/assets/js/storage-optimization.js'), 'which exists');

    // ── Who may do it, and how ────────────────────────────────────────────────
    foreach (['can' => false, 'network' => true] as $what => $value) {
        $before = Site::$$what;
        Site::$$what = $value;
        $page = page(state('copying'));
        $journal->error = new LogicException('must not be read');
        try { html($page); check(false, 'page must be refused'); } catch (RuntimeException $error) { check($error->getCode() === 403, "$what: page refused before the state is read"); }
        check($page->perform(ask('pause'), 'POST') === 'forbidden', "$what: action refused");
        $answer = ajax($page);
        check($answer->getMessage() === 'error' && $answer->getCode() === 403, "$what: background work refused");
        check($driver->steps === [], "$what: nothing ran");
        Site::$$what = $before;
    }
    $page = page(state('copying'));
    $journal->error = new LogicException('must not be read');
    foreach ([['x'], '', 'invalid', null] as $nonce) { check($page->perform(['_wpnonce' => $nonce] + ask('pause'), 'POST') === 'invalid_request', 'request without a valid nonce is refused'); }
    check($page->perform(ask('pause'), 'GET') === 'invalid_request', 'following a link changes nothing');
    check(ajax($page, 'invalid')->getCode() === 403, 'background work needs the nonce');

    // ── Opening the page only reads ───────────────────────────────────────────
    $all = ['none' => [], 'paused' => state('paused'), 'active' => state('active'), 'rolled_back' => state('rolled_back'), 'cancelled' => state('cancelled'), 'space' => state('cancelled', ['cancelled_for' => 'space']), 'complete' => state('complete')];
    foreach (SiteStorage::WORKING as $phase) {
        $all[$phase] = state($phase);
        $all[$phase . ' stopped'] = state($phase, $stuck + ['last_error' => 'busy', 'intent' => ['preparing' => 'prepare', 'copying' => 'copy', 'verifying' => 'verify', 'cutting_over' => 'cutover', 'rolling_back' => 'rollback', 'cancelling' => 'cancel', 'cleaning' => 'cleanup'][$phase]]);
    }
    $all['expired'] = state('active', ['rollback_until' => time() - 1]);
    $all['cleaning mismatch'] = ['last_error' => 'mismatch'] + $all['cleaning stopped'];
    $expected = [
        'none' => ['check'], 'cancelled' => ['check'], 'space' => ['check'], 'complete' => ['check'],
        'paused' => ['cancel', 'resume'], 'active' => ['rollback'], 'expired' => ['cleanup', 'rollback'], 'rolled_back' => ['cleanup'],
        'preparing' => ['cancel', 'continue', 'pause'], 'copying' => ['cancel', 'continue', 'pause'], 'verifying' => ['cancel', 'continue', 'pause'],
        'cutting_over' => ['continue'], 'rolling_back' => ['cancel', 'continue'], 'cancelling' => ['continue'], 'cleaning' => ['continue'],
        'preparing stopped' => ['cancel', 'retry'], 'copying stopped' => ['cancel', 'retry'], 'verifying stopped' => ['cancel', 'retry'], 'cutting_over stopped' => ['cancel', 'retry'],
        'rolling_back stopped' => ['cancel', 'retry'], 'cancelling stopped' => ['retry'], 'cleaning stopped' => ['retry'], 'cleaning mismatch' => ['forceCleanup', 'retry'],
    ];
    check(array_diff_key($all, $expected) === [], 'every state is covered');
    $every = ['check', 'start', 'pause', 'resume', 'retry', 'cancel', 'rollback', 'cleanup', 'forceCleanup', 'continue', 'delete', 'Cancel', '', 'status', '__construct'];
    foreach ($all as $name => $state) {
        Site::$writes = 0;
        $page = page($state);
        $html = html($page);
        check(Site::$writes === 0 && $journal->writes === 0 && $driver->steps === [] && $driver->answers === [], "$name: opening the page changes nothing");
        check(offered($html) === $expected[$name], "$name: offers " . implode(',', offered($html)));
        $dom = xpath($html);
        check($dom->query('//h1')->length === 1, "$name: one main heading");
        $ids = array_map(static function ($node) { return $node->nodeValue; }, iterator_to_array($dom->query('//@id')));
        check($ids === array_unique($ids), "$name: ids are unique");
        foreach ($dom->query('//@for | //@aria-labelledby | //@aria-describedby') as $ref) { check(in_array($ref->nodeValue, $ids, true), "$name: label points to an element"); }
        foreach ($dom->query('//form') as $form) {
            check($form->getAttribute('method') === 'post' && $dom->query('.//input[@name="_wpnonce" and @value="valid"]', $form)->length === 1, "$name: forms are protected");
            check($dom->query('.//button[@type="submit"]', $form)->length === 1 && trim($dom->query('.//button', $form)->item(0)->textContent) !== '', "$name: one named button");
        }
        foreach ($dom->query('//input[@type="checkbox"]') as $box) { check($box->hasAttribute('required') && $box->parentNode->nodeName === 'label' && trim($box->parentNode->textContent) !== '', "$name: boxes are required and have a label"); }
        check($dom->query('//*[@tabindex] | //script | //*[@style]')->length === 0, "$name: native controls only");
        check($dom->query('//textarea[@readonly and @aria-describedby]')->length === 1, "$name: details can be copied");
        check($dom->query('//progress')->length === ($name === 'paused' || in_array($name, SiteStorage::WORKING, true) ? 1 : 0), "$name: progress only while there is some");
        check($dom->query('//progress[@data-running]')->length === (in_array($name, SiteStorage::WORKING, true) ? 1 : 0), "$name: the script continues only running work");
        // The same list is enforced when a request comes in, whatever the page showed.
        foreach ($every as $action) {
            if (in_array($action, $expected[$name], true) || ('start' === $action && ['check'] === $expected[$name])) { continue; }
            $page = page($state);
            check($page->perform(ask($action, ['confirm_' . $action => '1']), 'POST') === 'unavailable' && $driver->steps === [] && $journal->writes === 0, "$name: refuses '$action'");
        }
        foreach (array_intersect(['cancel', 'rollback', 'cleanup', 'forceCleanup'], $expected[$name]) as $action) {
            check($dom->query('//input[@type="checkbox" and @name="confirm_' . $action . '"]')->length === 1, "$name: '$action' has its own box");
            foreach ([[], ['confirm_' . $action => ['1']], ['confirm_' . $action => 'on'], ['confirm' => '1']] as $answer) {
                $page = page($state);
                check($page->perform(ask($action, $answer), 'POST') === 'confirmation_required' && $journal->writes === 0, "$name: '$action' needs the box");
            }
        }
    }
    foreach ([['pause'], null, 7] as $action) { check(page(state('copying'))->perform(['storage_action' => $action] + ask(''), 'POST') === 'unavailable', 'other input types are refused'); }

    // ── What the actions do ───────────────────────────────────────────────────
    foreach ([['copying', 'pause', 'paused'], ['paused', 'resume', 'copying'], ['copying', 'cancel', 'cancelling'], ['active', 'rollback', 'rolling_back'], ['rolled_back', 'cleanup', 'cleaning'], ['expired', 'cleanup', 'cleaning'], ['rolling_back', 'cancel', 'active']] as [$name, $action, $phase]) {
        $page = page($all[$name]);
        Site::$options = 'active' === $phase ? [SiteStorage::OPTION => ['phase' => 'active']] : []; // Already announced, so no table is touched here.
        check($page->perform(ask($action, ['confirm_' . $action => '1']), 'POST') === 'updated', "$name: $action works");
        check($journal->state['phase'] === $phase && Site::$options[SiteStorage::OPTION]['phase'] === $phase, "$name: $action leads to $phase");
        check((Site::$scheduled > 0) === in_array($phase, SiteStorage::WORKING, true), "$phase: scheduled only when there is work");
    }
    $page = page($all['copying stopped']);
    check($page->perform(ask('retry'), 'POST') === 'updated' && $journal->state['attempts'] === 0 && $journal->state['intent'] === null, 'trying again starts the count again');

    // ── Check and start ───────────────────────────────────────────────────────
    $page = page();
    check($page->perform(ask('check', ['confirm_backup' => '1', 'confirm_space' => '1000', 'available_bytes' => '99999', 'standard' => '1']), 'POST') === 'checked', 'check runs');
    check($driver->answers === ['standard' => false, 'available_bytes' => null] && $journal->writes === 0, 'a check takes nothing from the request');
    $html = html($page);
    check(offered($html) === ['start'] && strpos($html, 'Ready to start') !== false, 'a site that can start gets the form');
    $dom = xpath($html);
    check($dom->query('//input[@name="confirm_backup"]')->length === 1 && $dom->query('//input[@name="confirm_space" and @value="1000"]')->length === 1, 'backup and unknown free space are asked');
    check($dom->query('//input[@name="rollback_days" and @type="number" and @min="1" and @max="90" and @value="7"]')->length === 1, 'the period has a safe default');
    check(strpos($html, 'cannot measure the free space') !== false && strpos($html, '280.0 MB to 450.0 MB') !== false, 'sizes are explained');
    // Regression: random rows converted to 70% of their size, not the 28-45% the page promised for every site.
    check(strpos($html, 'typical sites need about 280.0 MB to 450.0 MB') !== false && strpos($html, 'already compressed or encrypted saves less') !== false, 'the estimate is for typical data and names data that does not shrink');
    foreach (['', '0', '-1', '91', '7.5', '7e1', ' 7', '07', "7\n", ['7'], null] as $days) {
        $page = page();
        check($page->perform(ask('start', ['rollback_days' => $days, 'confirm_backup' => '1', 'confirm_space' => '1000']), 'POST') === 'invalid_period' && $journal->writes === 0, 'period refused');
    }
    foreach ([[], ['confirm_backup' => '1'], ['confirm_backup' => '1', 'confirm_space' => '899'], ['confirm_backup' => 'yes', 'confirm_space' => '1000'], ['confirm_backup' => '1', 'confirm_space' => '1e9'], ['confirm_backup' => '1', 'confirm_space' => ['1000']]] as $answer) {
        $page = page();
        check($page->perform(ask('start', ['rollback_days' => '30'] + $answer), 'POST') === 'confirmation_required' && $journal->writes === 0, 'start needs both boxes');
        check(xpath(html($page))->query('//input[@name="rollback_days" and @value="30"]')->length === 1, 'and keeps the chosen period');
    }
    $page = page();
    check($page->perform(ask('start', ['rollback_days' => '30', 'confirm_backup' => '1', 'confirm_space' => '1000', 'standard' => '1']), 'POST') === 'updated', 'start works');
    check($journal->state['phase'] === 'preparing' && $journal->state['rollback_days'] === 30 && $driver->answers['standard'] === false, 'with the chosen period; the direction comes from the database');
    foreach (['version', 'compression', 'permissions', 'engine', 'structure', 'triggers', 'already', 'leftovers', 'space_low'] as $reason) {
        $page = page();
        $driver->reasons = [$reason];
        $page->perform(ask('check'), 'POST');
        $html = html($page);
        check(offered($html) === ['check'] && xpath($html)->query('//ul/li')->length === 1, "$reason: explained, and nothing can start");
        $page = page();
        $driver->reasons = [$reason];
        check($page->perform(ask('start', ['rollback_days' => '7', 'confirm_backup' => '1', 'confirm_space' => '1000']), 'POST') === 'confirmation_required' && $journal->writes === 0, "$reason: a direct request cannot start either");
    }
    MigrationService::$pending = true;
    $page = page();
    check($page->perform(ask('start', ['rollback_days' => '7', 'confirm_backup' => '1', 'confirm_space' => '1000']), 'POST') === 'confirmation_required' && $journal->writes === 0, 'waiting database updates come first');
    check(strpos(html($page), 'Migration screen') !== false, 'and the page says where');
    MigrationService::$pending = false;
    MigrationService::$db->options = 'row_format=DYNAMIC COMPRESSION="zlib"';
    $page = page($all['complete']);
    $html = html($page);
    check(strpos($html, 'Smaller layout in use') !== false, 'the page reads the layout from the database');
    check(strpos($html, 'real size, which is usually smaller') !== false && strpos($html, 'real, smaller size') === false, 'the reported size is not promised to shrink: random data does not');
    $page->perform(ask('check'), 'POST');
    check($driver->answers['standard'] === true && strpos(html($page), 'Return to the standard layout') !== false, 'a converted site can go back');
    MigrationService::$db->options = '';

    // ── Progress ──────────────────────────────────────────────────────────────
    foreach ([['copying', 40, 0, 20.0], ['verifying', 100, 40, 70.0], ['verifying', 100, 100, 99], ['copying', 300, 0, 50.0], ['cutting_over', 100, 100, 99], ['rolling_back', 100, 40, 40.0], ['cleaning', 100, 40, 40.0], ['cancelling', 40, 0, null], ['preparing', 0, 0, 0]] as [$phase, $copied, $verified, $percent]) {
        $progress = StorageOptimization::progress(state($phase) + ['completed_rows' => $copied, 'verified_rows' => $verified, 'total_rows' => 100]);
        check(null === $percent ? null === $progress['percent'] : (float) $progress['percent'] === (float) $percent, "$phase $copied/$verified shows " . var_export($progress['percent'], true));
        check($progress['running'] && $progress['label'] !== '', "$phase has a name");
    }
    check(StorageOptimization::progress(state('copying') + ['completed_rows' => 5, 'total_rows' => 0])['percent'] === 0.0, 'an unknown total is not a finished job');
    check(StorageOptimization::progress(state('copying') + ['completed_rows' => 1500, 'total_rows' => 1000])['rows'] === '1,500 rows', 'an estimate that was too low is not shown');

    // ── Work done for the open page ───────────────────────────────────────────
    $page = page(state('copying', ['intent' => 'copy', 'last_error' => 'busy', 'attempts' => 4]));
    $driver->error = new RuntimeException('Duplicate entry visitor@example.test for key wp_secret', 1062);
    $answer = ajax($page);
    check($answer->getMessage() === 'ok' && $answer->body['running'] === false && $driver->steps === ['copy'], 'the page learns when automatic work stops');
    check(strpos(json_encode($answer->body), 'visitor@') === false, 'without the database error');
    check(Site::$options[SiteStorage::OPTION]['stopped'] === true && Site::$scheduled === 0, 'and people are told');
    $page = page(state('copying'));
    $journal->error = new RuntimeException('SELECT secret');
    $answer = ajax($page);
    check($answer->getCode() === 503 && $answer->body === null, 'a dead database is an error the page tries again');

    // ── No raw errors, names or visitor data ──────────────────────────────────
    foreach ([[MySqlJournal::BUSY, 'busy'], [MySqlJournal::UNSUPPORTED, 'unsupported'], [0, 'failed'], [1045, 'failed']] as [$code, $result]) {
        $page = page(state('copying'));
        $journal->error = new RuntimeException("Access denied for user 'secret_user'@'db.example.test' SELECT visitor@example.test </textarea><script>", $code);
        check($page->perform(ask('pause'), 'POST') === $result, "code $code becomes '$result'");
        $html = html($page);
        check(!preg_match('/secret|visitor@|db\.example|<script|SELECT/', $html), "code $code: the page shows none of the error");
        check(offered($html) === [], "code $code: and offers nothing");
    }
    // Regression: a PHP without pdo_mysql was told its MySQL version was too old.
    $page = page(state('copying'));
    $journal->error = new RuntimeException('PDO for MySQL is not available.', MySqlJournal::UNSUPPORTED);
    check(strpos(html($page), 'MySQL 8.0.13 or newer') !== false, 'an old database server is named');
    Site::$pdo = false;
    $html = html($page);
    check(strpos($html, 'PHP extension pdo_mysql') !== false && strpos($html, 'MySQL 8.0.13') === false, 'without pdo_mysql the page names the extension, not the server version');
    check(strpos($html, 'pdo_mysql: missing') !== false, 'and the details for support say so');
    Site::$pdo = true;
    check(strpos(html($page), 'pdo_mysql: missing') === false, 'details mention pdo_mysql only when it is missing');
    // Regression: a converted site that lost pdo_mysql was told the standard layout was in use and nothing was needed.
    MigrationService::$db->options = 'row_format=DYNAMIC COMPRESSION="zlib"';
    Site::$pdo = false;
    $html = html($page);
    check(strpos($html, 'Smaller layout') !== false || strpos($html, 'compression saves') !== false, 'the page still shows the layout in use');
    check(strpos($html, 'nothing you need to do') === false && strpos($html, 'cannot change the layout until that is fixed') !== false, 'a converted site is not told the standard layout is in use');
    Site::$pdo = true;
    MigrationService::$db->options = '';
    MigrationService::$db->fail = true;
    check(!preg_match('/secret|visitor@/', html(page(state('copying')))), 'nor when the layout cannot be read');
    MigrationService::$db->fail = false;
    $page = page(state('copying', $stuck + ['intent' => 'copy', 'last_error' => '<b>SELECT</b>']));
    check(strpos(html($page), '<b>SELECT') === false, 'stored words are escaped');
    $_GET = ['storage_result' => '<script>x</script>'];
    $page = page();
    $page->handleRequest();
    check(strpos(html($page), 'role="status"') === false || strpos(html($page), '<script>x') === false, 'an unknown message is not shown');
    $_GET = ['storage_result' => ['updated']];
    $page->handleRequest();
    check(xpath(html($page))->query('//div[@role="status"]')->length === 0, 'nor another type');

    // ── Reminder ──────────────────────────────────────────────────────────────
    $remind = static function (?array $open = null, $screen = 'slimstat_page_slimview2') use (&$journal) {
        Site::$options = null === $open ? [] : [SiteStorage::OPTION => $open + ['until' => time() + 60, 'stopped' => false]];
        Site::$screen = $screen;
        Site::$notices = [];
        Site::$writes = 0;
        $page = page();
        $journal->error = new LogicException('a reminder must not open the journal');
        $page->showReminder();
        return Site::$notices;
    };
    Site::$scheduled = 0;
    check($remind() === [] && Site::$writes === 0, 'nothing on a normal site');
    check($remind(['phase' => 'copying', 'stopped' => true])[0][4] === 'error', 'a stop asks for a decision');
    check($remind(['phase' => 'copying', 'stopped' => true], 'dashboard') === [], 'only on SlimStat screens');
    check($remind(['phase' => 'copying', 'stopped' => true], 'slimstat_page_slimstat_storage_optimization') === [], 'and not on the page that explains it');
    check($remind(['phase' => 'active']) === [] && $remind(['phase' => 'paused']) === [], 'nothing while there is nothing to do');
    check($remind(['phase' => 'active', 'until' => time() - 1])[0][4] === 'info' && count($remind(['phase' => 'rolled_back'])) === 1, 'a copy that can go is mentioned');
    check(Site::$scheduled === 0, 'reminders schedule nothing');
    check($remind(['phase' => 'copying']) === [] && Site::$scheduled > 0, 'work that lost its scheduled event gets a new one');
    $remind(['phase' => 'copying']);
    check(Site::$writes === 0, 'only once');
    Site::$can = false;
    check($remind(['phase' => 'copying', 'stopped' => true]) === [], 'other people see nothing');

    // Activation after a deactivation mid-copy: the work gets its event back without a screen being opened.
    Site::$scheduled = 0;
    Site::$options = [SiteStorage::OPTION => ['phase' => 'copying', 'until' => 0, 'stopped' => false]];
    SiteStorage::wake();
    check(Site::$scheduled > 0, 'wake plans the next piece of open work');
    Site::$scheduled = 0;
    Site::$options = [SiteStorage::OPTION => ['phase' => 'copying', 'until' => 0, 'stopped' => true]];
    SiteStorage::wake();
    check(Site::$scheduled === 0, 'but not for work that waits on a person');
    check(preg_match('/init_environment\(\);[^}]*SiteStorage::wake\(\);/', slimstat_strip_comments_and_strings(file_get_contents(dirname(__DIR__) . '/wp-slimstat.php'))) === 1, 'single-site activation wakes open work');

    echo "PASS: $checks storage optimization screen checks\n";
}
