<?php

/**
 * Integration test for output escaping in wp_slimstat_reports::raw_results_to_html()
 *
 * Covers: #243, #244 — Defense-in-depth output escaping for reports default case
 * Source: admin/view/wp-slimstat-reports.php (default case + filter link wrapper)
 *
 * This test boots a minimal WordPress core environment so the real esc_url() is available,
 * loads the real wp_slimstat_reports class, calls raw_results_to_html() with test data
 * containing XSS payloads, captures the rendered HTML via ob_start()/ob_get_clean(), and
 * asserts the output is safely escaped.
 *
 * Run: php tests/reports-output-escaping-test.php
 */

declare(strict_types=1);

$default_wp_load_path = dirname(__DIR__, 4) . '/wp-load.php';
$wp_load_override     = getenv('TESTS_WP_LOAD_PATH');
$wp_load_path         = (false !== $wp_load_override && '' !== trim($wp_load_override)) ? trim($wp_load_override) : $default_wp_load_path;

if (is_dir($wp_load_path)) {
    $wp_load_path = rtrim($wp_load_path, '/\\') . '/wp-load.php';
}

if (!file_exists($wp_load_path)) {
    fwrite(STDERR, "ERROR: wp-load.php not found at {$wp_load_path}. Set TESTS_WP_LOAD_PATH to an absolute wp-load.php path or WordPress root.\n");
    exit(1);
}

// A WordPress that cannot reach its database dies through wp_die() with EXIT CODE 0 —
// dead_db()'s die() is a success to any aggregate reading `$?`. Measured on this machine
// with the LocalWP MySQL down: this script printed the full "Error establishing a database
// connection" page and test:all stayed green, a lane silently proving nothing (the
// PITFALLS 38/44 shape, in the one test that is in test:all precisely BECAUSE it needs a
// live WordPress). The shutdown guard turns any exit that did not reach the final verdict
// line into a loud failure.
$GLOBALS['reports_escaping_verdict_reached'] = false;
register_shutdown_function(static function (): void {
    if (empty($GLOBALS['reports_escaping_verdict_reached'])) {
        fwrite(STDERR, "\nFAIL: reports-output-escaping-test exited before reaching its verdict — "
            . "usually WordPress dying on the database connection, which exits 0. A lane that "
            . "cannot boot proves nothing and must say so.\n");
        // A shutdown function cannot change an exit code already set by die(); posix kill
        // is overkill — re-exit non-zero, which PHP honours from shutdown context.
        exit(1);
    }
});

if (!defined('SHORTINIT')) {
    define('SHORTINIT', true);
}

if (!defined('WP_ADMIN')) {
    define('WP_ADMIN', true);
}

require_once $wp_load_path;
require_once ABSPATH . WPINC . '/http.php';
require_once ABSPATH . WPINC . '/class-wp-http.php';
require_once ABSPATH . WPINC . '/kses.php';
// SHORTINIT does not load the block parser stack needed by the default pre_kses hook.
remove_all_filters('pre_kses');

// SHORTINIT omits the HTML API used by KSES. Load its parser and attribute-edit dependencies, guarded
// for older cores. WordPress 7.2 also calls WP_HTML_Processor::is_void(); its parent
// WP_HTML_Tag_Processor must be loaded first. No processor instance is constructed.
foreach ([
    'html5-named-character-references.php',
    'class-wp-html-decoder.php',
    'class-wp-html-span.php',
    'class-wp-html-text-replacement.php',
    'class-wp-html-attribute-token.php',
    'class-wp-html-tag-processor.php',
    'class-wp-html-processor.php',
] as $html_api_file) {
    $html_api_path = ABSPATH . WPINC . '/html-api/' . $html_api_file;
    if (file_exists($html_api_path)) {
        require_once $html_api_path;
    }
}

if (!defined('DOING_AJAX')) {
    define('DOING_AJAX', false);
}

// src/Constants.php is loaded by the plugin bootstrap, which SHORTINIT does not run. Defined
// here rather than required, because Constants.php calls plugin_dir_url()/get_admin_url() and
// SHORTINIT loads neither link-template.php nor the admin. Kept as a map so the control below
// can diff it against the real declaration list — see assert_no_drift().
$slimstat_constants = [
    'SLIMSTAT_ANALYTICS_DIR'       => dirname(__DIR__) . '/',
    'SLIMSTAT_ANALYTICS_URL'       => 'http://example.test/wp-content/plugins/wp-slimstat/',
    'SLIMSTAT_ANALYTICS_ADMIN_URL' => 'http://example.test/wp-admin/',
    'SLIMSTAT_ANALYTICS_SITE'      => 'https://wp-slimstat.com',
];
foreach ($slimstat_constants as $slimstat_const_name => $slimstat_const_value) {
    defined($slimstat_const_name) || define($slimstat_const_name, $slimstat_const_value);
}

$assertions = 0;

function assert_same($expected, $actual, string $message): void
{
    global $assertions;
    $assertions++;

    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$message} (expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . ")\n");
        exit(1);
    }
}

function assert_true($actual, string $message): void
{
    global $assertions;
    $assertions++;

    if ($actual !== true) {
        fwrite(STDERR, "FAIL: {$message} (expected true, got " . var_export($actual, true) . ")\n");
        exit(1);
    }
}

function assert_contains(string $needle, string $haystack, string $message): void
{
    global $assertions;
    $assertions++;

    if (strpos($haystack, $needle) === false) {
        fwrite(STDERR, "FAIL: {$message}\n  Expected to contain: '{$needle}'\n  In: " . substr($haystack, 0, 500) . "\n");
        exit(1);
    }
}

function assert_not_contains(string $needle, string $haystack, string $message): void
{
    global $assertions;
    $assertions++;

    if (strpos($haystack, $needle) !== false) {
        fwrite(STDERR, "FAIL: {$message}\n  Expected NOT to contain: '{$needle}'\n  In: " . substr($haystack, 0, 500) . "\n");
        exit(1);
    }
}

// ─── Minimal WordPress + SlimStat stubs ─────────────────────────────
// Only the functions/classes that the report renderer reaches in this test are stubbed.

if (!function_exists('__')) {
    function __($text, $domain = 'default')
    {
        return $text;
    }
}

if (!function_exists('admin_url')) {
    function admin_url($path = '')
    {
        return 'http://example.com/wp-admin/' . $path;
    }
}

if (!function_exists('is_rtl')) {
    function is_rtl()
    {
        return false;
    }
}

// Historical analytics names need not have a current WordPress account.
if (!function_exists('get_users')) {
    function get_users($args = [])
    {
        return [];
    }
}

if (!function_exists('get_user_by')) {
    function get_user_by($field, $value)
    {
        return false;
    }
}

if (!class_exists('wp_slimstat')) {
    class wp_slimstat
    {
        public static $settings = [
            'async_load'                     => 'off',
            'rows_to_show'                   => 20,
            'show_hits'                      => 'off',
            'show_display_name'              => 'off',
            'convert_ip_addresses'          => 'off',
            'show_complete_user_agent_tooltip' => 'off',
            'limit_results'                  => 0,
        ];
    }
}

if (!class_exists('wp_slimstat_db')) {
    class wp_slimstat_db
    {
        public static $debug_message       = '';
        public static $pageviews           = 100;
        public static $filters_normalized  = ['utime' => [], 'columns' => [], 'misc' => ['start_from' => 0]];

        // Every remaining static the real class declares, with its real default.
        // `$valueless_operators` was added to the real class by de4d94e7 (the #305 value-less
        // filter fix, v5.5.0) and used at wp-slimstat-reports.php:2688 and :2735; the stub was
        // never updated, so this lane died mid-run at the first filter render and reached none
        // of its escaping assertions. assert_no_drift() below is what keeps this list honest.
        public static $columns_names       = [];
        public static $operator_names      = [];
        public static $valueless_operators = ['is_empty', 'is_not_empty'];
        public static $sql_where           = ['columns' => '', 'time_range' => ''];
        public static $all_columns_names   = [];

        /**
         * Mirror the real parser's split-then-decode behavior so delimiter bugs surface here.
         */
        public static function parse_filters($filters_string)
        {
            $result = ['columns' => [], 'date' => [], 'misc' => []];

            if (!empty($filters_string)) {
                foreach (explode('&&&', $filters_string) as $match) {
                    if (!preg_match('/([^\s]+)\s([^\s]+)\s(.+)?/', urldecode($match), $parts)) {
                        continue;
                    }

                    if (isset($parts[1], $parts[2])) {
                        $result['columns'][$parts[1]] = [$parts[2], $parts[3] ?? ''];
                    }
                }
            }

            return $result;
        }
    }
}

// ── CONTROL: nothing here can drift from the source it stands in for ─────────────────────────
//
// A stub missing a static, or a bootstrap missing a constant, does not fail an assertion — it
// FATALS, and takes every assertion after it with it. That is how this lane came to be running
// zero of its escaping checks while `composer test:all` said nothing was wrong. So both
// declaration lists are read from source and diffed against what this file provides.

/**
 * Read a plugin file this test asserts ABOUT, failing by name if it cannot be read.
 *
 * Every source-shape check in this file diffs against a string from disk, and an unreadable
 * subject yields '' — which no `assert_not_contains` can tell from "the dangerous pattern is
 * absent". Naming the read here means the failure says "this file moved" instead of the
 * downstream assertion saying "the escaping is missing", which is a different bug report.
 */
function read_source(string $rel_path): string
{
    $source = @file_get_contents(__DIR__ . '/../' . $rel_path);

    assert_true(
        false !== $source,
        "{$rel_path} is readable — an unreadable subject declares nothing, which every check "
            . 'against it would read as agreement'
    );

    return (string) $source;
}

/**
 * Fail if $rel_path declares a name this file does not provide.
 *
 * The docblock here used to say "an unreadable file needs no separate branch: it yields no
 * matches, and the vacuity assertion below is what fires". True — but it covered only one of
 * the two ways this control stops being a control. The other: preg_match_all() FAILS, returns
 * false, and leaves $declared with no [1] key, so array_diff() below dies with "Argument #1
 * must be of type array, null given" — a fatal inside the control that exists to prevent
 * fatals, arriving as a crash rather than a named failure. Both are checked, in order.
 *
 * @param string[] $provided
 */
function assert_no_drift(string $rel_path, string $pattern, array $provided, string $noun): void
{
    $declared = [];
    $matched  = preg_match_all($pattern, read_source($rel_path), $declared);

    // preg_last_error(), not preg_last_error_msg(): the 8.0 spelling IS permitted elsewhere in
    // this repo (php74-no-php80-functions-test.php lists it as polyfilled), but that polyfill
    // arrives via the plugin bootstrap, and this file boots under SHORTINIT and never loads it
    // — on the PHP 7.4 container the CI step runs in, _msg() would fatal.
    assert_true(
        false !== $matched && isset($declared[1]),
        "the {$noun} pattern ran against {$rel_path} and captured a group 1 "
            . '(preg error code ' . preg_last_error() . ')'
    );

    assert_true(
        [] !== $declared[1],
        "{$rel_path} declares at least one {$noun} (else this control is vacuous)"
    );
    assert_same(
        [],
        array_values(array_diff($declared[1], $provided)),
        "this file provides every {$noun} {$rel_path} declares — a missing one is a PHP 8 fatal, "
            . 'not a notice, and kills every assertion after its first use'
    );
}

assert_no_drift(
    'admin/view/wp-slimstat-db.php',
    '/^\s*public static \$([A-Za-z_][A-Za-z0-9_]*)/m',
    array_keys((new ReflectionClass('wp_slimstat_db'))->getStaticProperties()),
    'public static'
);
assert_no_drift(
    'src/Constants.php',
    '/^\s*define\(\'([A-Z0-9_]+)\'/m',
    array_keys($slimstat_constants),
    'constant'
);

if (!class_exists('wp_slimstat_admin')) {
    class wp_slimstat_admin
    {
        public static $current_screen = 'slimview1';
    }
}

if (!class_exists('wp_slimstat_i18n')) {
    class wp_slimstat_i18n
    {
        public static function get_string($code)
        {
            return $code;
        }
    }
}

function make_data_callback(array $test_data): array
{
    $GLOBALS['__test_report_data'] = $test_data;
    return ['TestDataProvider', 'getData'];
}

class TestDataProvider
{
    public static function getData($args)
    {
        return $GLOBALS['__test_report_data'];
    }
}

require_once __DIR__ . '/../src/Reports/ReportPrivacy.php';
require_once __DIR__ . '/../src/Reports/ReportData.php';
require_once __DIR__ . '/../src/Ecommerce/Report.php';
require_once __DIR__ . '/../src/Ecommerce/Widgets.php';
require_once __DIR__ . '/../admin/view/wp-slimstat-reports.php';

function render_column(string $column, ?string $value, string $where = '', bool $use_date_filters = true): string
{
    $test_data = [
        [$column => $value, 'counthits' => 1],
    ];

    ob_start();
    wp_slimstat_reports::raw_results_to_html([
        'columns'   => $column,
        'type'      => 'top',
        'raw'       => make_data_callback($test_data),
        'where'     => $where,
        'filter_op' => 'equals',
        'use_date_filters' => $use_date_filters,
    ]);

    return ob_get_clean();
}

// Live rows use their own five-minute window; the selected period's total cannot
// be their denominator, even when it happens to be nonzero.
foreach ([0, 1, 100] as $historical_pageviews) {
    wp_slimstat_db::$pageviews = $historical_pageviews;
    $live_row = render_column('ip', '192.0.2.1', '', false);
    assert_contains('class="slimstat-count-pct" dir="ltr">1</span>', $live_row, 'Live count stays visible independently of historical totals');
    assert_not_contains('class="slimstat-pct"', $live_row, 'Live rows do not divide by the selected historical period');
    assert_not_contains('slimstat-tooltip-bar-wrap', $live_row, 'Live rows do not draw a bar from an unrelated denominator');
}
wp_slimstat_db::$pageviews = 100;
$period_row = render_column('ip', '192.0.2.1');
assert_contains('(1.00%)', $period_row, 'Period-scoped rows retain their measured percentage');
assert_contains('style="width:1%"', $period_row, 'Period-scoped rows retain their percentage bar');

function extract_href(string $html): string
{
    // KSES may normalize single-quoted attributes to double quotes.
    if (preg_match('/href=([\'"])(.*?)\\1/', $html, $matches)) {
        return $matches[2];
    }

    return '';
}

// SHORTINIT omits URL helpers. Keep a port and subdirectory in the site fixture.
if (!function_exists('get_site_url')) {
    function get_site_url($blog_id = null) { return 'https://example.test:8443/subsite'; }
}
$resource = '/wp-login.php?redirect_to=http://example.test:9790/wp-admin/&reauth=1';
wp_slimstat::$settings['convert_resource_urls_to_titles'] = 'no';
$resource_html = render_column('resource', $resource, 'resource IS NOT NULL');
assert_same('https://example.test:8443' . $resource, html_entity_decode(extract_href($resource_html), ENT_QUOTES), 'Resource open links survive KSES with a URL and port in their query');
foreach (['/subsite/a%2Fb?value=a%26b', '/search?q=日本語', 'https://other.example/path?next=http://example.test:9790/'] as $path) {
    $expected = strpos($path, 'https://') === 0 ? $path : 'https://example.test:8443' . $path;
    $expected = str_replace('日本語', '%E6%97%A5%E6%9C%AC%E8%AA%9E', $expected);
    assert_same($expected, html_entity_decode(extract_href(render_column('resource', $path, 'resource IS NOT NULL')), ENT_QUOTES), 'Resource open links preserve encoded paths, Unicode and absolute URLs');
}
assert_same('', extract_href(render_column('resource', 'javascript:alert(1)', 'resource IS NOT NULL')), 'Unsafe resource schemes remain blocked');

// The Users by Page renderer must also accept supplied historical rows with a NULL resource.
set_error_handler(static function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});
try {
    foreach ([null, ''] as $missing_resource) {
        assert_same(get_site_url(), wp_slimstat_reports::get_resource_url($missing_resource), 'Missing resources keep the existing empty-path URL');
        ob_start();
        try {
            wp_slimstat_reports::show_group_by([
                'columns'      => 'resource',
                'column_group' => 'username',
                'raw'          => make_data_callback([
                    ['resource' => $missing_resource, 'column_group' => 'historical-user', 'counthits' => 2],
                ]),
            ]);
        } finally {
            $group_html = ob_get_clean();
        }
        assert_contains('historical-user', $group_html, 'Users by Page preserves the user when the resource is missing');
        assert_contains('<span>2</span>', $group_html, 'Users by Page preserves the count when the resource is missing');
        assert_same(get_site_url(), extract_href($group_html), 'Users by Page keeps its existing empty-path link');
    }
} finally {
    restore_error_handler();
}

// A nonempty numeric name must survive rendering, while genuinely missing names stay Guest.
foreach (['username', 'author'] as $column) {
    foreach (['0', 'historical-name', '', null] as $name) {
        $html = render_column($column, $name);
        if (null === $name || '' === $name) {
            assert_contains('Guest', $html, "$column: missing identity stays Guest outside known-only reports");
        } else {
            assert_not_contains('Guest', $html, "$column: nonempty identity must not become Guest");
            assert_contains('>' . $name . ' (account deleted)', $html, "$column: historical name is preserved, marked as a deleted account (QA §5)");
        }
    }
}

// Test 1: Clean fingerprint value passes through the default case.
$html = render_column('fingerprint', 'abc123def456');
assert_contains('abc123def456', $html, 'Clean fingerprint must appear in rendered output');
assert_contains('slimstat-filter-link', $html, 'Filter link must be rendered');
assert_contains('<span dir="auto">abc123def456</span>', str_replace("'", '"', $html), 'Filter direction survives KSES on supported WordPress versions');
assert_contains('fingerprint', $html, 'href must reference fingerprint column');

// Test 2: Script tag in fingerprint is escaped via esc_html() in the default case.
$html = render_column('fingerprint', '<script>alert(1)</script>');
assert_not_contains('<script>', $html, 'Raw script tag must not appear in rendered output');
assert_contains('&lt;script&gt;', $html, 'Script tag must be HTML-entity-escaped');
assert_contains('slimstat-filter-link', $html, 'Filter link must still render');

// Test 3: IMG onerror payload is escaped.
$html = render_column('fingerprint', '<img src=x onerror=alert(1)>');
assert_not_contains('<img src=x', $html, 'Raw img tag must not appear in output');
assert_contains('&lt;img', $html, 'IMG tag must be HTML-escaped');

// Test 4: SVG onload payload is escaped.
$html = render_column('fingerprint', '"><svg/onload=alert(1)>');
assert_not_contains('<svg', $html, 'Raw SVG tag must not appear in output');
assert_contains('&lt;svg', $html, 'SVG tag must be HTML-escaped');

// Test 5: Single-quote attribute injection is escaped.
$html = render_column('fingerprint', "' onclick='alert(1)'");
assert_not_contains("onclick='alert(1)'", $html, 'Raw onclick must not appear in output');

// Test 6: The filter link href uses real esc_url() output and is not double-escaped.
$html = render_column('fingerprint', 'testvalue');
$href = extract_href($html);
assert_true(1 === preg_match('/&(?:#0?38|amp);fs%5Bfingerprint%5D=/', $href), 'Real esc_url() and KSES must HTML-escape query separators');
assert_not_contains('&amp;amp;', $html, 'href must not be double-escaped');

// Test 7: Filter values are pre-encoded before fs_url() so parse_filters preserves delimiters.
$html = render_column('fingerprint', 'alpha&&&beta=gamma');
$href = extract_href($html);
assert_not_contains('alpha&&&beta', $href, 'Raw filter delimiter must not leak into href');
assert_contains('alpha%26%26%26beta%253Dgamma', $href, 'Delimiter and equals sign must survive the parse_filters round-trip');

// Test 8: Empty fingerprint value renders safely.
$html = render_column('fingerprint', '');
assert_true(is_string($html), 'Empty fingerprint must not crash renderer');

// Test 9: Long fingerprint value (256 chars) renders without truncation in link text.
$long_value = str_repeat('x', 256);
$html = render_column('fingerprint', $long_value);
assert_contains($long_value, $html, 'Full 256-char fingerprint must appear in output');

// Test 10: Unicode characters are preserved in rendered output.
$html = render_column('fingerprint', '日本語test');
assert_contains('日本語test', $html, 'Unicode characters must be preserved');

// Test 11: Pre-escaped HTML entities remain inert under the real esc_html() behavior.
$html = render_column('fingerprint', '&lt;script&gt;');
assert_contains('&lt;script&gt;', $html, 'Pre-escaped entities must remain escaped');
assert_not_contains('<script>', $html, 'Escaped entities must not produce raw tags');

// Test 12: The default case applies to other unhandled columns too.
$html = render_column('notes', '<b>bold</b>injected');
assert_not_contains('<b>bold</b>', $html, 'Notes column must also be escaped via the default case');
assert_contains('&lt;b&gt;bold&lt;/b&gt;', $html, 'Notes must be HTML-escaped');

// Test 13: Null bytes do not bypass escaping.
$html = render_column('fingerprint', "test\x00<script>xss</script>");
assert_not_contains('<script>xss</script>', $html, 'Null byte must not bypass escaping');

// ─── CVE-2026-7634: Browsers report user_agent tooltip XSS ──────────

function render_browser_row(string $user_agent, string $tooltip_setting): string
{
    wp_slimstat::$settings['show_complete_user_agent_tooltip'] = $tooltip_setting;

    $test_data = [
        [
            'browser'         => 'Chrome',
            'browser_version' => '120',
            'user_agent'      => $user_agent,
            'counthits'       => 1,
        ],
    ];

    ob_start();
    wp_slimstat_reports::raw_results_to_html([
        'columns'   => 'browser',
        'type'      => 'top',
        'raw'       => make_data_callback($test_data),
        'where'     => '',
        'filter_op' => 'equals',
    ]);
    return ob_get_clean();
}

// Test 14: Malicious user_agent rendered with tooltip ON has script-like markup defanged.
$html = render_browser_row('Mozilla/5.0 <img src=x onerror=alert(/XSS_94821/)>', 'on');
assert_contains('slimstat-tooltip-content', $html, 'Tooltip container is emitted when setting is on');
assert_not_contains('onerror=', $html, 'onerror attribute must be stripped from rendered tooltip');
assert_contains('Mozilla/5.0', $html, 'Benign UA prefix still rendered');

// Test 15: <script> in user_agent is removed from rendered tooltip (wp_kses_post strips script).
$html = render_browser_row('<script>alert(1)</script>UA', 'on');
assert_not_contains('<script>alert(1)</script>', $html, 'script tag must be stripped from tooltip');

// Test 16: Tooltip-OFF baseline — no tooltip span emitted, gating still works.
$html = render_browser_row('Mozilla/5.0', 'off');
assert_not_contains('slimstat-tooltip-content', $html, 'No tooltip span when setting is off');

// Test 17: inline_help() preserves legitimate HTML used in existing tooltips (regression guard).
$rendered = wp_slimstat_reports::inline_help('<strong>Tip:</strong> read the <a href="/docs">docs</a>', false);
assert_contains('<strong>', $rendered, 'wp_kses_post preserves <strong> in tooltip text');
assert_contains('</strong>', $rendered, 'wp_kses_post preserves </strong>');
assert_contains('<a href="/docs">', $rendered, 'wp_kses_post preserves safe <a href> tags');

// Test 18: inline_help() strips event-handler attributes.
$rendered = wp_slimstat_reports::inline_help('<img src=x onerror=alert(1)>', false);
assert_not_contains('onerror', $rendered, 'wp_kses_post strips onerror handler');

// Test 19: inline_help() strips <script> tags entirely.
$rendered = wp_slimstat_reports::inline_help('<script>alert(1)</script>after', false);
assert_not_contains('<script', $rendered, 'wp_kses_post strips <script> tags');

// Test 20: inline_help() preserves common formatting tags used in report tooltips (<em>, <br>, <p>, <span class>).
$rendered = wp_slimstat_reports::inline_help('<em>note</em><br><p><span class="x">hi</span></p>', false);
assert_contains('<em>', $rendered, 'wp_kses_post preserves <em>');
assert_contains('<br', $rendered, 'wp_kses_post preserves <br>');
assert_contains('<p>', $rendered, 'wp_kses_post preserves <p>');
assert_contains('<span class="x">', $rendered, 'wp_kses_post preserves <span class>');

// ─── Country column escaping (CF-IPCountry stored-XSS, runtime) #5 ──
// The 'country' column case in raw_results_to_html() echoes the visitor country
// (which can come from the attacker-controlled CF-IPCountry header) into a flag
// alt, the row-details tooltip, and the country-name label. Drive it like Tests
// 1-13 and assert no live attribute survives. A raw quote would form `"onclick=`;
// escaped, it becomes `&quot;onclick=`.
$html = render_column('country', '"onclick=alert(1)');
assert_not_contains('"onclick=', $html, 'Country value must not yield a live onclick (raw quote+handler) in rendered HTML');
assert_contains('&quot;onclick=', $html, 'Country quote must be entity-escaped in the rendered country column');

// ─── Country flag sinks not reachable via render_column() (#5) ──────
// The Audience world-map flag (wp-slimstat-reports.php) and the access-log flag
// (right-now.php) are emitted by separate render paths render_column() can't drive
// under SHORTINIT, so guard them by source shape. The runtime DOM proof for these
// lives in tests/e2e/cf-ipcountry-xss.spec.ts.
// right-now.php is read but never required by this file, so nothing else would notice it
// moving; read_source() makes that failure say so instead of leaving four assertions below
// to report missing escaping in a file they never opened.
$reports_src  = preg_replace('/\s+/', ' ', read_source('admin/view/wp-slimstat-reports.php'));
$rightnow_src = preg_replace('/\s+/', ' ', read_source('admin/view/right-now.php'));

// Sink 1 — Audience world-map flag (alt + src). The stored code is validated to
// 2 alphanumerics upstream and the flag path is realpath()-gated; the src is also
// esc_url()'d so "escaped everywhere they are rendered into flag images" holds for
// this sink too (defense-in-depth for legacy/poisoned rows).
assert_contains("esc_attr(\$country['code'])", $reports_src, 'World-map flag alt must wrap $country[code] in esc_attr()');
assert_not_contains("alt=\"' . \$country['code'] . '\"", $reports_src, 'World-map flag alt must not echo $country[code] unescaped');
assert_contains("class=\"country-flag\" src=\"' . esc_url(\$image_url) . '\"", $reports_src, 'World-map flag src must be esc_url()-wrapped');
assert_not_contains("class=\"country-flag\" src=\"' . \$image_url . '\"", $reports_src, 'World-map flag src must not echo $image_url unescaped');

// Sink 2 — access-log country flag (href esc_url; src + title esc_attr).
assert_contains("esc_url(wp_slimstat_reports::fs_url('country equals", $rightnow_src, 'Access-log country href must be esc_url()-wrapped');
assert_contains("esc_attr(\$results[ \$i ][ 'country' ])", $rightnow_src, 'Access-log flag src country arg must be esc_attr()');
assert_contains("esc_attr(wp_slimstat_i18n::get_string('c-' . \$results[\$i]['country']))", $rightnow_src, 'Access-log flag title must be esc_attr()');
assert_not_contains("\$plugin_url, \$results[ \$i ][ 'country' ]", $rightnow_src, 'Access-log flag src must no longer pass the raw country into sprintf');

// Sink 3 — country COLUMN flag (raw_results_to_html): the stored code is validated
// to 2 alphanumerics before becoming a filesystem path, and the resulting src is
// esc_url()'d (defense-in-depth for legacy/poisoned rows).
assert_contains("preg_match('/^[a-z0-9]{2}\$/i', (string) \$country)", $reports_src, 'Country column flag must validate the code before the flag path lookup');
assert_contains("src=\"' . esc_url(\$image_url) . '\"", $reports_src, 'Country column flag src must be esc_url()-wrapped');

// Sink 4 — language COLUMN flag (raw_results_to_html): the visitor-supplied
// Accept-Language subtag is validated before the flag path, and every echoed copy
// (alt / row code / name) is escaped, like the country column.
assert_contains("preg_match('/^[a-z0-9]{2}\$/i', (string) \$last_language_part)", $reports_src, 'Language flag must validate the subtag before the flag path lookup');
assert_contains("esc_html(wp_slimstat_i18n::get_string('l-' . \$lang_value))", $reports_src, 'Language name must be esc_html()-escaped');
assert_not_contains("alt=\"' . \$results[\$i][\$_args['columns']] . '\"", $reports_src, 'Language flag alt must not echo the raw language value');

// Summary providers share a separate empty-columns branch; defend all three HTML sinks.
ob_start();
wp_slimstat_reports::raw_results_to_html([
    'columns' => '',
    'raw' => make_data_callback([[
        'metric' => '<strong>Visits</strong><img src=x onerror="attack()">',
        'value' => '<em>42</em><script>attack()</script>',
        'details' => '<a href="javascript:attack()">Details</a>',
    ]]),
]);
$summary = ob_get_clean();
assert_not_contains('onerror=', $summary, 'Summary metric strips event handlers');
assert_not_contains('<script>', $summary, 'Summary value strips script markup');
assert_not_contains('javascript:', $summary, 'Summary details strips unsafe URLs');
assert_contains('<strong>Visits</strong>', $summary, 'Summary metric preserves intended formatting');
assert_contains('<em>42</em>', $summary, 'Summary value preserves intended formatting');

// The new report API must filter tooltip text without removing its fixed SVG icon.
require_once __DIR__ . '/../src/Reports/Contracts/ReportInterface.php';
require_once __DIR__ . '/../src/Reports/Contracts/RenderableInterface.php';
require_once __DIR__ . '/../src/Reports/Abstracts/AbstractReport.php';
class TooltipEscapingReport extends \SlimStat\Reports\Abstracts\AbstractReport {
    public $test_tooltip;
    protected function init(): void {}
    public function get_data(): array { return []; }
    public function get_renderer(): string { return ''; }
    public function get_id(): string { return 'tooltip-test'; }
    public function get_tooltip(): ?string { return $this->test_tooltip; }
    public function tooltip_html(): string { return $this->get_header_tooltip(); }
}
$tooltip_report = (new ReflectionClass(TooltipEscapingReport::class))->newInstanceWithoutConstructor();
$tooltip_report->test_tooltip = '<strong>Help</strong><img src=x onerror="attack()"><a href="javascript:attack()">Unsafe</a>';
$tooltip_html = $tooltip_report->tooltip_html();
assert_contains('<svg ', $tooltip_html, 'Fixed tooltip SVG icon remains');
assert_contains('<strong>Help</strong>', $tooltip_html, 'Tooltip permitted formatting remains');
assert_not_contains('onerror=', $tooltip_html, 'Tooltip rejects event handlers');
assert_not_contains('javascript:', $tooltip_html, 'Tooltip rejects unsafe URL');
$tooltip_report->test_tooltip = null;
assert_contains('tooltip-test', $tooltip_report->tooltip_html(), 'Absent tooltip uses escaped report ID');

$filter_label = 'Customer\'s "form" <img src=x onerror="attack()">';
wp_slimstat_db::$all_columns_names['addon_form'] = [$filter_label];
wp_slimstat_db::$operator_names['equals'] = 'equals';
$filter_html = wp_slimstat_reports::get_filters_html(['addon_form' => ['equals', 'cf7:5']]);
assert_contains("title='Remove filter for " . esc_attr($filter_label) . "'", $filter_html, 'Filter title escapes quotes and markup from its label');
assert_contains(esc_html(strtolower($filter_label)), $filter_html, 'Visible filter label is plain text');
assert_not_contains('<img', $filter_html, 'Filter labels cannot inject image markup');

$GLOBALS['reports_escaping_verdict_reached'] = true;
echo "All {$assertions} assertions passed in reports-output-escaping-test.php\n";
