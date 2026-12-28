<?php
/**
 * Unit tests for GDPR consent cookie operations and nonce-skip pattern.
 *
 * Tests GDPRService cookie management (setConsent, hasConsentDecision,
 * getBannerHtml) and verifies the nonce-skip pattern for anonymous users
 * in consent REST controllers.
 *
 * @since 5.4.0
 */

declare(strict_types=1);

// ─── Namespace stub: override setcookie/is_ssl inside GDPRService namespace ──
namespace SlimStat\Services {
    function setcookie(string $name, string $value = '', $options = 0): bool
    {
        global $_setcookie_calls;
        $_setcookie_calls[] = ['name' => $name, 'value' => $value, 'options' => $options];
        return true;
    }

    function is_ssl(): bool
    {
        return false;
    }
}

// ─── Stub namespaced classes for ConsentHandler dependencies ─────
namespace SlimStat\Providers {
    class IPHashProvider {
        public static function upgradeToPii(array $stat): array { return $stat; }
    }
}

namespace SlimStat\Tracker {
    class Session {
        public static function deleteTrackingCookie(): void { $GLOBALS['tracking_cookie_deletions'] = ($GLOBALS['tracking_cookie_deletions'] ?? 0) + 1; }
    }
    class Utils {
        public static function getValueWithoutChecksum($v) { return $v; }
    }
}

namespace SlimStat\Utils {
    class Consent {
        public static function piiAllowed(): bool { return true; }
        public static function getIntegrationKey(): string { return 'slimstat_banner'; }
        public static function normalizeConsent($c) { return is_array($c) ? $c : ['statistics' => $c]; }
    }
}

// ─── Everything else in global namespace ─────────────────────────
namespace {

$assertions = 0;

function assert_true($actual, string $message): void
{
    global $assertions;
    $assertions++;

    if ($actual !== true) {
        fwrite(STDERR, "FAIL: {$message} (expected true, got " . var_export($actual, true) . ")\n");
        exit(1);
    }
}

function assert_false($actual, string $message): void
{
    global $assertions;
    $assertions++;

    if ($actual !== false) {
        fwrite(STDERR, "FAIL: {$message} (expected false, got " . var_export($actual, true) . ")\n");
        exit(1);
    }
}

function assert_same($expected, $actual, string $message): void
{
    global $assertions;
    $assertions++;

    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$message} (expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . ")\n");
        exit(1);
    }
}

// ─── WordPress constants ─────────────────────────────────────────
if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__);
}
if (!defined('COOKIEPATH')) {
    define('COOKIEPATH', '/');
}
if (!defined('COOKIE_DOMAIN')) {
    define('COOKIE_DOMAIN', '.test.local');
}
if (!defined('DAY_IN_SECONDS')) {
    define('DAY_IN_SECONDS', 86400);
}

// ─── WordPress function stubs ────────────────────────────────────

if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field($str)
    {
        return is_string($str) ? trim(strip_tags($str)) : '';
    }
}

if (!function_exists('wp_unslash')) {
    function wp_unslash($value)
    {
        return is_string($value) ? stripslashes($value) : $value;
    }
}

if (!function_exists('is_ssl')) {
    function is_ssl()
    {
        return false;
    }
}

if (!function_exists('__')) {
    function __($text, $domain = 'default')
    {
        return $text;
    }
}

if (!function_exists('apply_filters')) {
    function apply_filters($tag, $value, ...$args)
    {
        return $value;
    }
}

if (!function_exists('do_action')) {
    function do_action($tag, ...$args)
    {
        // no-op
    }
}

if (!function_exists('wp_kses')) {
    function wp_kses($string, $allowed_html, $allowed_protocols = [])
    {
        return $string;
    }
}

if (!function_exists('wp_kses_post')) {
    function wp_kses_post($data)
    {
        return $data;
    }
}

if (!function_exists('esc_html')) {
    function esc_html($text)
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('esc_attr')) {
    function esc_attr($text)
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }
}

// setcookie stub capture array
$_setcookie_calls = [];

// Nonce and user stubs
$_stub_user_id     = 0;
$_stub_nonce_valid = true;

if (!function_exists('get_current_user_id')) {
    function get_current_user_id()
    {
        global $_stub_user_id;
        return $_stub_user_id ?? 0;
    }
}

if (!function_exists('wp_verify_nonce')) {
    function wp_verify_nonce($nonce, $action)
    {
        global $_stub_nonce_valid;
        return $_stub_nonce_valid;
    }
}

// wp_send_json_error / wp_send_json_success stubs
$_stub_json_error   = null;
$_stub_json_success = null;

if (!function_exists('wp_send_json_error')) {
    function wp_send_json_error($data = null)
    {
        global $_stub_json_error;
        $_stub_json_error = $data;
        throw new \RuntimeException('wp_send_json_error called');
    }
}

if (!function_exists('wp_send_json_success')) {
    function wp_send_json_success($data = null)
    {
        global $_stub_json_success;
        $_stub_json_success = $data;
    }
}

if (!function_exists('check_ajax_referer')) {
    function check_ajax_referer($action, $key = false)
    {
        global $_stub_nonce_valid;
        if (!$_stub_nonce_valid) {
            throw new \RuntimeException('check_ajax_referer failed');
        }
        return true;
    }
}

// function_exists('pll__') must return false — we deliberately do NOT define pll__().

// ─── Stub classes ────────────────────────────────────────────────

if (!class_exists('WP_Error')) {
    class WP_Error
    {
        public $code;
        public $message;
        public $data;

        public function __construct($code = '', $message = '', $data = '')
        {
            $this->code    = $code;
            $this->message = $message;
            $this->data    = $data;
        }

        public function get_error_code()
        {
            return $this->code;
        }

        public function get_error_message()
        {
            return $this->message;
        }

        public function get_error_data()
        {
            return $this->data;
        }
    }
}

if (!class_exists('WP_REST_Request')) {
    class WP_REST_Request
    {
        private $method;
        private $route;
        private $attributes;

        public function __construct(string $method = 'GET', string $route = '', array $attributes = [])
        {
            $this->method     = $method;
            $this->route      = $route;
            $this->attributes = $attributes;
        }

        public function get_param(string $key)
        {
            return $this->attributes[$key] ?? null;
        }

        public function get_method(): string
        {
            return $this->method;
        }
    }
}

if (!class_exists('WP_REST_Response')) {
    class WP_REST_Response
    {
        public $data;
        public $status;

        public function __construct($data = null, int $status = 200)
        {
            $this->data   = $data;
            $this->status = $status;
        }

        public function get_status(): int
        {
            return $this->status;
        }
    }
}

if (!class_exists('wp_slimstat')) {
    class wp_slimstat
    {
        public static $settings = [];
    }
}

// ─── Load source under test ─────────────────────────────────────

require_once __DIR__ . '/../src/Services/GDPRService.php';

use SlimStat\Services\GDPRService;

// ═══════════════════════════════════════════════════════════════════════════
// Section 1: GDPRService Cookie Operations
// ═══════════════════════════════════════════════════════════════════════════

// ─── Test 1: setConsent uses COOKIE_DOMAIN ───────────────────────

$_setcookie_calls = [];
unset($_COOKIE['slimstat_gdpr_consent']);

$service = new GDPRService(['gdpr_enabled' => 'on', 'use_slimstat_banner' => 'on']);
$service->setConsent('accepted');

assert_same(1, count($_setcookie_calls), 'setConsent should call setcookie once');
assert_same(COOKIE_DOMAIN, $_setcookie_calls[0]['options']['domain'], 'setConsent should use COOKIE_DOMAIN');
assert_same(COOKIEPATH, $_setcookie_calls[0]['options']['path'], 'setConsent should use COOKIEPATH');
assert_same('slimstat_gdpr_consent', $_setcookie_calls[0]['name'], 'setConsent should use correct cookie name');
assert_same('accepted', $_setcookie_calls[0]['value'], 'setConsent should set accepted value');

// ─── Test 2: hasConsentDecision returns true when cookie set ─────

$_COOKIE['slimstat_gdpr_consent'] = 'accepted';
$service = new GDPRService(['gdpr_enabled' => 'on', 'use_slimstat_banner' => 'on']);
assert_true($service->hasConsentDecision(), 'hasConsentDecision should return true when cookie is set');

// ─── Test 3: hasConsentDecision returns false when no cookie ─────

unset($_COOKIE['slimstat_gdpr_consent']);
$service = new GDPRService(['gdpr_enabled' => 'on', 'use_slimstat_banner' => 'on']);
assert_false($service->hasConsentDecision(), 'hasConsentDecision should return false when cookie not set');

// ─── Test 4: getBannerHtml returns empty when consent exists ─────

$_COOKIE['slimstat_gdpr_consent'] = 'accepted';
$service = new GDPRService([
    'gdpr_enabled' => 'on', 'use_slimstat_banner' => 'on',
    'opt_out_message'     => 'Test message',
    'gdpr_theme_mode'     => '',
]);
assert_true(strpos($service->getBannerHtml(), 'slimstat-privacy-settings') !== false, 'decided visitors can reopen privacy controls');

// ─── Test 5: getBannerHtml returns HTML when no consent ──────────

unset($_COOKIE['slimstat_gdpr_consent']);
$service = new GDPRService([
    'gdpr_enabled'              => 'on',
    'use_slimstat_banner'       => 'on',
    'opt_out_message'           => 'Test message',
    'gdpr_accept_button_text'   => 'Accept',
    'gdpr_decline_button_text'  => 'Decline',
    'gdpr_theme_mode'           => '',
]);
$html = $service->getBannerHtml();
assert_true(strpos($html, 'slimstat-gdpr-banner') !== false, 'getBannerHtml should contain banner ID when no consent');
assert_true(strlen($html) > 0, 'getBannerHtml should return non-empty HTML when no consent');

// ═══════════════════════════════════════════════════════════════════════════
// Section 2: Actual Handler Nonce Verification
// Tests call the real controller/handler methods to verify nonce is enforced.
// ═══════════════════════════════════════════════════════════════════════════

// Load the actual handlers under test
require_once __DIR__ . '/../src/Interfaces/RestControllerInterface.php';
require_once __DIR__ . '/../src/Controllers/Rest/GDPRBannerRestController.php';
require_once __DIR__ . '/../src/Services/Privacy/ConsentHandler.php';

// ─── Test 6: GDPRBannerRestController rejects anonymous user with bad nonce ───
// Nonce is verified for ALL users (including anonymous) to prevent CSRF-based forced consent.

$_stub_user_id     = 0; // anonymous
$_stub_nonce_valid = false;
\wp_slimstat::$settings = ['gdpr_enabled' => 'on', 'use_slimstat_banner' => 'on'];

$controller = new \SlimStat\Controllers\Rest\GDPRBannerRestController();
$request = new \WP_REST_Request('POST', '/slimstat/v1/gdpr/consent', ['consent' => 'accepted', 'nonce' => 'bad_nonce_123']);
$result = $controller->handle_consent($request);

assert_true($result instanceof \WP_Error, 'handle_consent should return WP_Error for anonymous with invalid nonce');
assert_same('rest_forbidden', $result->get_error_code(), 'handle_consent should return rest_forbidden error code');
assert_same(403, $result->get_error_data()['status'], 'handle_consent should return 403 status');

// ─── Test 7: GDPRBannerRestController rejects logged-in user with bad nonce ───

$_stub_user_id     = 1; // logged-in
$_stub_nonce_valid = false;
\wp_slimstat::$settings = ['gdpr_enabled' => 'on', 'use_slimstat_banner' => 'on'];

$controller = new \SlimStat\Controllers\Rest\GDPRBannerRestController();
$request = new \WP_REST_Request('POST', '/slimstat/v1/gdpr/consent', ['consent' => 'accepted', 'nonce' => 'expired_nonce']);
$result = $controller->handle_consent($request);

assert_true($result instanceof \WP_Error, 'handle_consent should return WP_Error for logged-in user with bad nonce');
assert_same('rest_forbidden', $result->get_error_code(), 'handle_consent should return rest_forbidden for logged-in bad nonce');

// ─── Test 8: GDPRBannerRestController accepts request with valid nonce ───

$_stub_user_id     = 1; // logged-in
$_stub_nonce_valid = true;
$_setcookie_calls = [];
\wp_slimstat::$settings = ['gdpr_enabled' => 'on', 'use_slimstat_banner' => 'on'];

$controller = new \SlimStat\Controllers\Rest\GDPRBannerRestController();
$request = new \WP_REST_Request('POST', '/slimstat/v1/gdpr/consent', ['consent' => 'accepted', 'nonce' => 'valid_nonce']);
$result = $controller->handle_consent($request);

assert_true($result instanceof \WP_REST_Response, 'handle_consent should return WP_REST_Response on valid nonce');
assert_same(200, $result->get_status(), 'handle_consent should return 200 on success');
assert_true($result->data['success'] ?? false, 'handle_consent response should indicate success');

// ─── Test 9: GDPRBannerRestController rejects empty nonce (anonymous cached page) ───

$_stub_user_id     = 0; // anonymous
$_stub_nonce_valid = false;
\wp_slimstat::$settings = ['gdpr_enabled' => 'on', 'use_slimstat_banner' => 'on'];

$controller = new \SlimStat\Controllers\Rest\GDPRBannerRestController();
$request = new \WP_REST_Request('POST', '/slimstat/v1/gdpr/consent', ['consent' => 'accepted', 'nonce' => '']);
$result = $controller->handle_consent($request);

assert_true($result instanceof \WP_Error, 'handle_consent should return WP_Error for anonymous with empty nonce');
assert_same('rest_forbidden', $result->get_error_code(), 'empty nonce from cached page should be rejected');

// ─── Test 10: ConsentHandler::handleBannerConsent rejects invalid nonce ───

$_stub_user_id     = 0; // anonymous
$_stub_nonce_valid = false;
\wp_slimstat::$settings = ['gdpr_enabled' => 'on', 'use_slimstat_banner' => 'on'];

// In non-JSON mode, handleBannerConsent returns false when nonce fails
$nonce_result = \SlimStat\Services\Privacy\ConsentHandler::handleBannerConsent(false, [
    'nonce'   => 'stale_nonce',
    'consent' => 'accepted',
]);
assert_false($nonce_result, 'handleBannerConsent should return false when nonce verification fails');

// A stale cached page must still be able to withdraw through either public banner endpoint.
foreach (['', 'stale_nonce'] as $nonce) {
    $GLOBALS['tracking_cookie_deletions'] = 0;
    assert_true(\SlimStat\Services\Privacy\ConsentHandler::handleBannerConsent(false, [
        'nonce' => $nonce, 'consent' => 'denied',
    ]), 'AJAX withdrawal must accept an empty or expired token');
    assert_same(1, $GLOBALS['tracking_cookie_deletions'], 'AJAX withdrawal removes the tracking cookie');
    $GLOBALS['tracking_cookie_deletions'] = 0;
    $request = new \WP_REST_Request('POST', '/slimstat/v1/gdpr/consent', ['consent' => 'denied', 'nonce' => $nonce]);
    $result = $controller->handle_consent($request);
    assert_true($result instanceof \WP_REST_Response, 'REST banner withdrawal accepts expired tokens');
    assert_same(1, $GLOBALS['tracking_cookie_deletions'], 'REST banner withdrawal removes the tracking cookie');
}

// ─── Test 11: ConsentHandler::handleBannerConsent succeeds with valid nonce ───

$_stub_user_id     = 1; // logged-in
$_stub_nonce_valid = true;
$_setcookie_calls = [];
\wp_slimstat::$settings = ['gdpr_enabled' => 'on', 'use_slimstat_banner' => 'on'];

$consent_result = \SlimStat\Services\Privacy\ConsentHandler::handleBannerConsent(false, [
    'nonce'   => 'valid_nonce',
    'consent' => 'accepted',
]);
assert_true($consent_result, 'handleBannerConsent should return true with valid nonce');

// ═══════════════════════════════════════════════════════════════════════════
// Section 3: Production Path — ConsentChangeRestController + handleConsentRevoked
// The production banner JS POSTs to /consent-change (not /gdpr/consent)
// and calls slimstat_consent_revoked AJAX for deny. Test both.
// ═══════════════════════════════════════════════════════════════════════════

require_once __DIR__ . '/../src/Controllers/Rest/ConsentChangeRestController.php';

// ─── Test 12: ConsentChangeRestController rejects anonymous with bad nonce ───

$_stub_user_id     = 0;
$_stub_nonce_valid = false;

$cc = new \SlimStat\Controllers\Rest\ConsentChangeRestController();
$req = new \WP_REST_Request('POST', '/slimstat/v1/consent-change', [
    'source' => 'slimstat_banner',
    'parsed' => ['statistics' => 'allow'],
    'nonce'  => 'stale_nonce',
]);
$res = $cc->handle_consent_change($req);

assert_true($res instanceof \WP_Error, 'consent-change should return WP_Error for anonymous with bad nonce');
assert_same('rest_forbidden', $res->get_error_code(), 'consent-change should return rest_forbidden');

// ─── Test 13: ConsentChangeRestController rejects logged-in with bad nonce ───

$_stub_user_id     = 1;
$_stub_nonce_valid = false;

$cc = new \SlimStat\Controllers\Rest\ConsentChangeRestController();
$req = new \WP_REST_Request('POST', '/slimstat/v1/consent-change', [
    'source' => 'slimstat_banner',
    'parsed' => ['statistics' => 'allow'],
    'nonce'  => 'expired',
]);
$res = $cc->handle_consent_change($req);

assert_true($res instanceof \WP_Error, 'consent-change should return WP_Error for logged-in with bad nonce');

// ─── Test 13b: a withdrawal goes through with a bad nonce; anything else does not ───
// A cached page carries an expired nonce. Declining there must still delete the HttpOnly
// tracking cookie, which only the server can do.

foreach ([0, 1] as $_stub_user_id) {
    $GLOBALS['tracking_cookie_deletions'] = 0;
    $res = (new \SlimStat\Controllers\Rest\ConsentChangeRestController())->handle_consent_change(new \WP_REST_Request('POST', '/slimstat/v1/consent-change', [
        'source' => 'slimstat_banner',
        'parsed' => ['statistics' => 'deny'],
        'nonce'  => 'stale_nonce',
    ]));
    assert_true($res instanceof \WP_REST_Response && 200 === $res->status, 'a withdrawal with a stale nonce should be accepted');
    assert_same(1, $GLOBALS['tracking_cookie_deletions'], 'a withdrawal with a stale nonce should delete the tracking cookie');
}
foreach ([['statistics' => 'allow'], 'deny', null] as $not_a_withdrawal) {
    $GLOBALS['tracking_cookie_deletions'] = 0;
    $res = (new \SlimStat\Controllers\Rest\ConsentChangeRestController())->handle_consent_change(new \WP_REST_Request('POST', '/slimstat/v1/consent-change', [
        'source' => 'slimstat_banner',
        'parsed' => $not_a_withdrawal,
        'nonce'  => 'stale_nonce',
    ]));
    assert_true($res instanceof \WP_Error && 'rest_forbidden' === $res->code, 'a stale nonce is accepted for a well-formed withdrawal only');
    assert_same(0, $GLOBALS['tracking_cookie_deletions'], 'a rejected request must not touch the tracking cookie');
}

// ─── Test 14: malformed tracking cookies cannot reach hashing ───

$_COOKIE['slimstat_tracking_code'] = ['malformed'];
$cc = new \SlimStat\Controllers\Rest\ConsentChangeRestController();
$cache_key = new \ReflectionMethod($cc, 'getConsentCacheKey');
$cache_key->setAccessible(true);
assert_same('', $cache_key->invoke($cc), 'array tracking cookie should disable visitor-scoped consent caching');
unset($_COOKIE['slimstat_tracking_code']);

// The legacy revoke-only action cannot grant consent and must work on cached pages.
$_stub_user_id = 0;
$_stub_nonce_valid = false;
$_POST['nonce'] = 'stale';
$GLOBALS['tracking_cookie_deletions'] = 0;
\SlimStat\Services\Privacy\ConsentHandler::handleConsentRevoked();
assert_same(1, $GLOBALS['tracking_cookie_deletions'], 'legacy withdrawal deletes the cookie without a valid token');
assert_same('denied', $_COOKIE[\SlimStat\Services\GDPRService::CONSENT_COOKIE_NAME], 'legacy action can only deny consent');

// ═══════════════════════════════════════════════════════════════════════════

echo "All {$assertions} assertions passed in gdpr-consent-cookie-test.php\n";

} // end global namespace
