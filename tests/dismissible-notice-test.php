<?php
/** Execute the notice renderer and endpoint with isolated users and clocks. */
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') { http_response_code(403); exit(1); }
require __DIR__ . '/lib/source-scan.php';
$source = file_get_contents(dirname(__DIR__) . '/admin/index.php');
$methods = [
    'notice_is_dismissed' => '$key, $stamp',
    'show_dismissible_notice' => '$key, $stamp, $message, $buttons = [], $tone = "warning", $snooze = 0',
    'dismiss_notice' => '',
];
$code = '';
foreach ($methods as $method => $args) {
    $body = slimstat_function_body($source, $method);
    if (!$body) { fwrite(STDERR, "FAIL: missing $method\n"); exit(1); }
    $code .= 'public static function ' . $method . '(' . $args . ') {' . $body . '}';
}
eval('class NoticeProbe { ' . $code . ' }');
function get_current_user_id() { return $GLOBALS['user']; }
function get_current_blog_id() { return $GLOBALS['blog']; }
function get_user_meta($user, $key, $single) { return $GLOBALS['meta'][$user][$key] ?? []; }
function update_user_meta($user, $key, $value) {
    if (!empty($GLOBALS['before_write'])) { $callback = $GLOBALS['before_write']; unset($GLOBALS['before_write']); $callback(); }
    if (!empty($GLOBALS['fail_write'])) return false;
    $GLOBALS['meta'][$user][$key] = $value; return true;
}
function current_user_can($cap) { return $GLOBALS['allowed']; }
function wp_create_nonce($action) { return hash('sha256', $action . ':secret'); }
function check_ajax_referer($action, $key) { if (($_POST[$key] ?? '') !== wp_create_nonce($action)) throw new RuntimeException('nonce'); }
function wp_unslash($value) { return $value; }
function wp_send_json_error($value = null, $status = null) { throw new RuntimeException('denied'); }
function wp_send_json_success() { throw new RuntimeException('saved'); }
function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES); }
function esc_html($v) { return esc_attr($v); }
function esc_url($v) { return esc_attr($v); }
function esc_html__($v, $domain) { return esc_html($v); }
function __($v, $domain) { return $v; }
function wp_kses_post($v) { return $v; }
function wpautop($v) { return "<p>" . $v . "</p>"; }
function admin_url($v) { return '/wp-admin/' . $v; }
$GLOBALS['user'] = $GLOBALS['blog'] = 1;
$GLOBALS['allowed'] = true;
$GLOBALS['meta'] = [];
function check($ok, $message) { if (!$ok) throw new RuntimeException($message); }
function render($stamp, $snooze = 0) {
    ob_start(); NoticeProbe::show_dismissible_notice('tracking', $stamp, 'New visits are not being recorded.', [['Fix', '/fix', false]], 'error', $snooze); return ob_get_clean();
}
function dismiss($html, $expected) {
    $_POST = ['action' => 'slimstat_dismiss_notice'];
    foreach (['key', 'stamp', 'snooze', 'nonce'] as $key) {
        preg_match('/data-notice-' . $key . '="([^"]*)"/', $html, $m);
        $_POST[$key] = html_entity_decode($m[1] ?? '');
    }
    try { NoticeProbe::dismiss_notice(); } catch (RuntimeException $e) { check($e->getMessage() === $expected, $e->getMessage()); return; }
    throw new RuntimeException('Endpoint did not answer');
}
$stamp = hash('sha256', 'occurrence-one');
$html = render($stamp, 86400);
check(strpos($html, 'is-dismissible') !== false && strpos($html, 'slimstat-custom-db-notice') !== false && strpos($html, 'button-primary') !== false, 'Shared accessible banner missing');
check(strpos($html, 'class="slimstat-alert-content" dir="auto"') !== false, 'Notice copy needs its own directional content block');
dismiss($html, 'saved');
check(render($stamp, 86400) === '', 'Dismissal not persisted');
$GLOBALS['user'] = 2;
check(render($stamp) !== '', 'Dismissal leaked to another administrator');
$GLOBALS['user'] = 1; $GLOBALS['blog'] = 2;
check(render($stamp) !== '', 'Dismissal leaked to another site');
$GLOBALS['blog'] = 1;
check(render(hash('sha256', 'occurrence-two')) !== '', 'New occurrence hidden');
$GLOBALS['meta'][1]['slimstat_notice_dismissals_1_tracking']['until'] = time() - 1;
check(render($stamp, 86400) !== '', '24 hour snooze did not expire');
$GLOBALS['allowed'] = false;
dismiss($html, 'denied');
$GLOBALS['allowed'] = true;
try { $_POST['nonce'] = 'invalid'; NoticeProbe::dismiss_notice(); throw new RuntimeException('Invalid nonce accepted'); } catch (RuntimeException $e) { check($e->getMessage() === 'nonce', $e->getMessage()); }
// A valid token cannot be reused to turn a snooze into permanent dismissal.
preg_match('/data-notice-nonce="([^"]*)"/', $html, $m);
$_POST['nonce'] = $m[1]; $_POST['snooze'] = '0';
try { NoticeProbe::dismiss_notice(); throw new RuntimeException('Changed snooze accepted'); } catch (RuntimeException $e) { check($e->getMessage() === 'nonce', $e->getMessage()); }
// Interleave another successful dismissal after this request's read, before its write.
$GLOBALS['before_write'] = static function () use ($stamp) {
    $post = $_POST;
    ob_start(); NoticeProbe::show_dismissible_notice('insight-post-editor', $stamp, 'Preview'); $other = ob_get_clean();
    dismiss($other, 'saved');
    $_POST = $post;
};
dismiss($html, 'saved');
check(NoticeProbe::notice_is_dismissed('insight-post-editor', $stamp), 'Overlapping dismissal lost the other placement');
check(NoticeProbe::notice_is_dismissed('tracking', $stamp), 'Overlapping dismissal lost this placement');
$GLOBALS['fail_write'] = true;
ob_start(); NoticeProbe::show_dismissible_notice('insight-order-journey', $stamp, 'Preview'); $other = ob_get_clean();
dismiss($other, 'denied');
unset($GLOBALS['fail_write']);
// Previously stored preferences remain readable; a newer occurrence takes precedence.
$GLOBALS['meta'][1]['slimstat_notice_dismissals_1']['legacy'] = ['stamp' => $stamp, 'until' => 0];
check(NoticeProbe::notice_is_dismissed('legacy', $stamp), 'Existing preference was discarded');
$newStamp = hash('sha256', 'new-occurrence');
ob_start(); NoticeProbe::show_dismissible_notice('legacy', $newStamp, 'Notice'); $new = ob_get_clean();
dismiss($new, 'saved');
check(NoticeProbe::notice_is_dismissed('legacy', $newStamp), 'New preference was not saved');
check(!NoticeProbe::notice_is_dismissed('legacy', $stamp), 'Legacy record overrode the new occurrence');
// Migration resets performed by the previous release must remain effective after upgrade.
ob_start(); NoticeProbe::show_dismissible_notice('migration', $stamp, 'Migration'); $migration = ob_get_clean();
dismiss($migration, 'saved');
check(($GLOBALS['meta'][1]['slimstat_notice_dismissals_1']['migration']['stamp'] ?? '') === $stamp, 'Migration dismissal is unreadable after rollback');
// Older code clears only the migration entry of the shared record.
unset($GLOBALS['meta'][1]['slimstat_notice_dismissals_1']['migration']);
$GLOBALS['meta'][1]['slimstat_notice_dismissals_1_migration'] = ['stamp' => $stamp, 'until' => 0];
check(!NoticeProbe::notice_is_dismissed('migration', $stamp), 'Rollback reset was shadowed by a dedicated migration record');
check(NoticeProbe::notice_is_dismissed('insight-post-editor', $stamp), 'Migration reset lost another preview preference');
echo "PASS: overlapping dismissals and failed writes preserve independent preferences\n";
echo "PASS: dismissal is per administrator/site/occurrence, expires, and requires capability and bound nonce\n";

// #465: an available consent integration must not make consent-disabled tracking look configured.
require dirname(__DIR__) . '/src/Services/SettingsStatus.php';
require dirname(__DIR__) . '/src/Utils/Consent.php';
class_alias(NoticeProbe::class, 'wp_slimstat_admin');
$privacy_body = slimstat_function_body(file_get_contents(dirname(__DIR__) . '/wp-slimstat.php'), 'show_privacy_review_notice');
eval('class wp_slimstat { public static $settings = []; public static function show_privacy_review_notice() {' . $privacy_body . '} }');
function wp_has_consent($category) { return false; }
function wp_get_consent_type() { return $GLOBALS['cmp_type']; }
define('DAY_IN_SECONDS', 86400);
$GLOBALS['pagenow'] = 'plugins.php';
$_GET = [];
$GLOBALS['cmp_type'] = 'optin';
$GLOBALS['meta'] = [];
$GLOBALS['allowed'] = true;
$notice_settings = ['gdpr_enabled' => 'off', 'is_tracking' => 'on', 'privacy_review_notice' => 'no'];
wp_slimstat::$settings = $notice_settings;
function privacy_notice() { ob_start(); wp_slimstat::show_privacy_review_notice(); return ob_get_clean(); }
$html = privacy_notice();
check(strpos($html, 'records visits without checking consent') !== false, 'An active CMP with consent checks disabled needs a setup notice');
check(strpos($html, 'slimconfig&amp;tab=9') !== false, 'Setup notice must link to Privacy settings');
check(wp_slimstat::$settings === $notice_settings, 'Showing the notice must not change saved choices');
dismiss($html, 'saved');
check(privacy_notice() === '', 'Setup notice must respect the current administrator dismissal');
$GLOBALS['meta'] = [];
foreach (['', 'optin', 'optout'] as $type) {
    $GLOBALS['cmp_type'] = $type;
    check(strpos(privacy_notice(), 'WP Consent API is available') !== false, 'A provider may register its consent type only in the browser');
}
$GLOBALS['allowed'] = false;
check(privacy_notice() === '', 'Report-only users must not receive the setup notice');
$GLOBALS['allowed'] = true;
wp_slimstat::$settings['is_tracking'] = 'off';
check(privacy_notice() === '', 'A site with tracking stopped must not be told it records visits');
wp_slimstat::$settings = $notice_settings;
wp_slimstat::$settings['gdpr_enabled'] = 'on';
check(strpos(privacy_notice(), 'records visits without checking consent') === false, 'Enabling consent checks resolves this warning');
echo "PASS: consent setup warning is read-only, administrator-only, dismissible, and requires the consent API with tracking enabled\n";
