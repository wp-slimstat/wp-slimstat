<?php
/** Execute the settings action boundary and textarea render with hostile inputs. */
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    http_response_code(403);
    exit(1);
}
function check($ok, $message) { if (!$ok) { throw new RuntimeException($message); } }
function __($text, $domain = '') { return $text; }
function esc_html__($text, $domain = '') { return esc_html($text); }
function esc_attr_e($text, $domain = '') { echo esc_attr($text); }
// Match WordPress: recognized entities are not double-encoded.
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false); }
function esc_attr($text) { return esc_html($text); }
function esc_attr__($text, $domain = '') { return esc_attr($text); }
function esc_textarea($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_url($text) { return esc_attr($text); }
function wp_kses_post($text) { return strip_tags($text, '<li><a><strong><p>'); }
function sanitize_text_field($text) { return trim(preg_replace('/[\r\n\t ]+/', ' ', strip_tags($text))); }
function sanitize_textarea_field($text) { return trim(preg_replace('/%[a-f0-9]{2}/i', '', strip_tags($text))); }
function wp_check_invalid_utf8($text) { return $text; }
function sanitize_key($text) { return preg_replace('/[^a-z0-9_-]/', '', strtolower($text)); }
function wp_unslash($value) { return is_array($value) ? array_map('wp_unslash', $value) : stripslashes($value); }
function wp_verify_nonce($nonce, $action) { return $nonce === 'valid'; }
function current_user_can($cap) { return $cap === 'manage_network_options' ? ($GLOBALS['network_allowed'] ?? false) : $GLOBALS['allowed']; }
function wp_die($message) { throw new LogicException($message); }
function wp_nonce_field(...$args) {}
function is_network_admin() { return $GLOBALS['network'] ?? false; }
function esc_html_e($text, $domain = '') { echo esc_html($text); }
function _n($single, $plural, $n, $domain = '') { return 1 === $n ? $single : $plural; }
function wp_html_excerpt($text, $length, $more = '') { return substr($text, 0, $length); }
function sanitize_title($text) { return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($text)), '-'); }
function wp_json_encode($data, $flags = 0) { return json_encode($data, $flags); }
function wp_specialchars_decode($text, $quote = ENT_NOQUOTES) { return htmlspecialchars_decode($text, $quote); }
function wp_add_inline_script($handle, $data, $position = 'after') { $GLOBALS['inline_scripts'][] = $data; }
require_once __DIR__ . '/../src/Services/SettingsStatus.php';
require_once __DIR__ . '/../src/Ecommerce/Report.php';
require_once __DIR__ . '/../src/Ecommerce/Widgets.php';
eval('namespace SlimStat\\Utils; class Consent { public static function hasConsentSource() { return false; } }');
eval('namespace SlimStat\\Forms; class Store { public static function ready() { return false; } public static function stored() { return false; } }');
class wp_slimstat {
    public static $wpdb;
    public static $settings = [];
    public static function pro_is_installed() { return false; }
    public static function pro_plugin_active() { return false; }
    public static function update_option(...$args) { $GLOBALS['writes']++; $GLOBALS['written'] = $args; }
    public static function get_fresh_defaults() { return []; }
}
class wp_slimstat_admin {
    public static $config_url = '/wp-admin/admin.php?page=slimconfig&amp;tab=';
    public static function show_message(...$args) { $GLOBALS['messages'][] = $args; }
    public static function get_template(...$args) {}
}
wp_slimstat::$wpdb = new class { public $prefix = 'wp_'; public function query($sql) { $GLOBALS['writes']++; } };
$GLOBALS['wpdb'] = wp_slimstat::$wpdb;
$source = file_get_contents(__DIR__ . '/../admin/config/index.php');
// Execute the real save loop: only the heatmap page list should preserve line separators.
$save_start = strpos($source, '        // All other options');
$save_end = strpos($source, '        // Only an explicit integration save', $save_start);
check(false !== $save_start && false !== $save_end, 'settings save loop disappeared');
$save_loop = substr($source, $save_start, $save_end - $save_start);
$current_tab = 7;
$settings = [7 => ['rows' => ['heatmap_pages' => ['type' => 'textarea'], 'other_text' => ['type' => 'textarea']]]];
foreach (["\n", "\r\n", "\r"] as $separator) {
    $pages = '/product-range-1/*' . $separator . '/product-range-2/*';
    $posted_options = ['heatmap_pages' => '<b>' . $pages . '</b>', 'other_text' => "one\ntwo"];
    eval($save_loop);
    check($pages === wp_slimstat::$settings['heatmap_pages'], 'heatmap page list lost line breaks or kept HTML');
    check('one two' === wp_slimstat::$settings['other_text'], 'unrelated textarea sanitation changed');
}
foreach (['https://example.com/caf%C3%A9/', '/my%20page/', '/c++/', '/c%2B%2B/'] as $pages) {
    $posted_options = ['heatmap_pages' => '<script>bad()</script><b>' . $pages . '</b>'];
    eval($save_loop);
    check($pages === wp_slimstat::$settings['heatmap_pages'], 'encoded path changed or HTML survived the settings save');
}
$start = strpos($source, '// Save options');
$end = strpos($source, '    // Some of them require extra processing', $start);
check($start !== false && $end !== false, 'settings boundary disappeared');
$boundary = substr($source, $start, $end - $start) . "\n}";
foreach (['reset-settings', 'truncate-table'] as $action) {
    $current_tab = 1;
    $settings = [1 => ['rows' => ['option' => ['type' => 'text']]]];
    $_REQUEST = ['slimstat_update_settings' => 'valid'];
    $_GET = ['action' => $action];
    $_POST = [];
    $GLOBALS['allowed'] = false;
    $GLOBALS['writes'] = 0;
    try { eval($boundary); throw new RuntimeException('unauthorized action accepted'); }
    catch (LogicException $error) { check($error->getMessage() === 'Insufficient permissions.', 'wrong denial'); }
    check($GLOBALS['writes'] === 0, 'destructive write before authorization');
    $GLOBALS['allowed'] = true;
    eval($boundary);
    check($GLOBALS['writes'] > 0, 'authorized action did not execute');
}
// Completing the privacy review records the task and nothing else.
$current_tab = 9;
$settings = [9 => ['rows' => ['gdpr_enabled' => ['type' => 'toggle']]]];
wp_slimstat::$settings = ['gdpr_enabled' => 'on', 'anonymize_ip' => 'no', 'set_tracker_cookie' => 'on'];
$_REQUEST = ['slimstat_update_settings' => 'valid'];
$_GET = ['action' => 'privacy-reviewed'];
$_POST = [];
$GLOBALS['allowed'] = false;
$GLOBALS['writes'] = 0;
try { eval($boundary); throw new RuntimeException('unauthorized review accepted'); }
catch (LogicException $error) { check($error->getMessage() === 'Insufficient permissions.', 'wrong review denial'); }
check(0 === $GLOBALS['writes'] && !isset(wp_slimstat::$settings['privacy_review_notice']), 'review recorded before authorization');
$GLOBALS['allowed'] = true;
eval($boundary);
check(1 === $GLOBALS['writes'] && ['gdpr_enabled' => 'on', 'anonymize_ip' => 'no', 'set_tracker_cookie' => 'on', 'privacy_review_notice' => 'no'] === wp_slimstat::$settings, 'review changed a privacy setting');
// The privacy-safe button stores the five new-install privacy values, and only on an authorized request.
eval('namespace SlimStat\\Services\\Privacy; class StoredDataScan { public static function advance($restart) { $GLOBALS["scans"]++; return []; } }');
foreach ([['valid', false, 'restart'], ['invalid', true, 'restart'], ['valid', true, ['restart']]] as [$nonce, $allowed, $operation]) {
    $_REQUEST = ['slimstat_update_settings' => $nonce];
    $_GET = ['action' => 'scan-stored-data'];
    $_POST = ['slimstat_update_settings' => $nonce, 'slimstat_scan' => $operation];
    $GLOBALS['allowed'] = $allowed;
    $GLOBALS['scans'] = $GLOBALS['writes'] = 0;
    try { eval($boundary); } catch (LogicException $error) { /* authorization or invalid payload */ }
    check(0 === $GLOBALS['scans'] && 0 === $GLOBALS['writes'], 'stored-data scan ran without authorization or with invalid input');
}
$_POST = [];
$GLOBALS['allowed'] = true;
$_REQUEST = ['slimstat_update_settings' => 'valid'];
try { eval($boundary); throw new RuntimeException('GET started a scan'); }
catch (LogicException $error) { check('Invalid scan request.' === $error->getMessage(), 'wrong GET scan denial'); }

$safe = \SlimStat\Services\SettingsStatus::SAFE_PRIVACY;
check(['gdpr_enabled' => 'on', 'anonymize_ip' => 'on', 'set_tracker_cookie' => 'off', 'do_not_track' => 'on', 'mask_personal_data' => 'on'] === $safe, 'the privacy-safe set changed');
$upgraded = ['gdpr_enabled' => 'off', 'anonymize_ip' => 'off', 'set_tracker_cookie' => 'on', 'hash_ip' => 'off', 'consent_integration' => 'wp_consent_api', 'auto_purge' => '0', 'archive_retention_days' => '0', 'geolocation_provider' => 'maxmind'];
check(array_keys($safe) === \SlimStat\Services\SettingsStatus::privacyDifferences($upgraded), 'an upgraded site must list all five differences, absent keys included');
check(['do_not_track'] === \SlimStat\Services\SettingsStatus::privacyDifferences(['do_not_track' => 'off'] + $safe), 'one differing value must be listed alone');
check([] === \SlimStat\Services\SettingsStatus::privacyDifferences($safe + $upgraded), 'a site already on the safe values has nothing to change');
check([] === \SlimStat\Services\SettingsStatus::privacyDifferences(['set_tracker_cookie' => 'no'] + $safe), 'the Settings form stores an off switch as "no", which must count as off');
// Runtime settings can carry fallbacks (the banner swapped in for an inactive plugin); the stored option must not gain them.
$runtime = ['use_slimstat_banner' => 'on', 'consent_integration' => 'slimstat_banner'] + $upgraded;
$_GET = ['action' => 'privacy-safe-settings'];
foreach ([[false, 'valid'], [true, 'bad'], [true, '']] as [$allowed, $nonce]) {
    [wp_slimstat::$settings, $GLOBALS['option_fixture'], $GLOBALS['allowed'], $GLOBALS['writes'], $GLOBALS['written']] = [$runtime, ['slimstat_options' => $upgraded], $allowed, 0, null];
    $_REQUEST = ['slimstat_update_settings' => $nonce];
    try { eval($boundary); check('valid' !== $nonce, 'unauthorized privacy-safe request accepted'); }
    catch (LogicException $error) { check('Insufficient permissions.' === $error->getMessage(), 'wrong privacy-safe denial'); }
    check(0 === $GLOBALS['writes'] && $runtime === wp_slimstat::$settings, 'privacy settings changed without an authorized request');
}
[$_REQUEST, $GLOBALS['allowed']] = [['slimstat_update_settings' => 'valid'], true];
eval($boundary);
check(1 === $GLOBALS['writes'] && 'slimstat_options' === $GLOBALS['written'][0], 'the privacy-safe request must store the option once');
check(array_merge($upgraded, $safe) === $GLOBALS['written'][1], 'reducing collection must not mark an unverified privacy setup reviewed');
check(array_merge($runtime, $safe) === wp_slimstat::$settings, 'this request must run on the new values without dismissing the review');
// No request, no change: an ordinary page load and an unrelated action leave the same site alone.
foreach ([[], ['action' => 'reset-tracker-error']] as $_GET) {
    [wp_slimstat::$settings, $GLOBALS['writes']] = [$runtime, 0];
    try { eval($boundary); } catch (Error $error) { /* reset-tracker-error calls a class this test does not load */ }
    check(0 === $GLOBALS['writes'] && $runtime === wp_slimstat::$settings, 'privacy settings changed without the privacy-safe request');
}
unset($GLOBALS['option_fixture']);
// Erasing a visitor by IP address: administrators only, a real address only, paged until done, outcome stated.
class WP_Error {
    private $message;
    public function __construct($code = '', $message = 'erase failed') { $this->message = $message; }
    public function get_error_message() { return $this->message; }
}
function is_wp_error($thing) { return $thing instanceof WP_Error; }
eval('namespace SlimStat\\Services\\Privacy; class DataEraser { public static function anonymizeByIp($ip, $page = 1) {
    $GLOBALS["erase_calls"][] = [$ip, $page];
    $next = array_shift($GLOBALS["erase_results"]);
    if ($next instanceof \\Throwable) { throw $next; }
    return $next;
} }');
$erase = static function ($ip, array $results, $nonce = 'valid', $allowed = true) use ($boundary, &$current_tab, &$settings) {
    [$_GET, $_POST, $_REQUEST] = [['action' => 'anonymize-ip'], ['slimstat_erase_ip' => $ip], ['slimstat_update_settings' => $nonce]];
    [$GLOBALS['allowed'], $GLOBALS['erase_calls'], $GLOBALS['erase_results'], $GLOBALS['messages'], $GLOBALS['writes']] = [$allowed, [], $results, [], 0];
    try { eval($boundary); } catch (LogicException $error) { return $error->getMessage(); }
    return $GLOBALS['messages'][0] ?? null;
};
$page = static function ($count, $done) { return ['items_removed' => $count > 0, 'items_retained' => false, 'messages' => [], 'done' => $done, 'count' => $count]; };
check('Insufficient permissions.' === $erase('203.0.113.9', [$page(1, true)], 'valid', false) && [] === $GLOBALS['erase_calls'], 'erase by IP ran without the capability');
foreach (['bad', ''] as $nonce) {
    $erase('203.0.113.9', [$page(1, true)], $nonce);
    check([] === $GLOBALS['erase_calls'], 'erase by IP ran without a valid nonce');
}
foreach (['', 'not-an-ip', '203.0.113', '203.0.113.9 OR 1=1', ['203.0.113.9']] as $bad_ip) {
    $message = $erase($bad_ip, [$page(1, true)]);
    check([] === $GLOBALS['erase_calls'] && 'error' === ($message[1] ?? ''), 'erase by IP accepted something that is not an IP address');
}
$message = $erase(' 203.0.113.9 ', [$page(500, false), $page(37, true)]);
check([['203.0.113.9', 1], ['203.0.113.9', 2]] === $GLOBALS['erase_calls'], 'erase by IP must page until the eraser reports done');
check(false !== strpos($message[0], '537') && false !== strpos($message[0], '203.0.113.9') && 'error' !== ($message[1] ?? 'info'), 'erase by IP must report how many records it anonymized');
$message = $erase('2001:db8::1', [$page(0, true)]);
check([['2001:db8::1', 1]] === $GLOBALS['erase_calls'] && false !== strpos($message[0], 'Other stored data was not checked'), 'no IP match must not claim there is no personal data');
$message = $erase('203.0.113.9', array_fill(0, 40, $page(0, false)));
check(40 === count($GLOBALS['erase_calls']) && false !== strpos($message[0], 'More records remain'), 'pending related-data cleanup must request another pass even before any pageview fields change');
$message = $erase('203.0.113.9', [$page(500, false), new WP_Error(), $page(1, true)]);
check(2 === count($GLOBALS['erase_calls']) && ['erase failed', 'error'] === array_slice($message, 0, 2), 'a failed erase must stop and report the eraser\'s own error');
$message = $erase('203.0.113.9', [new RuntimeException('Ecommerce privacy erasure failed.')]);
check(1 === count($GLOBALS['erase_calls']) && 'error' === ($message[1] ?? ''), 'an exception from the eraser must become an error notice, not a broken page');
$message = $erase('203.0.113.9', array_fill(0, 100, $page(500, false)));
check(40 === count($GLOBALS['erase_calls']) && false !== strpos($message[0], '20000') && false !== strpos($message[0], 'again'), 'an erase that is not finished must stop at the cap and say that more remain');
[$_GET, $_POST] = [[], []];
[$current_tab, $settings, $_GET, wp_slimstat::$settings] = [1, [1 => ['rows' => ['option' => ['type' => 'text']]]], ['action' => 'truncate-table'], []];
foreach (['bad', ['valid'], ''] as $nonce) {
    $_REQUEST = ['slimstat_update_settings' => $nonce];
    $GLOBALS['writes'] = 0;
    eval($boundary);
    check($GLOBALS['writes'] === 0, 'invalid nonce caused writes');
}
$_REQUEST = ['slimstat_update_settings' => 'valid'];
foreach (['not-an-array', ['option' => ['nested']]] as $options) {
    $_POST = ['options' => $options];
    $GLOBALS['writes'] = 0;
    try { eval($boundary); throw new RuntimeException('invalid input accepted'); }
    catch (LogicException $error) { check($error->getMessage() === 'Invalid settings data.', 'wrong shape denial'); }
    check($GLOBALS['writes'] === 0, 'malformed settings caused writes');
}
$_POST = ['options' => ['extension_payload' => ['nested' => 'preserved']]];
$_GET = [];
eval($boundary);
check($posted_options['extension_payload']['nested'] === 'preserved', 'unknown extension payload rejected');
$GLOBALS['network'] = true;
$GLOBALS['network_allowed'] = false;
$_GET = ['action' => 'reset-settings'];
$GLOBALS['writes'] = 0;
try { eval($boundary); throw new RuntimeException('site admin changed network settings'); }
catch (LogicException $error) { check($GLOBALS['writes'] === 0, 'network authorization follows writes'); }
$GLOBALS['network_allowed'] = true;
eval($boundary);
check($GLOBALS['writes'] > 0, 'network administrator action refused');
$GLOBALS['network'] = false;
$current_tab = 1;
$GLOBALS['wp_locale'] = (object) ['text_direction' => 'ltr'];
[$last_tracker_error, $last_geoip_error] = [[], []]; // Read from options at the top of the real page.
$settings = [1 => ['title' => 'Settings', 'rows' => ['hostile' => [
    'type' => 'textarea', 'title' => 'Text', 'description' => '',
    'after_input_field' => '<input type="hidden" name="trusted-extension" value="1">',
]]]];
wp_slimstat::$settings['hostile'] = '</textarea><script>alert(1)</script>\\literal';
$start = strpos($source, '$tabs_html =');
$end = strpos($source, '<script>', $start);
check($start !== false && $end !== false, 'settings render boundary disappeared');
ob_start();
eval(substr($source, $start, $end - $start));
$html = ob_get_clean();
check(strpos($html, '&lt;/textarea&gt;&lt;script&gt;') !== false, 'textarea breakout not escaped');
check(strpos($html, '\\literal') !== false, 'literal backslash lost on render');
check(strpos($html, 'name="trusted-extension"') !== false, 'extension field markup removed');
check(strpos($html, '<tr id="slimstat-setting-hostile"') !== false, 'setting row has no deep-link id');
check(strpos($html, 'Setup status') !== false && strpos($html, 'role="search"') !== false && strpos($html, 'slimstat-save-bar__status') !== false, 'status panel, search or save bar missing');
$index = implode('', $GLOBALS['inline_scripts'] ?? []);
check(strpos($index, 'slimstatSettingsIndex') !== false && strpos($index, '"id":"slimstat-setting-hostile"') !== false, 'search index missing the setting');
check(strpos($index, 'slimconfig\\u0026tab=') !== false && strpos($index, 'amp;') === false, 'search index URL keeps the HTML-escaped &amp;, so old links land on General');
check(strpos($index, 'alert') === false && strpos($index, 'literal') === false, 'search index leaks a stored value');
echo "PASS: settings capabilities precede destructive actions; malformed nonce/options refuse writes; textarea escaped without stripping extension fields\n";

// Audit A10: on/off renders a native role="switch"; a two-way choice renders a segmented radio group.
$settings = [1 => ['title' => 'Settings', 'rows' => [
    'flag'   => ['type' => 'toggle', 'title' => 'Flag', 'description' => ''],
    'locked' => ['type' => 'toggle', 'title' => 'Locked', 'description' => '', 'readonly' => true],
    'mode'   => ['type' => 'toggle', 'title' => 'Mode', 'description' => '', 'custom_label_on' => 'Client', 'custom_label_off' => 'Server'],
]]];
wp_slimstat::$settings = ['flag' => 'on', 'locked' => 'on', 'mode' => 'no'];
ob_start();
eval(substr($source, $start, $end - $start));
$html = ob_get_clean();
check(strpos($html, 'bootstrap') === false && strpos($html, 'data-on-text') === false, 'toggle still renders bootstrap-switch markup');
check(preg_match('/<input class="slimstat-checkbox-toggle slimstat-switch" type="checkbox" role="switch"\s+name="options\[flag\]"\s+id="flag" checked="checked">/', $html) === 1, 'on/off toggle is not a checked role="switch" checkbox');
check(preg_match('/id="locked" checked="checked" aria-readonly="true" onclick="return false">/', $html) === 1, 'readonly switch is clickable or disabled');
check(strpos($html, '<th scope="row"><span id="mode-label">Mode</span></th>') !== false && strpos($html, 'role="radiogroup" aria-labelledby="mode-label"') !== false, 'two-way choice is not a labelled radio group');
check(preg_match('/id="mode" value="on">/', $html) === 1 && preg_match('/id="mode-off" value="no" checked="checked">/', $html) === 1, 'segmented group does not reflect the saved "no"');
check(substr_count($html, 'name="options[mode]"') === 3, 'segmented group must post hidden no + two radios');
echo "PASS: settings toggles render as role=switch (readonly blocks clicks) and two-way choices as a labelled radio group\n";

// Execute shared admin sinks, preserving CSS child combinators and valid text.
require_once __DIR__ . '/lib/source-scan.php';
function wp_strip_all_tags($text) { return strip_tags(preg_replace('#<(script|style)[^>]*>.*?</\1>#is', '', $text)); }
function wp_kses($text, $allowed) { return strip_tags($text, '<' . implode('><', array_keys($allowed)) . '>'); }
function wpautop($text) { return '<p>' . $text . '</p>'; }
function get_option($name, $default = []) { return $GLOBALS['option_fixture'][$name] ?? ['show_on_front' => 'page', 'page_on_front' => 1][$name] ?? $GLOBALS['saved_filters_fixture'] ?? $default; }
class wp_slimstat_reports { public static $last_filters; public static function fs_url($filters) { self::$last_filters = $filters; return '/admin?filter="onmouseover="attack'; } }
$admin = file_get_contents(__DIR__ . '/../admin/index.php');
$methods = '';
foreach (['wp_slimstat_userdefined_stylesheet' => '', 'add_column_header' => '$_columns = []', 'add_post_column' => '$_column_name, $_post_id', 'show_message' => '$_message = "", $_type = "info", $_dismiss_handle = ""', 'is_valid_saved_filter' => '$label, $details', 'saved_filter_display_html' => '$label, $operator, $encoded_value'] as $name => $args) {
    $methods .= 'public static function ' . $name . '(' . $args . ') {' . slimstat_function_body($admin, $name) . '}';
}
function get_post($id) { return null; }
eval('class SlimstatAdminRenderProbe { public static function can_view_stats() { return false; } public static $data_for_column = []; ' . $methods . '}');
wp_slimstat::$settings['custom_css'] = 'body > p { color: red; }</style><script>attack()</script>';
ob_start(); SlimstatAdminRenderProbe::wp_slimstat_userdefined_stylesheet(); $css = ob_get_clean();
check(strpos($css, '<script') === false && substr_count($css, '</style>') === 1, 'custom CSS breaks out of style element');
check(strpos($css, 'body > p') !== false && strpos($css, '&gt;') === false, 'CSS child combinator encoded');
wp_slimstat::$settings['posts_column_pageviews'] = 'on';
wp_slimstat::$settings['posts_column_day_interval'] = '" onmouseover="attack';
$header = SlimstatAdminRenderProbe::add_column_header();
check(strpos($header['wp-slimstat'], '&quot; onmouseover=&quot;') !== false, 'column header attribute unescaped');
SlimstatAdminRenderProbe::$data_for_column = ['url' => [7 => '/page'], 'count' => [7 => '<script>attack</script>']];
ob_start(); SlimstatAdminRenderProbe::add_post_column('wp-slimstat', 7); $column = ob_get_clean();
check(strpos($column, '<script>') === false && strpos($column, '&lt;script&gt;') !== false, 'column count unescaped');
check(strpos($column, 'filter=&quot;onmouseover=&quot;') !== false, 'column URL attribute unescaped');
check(strpos(wp_slimstat_reports::$last_filters, 'resource matches ') === 0, 'pretty permalink column bounds the path');
foreach (['/about/', '/wordpress/about/', '/literal_%/post'] as $url) {
    SlimstatAdminRenderProbe::$data_for_column['url'][7] = $url;
    ob_start(); SlimstatAdminRenderProbe::add_post_column('wp-slimstat', 7); ob_end_clean();
    check(preg_match('/^resource matches (\S+)&&&interval /', wp_slimstat_reports::$last_filters, $match) === 1, 'missing bounded resource filter');
    $pattern = '~' . rawurldecode($match[1]) . '~i';
    foreach ([$url => 1, $url . '?campaign=one' => 1, $url . '#intro' => 1, $url . 'child/' => 0, '/other' . $url => 0, strtoupper($url) => 0] as $resource => $expected) {
        check(preg_match($pattern, $resource) === $expected, 'pretty permalink link matches the wrong resource: ' . $resource);
    }
}
SlimstatAdminRenderProbe::$data_for_column['url'][1] = '/';
ob_start(); SlimstatAdminRenderProbe::add_post_column('wp-slimstat', 1); ob_end_clean();
check(strpos(wp_slimstat_reports::$last_filters, '&&&content_id equals 1') !== false, 'front page filter includes other plain-permalink content');
SlimstatAdminRenderProbe::$data_for_column['url'][7] = '/?page_id=3';
ob_start(); SlimstatAdminRenderProbe::add_post_column('wp-slimstat', 7); ob_end_clean();
check(preg_match('/^resource matches (\S+)&&&interval /', wp_slimstat_reports::$last_filters, $match) === 1, 'plain permalink column uses a bounded query match');
$pattern = '~' . rawurldecode($match[1]) . '~i';
foreach (['/?page_id=3' => 1, '/?page_id=3&campaign=one' => 1, '/?page_id=3#comments' => 1, '/?page_id=3&campaign=one#comments' => 1, '/?page_id=3401' => 0, '/?page_id=3401#comments' => 0, '/other/?page_id=3' => 0, '/?PAGE_ID=3' => 0] as $resource => $expected) {
    check(preg_match($pattern, $resource) === $expected, 'post-column link matches the wrong resource: ' . $resource);
}
ob_start(); SlimstatAdminRenderProbe::show_message('<strong>Keep</strong><script>attack</script>'); $notice = ob_get_clean();
check(strpos($notice, '<strong>Keep</strong>') !== false && strpos($notice, '<script>') === false, 'notice markup not filtered at output');

$handler = slimstat_function_body($admin, 'manage_filters');
$start = strpos($handler, '$new_filter =');
$end = strpos($handler, '// Check if this filter is already saved', $start);
check($start !== false && $end !== false, 'saved filter validation missing');
$validation = str_replace('self::', 'SlimstatAdminRenderProbe::', substr($handler, $start, $end - $start));
wp_slimstat_db::$all_columns_names = ['browser' => ['Browser', 'varchar'], 'resource' => ['Permalink', 'varchar'], 'content_id' => ['Content ID', 'int'], 'no_filter_selected_2' => ['', 'none'], 'interval' => ['Interval', 'int'], 'strtotime' => [0, 'int'], 'utm_campaign' => ['Campaign', 'varchar']];
wp_slimstat_db::$operator_names = ['equals' => 'equals', 'contains' => 'contains', 'is_empty' => 'is empty'];
check('strtotime equals 2026-01-15' === SlimstatAdminRenderProbe::saved_filter_display_html('strtotime', 'equals', '2026-01-15'), 'saved date filter lost its column name');
// The label and operator are listed back in Saved Filters, so only known ones are kept.
$unknown_label = json_encode(['<img src=x>' => ['equals', 'a']]);
$unsafe_addon_label = json_encode(['addon_<img src=x>' => ['equals', 'a']]);
$placeholder_label = json_encode(['no_filter_selected_2' => ['equals', 'a']]);
$unknown_operator = json_encode(['resource' => ['<b>attack</b>', 'a']]);
foreach (['null', 'false', '"scalar"', '{broken', '[]', '{"resource":["equals",[]]}', $unknown_label, $unsafe_addon_label, $placeholder_label, $unknown_operator, '{"resource":["equals",""]}', '{"interval":["is_empty",""]}', '{"browser":["equals","%20"]}', '{"browser":["equals","+"]}', '{"browser":["equals","&&&"]}', json_encode(['resource' => ['equals', "\nX"]]), json_encode(['utm_campaign' => ['equals', "\nX"]]), '{"browser":["equals","%0AX"]}', '{"strtotime":["equals","not-a-date"]}', '{"utm_campaign":["equals","<b>"]}', '{"utm_campaign":["equals","<script>x</script>"]}'] as $bad) {
    $_POST = ['filter_array' => addslashes($bad)]; // WordPress supplies slashed request values, including JSON escapes.
    try { eval($validation); throw new RuntimeException('malformed filter accepted: ' . $bad); }
    catch (LogicException $error) { check($error->getMessage() === 'Invalid filter data.', 'wrong filter rejection'); }
}
foreach (['/a&&&b/', '%20', '+', '&&&', '%0AX'] as $resource) {
    $_POST = ['filter_array' => addslashes(json_encode(['resource' => ['equals', $resource]]))];
    eval($validation);
    check($new_filter === ['resource' => ['equals', $resource]], 'literal resource filter changed during validation');
}
$filter = ['resource' => ['contains', '<tag> & "literal"'], 'content_id' => ['equals', 123]];
$_POST = ['filter_array' => addslashes(json_encode($filter))];
eval($validation);
check($new_filter === $filter, 'valid saved filter values changed during JSON parsing');
check('sales by source equals +' === SlimstatAdminRenderProbe::saved_filter_display_html('addon_ecommerce_source', 'equals', '+'), 'saved Store filter lost its human-readable label');
$addon_filter = ['addon_ecommerce_currency' => ['equals', 'USD'], 'addon_ecommerce_source' => ['equals', '+']];
$_POST = ['filter_array' => json_encode($addon_filter)];
eval($validation);
check($new_filter === $addon_filter, 'machine-safe add-on filter rejected');
$special_value      = 'A&B + %20 = x &&& y "quoted" &amp; \\ literal';
$encoded_value      = htmlentities($special_value, ENT_QUOTES, 'UTF-8');
$saved_filter_html  = SlimstatAdminRenderProbe::saved_filter_display_html('resource', 'equals', $encoded_value);
check('permalink equals ' . $encoded_value === $saved_filter_html, 'saved-filter display changed literal entity text');
check(strpos($saved_filter_html, '&amp;amp;') !== false, 'literal &amp; text would be decoded by the browser');
$saved_xss_html = SlimstatAdminRenderProbe::saved_filter_display_html('resource', 'equals', htmlentities('<img src=x onerror=alert(1)>', ENT_QUOTES, 'UTF-8'));
check(strpos($saved_xss_html, '&lt;img src=x onerror=alert(1)&gt;') !== false && strpos($saved_xss_html, '<img') === false, 'saved-filter value is not inert text');
echo "PASS: admin CSS, headers, links and notices escape by context; malformed or unknown saved filters refused; valid filter JSON preserved\n";

$list_start = strpos($handler, 'echo \'<div id="slim_filters_overlay">\'');
$list_end = strrpos($handler, 'break;');
check($list_start !== false && $list_end > $list_start, 'saved-filter list boundary missing');
$listing = str_replace('self::', 'SlimstatAdminRenderProbe::', substr($handler, $list_start, $list_end - $list_start));
foreach ([['unknown' => ['equals', 'x']], ['resource' => ['equals', '/allowed'], 'unknown' => ['equals', 'x']], [], 'malformed', ['resource' => ['equals', '']], ['interval' => ['is_empty', '']], ['browser' => ['equals', '%20']], ['browser' => ['equals', '+']], ['browser' => ['equals', '&&&']], ['resource' => ['equals', "\nX"]], ['utm_campaign' => ['equals', "\nX"]], ['strtotime' => ['equals', 'not-a-date']], ['utm_campaign' => ['equals', '<b>']], ['resource' => ['equals', '/restricted'], 'utm_campaign' => ['equals', '<script>x</script>']]] as $legacy) {
    $saved_filters = [17 => $legacy];
    ob_start(); eval($listing); $listed = ob_get_clean();
    check(strpos($listed, 'slimstat-filter-link') === false, 'invalid saved entry became a partial or empty apply link');
    check(strpos($listed, 'data-filter-id="17"') !== false, 'invalid saved entry cannot be deleted by its original ID');
    check($saved_filters === [17 => $legacy], 'listing rewrote stored filter data');
}
$saved_filters = [17 => $filter];
ob_start(); eval($listing); $listed = ob_get_clean();
check(substr_count($listed, 'slimstat-filter-link') === 1, 'valid saved filter lost its apply link');
echo "PASS: invalid saved entries stay intact and deletable, without partial or empty apply links\n";

function is_admin() { return true; }
class wp_slimstat_db { public static $debug_message = ''; public static $all_columns_names = []; public static $operator_names = []; public static $valueless_operators = ['is_empty', 'is_not_empty']; public const NON_COLUMN_FILTER_KEYS = ['interval']; }
if (!defined('ABSPATH')) {
    define('ABSPATH', dirname(__DIR__) . '/');
}
require_once __DIR__ . '/../src/Reports/ReportPrivacy.php';
require_once __DIR__ . '/../src/Reports/ReportData.php';
$reports = file_get_contents(__DIR__ . '/../admin/view/wp-slimstat-reports.php');
eval('class SlimstatSummaryProbe { public static function raw_results_to_html($_args = []) {' . slimstat_function_body($reports, 'raw_results_to_html') . '} private static function render_raw_data(array $_args, array $all_results) {' . slimstat_function_body($reports, 'render_raw_data') . '} }');
wp_slimstat::$settings['async_load'] = 'no';
ob_start();
SlimstatSummaryProbe::raw_results_to_html(['columns' => '', 'raw' => static function () {
    return [['metric' => '<strong>Visits</strong><script>attack()</script>', 'value' => '<script>attack()</script>42', 'details' => '<script>attack()</script>detail']];
}]);
$summary = ob_get_clean();
check(strpos($summary, '<script>') === false && strpos($summary, '<strong>Visits</strong>') !== false, 'summary branches must filter markup without removing formatting');
echo "PASS: summary metric, value and details use contextual HTML filtering (real WordPress KSES control in reports-output-escaping-test.php)\n";

// The external-page code must be copyable JavaScript, not literal backslash-n text.
function admin_url($path, $scheme = null) { return ($scheme === 'relative' ? '/wp-admin/' : 'https://example.test/wp-admin/') . $path; }
function plugins_url($path, $plugin = '') { return 'https://example.test/wp-content/plugins/wp-slimstat' . $path; }
$start = strpos($source, "'external_pages_script' => [");
$end = strpos($source, "'mozcom_access_id' => [", $start); // Next row on the Advanced tab.
check($start !== false && $end !== false, 'external-page settings row missing');
$external_row = eval('return [' . substr($source, $start, $end - $start) . '];');
$copyable_code = html_entity_decode(strip_tags($external_row['external_pages_script']['markup']), ENT_QUOTES, 'UTF-8');
check(strpos($copyable_code, '\\n') === false && strpos($copyable_code, "\nvar SlimStatParams") !== false, 'external tracking snippet contains literal backslash-n instead of JavaScript line breaks');
check(strpos($copyable_code, 'https://example.test/wp-content/plugins/wp-slimstat/wp-slimstat.min.js') !== false, 'external snippet must use installed local tracker');
echo "PASS: external tracking snippet renders real line breaks and the installed tracker URL\n";
