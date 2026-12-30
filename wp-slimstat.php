<?php
/*
 * Plugin Name: SlimStat Analytics
 * Plugin URI: https://wp-slimstat.com/
 * Description: The leading web analytics plugin for WordPress
 * Version: 6.1.6
 * Author: Jason Crouse, VeronaLabs
 * Text Domain: wp-slimstat
 * Domain Path: /languages
 * Author URI: https://wp-slimstat.com/
 * License: GPL-2.0+
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 5.6
 * Requires PHP: 7.4
*/

if (!defined('ABSPATH')) {
    exit;
}

/**
 * THE PHP FLOOR, CHECKED BEFORE ANYTHING IS LOADED.
 *
 * WordPress honours `Requires PHP: 7.4` only in the update/activation UI; an already-installed
 * plugin on a downgraded host loads regardless, and below the floor the requires below are
 * parse errors — uncatchable, fatal to the whole site including wp-admin. This returns instead,
 * with a notice. The notice function is declared INSIDE the branch so the common path pays
 * nothing for it, and it is not translated or recorded because the textdomain and the
 * degradation store both belong to the class that has not loaded.
 *
 * REACH: PHP 7.0–7.3. This file itself needs 7.0 to parse (`??` throughout) — proven by running
 * php:7.0-cli against it and pinned by a Tier 1 step — so on older runtimes the guard is never
 * reached and WordPress's header check is the only guard; 5.5.0 declared the same floor.
 * `tests/php-floor-test.php` is the record: what is proven, what is ratcheted, and what
 * widening this would cost.
 */
if (PHP_VERSION_ID < 70400) {
    if (!function_exists('wp_slimstat_render_php_floor_notice')) {
        function wp_slimstat_render_php_floor_notice()
        {
            echo '<div class="notice notice-error"><p>'
                . 'SlimStat Analytics requires PHP 7.4 or newer. This site is running PHP '
                . esc_html(PHP_VERSION)
                . ', so SlimStat has not been loaded. Your analytics data is untouched.'
                . '</p></div>';
        }
    }

    add_action('admin_notices', 'wp_slimstat_render_php_floor_notice');

    return;
}

// Both first-party and scoped dependency autoloaders are required.
if (!file_exists(__DIR__ . '/vendor/autoload.php') || !file_exists(__DIR__ . '/vendor-prefixed/autoload.php')) {
    return;
}

// Set the plugin version and directory
define('SLIMSTAT_ANALYTICS_VERSION', '6.1.6');
define('SLIMSTAT_FILE', __FILE__);
define('SLIMSTAT_DIR', __DIR__);
define('SLIMSTAT_URL', plugins_url('', __FILE__));

// include the autoloader if it exists
require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/vendor-prefixed/autoload.php';

// Load the scoped polyfill bootstraps in dependency order. Each short-circuits
// when the native extension/runtime already provides its functions.
$slimstat_dependency_root = __DIR__ . '/vendor-prefixed/veronalabs/browscap-php/src/Symfony/Polyfill/';
require_once $slimstat_dependency_root . 'Ctype/bootstrap.php';
require_once $slimstat_dependency_root . 'Mbstring/bootstrap.php';
require_once $slimstat_dependency_root . 'Intl/Normalizer/bootstrap.php';
require_once $slimstat_dependency_root . 'Intl/Grapheme/bootstrap.php';
require_once $slimstat_dependency_root . 'Php73/bootstrap.php';
require_once $slimstat_dependency_root . 'Php80/bootstrap.php';
unset($slimstat_dependency_root);

// Include Constants.php to make SLIMSTAT_ANALYTICS_DIR available to traits
require_once __DIR__ . '/src/Constants.php';


/**
 * Main Slimstat Analytics Class
 *
 * @package Wp_SlimStat
 *
 * @todo REFACTOR TRACKING STATE: The $data_js and $stat properties should be refactored into a
 *       proper state object pattern to maintain encapsulation. Currently these properties are
 *       public to support refactored tracker classes (SlimStat\Tracker\*), but this breaks
 *       encapsulation and creates security risks. Future implementation should:
 *       1. Create a TrackingState class to encapsulate state management
 *       2. Update all Tracker classes to use the state object
 *       3. Make properties protected or private
 *       4. Ensure all state modifications go through validated methods
 *       This is tracked as technical debt for version 6.0
 */

// Include Constants.php to make SLIMSTAT_ANALYTICS_DIR available to traits
require_once __DIR__ . '/src/Constants.php';

class wp_slimstat
{
    public static $settings = [];

    public static $wpdb;
    public static $upload_dir = '';

    /**
     * Flag indicating programmatic (server-side) tracking is active.
     *
     * When true, CMP consent checks are bypassed in Consent::canTrack() and
     * Consent::piiAllowed(). This is used by slimtrack_server() for server-side
     * contexts (cron, CLI, redirect handlers) where no browser session exists.
     *
     * DNT headers, IP anonymization/hashing, and other non-consent settings
     * remain enforced.
     *
     * @var bool
     * @since 5.4.3
     */
    public static $is_programmatic_tracking = false;

    public static $update_checker = [];
    public static $raw_post_array = [];

    /**
     * @var array Tracking data from JavaScript (for internal tracking use only)
     * @internal Use get_data_js() / set_data_js() methods for controlled access.
     *
     * This property is now protected to maintain proper encapsulation and prevent external code
     * from bypassing consent checks or corrupting tracking state. All tracker classes use the
     * getter/setter methods which include validation and filter hooks for GDPR compliance.
     */
    protected static $data_js           = ['id' => 0];

    /**
     * @var array Current pageview tracking data (for internal tracking use only)
     * @internal Use get_stat() / set_stat() methods for controlled access.
     *
     * This property is now protected to maintain proper encapsulation and prevent external code
     * from bypassing consent checks or corrupting tracking state. All tracker classes use the
     * getter/setter methods which include validation and filter hooks for GDPR compliance.
     */
    protected static $stat              = [];

    protected static $date_i18n_filters = [];

    protected static $date_i18n_filter_depth = 0;

    /**
     * Gets the current data_js array (for internal tracking use only)
     *
     * @return array
     */
    public static function get_data_js()
    {
        return self::$data_js;
    }

    /**
     * Sets the data_js array (for internal tracking use only)
     *
     * This method provides controlled access to the data_js property and includes
     * basic validation to prevent tampering.
     *
     * @param array $data_js The tracking data from JavaScript
     * @return void
     * @internal For use by SlimStat tracking classes only
     */
    public static function set_data_js($data_js)
    {
        // Validate that we're receiving an array
        if (!is_array($data_js)) {
            return;
        }

        // Apply filter to allow validation/modification by consent management systems
        $data_js = apply_filters('slimstat_set_data_js', $data_js);

        self::$data_js = $data_js;
    }

    /**
     * Gets the current stat array (for internal tracking use only)
     *
     * @return array Current tracking state
     * @internal For use by SlimStat tracking classes only
     */
    public static function get_stat()
    {
        return self::$stat;
    }

    /**
     * Sets the stat array (for internal tracking use only)
     *
     * This method provides controlled access to the stat property and includes
     * basic validation to prevent tampering and ensure consent compliance.
     *
     * @param array $stat The pageview tracking data
     * @return void
     * @internal For use by SlimStat tracking classes only
     */
    public static function set_stat($stat)
    {
        // Validate that we're receiving an array
        if (!is_array($stat)) {
            return;
        }

        // Apply filter to allow validation/modification by consent management systems
        // This is critical for GDPR compliance - CMPs can inspect and modify data
        $stat = apply_filters('slimstat_set_stat', $stat);

        self::$stat = $stat;
    }

    /**
     * Backward-compatible wrapper for the tracking API.
     *
     * Explicit calls retain consent checks without automatic non-page exclusions.
     *
     * @since 5.4.3
     * @return int|false The record ID on success, or a negative error code on failure.
     */
    public static function slimtrack()
    {
        return \SlimStat\Tracker\Processor::process();
    }

    /**
     * Server-side tracking API that bypasses CMP consent checks.
     *
     * Use this method for programmatic tracking in server-side contexts where no
     * browser session exists (e.g., cron jobs, CLI scripts, redirect handlers).
     *
     * CMP consent is a browser-side concept. In server-side contexts, there is no
     * browser session and CMP consent has no meaningful role.
     *
     * The following settings remain enforced:
     * - DNT (Do Not Track) headers
     * - IP anonymization and hashing settings
     * - Tracker cookie configuration
     * - All exclusion rules
     *
     * @since 5.4.3
     * @return int|false The record ID on success, or a negative error code on failure.
     */
    public static function slimtrack_server()
    {
        $previous_programmatic_state = self::$is_programmatic_tracking;
        self::$is_programmatic_tracking = true;

        try {
            $result = \SlimStat\Tracker\Tracker::slimtrack();
        } finally {
            self::$is_programmatic_tracking = $previous_programmatic_state;
        }

        return $result;
    }

    /** Keep one-time setup and scheduled maintenance off public HTML requests. */
    private static function is_maintenance_request(): bool
    {
        return (is_admin() && !wp_doing_ajax()) || wp_doing_cron() || (defined('WP_CLI') && WP_CLI);
    }

    /**
     * Initializes variables and actions
     */
    public static function init()
    {
        add_action('admin_init', [\SlimStat\Tracker\Utils::class, 'sanitizeStoredErrorDetail']);
        // Fail-soft: a class-load failure here must not white-screen every request (issue #325).
        try {
            \SlimStat\Providers\RestApiManager::run();
        } catch (\Throwable $e) {
            self::record_degradation('rest_api', $e);
        }

        // Load all the settings
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only page/date/presentation selection; no privileged mutation is performed by this input. String page value only selects network/site settings and is never rendered or stored.
        if (is_network_admin() && (!isset($_GET['page']) || !is_string($_GET['page']) || false === strpos(wp_unslash($_GET['page']), 'slimview'))) {
            self::$settings = get_site_option('slimstat_options', []);
        } else {
            self::$settings = get_option('slimstat_options', []);
        }

        $_stored_settings = is_array(self::$settings) ? self::$settings : [];

        // Preserve whether settings were missing before defaults hide that distinction.
        // Physical freshness is checked after the custom analytics database is resolved.
        $_missing_settings = !is_array(self::$settings) || empty(self::$settings);
        $_needs_version_recovery = $_missing_settings || empty(self::$settings['version']) || !is_string(self::$settings['version']);
        $_fresh_install = $_missing_settings;
        if ($_missing_settings) {
            self::$settings = self::get_fresh_defaults();
        }

        self::$settings = array_merge(self::init_options(), self::$settings);

        // Repair a lookup URL that an earlier release stored from Pro's runtime override.
        $_repaired = \SlimStat\Utils\StoredSettings::withoutRuntimeOverrides(self::$settings);
        if ($_repaired !== self::$settings) {
            self::$settings = $_repaired;
            self::update_option('slimstat_options', self::$settings);
        }
        unset($_repaired);

        // Map legacy consent only when no modern choice was saved; retain all other settings.
        $_legacy = \SlimStat\Migration\LegacySettings5460::apply(
            self::$settings,
            SLIMSTAT_ANALYTICS_VERSION,
            $_fresh_install,
            function_exists('wp_has_consent'),
            $_stored_settings
        );
        if ($_legacy['ran']) {
            self::$settings = $_legacy['settings'];
            if ($_legacy['ip_notice']) {
                set_transient('slimstat_migration_5460_ip_notice', '1', 7 * DAY_IN_SECONDS);
            }
            // Apply the mapped choices immediately. Persist the migration stamp on maintenance.
            if (!$_needs_version_recovery && self::is_maintenance_request()) {
                self::update_option('slimstat_options', self::$settings);
            }
        }
        unset($_legacy);

        // Allow third party tools to edit the options
		self::$settings = apply_filters('slimstat_init_options', self::$settings);

		// Consent-sync: derive use_slimstat_banner from consent_integration.
		// Only run when GDPR is on — when off, banner stays off and canTrack() returns true early.
		if ('on' === (self::$settings['gdpr_enabled'] ?? 'off')) {
			$consent_integration = \SlimStat\Utils\Consent::getIntegrationKey();
			self::$settings['consent_integration'] = $consent_integration;

			// An unavailable selected CMP remains selected. Switching to another source
			// could trust its old consent cookie; Consent::piiAllowed() fails closed.

			if ('' === $consent_integration && ('on' === (self::$settings['use_slimstat_banner'] ?? 'off'))) {
				$consent_integration = 'slimstat_banner';
				self::$settings['consent_integration'] = $consent_integration;
			}

			if ('slimstat_banner' === $consent_integration) {
				self::$settings['use_slimstat_banner'] = 'on';
			} else {
				self::$settings['use_slimstat_banner'] = 'off';
			}
		} // end GDPR consent-sync

        // Allow third-party tools to use a custom database for Slimstat
        self::$wpdb = apply_filters('slimstat_custom_wpdb', $GLOBALS['wpdb']);

        if ($_needs_version_recovery) {
            // Resolve after add-on settings filters: the physical analytics database,
            // not an absent options row, determines whether there is an upgrade to do.
            if (!\SlimStat\Migration\MissingSettingsRecovery::isFresh(self::$wpdb, $GLOBALS['wpdb']->prefix)) {
                if ($_missing_settings) {
                    $_upgrade_defaults = self::init_options();
                    $_network_settings = is_multisite() ? get_site_option('slimstat_options', []) : [];
                    foreach (self::get_fresh_defaults() as $_key => $_value) {
                        if ('on' === ($_network_settings['addon_network_settings_' . $_key] ?? '')) { continue; }
                        if (array_key_exists($_key, $_upgrade_defaults)) {
                            if ($_value !== $_upgrade_defaults[$_key]) { self::$settings[$_key] = $_upgrade_defaults[$_key]; }
                        } else { unset(self::$settings[$_key]); }
                    }
                }
                self::$settings['version'] = 'recovery';
                self::$settings['_settings_recovery'] = true;
            }
            self::update_option('slimstat_options', self::$settings);
        }

        // Define the folder where to store the geolocation database (shared among sites in a network, by default)
        if (defined('UPLOADS')) {
            $base = ABSPATH . UPLOADS;
        } else {
            $upload_dir_info = wp_upload_dir();
            $base            = $upload_dir_info['basedir'];

            // Handle multisite environment
            if (is_multisite() && !(is_main_network() && is_main_site() && defined('MULTISITE'))) {
                $base = str_replace('/sites/' . get_current_blog_id(), '', $base);
            }
        }

        // ONE rtrim, AFTER both branches, so this agrees byte-for-byte with the path
        // slimstat_uninstall_data_dir() builds. The first version of this put the rtrim inside
        // the `else` only, and claimed in its own comment to cover both — while core defines
        // UPLOADS WITH A TRAILING SLASH (ms-default-constants.php: `UPLOADBLOGSDIR . '/' .
        // $site_id . '/files/'`), so the branch it skipped is the one multisite takes. A
        // slimstat_maxmind_path filter comparing its input against this value would still have
        // seen two different strings, on exactly the topology the comment was about.
        self::$upload_dir = rtrim($base, '/\\') . '/wp-slimstat';

        // Apply filter to allow customization of the upload directory
        self::$upload_dir = apply_filters('slimstat_maxmind_path', self::$upload_dir);

        // Allow add-ons to turn off the tracker based on other conditions.
        // Exclude internal SlimStat endpoints from server-side tracking so they
        // don't appear as page visits in the Access Log:
        //  - admin-ajax.php (AJAX tracking handler)
        //  - /request/{hash}/ (adblock bypass tracking endpoint)
        //  - /{hash}.js, /{hash}.css (adblock bypass JS/CSS file serving via Routing.php)
        $_request_uri = self::get_request_uri();
        $_is_internal_endpoint = false !== strpos($_request_uri, 'wp-admin/admin-ajax.php')
            || (bool) preg_match('#/request/[a-f0-9]{32}/?$|/[a-f0-9]{32}\.(?:js|css)(?:\?|$)#', $_request_uri);
        $is_tracking_filter    = apply_filters('slimstat_filter_pre_tracking', !$_is_internal_endpoint);
        $is_tracking_filter_js = apply_filters('slimstat_filter_pre_tracking_js', true);
        unset($_request_uri, $_is_internal_endpoint);

        // Front-end page requests remove a tracking cookie the visitor no longer consents to, whether or not this page is tracked.
        add_action('template_redirect', [\SlimStat\Tracker\Session::class, 'deleteTrackingCookieWithoutConsent'], 1);

        // Enable the tracker (both server- and client-side)
        if ((!is_admin() || 'on' == self::$settings['track_admin_pages']) && 'on' == self::$settings['is_tracking'] && $is_tracking_filter) {

            // Is server-side tracking active?
            if ('on' != self::$settings['javascript_mode']) {
                // Canonical redirects run at template_redirect priority 10, before a page is rendered.
                add_action(is_admin() ? 'admin_init' : 'template_redirect', [\SlimStat\Tracker\Tracker::class, 'slimtrack'], is_admin() ? 5 : 20);

                if ('on' != self::$settings['ignore_wp_users']) {
                    add_action('login_init', [\SlimStat\Tracker\Tracker::class, 'slimtrack'], 10);
                }
            }

            // Slimstat tracks screen resolutions, outbound links and other client-side information using a client-side tracker
            add_action(is_admin() ? 'admin_enqueue_scripts' : 'wp_enqueue_scripts', [self::class, 'enqueue_tracker'], 15);
            if ('on' != self::$settings['ignore_wp_users']) {
                add_action('login_enqueue_scripts', [self::class, 'enqueue_tracker'], 10);
            }

			add_filter('script_loader_tag', [self::class, 'add_defer_to_script_tag'], 10, 2);
		}

		$banner_enabled = ('on' === (self::$settings['gdpr_enabled'] ?? 'off'))
			&& ('on' === (self::$settings['use_slimstat_banner'] ?? 'off'));
		if ($banner_enabled) {
			if ('slimstat_banner' === (self::$settings['consent_integration'] ?? '')) {
				add_action('wp_enqueue_scripts', [\SlimStat\Services\GDPRService::class, 'enqueueWooCommerceConsent'], 100);
			}
			add_action('wp_enqueue_scripts', [self::class, 'enqueue_gdpr_assets'], 20);
			add_action('login_enqueue_scripts', [self::class, 'enqueue_gdpr_assets'], 20);
			add_action('wp_footer', [self::class, 'render_gdpr_banner'], 5);
			add_action('login_footer', [self::class, 'render_gdpr_banner'], 5);
		}

        // Registers Slimstat with WP Consent API if enabled in plugin settings
        if ((self::$settings['consent_integration'] ?? '') === 'wp_consent_api') {
            // Check if WP Consent API plugin is actually active
            if (function_exists('wp_has_consent')) {
                $plugin = plugin_basename(SLIMSTAT_FILE);
                add_filter("wp_consent_api_registered_{$plugin}", '__return_true');

                // Register cookie info with WP Consent API for CMP display.
                // Deferred to 'init' (priority 10) so the textdomain is loaded first
                // (load_textdomain runs on 'init' priority 1). Calling __() here would
                // trigger a _load_textdomain_just_in_time notice in WordPress 6.7+.
                if (function_exists('wp_add_cookie_info')) {
                    $session_duration = intval(self::$settings['session_duration'] ?? 1800);
                    add_action('init', static function () use ($session_duration) {
                        wp_add_cookie_info(
                            'slimstat_tracking_code',
                            __('SlimStat Analytics', 'wp-slimstat'),
                            'statistics',
                            sprintf(
                                /* translators: %d: number of seconds for session duration */
                                _n('%d second', '%d seconds', $session_duration, 'wp-slimstat'),
                                $session_duration
                            ),
                            __('Session cookie that identifies returning visitors for analytics.', 'wp-slimstat'),
                            '',
                            false,
                            false
                        );
                    }, 10);
                }
            }
        }

        // Register WordPress Privacy API exporters and erasers (GDPR Article 15 & 17)
        add_filter('wp_privacy_personal_data_exporters', [\SlimStat\Services\Privacy\DataExporter::class, 'registerExporters']);
        add_filter('wp_privacy_personal_data_erasers', [\SlimStat\Services\Privacy\DataEraser::class, 'registerErasers']);

        // Register privacy policy content
        add_action('admin_init', [self::class, 'registerPrivacyPolicyContent']);

        // One-time notice when the v5.4.6 migration reset IP anonymization settings
        add_action('admin_notices', [self::class, 'show_migration_5460_ip_notice']);
        add_action('admin_notices', [self::class, 'show_privacy_review_notice']);

        // Register AJAX handlers for consent upgrade/revocation (anonymous tracking mode)
        try {
            \SlimStat\Services\Privacy\ConsentHandler::registerAjaxHandlers();
        } catch (\Throwable $e) {
            self::record_degradation('consent_ajax', $e);
        }

        // Hook a DB clean-up routine to the daily cronjob
        add_action('wp_slimstat_purge', [self::class, 'wp_slimstat_purge']);
		add_action( 'wp_slimstat_purge', array( \SlimStat\Schema\Agents::class, 'purge' ), 20 );

        // Hook a GeoIP database update routine to the daily cronjob
        add_action('wp_slimstat_update_geoip_database', [self::class, 'wp_slimstat_update_geoip_database']);

        add_action('wp_slimstat_update_browscap', [\SlimStat\Services\Browscap::class, 'update_browscap_database']);

        // Allow external domains on CORS requests
        add_filter('allowed_http_origins', [self::class, 'open_cors_admin_ajax']);

        // Internal GDPR banner/consent handling removed. Use external CMP plugins.

        // If this request was a redirect, we should update the content type accordingly
        add_filter('wp_redirect_status', [\SlimStat\Tracker\Tracker::class, 'update_content_type'], 10, 2);

        // Shortcodes
        add_shortcode('slimstat', [\SlimStat\Shortcodes\Shortcode::class, 'render']);
        add_shortcode('slimstat_privacy_settings', [\SlimStat\Services\GDPRService::class, 'privacySettingsButton']);

        // Init the plugin functionality
        add_action('init', [self::class, 'init_plugin']);

        \SlimStat\Ecommerce\Integration::boot();

        \SlimStat\Heatmap\Store::boot();

        // Scheduled only while a storage conversion that a person started has work left.
        add_action(\SlimStat\StorageOptimization\SiteStorage::HOOK, [\SlimStat\StorageOptimization\SiteStorage::class, 'cron']);

        \SlimStat\Forms\Integration::boot();

        // WP-Cron has no logged-in user, so its handlers must boot outside the admin library.
        if (self::is_maintenance_request()) {
            new \SlimStat\Services\CronEventManager();
        }

        // REST API Support
        add_action('rest_api_init', [self::class, 'register_rest_route']);

        // Load the admin library
        if (is_user_logged_in()) {
            include_once(plugin_dir_path(__FILE__) . 'admin/index.php');
            add_action('init', ['wp_slimstat_admin', 'init'], 60);

            // The index-repair subsystem. Nothing called this, so the whole thing —
            // twelve migrations, the Migration page, the one-click retry notice and the
            // AJAX endpoints behind it — was dead code, and an install whose indexes
            // failed to build had no way to repair them. The legacy fallback did not
            // help: show_indexes_notice() suppressed itself on class_exists() of the
            // class below, which is always true. Both halves of the repair path were
            // out, and neither failed loudly. (D51)
            //
            // init() registers on `init` at 70, after the admin's own 60. Migrations
            // never run on their own — they run only from the Migration page, on an
            // explicit click.
            \SlimStat\Migration\MigrationService::init();
            if (is_admin() && !\SlimStat\Migration\MigrationService::migrationsDisabled()) {
                (new \SlimStat\Services\Admin\StorageOptimization(new \SlimStat\StorageOptimization\SiteStorage()))->hooks();
            }
        }
    }
    // end init

    /**
     * Load plugin textdomain
     *
     * @return void
     */
    public static function load_textdomain()
    {
        // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Keep bundled translations available on the supported WordPress 5.6 floor and renamed plugin directories.
        load_plugin_textdomain('wp-slimstat', false, dirname(plugin_basename(__FILE__)) . '/languages');
    }

    /**
     * Ask upgraded sites to review privacy and flag identifier settings without a consent source.
     * Shown on the Dashboard, Plugins and SlimStat screens only; Settings > General and Privacy carry
     * the same status in their panels. A snooze is temporary: an unresolved problem returns.
     */
    public static function show_privacy_review_notice(): void
    {
        if (!current_user_can('manage_options') || !class_exists('wp_slimstat_admin')) { return; }
        global $pagenow;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen routing.
        $page = isset($_GET['page']) && is_string($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen routing.
        $tab = isset($_GET['tab']) ? absint($_GET['tab']) : 1;
        if (!in_array($pagenow, ['index.php', 'plugins.php'], true) && (0 !== strpos($page, 'slim') || ('slimconfig' === $page && in_array($tab, [1, 9], true)))) { return; }
        $missing = \SlimStat\Services\SettingsStatus::consentSourceMissing(self::$settings, \SlimStat\Utils\Consent::hasConsentSource());
        // Some providers register their consent type only in the browser. API
        // availability is reliable here; it does not prove a banner is configured.
        $unchecked = 'on' !== (self::$settings['gdpr_enabled'] ?? 'off') && 'on' === (self::$settings['is_tracking'] ?? 'on')
            && function_exists('wp_has_consent');
        if (!$missing && !$unchecked && !\SlimStat\Services\SettingsStatus::privacyReviewPending(self::$settings)) { return; }
        $message = $missing
            ? __('SlimStat privacy mode is on but no working consent source is configured. Only anonymous pageview counts are enabled. Configure a consent integration before collecting identifiers.', 'wp-slimstat')
            : __('Review SlimStat privacy settings for your visitors. Existing settings are preserved. Check consent, IP protection, cookies, and archive retention; existing archives are kept until you choose an expiration period.', 'wp-slimstat');
        $strict = 'on' === (self::$settings['consent_strict'] ?? 'off');
        if ($missing && $strict) {
            $message = __('SlimStat is set to wait for consent before any analytics. No visits are counted until a working consent source is configured.', 'wp-slimstat');
        }
        if ($unchecked) {
            $message = __('WP Consent API is available, but SlimStat records visits without checking consent. In Privacy & GDPR, enable Require visitor consent, select WP Consent API and configure your consent banner. Enable Wait for consent before any analytics if no counts should be recorded before a choice.', 'wp-slimstat');
        }
        $stamp = $unchecked ? 'privacy-consent-disabled' : ($missing ? 'privacy-source-missing-' . ($strict ? 'strict' : 'limited') : 'privacy-review-20261113');
        $warning = $missing || $unchecked;
        \wp_slimstat_admin::show_dismissible_notice('privacy-review', hash('sha256', $stamp), $message,
            [[__('Review privacy settings', 'wp-slimstat'), admin_url('admin.php?page=slimconfig&tab=9'), false]], $warning ? 'warning' : 'info', $warning ? DAY_IN_SECONDS : 7 * DAY_IN_SECONDS);
    }

    public static function show_migration_5460_ip_notice(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (!get_transient('slimstat_migration_5460_ip_notice')) {
            return;
        }

        delete_transient('slimstat_migration_5460_ip_notice');

        $settings_url = admin_url('admin.php?page=slimconfig&tab=9');
        ?>
        <div class="notice notice-warning">
            <p>
                <strong><?php esc_html_e('SlimStat: IP privacy settings reset', 'wp-slimstat'); ?></strong><br>
                <?php esc_html_e('This update restored full-IP storage (the 5.3.x default) by turning off IP anonymization and daily visitor hashing. If your site serves EU visitors, please review your privacy settings.', 'wp-slimstat'); ?>
                &nbsp;<a href="<?php echo esc_url($settings_url); ?>"><?php esc_html_e('Review privacy settings', 'wp-slimstat'); ?></a>
            </p>
        </div>
        <?php
    }

    /**
     * The main logging function
     *
     * @param string $message The message to be logged.
     * @param string $level   The log level (e.g., 'info', 'warning', 'error'). Default is 'info'.
     *
     * @uses error_log
     */
    public static function log($message, $level = 'info')
    {
        if (is_array($message)) {
            $message = wp_json_encode($message);
        }

        $log_level = strtoupper($level);

        // Log when debug is enabled
        if (defined('WP_DEBUG') && WP_DEBUG) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic logging is guarded by WP_DEBUG; normal production requests do not log here.
            error_log(sprintf('[WP SLIMSTAT] [%s]: %s', $log_level, $message));
        }
    }

    /**
     * Option holding the fail-soft degradations recorded since the last healthy pass.
     *
     * Shape: [ '<step>' => [ 'message' => string, 'time' => int ], ... ]
     */
    const DEGRADATION_OPTION = 'slimstat_degradations';

    /**
     * NETWORK option holding the blog ids a network activation still owes tables to.
     *
     * A network option, not a per-blog one: the walk switches blogs as it goes, so a
     * per-blog option would be written to whichever site the loop happened to be standing
     * on. Deleted when the list empties, so its absence means "nothing pending".
     */
    const ACTIVATION_CURSOR_OPTION = 'slimstat_network_activation_pending';

    /**
     * NETWORK option naming the blog whose setup is in flight right now.
     *
     * Written before the work and cleared with the cursor. Its only reader is the pass
     * AFTER the one that wrote it: finding the same blog still at the head of the list
     * means that pass never returned, which is the one thing a caught exception cannot
     * tell you.
     */
    const ACTIVATION_ATTEMPT_OPTION = 'slimstat_network_activation_attempting';

    /**
     * Seconds one pass of the network-activation walk may spend starting new sites.
     *
     * Ten, matching AddUserAgentDimension::PASS_SECONDS — the one value in this codebase
     * measured against a real corpus rather than chosen.
     *
     * A SEPARATE CONSTANT, NOT A SHARED ONE, and that is the point of this paragraph. The
     * three migration budgets are slices of a dedicated AJAX request that the browser
     * re-posts until the work is done; this one is spent INSIDE core's plugin-activation
     * request, which must still reach the `update_site_option('active_sitewide_plugins')`
     * that records the activation. Sharing the constant would mean raising it for a slow
     * fact-table scan silently pushes the activation walk toward dying inside its hook —
     * one number answering to four different deadlines.
     */
    const ACTIVATION_PASS_SECONDS = 10;

    /** Last time the purge cron completed. Absence of success is the durable signal (C34). */
    const LAST_PURGE_OK_OPTION = 'slimstat_last_purge_ok';

    /** Seconds between purge runs — `twicedaily`, per admin/index.php's wp_schedule_event(). */
    const PURGE_INTERVAL = 12 * HOUR_IN_SECONDS;

    /** Re-write a still-failing step at most this often, to bound wp_options writes. */
    const DEGRADATION_REFRESH = 3600;

    /**
     * Forget a degradation that has not recurred for this long.
     *
     * A still-broken step re-stamps its record every DEGRADATION_REFRESH, so a
     * record older than a few multiples of that means the failure stopped happening
     * and the notice should clear itself. This is the ONLY healing rule, deliberately:
     * an in-process "this step succeeded" flag cannot heal `gdpr_banner` or
     * `gdpr_banner_render`, which run on front-end and wp-login requests — a
     * different PHP process from the wp-admin one that would read the flag.
     */
    const DEGRADATION_TTL = 10800; // 3 hours

    /**
     * The two kinds of degradation, and they heal differently — which is why the kind is
     * recorded here rather than guessed by the renderer from the step's name.
     *
     * LOAD is the #325 class: a feature whose code would not load, so it was disabled. It
     * re-stamps itself on every request that retries it, so ageing out after DEGRADATION_TTL
     * is the correct healing model, and "reinstall the plugin and flush your opcache" is
     * genuinely the remedy.
     *
     * OPERATIONAL is everything that KEPT WORKING and reported a problem: a purge that could
     * not archive, a migration that could not add a column, a character-set conversion that
     * failed. None of it is fixed by reinstalling, and none of it re-stamps on a timer that
     * matches the TTL — the purge runs twice daily against a 3-hour TTL — so these are
     * re-derived from live state instead. Telling their owner to reinstall is false advice.
     */
    const DEGRADATION_LOAD = 'load';

    const DEGRADATION_OPERATIONAL = 'operational';

    const DEGRADATION_TRACKING = 'tracking';

    /**
     * Record a fail-soft degradation so it is visible WITHOUT WP_DEBUG.
     *
     * self::log() only writes when WP_DEBUG is on, so on a normal production site
     * a swallowed \Throwable left no trace anywhere: the plugin looked healthy while
     * a sub-feature was dead. This persists a bounded record that
     * wp_slimstat_admin::show_degradation_notice() surfaces to administrators.
     *
     * Only touches the database when the recorded message actually changes, so a
     * persistently broken install does not add a wp_options write to every request.
     *
     * @param string             $step     Stable machine key for the guarded step, e.g. 'browscap'.
     * @param \Throwable|string  $e        The swallowed error, or a description of a failure that
     *                                     produced no exception — a query that returned false, or
     *                                     a precondition that was not met.
     * @param string             $severity DEGRADATION_LOAD or DEGRADATION_OPERATIONAL. Declared
     *                                     HERE, at the catch block that knows which it is, and not
     *                                     reconstructed downstream by pattern-matching the step
     *                                     name — a renderer-side list has to be kept in sync with
     *                                     two dozen call sites by discipline alone, and three of
     *                                     those keys are built by concatenation at runtime so no
     *                                     such list can ever be complete.
     * @return void
     */
    public static function record_degradation($step, $e, $severity = self::DEGRADATION_LOAD)
    {
        $message = $e instanceof \Throwable ? $e->getMessage() : (string) $e;

        $message = mb_substr($message, 0, 200, 'UTF-8');
        $now     = time();
        $stored  = self::get_degradations();

        // Same failure, recorded recently → nothing new to say, skip the write.
        if (isset($stored[$step]['message'], $stored[$step]['time'])
            && $stored[$step]['message'] === $message
            && ($stored[$step]['severity'] ?? self::DEGRADATION_LOAD) === $severity
            && ($now - (int) $stored[$step]['time']) < self::DEGRADATION_REFRESH
        ) {
            return;
        }

        self::log(sprintf('SlimStat: %s failed: %s', $step, $message), 'error');
        $since = $stored[$step]['since'] ?? $stored[$step]['time'] ?? $now;
        $stored[$step] = ['message' => $message, 'time' => $now, 'since' => $since, 'severity' => $severity];
        // autoload=false, and it is not cosmetic (C34). Without the third argument this
        // option joins the `alloptions` blob and is fetched on EVERY request — on exactly
        // the sites already unhealthy enough to be recording degradations. It is read only
        // by get_degradations(), which runs on admin screens. H2's own governance gate
        // fails a new autoloaded option; this was one, introduced by the D1 fix.
        update_option(self::DEGRADATION_OPTION, $stored, false);
    }

    /**
     * Forget one degradation because its caller has just observed the cause gone.
     *
     * DEGRADATION_TTL heals failures that stop recurring; this is for the caller that PROVES
     * the fix, so the notice does not contradict the screen beside it for up to three hours.
     * Unrelated records are kept, and the option is deleted when none remain.
     *
     * @param string $step The key record_degradation() stored it under.
     * @return void
     */
    public static function clear_degradation($step)
    {
        $stored = get_option(self::DEGRADATION_OPTION, []);
        if (!is_array($stored) || !isset($stored[$step])) {
            return;
        }

        unset($stored[$step]);
        if ($stored) {
            update_option(self::DEGRADATION_OPTION, $stored, false);
        } else {
            delete_option(self::DEGRADATION_OPTION);
        }
    }

    /**
     * Currently-true degradations. Pending tracking schema recovery survives the
     * notice TTL until reconciliation verifies it; other old failures expire.
     *
     * @return array<string,array>
     */
    public static function get_degradations()
    {
        $stored = get_option(self::DEGRADATION_OPTION, []);
        if (!is_array($stored)) {
            return [];
        }

        // Earlier record/reconcile calls can persist this derived entry. Recompute it
        // from the last successful purge so recovery does not wait for the notice TTL.
        unset($stored['purge (no successful run)']);

        $cutoff  = time() - self::DEGRADATION_TTL;
        $current = array_filter($stored, static function ($record, $step) use ($cutoff) {
            $pending_schema = ($record['severity'] ?? '') === self::DEGRADATION_TRACKING
                && in_array($step, ['activation', 'schema upgrade'], true);
            return isset($record['time']) && ($pending_schema || (int) $record['time'] >= $cutoff);
        }, ARRAY_FILTER_USE_BOTH);

        // C34 — synthesised, not stored. Operational degradations expire after
        // DEGRADATION_TTL (3 h) while the purge runs twicedaily (12 h), so a purge failing on
        // every run was visible for 3 hours and invisible for 9. Deriving this from the
        // last-success stamp makes the durable fact — "it has not succeeded" — the one that
        // reports, instead of the perishable one.
        if (self::purge_is_stale()) {
            $last_ok = (int) get_option(self::LAST_PURGE_OK_OPTION, 0);

            $current['purge (no successful run)'] = [
                'message' => sprintf(
                    'the purge has not completed since %s. It runs twice daily, so more than two '
                    . 'missed runs means it is failing rather than merely idle — and any error it '
                    . 'recorded has already aged out of this list.',
                    gmdate('Y-m-d H:i', $last_ok) . ' UTC'
                ),
                'time'     => time(),
                'since'    => $last_ok,
                'severity' => self::DEGRADATION_OPERATIONAL,
            ];
        }

        return $current;
    }

    /**
     * Drop stored degradations that have aged out, so the option does not linger in
     * `alloptions` forever on a site that was broken once and then fixed.
     *
     * Hooked on admin_init (and not during ajax), so front-end requests pay nothing.
     *
     * @return void
     */
    public static function reconcile_degradations()
    {
        $stored = get_option(self::DEGRADATION_OPTION, []);
        if (!is_array($stored) || !$stored) {
            return;
        }

        $remaining = self::get_degradations();
        if (count($remaining) === count($stored)) {
            return;
        }

        if ($remaining) {
            // autoload=false here too. Two writers, and a single un-flagged one is enough:
            // WordPress takes the autoload value from whichever write happened last, so
            // fixing only the recorder would have left this pruning path silently undoing it.
            update_option(self::DEGRADATION_OPTION, $remaining, false);
        } else {
            delete_option(self::DEGRADATION_OPTION);
        }
    }

    /**
     * Resolve the active geolocation provider.
     *
     * New UI sets 'geolocation_provider' explicitly (incl. 'disable').
     * Legacy installs only have 'enable_maxmind' (tri-state: 'on', 'no', 'disable').
     *
     * @return string|false  'maxmind', 'dbip', 'cloudflare', or false if disabled
     */
    public static function resolve_geolocation_provider()
    {
        static $cache = [];

        // Sanitize both settings that drive resolution
        $provider_san = sanitize_text_field(self::$settings['geolocation_provider'] ?? '');

        // Normalize legacy tri-state ('on'|'no'|'disable') to deterministic token
        $legacy_san = sanitize_text_field(self::$settings['enable_maxmind'] ?? '');
        if ('on' === $legacy_san) {
            $legacy_norm = 'on';
        } elseif ('no' === $legacy_san) {
            $legacy_norm = 'no';
        } else {
            $legacy_norm = 'disable';
        }

        // Cache key invalidates when settings change mid-request (e.g. settings save)
        $cache_key = $provider_san . '|' . $legacy_norm;

        if (array_key_exists($cache_key, $cache)) {
            return $cache[$cache_key];
        }

        $result = false;

        if ('' !== $provider_san) {
            if ('disable' === $provider_san) {
                $cache[$cache_key] = false;
                return false;
            }
            if (in_array($provider_san, \SlimStat\Services\GeoService::ALL_PROVIDERS, true)) {
                $cache[$cache_key] = $provider_san;
                return $provider_san;
            }
            // Invalid value — fall through to legacy flag
        }

        if ('on' === $legacy_norm) {
            $result = 'maxmind';
        } elseif ('no' === $legacy_norm) {
            $result = 'dbip';
        }

        $cache[$cache_key] = $result;
        return $result;
    }

    /**
     * Decodes the permalink
     */
    public static function get_request_uri()
    {
        $request_url = '';

        if (isset($_SERVER['REQUEST_URI'])) {
            return urldecode(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])));
        } elseif (isset($_SERVER['SCRIPT_NAME'])) {
            $request_url = sanitize_text_field(wp_unslash($_SERVER['SCRIPT_NAME']));
        } elseif (isset($_SERVER['PHP_SELF'])) {
            $request_url = sanitize_text_field(wp_unslash($_SERVER['PHP_SELF']));
        }

        if (isset($_SERVER['QUERY_STRING'])) {
            $request_url .= '?' . sanitize_text_field(wp_unslash($_SERVER['QUERY_STRING']));
        }

        return $request_url;
    }

    // end get_request_uri

    public static function is_local_ip_address($ip_address = '')
    {
        return !filter_var($ip_address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE);
    }

    /**
     * Implements the Slimstat Shortcode API
     */
    public static function slimstat_shortcode($_attributes = '', $_content = '')
    {
        return \SlimStat\Shortcodes\Shortcode::render($_attributes, $_content);
    }

    // end slimstat_shortcode


    public static function init_plugin()
    {
        // Fail-soft (issue #325): each of these unconditional every-request calls
        // autoloads a src class. Isolate them per step so one class-load failure
        // degrades only that sub-feature instead of skipping the rest and, worse,
        // white-screening every page and the wp-login screen.

        // Include our browser detector library.
        try {
            \SlimStat\Services\Browscap::init();
        } catch (\Throwable $e) {
            self::record_degradation('browscap', $e);
        }

        // Make sure the upload directory exists and is protected.
        try {
            self::create_upload_directory();
        } catch (\Throwable $e) {
            self::record_degradation('upload_directory', $e);
        }

        // Initialize adblock bypass functionality.
        try {
            \SlimStat\Tracker\Tracker::rewrite_rule_tracker();
            add_action('template_redirect', [\SlimStat\Tracker\Tracker::class, 'adblocker_javascript']);
            add_action('init', [\SlimStat\Tracker\Tracker::class, 'rewrite_rule_tracker']);
        } catch (\Throwable $e) {
            self::record_degradation('adblock_bypass', $e);
        }
    }

    /**
     * Opens given domains during CORS requests to admin-ajax.php
     */
    public static function open_cors_admin_ajax($_allowed_origins = [])
    {
        $exploded_domains = self::string_to_array(self::$settings['external_domains']);

        if (!empty($exploded_domains) && !empty($exploded_domains[0])) {
            $_allowed_origins = array_merge($_allowed_origins, $exploded_domains);
        }

        return $_allowed_origins;
    }
    // end open_cors_admin_ajax

    /**
     * Implements a REST API interface to retrieve Slimstat reports and metrics
     */
    public static function rest_api_response($_request = [])
    {
        $filters = '';
        if (!empty($_request['filters'])) {
            $filters = $_request['filters'];
        }

        if (empty($_request['dimension'])) {
            return new WP_Error('rest_invalid', esc_html__('[REST API] The <code>dimension</code> parameter is required. Please review your request and try again.', 'wp-slimstat'), ['status' => 400]);
        }

        if (empty($_request['function'])) {
            return new WP_Error('rest_invalid', esc_html__('[REST API] The <code>function</code> parameter is required. Please review your request and try again.', 'wp-slimstat'), ['status' => 400]);
        }

        include_once(plugin_dir_path(__FILE__) . 'admin/view/wp-slimstat-db.php');
        wp_slimstat_db::init($filters);

        $response = [
            'function'  => htmlentities($_request['function'], ENT_QUOTES, 'UTF-8'),
            'dimension' => htmlentities($_request['dimension'], ENT_QUOTES, 'UTF-8'),

            'data' => 0,
        ];

        switch ($_request['function']) {
            case 'count':
            case 'count-all':
                $response['data'] = wp_slimstat_db::count_records($_request['dimension'], '', false === strpos($_request['function'], '-all'));
                break;

            case 'recent':
            case 'recent-all':
            case 'top':
            case 'top-all':
                $function = 'get_' . str_replace('-all', '', $_request['function']);

                // Retrieve the data
                $response['data'] = \SlimStat\Reports\ReportPrivacy::rows(array_values(wp_slimstat_db::$function($_request['dimension'], '', '', false === strpos($_request['function'], '-all'))));
                break;

            default:
                // This should never happen, because of the 'enum' condition for this parameter. But never say never...
                $response['data'] = new WP_Error('rest_invalid', esc_html__('[REST API] You sent an invalid request. Accepted function values include: <code>count, count-all, recent, recent-all, top and top-all</code>. Please review your request and try again.', 'wp-slimstat'), ['status' => 400]);
                break;
        }

        return rest_ensure_response($response);
    }
    // end rest_api_response

    /**
     * Implements a REST API authentication mechanism via token
     */
    public static function rest_api_authorization($_request = [])
    {
        $token = $_request['token'] ?? '';
        if ($_request instanceof WP_REST_Request) {
            $authorization = (string) $_request->get_header('authorization');
            if (preg_match('/^Bearer\s+(\S+)$/i', $authorization, $matches)) {
                $token = $matches[1];
            }
        }
        if (!is_string($token) || '' === $token) {
            return new WP_Error('rest_invalid', esc_html__('[REST API] Please use a valid token in order to access the REST API endpoint at this URL.', 'wp-slimstat'), ['status' => 400]);
        }
        $valid_tokens = self::string_to_array(self::$settings['rest_api_tokens']);
        foreach ($valid_tokens as $valid_token) {
            if (is_string($valid_token) && '' !== $valid_token && hash_equals($valid_token, $token)) {
                return true;
            }
        }
        return false;
    }
    // end rest_api_authorization

    /**
     * Registers a new REST API route for the Slimstat endpoint
     */
    public static function register_rest_route()
    {
        register_rest_route('slimstat/v1', '/get', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [self::class, 'rest_api_response'],
            'permission_callback' => [self::class, 'rest_api_authorization'],
            'args'                => [
                'token' => [
                    'description' => __('You will need to specify a valid token to be able to query the data. Tokens are defined in SlimStat > Settings > Access Control.', 'wp-slimstat'),
                    'type'        => 'string',
                ],
                'function' => [
                    'description' => __('This parameter specifies the type of query you would like to perform. Accepted function values include: count, count-all, recent, recent-all, top and top-all.', 'wp-slimstat'),
                    'type'        => 'string',
                    'enum'        => ['count', 'count-all', 'recent', 'recent-all', 'top', 'top-all'],
                ],
                'dimension' => [
                    'description' => __('This parameter indicates what dimension to return: * (all data), ip, resource, browser, operating system, etc. You can only specify one dimension at a time.', 'wp-slimstat'),
                    'type'        => 'string',
                    'enum'        => ['*', 'id', 'ip', 'username', 'email', 'country', 'referer', 'resource', 'searchterms', 'browser', 'platform', 'language', 'resolution', 'content_type', 'content_id', 'tz_offset', 'outbound_resource'],
                ],
                'filters' => [
                    'description' => __('This parameter is used to filter a given dimension (resources, browsers, operating systems, etc) so that it satisfies certain conditions (e.g. browser contains Chrome). Please make sure to urlencode this value, and to use the usual filter format: browser contains Chrome&&&referer contains slim', 'wp-slimstat')
                        // The urlencoded example is kept out of the translatable string: %20/%26 read as
                        // printf placeholders to i18n tooling, and the example must not be translated anyway.
                        . ' (encoded: browser%20contains%20Chrome%26%26%26referer%20contains%20slim)',
                    'type'        => 'string',
                ],
            ],
        ]);
    }
    // end register_rest_route

    /**
     * Converts a series of comma separated values into an array
     */
    public static function string_to_array($_option = '')
    {
        if (empty($_option) || !is_string($_option)) {
            return [];
        } else {
            return array_filter(array_map('trim', explode(',', $_option)));
        }
    }
    // end string_to_array

    /**
     * Returns Matomo search engine mapping JSON, cached.
     */
    public static function get_search_engines()
    {
        static $cached_search_engines = null;
        if (null !== $cached_search_engines) {
            return $cached_search_engines;
        }

        $data = get_transient('slimstat_matomo_searchengine');
        if (false === $data) {
            $json_path = plugin_dir_path(__FILE__) . 'admin/assets/data/matomo-searchengine.json';
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin file, WP_Filesystem not needed
            $json      = @file_get_contents($json_path);
            $data      = json_decode($json, true);
            if (!is_array($data)) {
                $data = [];
            }
            set_transient('slimstat_matomo_searchengine', $data, WEEK_IN_SECONDS);
        }

        $cached_search_engines = $data;
        return $cached_search_engines;
    }
    // end get_search_engines

    /**
     * Toggles WordPress filters on date_i18n function
     */
    public static function toggle_date_i18n_filters($_turn_on = true)
    {
        if (!$_turn_on) {
            self::$date_i18n_filter_depth++;
            if (1 < self::$date_i18n_filter_depth) {
                return;
            }

            $hook = $GLOBALS['wp_filter']['date_i18n'] ?? null;
            self::$date_i18n_filters = $hook instanceof \WP_Hook ? $hook->callbacks : [];
            remove_all_filters('date_i18n');
            return;
        }

        if (0 === self::$date_i18n_filter_depth || 0 < --self::$date_i18n_filter_depth) {
            return;
        }

        $filters = self::$date_i18n_filters;
        self::$date_i18n_filters = [];
        remove_all_filters('date_i18n');
        foreach ($filters as $priority => $callbacks) {
            foreach ($callbacks as $callback) {
                if (isset($callback['function']) && is_callable($callback['function'])) {
                    add_filter('date_i18n', $callback['function'], $priority, (int) $callback['accepted_args']);
                }
            }
        }
    }
    // end toggle_date_i18n_filters

    /**
     * Calls the date_i18n function without filters
     */
    /**
     * date_i18n() with this plugin's own date filters suspended.
     *
     * THE SECOND ARGUMENT USED TO BE ACCEPTED BY THE CALLER AND NOT BY THIS FUNCTION, and PHP
     * discards a surplus argument to a userland function without a warning of any kind. Two call
     * sites in `get_overview_summary()` passed one:
     *
     *   Today      dt >       date_i18n('U', mktime(0,0,0, m, d,   Y))
     *   Yesterday  dt BETWEEN date_i18n('U', mktime(0,0,0, m, d-1, Y))
     *                     AND date_i18n('U', mktime(23,59,59, m, d-1, Y))
     *
     * With the timestamp dropped, every one of those became "now". So **Today asked for pageviews
     * in the future** and **Yesterday asked for a window zero seconds wide**. Measured on the
     * bench corpus before the fix: Today rendered 0 against a true 5,051, Yesterday 0 against
     * 1,418. Both had read 0 on every install, forever, and EXPECTED-DIFFS had recorded the
     * symptom as a live-window quirk that made the report non-comparable — a defect wearing an
     * exemption.
     *
     * `false` is WordPress's own default for `$timestamp_with_offset`, so forwarding it unchanged
     * keeps every existing one-argument call byte-identical — verified against core rather than
     * assumed: `date_i18n()` uses neither `func_num_args()` nor `func_get_args()`, so there is no
     * path that can tell an explicitly-passed default from an omitted one.
     *
     * THE RETURN TYPE IS `int|string`, NOT `string`, AND THE DISTINCTION IS THE ONE THAT MATTERS
     * HERE. Core short-circuits `'U'` — the only format this codebase's timestamp callers use —
     * and returns `current_time('timestamp')`, an **int**. Every other format returns a formatted
     * string. An earlier draft of this docblock said `@return string`, which is wrong for exactly
     * the case `now()` and the two Overview metrics depend on, and it is the only machine-readable
     * type on the function: PHPStan would have inferred `string` for `date_i18n('U')` and flagged
     * — or "fixed" — every int-typed consumer downstream of it.
     *
     * @param string    $_format
     * @param int|false $_timestamp Timestamp WITH the site's GMT offset already applied — the
     *                              same scheme `dt` is stored in. false means "now".
     * @return int|string int for 'U', a formatted string otherwise.
     */
    public static function date_i18n($_format, $_timestamp = false)
    {
        self::toggle_date_i18n_filters(false);
        try {
            return date_i18n($_format, $_timestamp);
        } finally {
            self::toggle_date_i18n_filters(true);
        }
    }
    // end date_i18n

    /**
     * Returns the current timestamp in the same format stored in the dt column.
     * MUST be used by all queries that compare against dt values.
     *
     * WordPress date_i18n('U') returns current_time('timestamp') — a legacy
     * quirk where 'U' format includes the site's GMT offset. This matches
     * how Processor::process() stores $stat['dt'] via self::date_i18n('U').
     *
     * @since 5.4.7
     * @return int Current timestamp matching dt column format
     */
    public static function now(): int {
        return (int) self::date_i18n('U');
    }

    /**
     * Returns default options with geolocation_provider set for fresh installs and resets.
     *
     * geolocation_provider is excluded from init_options() because init() merges
     * those defaults into stored settings — which would override the legacy
     * enable_maxmind flag on upgraded installs before lazy migration runs.
     *
     * Fresh installs default to DB-IP (free, no license key required).
     */
    public static function get_fresh_defaults()
    {
        $defaults = self::init_options();
        // Existing installations keep their saved choices; these apply only on activation/reset.
        $defaults = array_merge($defaults, \SlimStat\Services\SettingsStatus::SAFE_PRIVACY, [
            'auto_purge_delete' => 'no', 'privacy_review_notice' => 'no',
            'rest_api_tokens' => '', 'archive_retention_days' => 420,
            // Fresh settings already use the current consent model. Avoid a migration write on the first page.
            \SlimStat\Migration\LegacySettings5460::FLAG => SLIMSTAT_ANALYTICS_VERSION,
        ]);
        $defaults['geolocation_provider'] = 'dbip';
        // Heatmaps start on for new installs only; init_options() keeps upgrades opted out.
        $defaults['heatmap_capture'] = self::pro_plugin_active() ? 'full' : 'off';
        // The release notice is for updated sites; new installs get Get started instead.
        $defaults['notice_latest_news'] = 'no';
        return $defaults;
    }

    /**
     * Returns the current geolocation precision ('country' or 'city').
     */
    public static function get_geolocation_precision()
    {
        return ('on' == self::$settings['geolocation_country']) ? 'country' : 'city';
    }

    /**
     * Sets the default values for all the options
     */
    public static function init_options()
    {
        return [
            'version'                => SLIMSTAT_ANALYTICS_VERSION,
            '_migration_5460'        => '0',  // one-shot: reset broken v5.4.1 defaults on first boot after this build
            'secret'                 => wp_hash(wp_generate_password(64, true, true)),
            'browscap_last_modified' => 0,

            // General
            // -----------------------------------------------------------------------

            // General - Tracker
            'is_tracking'       => 'on',
            'track_admin_pages' => 'no',
            'javascript_mode'   => 'on',   // Client mode: works with all caching plugins (WP Rocket, W3TC, etc.)

            // General - WordPress Integration
            'add_dashboard_widgets'  => 'on',
            'dashboard_summary'      => 'on',
            'editor_insights'        => 'on',
            'order_insights'         => 'on',
            'use_separate_menu'      => 'on',
            'add_posts_column'       => 'no',
            'posts_column_pageviews' => 'on',
            'display_notifications' => 'on',

            // General - Database
            'auto_purge'        => 420,
            'auto_purge_delete' => 'on',
            'archive_retention_days' => 0, // Upgrades must explicitly choose when existing archives expire.
            'auto_purge_optimize' => 'no',

            // Heatmaps (6.1.2): off | main | full; rate in 1/10,000 of pageviews; pages is a
            // wildcard list like the permalink exclusions, empty for all pages.
            'heatmap_capture' => 'off',
            'heatmap_rate'    => 10000,
            'heatmap_pages'   => '',

            // Tracker
            // -----------------------------------------------------------------------

            // Tracker - Data Protection
            // anonymize_ip: mask IP before storing; hash_ip: generate daily visitor_id based on masked IP + UA
            'gdpr_enabled'             => 'off',  // v5.3.x had no GDPR — off by default; admin enables when ready
            'mask_personal_data' => 'off', // Existing sites retain their report access choices.
            'anonymize_ip'             => 'off',  // Restored: full IPs stored by default (5.3.x behavior)
            'hash_ip'                  => 'off',  // Restored: no daily visitor hash by default (5.3.x behavior)
			'set_tracker_cookie'       => 'on',   // v5.3.x default: session cookie identifies returning visitors
			'use_slimstat_banner'      => 'off',  // Admin must explicitly enable via consent integration
			'consent_integration'      => '',      // No CMP by default — admin selects when enabling GDPR
            'consent_level_integration'=> 'statistics',
			'opt_out_message'          => '',
			'gdpr_accept_button_text'  => 'Accept',
			'gdpr_decline_button_text' => 'Decline',
            'gdpr_theme_mode'          => 'auto', // 'light', 'dark', 'auto'
            'consent_strict'           => 'off', // Opt-in: upgrades keep their existing limited-count behavior.
            'anonymous_tracking'       => 'off',
            'do_not_track'             => 'off',
            'display_opt_out'          => 'no',
            'opt_out_cookie_names'     => '',
            'opt_in_cookie_names'      => '',

            // Tracker - Link Tracking
            'track_same_domain_referers'             => 'no',
            'do_not_track_outbound_classes_rel_href' => 'noslimstat,ab-item',
            'extensions_to_track'                    => 'pdf,doc,xls,zip',

            // Tracker - Advanced Options
            // NOTE: geolocation_provider is intentionally NOT in init_options().
            // init() merges these defaults into stored settings, which would override
            // the legacy enable_maxmind flag on upgraded installs before lazy migration runs.
            // Use get_fresh_defaults() for new installs and settings reset.
            'geolocation_country' => 'on',
            'session_duration'    => 1800,
            'extend_session'      => 'no',
            'enable_cdn'          => 'no',
            'ajax_relative_path'  => 'no',

            // Tracker - External Pages
            'external_domains' => '',

            // Reports
            // -----------------------------------------------------------------------

            // Reports - Functionality
            'use_current_month_timespan'      => 'no',
            'posts_column_day_interval'       => 28,
            'rows_to_show'                    => '20',
            'ip_lookup_service'               => 'https://ip-api.com/#',
            'comparison_chart'                => 'on',
            'show_display_name'               => 'no',
            'convert_resource_urls_to_titles' => 'on',
            'convert_ip_addresses'            => 'no',

            // Reports - Access Log and World Map
            'refresh_interval'        => '60',
            'number_results_raw_data' => '50',
            'max_dots_on_map'         => '50',

            // Reports - Miscellaneous
            'custom_css'                       => '',
            'chart_colors'                     => '',
            'mozcom_access_id'                 => '',
            'mozcom_secret_key'                => '',
            'show_complete_user_agent_tooltip' => 'no',
            // Reports load after the page instead of blocking it. Changes no number, only
            // when the numbers arrive, and it is what issue #160 asks for. (D-defaults)
            'async_load'                       => 'on',
            'limit_results'                    => '200',
            'enable_sov'                       => 'no',

            // Exclusions
            // -----------------------------------------------------------------------

            // Exclusions - User Properties
            'ignore_wp_users'     => 'no',
            'ignore_spammers'     => 'on',
            // Bots are 27.7% of stored rows on the reference dataset, and every one of them
            // is parsed by Browscap before being kept. Filtering them by default reclaims
            // more storage than the whole normalisation phase, at zero migration risk.
            //
            // This reaches NEW installs only, and that is structural rather than lucky:
            // install writes get_fresh_defaults() -> init_options() into the option, and
            // init() merges array_merge(init_options(), $stored) with stored winning. Every
            // existing install therefore already holds all 110 keys and keeps its own value.
            // Verified on this install: ignore_bots is STORED as 'no' and stays 'no'.
            //
            // That matters because flipping it for an existing site would make historical
            // and new traffic counts incomparable — which the plan requires never happen
            // silently. (D-defaults)
            'ignore_bots'         => 'on',
            'ignore_prefetch'     => 'on',
            'ignore_users'        => '',
            'ignore_ip'           => '',
            'ignore_countries'    => '',
            'ignore_languages'    => '',
            'ignore_browsers'     => '',
            'ignore_platforms'    => '',
            'ignore_capabilities' => '',

            // Exclusions - Page Properties
            'ignore_resources'     => '',
            'ignore_resource_parameters' => '',
            'ignore_referers'      => '',
            'ignore_content_types' => '',

            // Access Control
            // -----------------------------------------------------------------------

            // Access Control - Reports
            'restrict_authors_view' => 'on',
            'capability_can_view'   => 'manage_options',
            'can_view'              => '',

            // Access Control - Reports
            'tracking_request_method' => 'ajax',

            // Access Control - Customizer
            'capability_can_customize' => 'manage_options',
            'can_customize'            => '',

            // Access Control - Settings
            'capability_can_admin' => 'manage_options',
            'can_admin'            => '',

            // Access Control - REST API
            'rest_api_tokens' => wp_hash(wp_generate_password(64, true, true)),

            // Maintenance
            // -----------------------------------------------------------------------
            'last_tracker_error'  => [0, '', 0],
            'show_sql_debug'      => 'no',
            'slimstat_debug'      => 'off',
            'db_indexes'          => 'on',
            'enable_maxmind'      => 'disable',
            'maxmind_license_key' => '',
            'enable_browscap'     => 'no',

            // Notices
            // -----------------------------------------------------------------------
            'notice_latest_news'       => 'on',
            'notice_browscap'          => 'on',
            'notice_browscap_fileinfo' => 'on',
            'notice_geolite'           => 'on',
            'notice_caching'           => 'on',
            'notice_getstarted'        => 'on',

            // Network-wide Settings
            'locked_options' => '',
        ];
    }
    // end init_options

    /**
     * Saves a given option in the database
     *
     * @param string    $_key      Option name.
     * @param mixed     $_value    Option value.
     * @param bool|null $_autoload Whether to autoload. `null` leaves the decision to
     *                             WordPress, which autoloads anything new — fine for
     *                             settings read on every request, wrong for anything
     *                             only an admin screen reads, because each write of an
     *                             autoloaded option invalidates the whole `alloptions`
     *                             cache. Network options have no autoload column, so
     *                             the flag is meaningless there and is not passed on.
     */
    public static function update_option($_key = '', $_value = '', $_autoload = null)
    {
        // Every save of the settings routes through here, so runtime overrides stop here once.
        if ('slimstat_options' === $_key && is_array($_value)) {
            $_stored = is_network_admin() ? get_site_option($_key) : get_option($_key);
            $_value = \SlimStat\Utils\StoredSettings::withoutRuntimeOverrides($_value, is_array($_stored) ? $_stored : null);
        }

        if (!is_network_admin()) {
            update_option($_key, $_value, $_autoload);
        } else {
            update_site_option($_key, $_value);
        }
    }
    // end update_option

    /**
     * Attach a script to every page to track visitors' screen resolution and other browser-based information
     */
    public static function enqueue_tracker()
    {
        if (\SlimStat\Heatmap\Store::isPreview()) {
            return false;
        }

        // Use the new unified tracking method setting
        $method = self::$settings['tracking_request_method'] ?? 'rest';

        // Handle legacy 'adblock' value (renamed to 'adblock_bypass' in v5.3.0)
        if ( 'adblock' === $method ) {
            $method = 'adblock_bypass';
        }

        // Plain permalinks cannot route the bypass script or request URLs. Use the
        // existing AJAX transport for this request, including consent, without
        // changing the saved preference for when pretty permalinks are enabled.
        if ('adblock_bypass' === $method && !get_option('permalink_structure')) {
            $method = 'ajax';
        }

        // Prepare URLs for all methods
        $rest_url          = rest_url('slimstat/v1/hit');
		$rest_base_url     = rest_url();
        // Mirror WordPress core's non-pretty REST routing so query fallback still works
        // on index-permalink and subdirectory installs.
        $rest_query_base   = trailingslashit(get_home_url(null, '', 'rest'));
        if ('index.php' !== substr(untrailingslashit($rest_query_base), -9)) {
            $rest_query_base .= 'index.php';
        }
        $rest_query_url    = add_query_arg('rest_route', '/slimstat/v1/hit', $rest_query_base);
        $ajax_url          = admin_url('admin-ajax.php');
        $ajax_url_relative = admin_url('admin-ajax.php', 'relative');

        $params = [
            'transport'       => $method,
            'ajaxurl_rest'    => $rest_url,
            'ajaxurl_rest_query' => $rest_query_url,
			'resturl'         => $rest_base_url,
            'ajaxurl_ajax'    => ('on' == self::$settings['ajax_relative_path']) ? $ajax_url_relative : $ajax_url,
        ];

        // Only provide adblock bypass URL when the rewrite rule is active.
        // The rewrite rule is only registered for 'adblock_bypass' transport,
        // so this URL would 404 for other transports — a dead fallback.
        if ('adblock_bypass' === $method) {
            $adblock_hash      = \SlimStat\Providers\RestApiManager::getSecureAdblockHash();
            $params['ajaxurl_adblock'] = home_url(sprintf('request/%s/', $adblock_hash));
        }

        // Set the primary ajaxurl based on the selected method
        if ('rest' === $method) {
            $params['ajaxurl'] = $rest_url;
        } elseif ('ajax' === $method) {
            $params['ajaxurl'] = ('on' == self::$settings['ajax_relative_path']) ? $ajax_url_relative : $ajax_url;
        } elseif ('adblock_bypass' === $method) {
            $params['ajaxurl'] = $params['ajaxurl_adblock'];
            // Also set transport to 'adblock_bypass' for JS clarity
            $params['transport'] = 'adblock_bypass';
        } else {
            $params['ajaxurl'] = $rest_url;
        }

        $baseurl           = wp_parse_url(get_home_url());
        $params['baseurl'] = empty($baseurl['path']) ? '/' : $baseurl['path'];
        $params['fingerprint_url'] = add_query_arg('ver', SLIMSTAT_ANALYTICS_VERSION, plugins_url('wp-slimstat-fingerprint.min.js', __FILE__));

        if (!empty(self::$settings['do_not_track_outbound_classes_rel_href'])) {
            $params['dnt'] = str_replace(' ', '', self::$settings['do_not_track_outbound_classes_rel_href']);
        }

		// Internal GDPR banner is optionally available alongside CMP integrations.

        // A consent-blocked server visit has no row yet; load the client so consent can start it.
        $consent_blocked = 'on' !== self::$settings['javascript_mode']
            && 'on' === (self::$settings['gdpr_enabled'] ?? 'off')
            && !\SlimStat\Utils\Consent::canTrack();
        if ('on' != self::$settings['javascript_mode'] && !$consent_blocked) {
            if (empty(self::$stat['id']) || intval(self::$stat['id']) < 0) {
                return false;
            }
            $params['id'] = \SlimStat\Tracker\Utils::getValueWithChecksum(intval(self::$stat['id']), \SlimStat\Tracker\Utils::DOMAIN_PAGEVIEW);
        } else {
            $params['ci'] = \SlimStat\Tracker\Utils::getValueWithChecksum(\SlimStat\Tracker\Utils::base64UrlEncode(wp_json_encode(\SlimStat\Tracker\Utils::getContentInfo())), \SlimStat\Tracker\Utils::DOMAIN_CONTENT);
        }

        // Always generate wp_rest_nonce (needed for consent banner CSRF protection).
        // The JS uses is_logged_in to decide whether to send it as X-WP-Nonce header.
        // Anonymous pages: is_logged_in='0' → no header → no 403 on cached pages.
        // Admin-cached pages: is_logged_in='1' (stale) → sends nonce → may 403 → retry
        // without nonce (handled by JS retry logic). This is acceptable since most caches
        // exclude logged-in users, and the retry adds only one extra request.
        $params['wp_rest_nonce'] = wp_create_nonce('wp_rest');
        $params['is_logged_in'] = is_user_logged_in() ? '1' : '0';
        // Expose consent/DNT info to client
		$params['wp_consent_integration'] = (self::$settings['consent_integration'] ?? '') === 'wp_consent_api' ? 'enabled' : 'disabled';
		$params['consent_integration'] = self::$settings['consent_integration'] ?? '';
        $params['consent_level_integration'] = (self::$settings['consent_level_integration'] ?? 'statistics');
        $params['respect_dnt'] = self::$settings['do_not_track'] ?? 'off';
        $gdpr_enabled_setting = strtolower((string) (self::$settings['gdpr_enabled'] ?? 'off'));
        $params['gdpr_enabled'] = in_array($gdpr_enabled_setting, ['off', 'no', 'false', '0'], true) ? 'off' : 'on';
        $params['consent_strict'] = self::$settings['consent_strict'] ?? 'off';
        $params['anonymous_tracking'] = self::$settings['anonymous_tracking'] ?? 'off';
        $params['anonymize_ip'] = self::$settings['anonymize_ip'] ?? 'no';
        $params['hash_ip'] = self::$settings['hash_ip'] ?? 'no';
        $params['set_tracker_cookie'] = self::$settings['set_tracker_cookie'] ?? 'on';
		// Mirror the same dual-condition guard used by the PHP banner output (lines 305-306):
		// banner HTML is only rendered when BOTH gdpr_enabled=on AND use_slimstat_banner=on.
		// If gdpr_enabled is off, the banner DOM never exists — JS must not enter banner-init mode
		// or it will set a "ran" lock and silently skip _send_pageview for all visitors.
		$params['use_slimstat_banner'] = ('on' === $params['gdpr_enabled'] && 'on' === (self::$settings['use_slimstat_banner'] ?? 'off')) ? 'on' : 'off';

		if ('on' === $params['use_slimstat_banner']) {
			// Fail-soft (issue #325): GDPRService may be unloadable. Reading its
			// cookie-name constant here runs on wp_enqueue_scripts AND
			// login_enqueue_scripts, so an uncaught error would white-screen the
			// front page and lock the admin out of wp-login. Degrade the banner
			// for this request instead of fatally aborting the enqueue.
			try {
				// Set GDPR consent endpoint based on tracking method
				if ('rest' === $method) {
					$params['gdpr_consent_endpoint'] = rest_url('slimstat/v1/gdpr/consent');
				} elseif ('ajax' === $method) {
					$params['gdpr_consent_endpoint'] = ('on' == self::$settings['ajax_relative_path']) ? $ajax_url_relative : $ajax_url;
				} elseif ('adblock_bypass' === $method) {
					$params['gdpr_consent_endpoint'] = $params['ajaxurl_adblock'];
				} else {
					$params['gdpr_consent_endpoint'] = rest_url('slimstat/v1/gdpr/consent');
				}
				$params['gdpr_cookie_name'] = \SlimStat\Services\GDPRService::CONSENT_COOKIE_NAME;
				$params['gdpr_cookie_path'] = defined('COOKIEPATH') ? COOKIEPATH : '/';
				$params['gdpr_cookie_domain'] = defined('COOKIE_DOMAIN') ? COOKIE_DOMAIN : '';
				$params['gdpr_consent_method'] = $method;
			} catch (\Throwable $e) {
				self::record_degradation('gdpr_banner', $e);
				$params['use_slimstat_banner'] = 'off';
			}
		}

        if ('on' === self::$settings['slimstat_debug'] || (defined('WP_DEBUG') && WP_DEBUG)) {
            $params['slimstat_debug'] = 'on';
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Only reduced to a page key and wildcard-matched; pageKeyFromUrl() sanitizes.
        $heatmap = \SlimStat\Heatmap\Store::params((string) ($_SERVER['REQUEST_URI'] ?? ''));
        if (null !== $heatmap) {
            $params['hm'] = $heatmap;
        }

        $params = apply_filters('slimstat_js_params', $params);

        // Add dependencies for consent integrations (e.g., WP Consent API)
        $dependencies = [];
        if ((self::$settings['consent_integration'] ?? '') === 'wp_consent_api') {
            // Only add dependency if the WP Consent API script is actually registered
            if (wp_script_is('wp-consent-api', 'registered') || wp_script_is('wp-consent-api', 'enqueued')) {
                $dependencies[] = 'wp-consent-api';
            }
        }

        // Register the correct script for adblock bypass, or default.
        //
        // THE CDN BRANCH IS GONE and enable_cdn no longer does anything: it served the tracker
        // from a jsDelivr path mirroring wp.org's SVN tags, which 404s on any unreleased build
        // with no fallback and nothing recorded. tests/tracker-script-origin-test.php holds the
        // full account and pins it. The option key stays in init_options() so the
        // array_merge(init_options(), $settings) invariant holds; it is simply never read.
        if ('adblock_bypass' === $method) {
            $hash_js  = md5(site_url() . 'slimstat');
            wp_register_script('wp_slimstat', home_url(sprintf('/%s.js/', $hash_js)), $dependencies, SLIMSTAT_ANALYTICS_VERSION, true);
        } else {
            // Stat the file only on the arm that reads the result. This runs on every
            // front-end page view, and the adblock-bypass arm versions on the constant.
            $local_script_version = SLIMSTAT_ANALYTICS_VERSION;
            $local_script_path    = plugin_dir_path(__FILE__) . 'wp-slimstat.min.js';

            if (file_exists($local_script_path)) {
                $local_script_version .= '.' . filemtime($local_script_path);
            }

            wp_register_script('wp_slimstat', plugins_url('/wp-slimstat.min.js', __FILE__), $dependencies, $local_script_version, true);
        }

        wp_script_add_data('wp_slimstat', 'strategy', 'defer');
        wp_enqueue_script('wp_slimstat');

        /**
         * Registers the 'wp_slimstat' script as an interactivity module if the registration function exists.
         *
         * Ensures compatibility with WordPress Interactivity API by registering the script module and its dependencies.
         */
        if (function_exists('wp_interactivity_register_script_module')) {
            wp_interactivity_register_script_module('wp_slimstat', [
                'name'         => 'wp_slimstat',
                'dependencies' => [],
            ]);
        }

        wp_localize_script('wp_slimstat', 'SlimStatParams', $params);

        return null;
    }

    // end enqueue_tracker

	/**
	 * Enqueue assets for the internal SlimStat GDPR banner.
	 *
	 * @return void
	 */
	/**
	 * The request's GDPRService.
	 *
	 * Memoized because an undecided visitor's request builds one for the stylesheet
	 * decision and another for the markup, and both answer the same question. Safe to
	 * reuse: every mutable input is read from $_COOKIE at call time, not captured here.
	 *
	 * @return \SlimStat\Services\GDPRService
	 */
	private static function gdpr_service()
	{
		static $service = null;

		if (null === $service) {
			$service = new \SlimStat\Services\GDPRService(self::$settings);
		}

		return $service;
	}

	public static function enqueue_gdpr_assets()
	{
		if ('on' !== (self::$settings['use_slimstat_banner'] ?? 'off')) {
			return;
		}

		// Only when the banner will actually appear. This stylesheet is 14.8 KB and
		// render-blocking, and it used to load for every visitor on every page — including
		// everyone who had already accepted or denied, for whom getBannerHtml() emits
		// nothing at all. (D45)
		//
		// Fail OPEN: this runs on login_enqueue_scripts as well, and the same fail-soft
		// rule as render_gdpr_banner() applies (issue #325) — an exception here must not
		// take down wp-login.php. When consent state cannot be determined the stylesheet
		// is enqueued, because the cost of guessing wrong that way is one unused file,
		// while the other way is an unstyled consent banner.
		try {
			if (!self::gdpr_service()->shouldRenderBanner()) {
				return;
			}
		} catch (\Throwable $e) {
			self::record_degradation('gdpr_banner_assets', $e);
		}

		wp_enqueue_style(
			'wp_slimstat_gdpr_banner',
			plugins_url('/assets/css/gdpr-banner.css', __FILE__),
			[],
			SLIMSTAT_ANALYTICS_VERSION
		);
	}

	/**
	 * Render the SlimStat GDPR banner markup.
	 *
	 * @return void
	 */
	public static function render_gdpr_banner()
	{
		if ('on' !== (self::$settings['use_slimstat_banner'] ?? 'off')) {
			return;
		}

		if (is_admin() && !wp_doing_ajax()) {
			return;
		}

		// Fail-soft: this also runs on login_footer, so a render failure must not
		// white-screen the wp-login page and lock the admin out (issue #325).
		try {
			$banner_html = self::gdpr_service()->getBannerHtml();

			if ('' === $banner_html) {
				return;
			}

			echo $banner_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Sanitized in GDPRService
		} catch (\Throwable $e) {
			self::record_degradation('gdpr_banner_render', $e);
		}
	}

    public static function add_defer_to_script_tag($_tag, $_handle)
    {
        if ('wp_slimstat' === $_handle && false === stripos($_tag, 'defer')) {
            $_tag = str_replace('<script ', '<script defer ', $_tag);
        }

        return $_tag;
    }

    /**
     * Removes old entries from the main table and performs other daily tasks
     */
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Retention uses core-prefix tables, manifest-intersected columns and bound cutoffs; archive/delete operations require fresh state.
    public static function bump_data_version(): void
    {
        $version = sprintf('%.6F', microtime(true));
        update_option('slimstat_data_ver', $version, true);
        // Goal and unique-visitor caches also contain answers derived from erased rows.
        update_option('slimstat_goals_cache_ver', $version, false);
        do_action('slimstat_data_changed');
    }

    /** Apply the separately configured archive lifetime, even when the live tables are empty. */
    private static function purge_expired_archives(): bool
    {
        $days = (int) (self::$settings['archive_retention_days'] ?? 0);
        if ($days <= 0) { return true; }
        $db = self::$wpdb;
        $prefix = $GLOBALS['wpdb']->prefix;
        $tables = [];
        foreach (['slim_stats_archive', 'slim_events_archive'] as $suffix) {
            $exists = $db->get_var($db->prepare('SHOW TABLES LIKE %s', $db->esc_like($prefix . $suffix)));
            if ($db->last_error) {
                self::record_degradation('archive retention', (string) $db->last_error, self::DEGRADATION_OPERATIONAL);
                return false;
            }
            if ($exists) { $tables[] = $prefix . $suffix; }
        }
        if (!$tables) { return true; }
        $cutoff = self::now() - $days * DAY_IN_SECONDS;
        $deadline = microtime(true) + 5;
        do {
            if (count($tables) === 2) {
                $batch = \SlimStat\Utils\PurgeArchive::purgeBatch($db, $prefix, 0, $cutoff, false, [], [], true);
            } else {
                // An interrupted archive setup must not retain the surviving table forever.
                // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared -- Core-prefix table selected above; cutoff bound as an integer.
                $deleted = $db->query($db->prepare("DELETE FROM {$tables[0]} WHERE dt < %d LIMIT 500", $cutoff));
                $batch = ['stats' => (int) $deleted, 'events' => 0, 'error' => (string) $db->last_error];
            }
            if ($batch['stats'] || $batch['events']) { self::bump_data_version(); }
            if ('' !== $batch['error']) {
                self::record_degradation('archive retention', $batch['error'], self::DEGRADATION_OPERATIONAL);
                return false;
            }
            if (!$batch['stats'] && !$batch['events']) { self::clear_degradation('archive retention'); return true; }
        } while (microtime(true) < $deadline);
        $next = wp_next_scheduled('wp_slimstat_purge');
        if (!$next || $next > time() + 120) { wp_schedule_single_event(time() + 60, 'wp_slimstat_purge'); }
        return false;
    }

    public static function wp_slimstat_purge()
    {
        $archives_complete = self::purge_expired_archives();
        $autopurge_interval = intval(self::$settings['auto_purge']);

        if ($autopurge_interval <= 0) {
            if ($archives_complete && (int) (self::$settings['archive_retention_days'] ?? 0) > 0) { self::update_option(self::LAST_PURGE_OK_OPTION, self::now(), false); }
            return;
        }

        $db = self::$wpdb;
        $days_ago             = self::now() - ( $autopurge_interval * DAY_IN_SECONDS );
        $table_stats          = $GLOBALS['wpdb']->prefix . 'slim_stats';
        $table_stats_archive  = $GLOBALS['wpdb']->prefix . 'slim_stats_archive';
        $table_events         = $GLOBALS['wpdb']->prefix . 'slim_events';
        $table_events_archive = $GLOBALS['wpdb']->prefix . 'slim_events_archive';

        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared -- Core-prefix identifiers and manifest-intersected archive columns; retention timestamps are bound on the analytics connection.
        // Nothing to purge is the overwhelmingly common case: retention defaults to 420
        // days and this runs every 12 hours. Probe both tables before writing so either
        // read error stops the job; if both are empty, stop without any rebuild. (D1)
        $has_work = false;
        foreach ([$table_stats, $table_events] as $table) {
            $found = $db->get_var($db->prepare("SELECT 1 FROM {$table} WHERE dt < %d LIMIT 1", $days_ago));
            // Check immediately: the next successful query clears last_error.
            $query_error = (string) $db->last_error;
            if ('' !== $query_error) {
                self::record_degradation('purge (checking retention)', $query_error, self::DEGRADATION_OPERATIONAL);
                return;
            }
            $has_work = $has_work || !empty($found);
        }
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared

        if (!$has_work) {
            if ($archives_complete) { self::update_option(self::LAST_PURGE_OK_OPTION, self::now(), false); }
            return;
        }

        $archive = ('no' != self::$settings['auto_purge_delete']);

        // Both archives' column lists, and the collision guard built from them, live on
        // \SlimStat\Utils\PurgeArchive so the INSERT and the guard cannot drift apart.
        //
        // INTERSECTED AGAINST THE LIVE SCHEMA, because the archive tables are declared
        // reconcile => false and are therefore frozen at the shape their source had when they
        // were first created. On an upgraded install the manifest declares columns the archive
        // has never had -- and naming one in the collision probe made it error, which
        // probeForCollision() reads as "cannot tell", which stops the DELETE. Every tick,
        // forever: events aged out, pageviews never did, and the message blamed utf8mb4.
        //
        // See PurgeArchive::copyableColumns() for the full account.
        //
        // Computed only when archiving. With "Delete Records" archiving off there is no INSERT
        // to build a column list for, and these four SHOW COLUMNS would be pure cost.
        $event_columns = [];
        $stats_columns = [];

        if ($archive) {
            $prefix     = $GLOBALS['wpdb']->prefix;
            $event_plan = \SlimStat\Utils\PurgeArchive::copyableColumns($db, $prefix, 'slim_events');
            $stats_plan = \SlimStat\Utils\PurgeArchive::copyableColumns($db, $prefix, 'slim_stats');

            $event_columns = $event_plan['copy'];
            $stats_columns = $stats_plan['copy'];

            if ($event_plan['lost'] || $stats_plan['lost']) {
                self::record_degradation('purge (archive schema)',
                    'Retention paused to prevent data loss. Repair the archive schema, or choose deletion without archiving in Maintenance. Unverified fields: '
                        . implode(', ', array_unique(array_merge($event_plan['lost'], $stats_plan['lost']))),
                    self::DEGRADATION_OPERATIONAL);
                return;
            }

            // No key, no statement. Refusing here is the same refusal probeForCollision()
            // makes: never DELETE through a question that could not be asked.
            if (!$event_plan['usable'] || !$stats_plan['usable']) {
                self::record_degradation(
                    'purge (archive schema)',
                    'an archive table is missing its primary key column, so nothing could be '
                        . 'archived and nothing was deleted. Recreate the archive tables, or turn '
                        . 'off archiving in Settings > Maintenance.',
                    self::DEGRADATION_OPERATIONAL
                );

                return;
            }
        }

        $limit = (int) ini_get('max_execution_time');
        $budget = $limit > 0 ? min(20.0, $limit / 2) : 20.0;
        $deadline = microtime(true) + $budget;
        $width = DAY_IN_SECONDS;
        $rows_removed = 0;
        $error = '';
        $old_timeouts = $db->get_row('SELECT @@SESSION.lock_wait_timeout AS metadata_wait, @@SESSION.innodb_lock_wait_timeout AS row_wait', ARRAY_A);
        $query_error = (string) $db->last_error;
        if ('' !== $query_error || !is_array($old_timeouts)
            || !ctype_digit((string) ($old_timeouts['metadata_wait'] ?? ''))
            || !ctype_digit((string) ($old_timeouts['row_wait'] ?? ''))) {
            self::record_degradation('purge (lock limits)', 'Could not read safe retention lock limits; no rows were removed.', self::DEGRADATION_OPERATIONAL);
            return;
        }
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared -- Core-prefix tables; validated integer session limits and prepared retention dates.
        try {
            $wait = max(1, min(5, (int) ceil($budget)));
            if (false === $db->query('SET SESSION lock_wait_timeout = ' . min($wait, (int) $old_timeouts['metadata_wait'])
                . ', innodb_lock_wait_timeout = ' . min($wait, (int) $old_timeouts['row_wait']))) {
                $error = 'Could not establish safe retention lock limits: ' . $db->last_error;
            } else {
                $oldest = [];
                foreach ([$table_stats, $table_events] as $table) {
                    $value = $db->get_var($db->prepare("SELECT MIN(dt) FROM {$table} WHERE dt < %d", $days_ago));
                    $query_error = (string) $db->last_error;
                    if ('' !== $query_error) { throw new \RuntimeException($query_error); }
                    if (null !== $value) { $oldest[] = (int) $value; }
                }
                $from = $oldest ? min($oldest) : $days_ago;
                while ($from < $days_ago && microtime(true) < $deadline) {
                    $to = min($days_ago, $from + $width);
                    $started = microtime(true);
                    $batch = \SlimStat\Utils\PurgeArchive::purgeBatch($db, $GLOBALS['wpdb']->prefix,
                        $from, $to, $archive, $event_columns, $stats_columns);
                    $rows_removed += $batch['stats'];
                    if ($batch['stats'] > 0 || $batch['events'] > 0) { self::bump_data_version(); }
                    $error = $batch['error'];
                    if ('' !== $error) {
                        if ($width > HOUR_IN_SECONDS && preg_match('/lock wait timeout|deadlock/i', $error)) {
                            $width = max(HOUR_IN_SECONDS, (int) floor($width / 2));
                            $error = '';
                            continue;
                        }
                        break;
                    }
                    // Drain exact-key batches before advancing, including new events on an old parent.
                    if (0 === $batch['stats'] && 0 === $batch['events']) { $from = $to; }
                    if (microtime(true) - $started > 1 && $width > HOUR_IN_SECONDS) {
                        $width = max(HOUR_IN_SECONDS, (int) floor($width / 2));
                    }
                }
            }
        } catch (\Throwable $failure) {
            $error = $failure->getMessage();
        } finally {
            if (false === $db->query('SET SESSION lock_wait_timeout = ' . (int) $old_timeouts['metadata_wait']
                . ', innodb_lock_wait_timeout = ' . (int) $old_timeouts['row_wait'])) {
                $error .= ' Could not restore retention lock limits: ' . $db->last_error;
            }
        }
        if ('' !== $error) {
            self::record_degradation('purge (verified retention)', $error, self::DEGRADATION_OPERATIONAL);
            return;
        }
        $remaining = false;
        foreach ([$table_stats, $table_events] as $table) {
            $found = $db->get_var($db->prepare("SELECT 1 FROM {$table} WHERE dt < %d LIMIT 1", $days_ago));
            $query_error = (string) $db->last_error;
            if ('' !== $query_error) {
                self::record_degradation('purge (checking completion)', $query_error, self::DEGRADATION_OPERATIONAL);
                return;
            }
            $remaining = $remaining || null !== $found;
        }
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
        if ($remaining) {
            $next = wp_next_scheduled('wp_slimstat_purge');
            if (!$next || $next > time() + 120) { wp_schedule_single_event(time() + 60, 'wp_slimstat_purge'); }
            return;
        }

        // OPTIMIZE TABLE on InnoDB is a full table rebuild, and its cost tracks table SIZE
        // rather than rows removed — back-to-back runs on a freshly rebuilt, unfragmented
        // table cost the same as the first. It also takes an exclusive metadata lock at its
        // boundaries, so tracking INSERTs queue behind it whenever a report query is open.
        // Worth paying only after a purge actually freed space, and rarely.
        //
        // The archive tables are gone from the list: they are append-only and never
        // fragment, so rebuilding them was pure cost forever.
        //
        // Stored as a non-autoloaded option rather than a transient, because a transient is
        // evictable and it would fail in the wrong direction: past its retention horizon a
        // site removes rows on every tick, so an evicted flag restores exactly the
        // twice-daily rebuild this exists to stop, on the largest sites. Stamped BEFORE the
        // rebuild so a crash cannot retry it every 12 hours.
        $last_optimized = (int) get_option('slimstat_purge_optimized_at', 0);

        if ('on' === (self::$settings['auto_purge_optimize'] ?? 'no')
            && $rows_removed > 0 && (self::now() - $last_optimized) > 30 * DAY_IN_SECONDS) {
            self::update_option('slimstat_purge_optimized_at', self::now(), false);
            // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared -- Core-prefix identifiers and manifest-intersected archive columns; retention timestamps are bound on the analytics connection.
            $db->query('OPTIMIZE TABLE ' . $table_stats);
            // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
            // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared -- Core-prefix identifiers and manifest-intersected archive columns; retention timestamps are bound on the analytics connection.
            $db->query('OPTIMIZE TABLE ' . $table_events);
            // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
        }

        // C34 — record that the purge SUCCEEDED, reached only by the path that completed.
        //
        // Every early return above records a degradation, and those expire after
        // DEGRADATION_TTL (3 h) while this cron runs `twicedaily` (12 h). So a purge that
        // fails every run was visible for 3 hours and invisible for 9, and an admin looking
        // at a healthy-looking screen had a 75% chance of being wrong.
        //
        // Absence of success is durable; presence of a recent failure is not. Stamping the
        // success and alarming on its staleness inverts the reporting so that the SILENT
        // case is the one that raises, which is the direction a health signal has to fail.
        if ($archives_complete) { self::update_option(self::LAST_PURGE_OK_OPTION, self::now(), false); }
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

    /**
     * Has the purge gone too long without a successful run?
     *
     * Two intervals, not one: a single missed tick is ordinary (WP-Cron is spawned by
     * traffic, so a quiet site skips ticks legitimately). Two consecutive misses is a
     * pattern, and the point of this signal is to be quiet until it is not.
     *
     * A site that has never purged reports healthy — there is no failure to report, and the
     * first run stamps the option.
     */
    public static function purge_is_stale(): bool
    {
        if (intval(self::$settings['auto_purge'] ?? 0) <= 0 && intval(self::$settings['archive_retention_days'] ?? 0) <= 0) {
            return false;   // all retention is off; silence is correct
        }

        $last_ok = (int) get_option(self::LAST_PURGE_OK_OPTION, 0);

        if ($last_ok <= 0) {
            return false;
        }

        return (self::now() - $last_ok) > (2 * self::PURGE_INTERVAL);
    }

    public static function wp_slimstat_update_geoip_database()
    {
        $provider = self::resolve_geolocation_provider();
        if (!in_array($provider, \SlimStat\Services\GeoService::DB_PROVIDERS, true)) {
            return;
        }

        // Calculate the most recent "first Tuesday + 2 days" that has already passed
        $this_month_update = strtotime('first Tuesday of this month') + (86400 * 2);
        $current_time = time();

        // If this month's update window hasn't arrived yet, use last month's window
        if ($current_time < $this_month_update) {
            $this_update = strtotime('first Tuesday of last month') + (86400 * 2);
        } else {
            $this_update = $this_month_update;
        }

        $last_update = get_option('slimstat_last_geoip_dl', 0);
        try {
            $geographicProvider = new \SlimStat\Services\Geolocation\GeolocationService($provider, []);
            if ($last_update < $this_update || !is_readable($geographicProvider->getProvider()->getDbPath())) {
                $ok = $geographicProvider->updateDatabase();

                if ($ok) {
                    update_option('slimstat_last_geoip_dl', time());
                }
            }
        } catch (\Throwable $e) {
            wp_slimstat::log('Geolocation database update failed: ' . $e->getMessage(), 'error');
        }
    }

    /**
     * Register privacy policy content for WordPress Privacy Tools
     *
     * @since 5.4.0
     */
    public static function registerPrivacyPolicyContent()
    {
        if (wp_doing_ajax() || !function_exists('wp_add_privacy_policy_content')) {
            return;
        }

        $content = '<h2>' . __('SlimStat Analytics', 'wp-slimstat') . '</h2>';
        $content .= '<p><strong>' . __('What personal data we collect and why', 'wp-slimstat') . '</strong></p>';
        $content .= '<p>' . __('SlimStat Analytics collects the following data about website visitors:', 'wp-slimstat') . '</p>';
        $content .= '<ul>';
        $content .= '<li>' . __('IP Address: Collected for analytics and security purposes. May be anonymized or hashed based on your privacy settings.', 'wp-slimstat') . '</li>';
        $content .= '<li>' . __('Page URLs: Tracks which pages are visited to analyze website usage.', 'wp-slimstat') . '</li>';
        $content .= '<li>' . __('Referrer Information: Tracks where visitors came from (search engines, other websites, etc.).', 'wp-slimstat') . '</li>';
        $content .= '<li>' . __('Browser and Device Information: User agent, screen resolution, and device type for analytics.', 'wp-slimstat') . '</li>';
        $content .= '<li>' . __('Timestamp: Date and time of each page visit.', 'wp-slimstat') . '</li>';

        if ('on' === (self::$settings['set_tracker_cookie'] ?? 'off')) {
            $content .= '<li>' . __('Cookies: A tracking cookie is used to identify returning visitors and maintain session continuity.', 'wp-slimstat') . '</li>';
        }

        if ('on' !== (self::$settings['ignore_wp_users'] ?? 'off')) {
            $content .= '<li>' . __('User Information: If you are logged in, your username and email may be associated with your visits (only with consent when GDPR mode is enabled).', 'wp-slimstat') . '</li>';
        }

        if (\SlimStat\Heatmap\Store::capturing()) {
            $content .= '<li>' . __('Heatmaps: Where visitors click on links, buttons and other page elements, and how far they scroll. What you type is never recorded.', 'wp-slimstat') . '</li>';
        }

        if (\SlimStat\Forms\Store::enabled() && \SlimStat\Forms\Registry::active()) {
            $content .= '<li>' . __('Form activity: Whether a form is seen, started, or successfully submitted, and whether validation errors or spam are reported. Form activity is linked to the existing tracked visit. Answers, passwords, messages, and payment details are never collected by Form Analytics.', 'wp-slimstat') . '</li>';
        }

        $content .= '<li>' . __('Interactions: Clicks, downloads and outbound links may be recorded after consent when GDPR mode is enabled. Sensitive URL parameters are removed before storage.', 'wp-slimstat') . '</li>';
        $content .= '<li>' . __('Browser fingerprint: Used for identifying visits only when identifying analytics is allowed. The bundled fingerprint library sends no monitoring requests.', 'wp-slimstat') . '</li>';
        if ('on' === (self::$settings['use_slimstat_banner'] ?? 'off')) {
            $content .= '<li>' . __('Consent preference: The SlimStat consent cookie remembers your choice for one year. Use Privacy settings on the site to change or withdraw consent.', 'wp-slimstat') . '</li>';
        }
        if (false !== self::resolve_geolocation_provider()) {
            $content .= '<li>' . __('Location: The IP address may be used for local geolocation when identifying analytics is allowed.', 'wp-slimstat') . '</li>';
        }
        $content .= '</ul>';

        $content .= '<p><strong>' . __('How long we retain your data', 'wp-slimstat') . '</strong></p>';
        $retention_days = intval(self::$settings['auto_purge'] ?? 420);
        $archive_days = intval(self::$settings['archive_retention_days'] ?? 0);
        if ($retention_days > 0) {
            $archive = 'no' !== (self::$settings['auto_purge_delete'] ?? 'on');
            $message = $archive
                /* translators: %d: age in days when live analytics records move to archive tables. */
                ? __('Analytics records older than %d days are moved to archive tables. Archiving does not delete personal data.', 'wp-slimstat')
                /* translators: %d: age in days when live analytics records are deleted. */
                : __('Analytics records older than %d days are permanently deleted during scheduled cleanup.', 'wp-slimstat');
            $content .= '<p>' . sprintf($message, $retention_days) . '</p>';
        } else {
            $content .= '<p>' . __('Automatic deletion of live analytics records is disabled.', 'wp-slimstat') . '</p>';
        }
        $content .= '<p>' . ($archive_days > 0
            /* translators: %d: maximum age in days of archived analytics records, from the original visit. */
            ? sprintf(__('Archived records older than %d days from the original visit are permanently deleted during scheduled cleanup.', 'wp-slimstat'), $archive_days)
            : __('Existing archived records are retained indefinitely until the administrator deletes them or sets an archive retention period.', 'wp-slimstat')) . '</p>';

        $content .= '<p><strong>' . __('Your rights', 'wp-slimstat') . '</strong></p>';
        $content .= '<p>' . __('Under GDPR, you have the right to:', 'wp-slimstat') . '</p>';
        $content .= '<ul>';
        $content .= '<li>' . __('Access your personal data collected by SlimStat', 'wp-slimstat') . '</li>';
        $content .= '<li>' . __('Request deletion of your personal data (Right to be Forgotten)', 'wp-slimstat') . '</li>';
        $content .= '<li>' . __('Opt-out of tracking by revoking consent (if GDPR mode is enabled)', 'wp-slimstat') . '</li>';
        $content .= '</ul>';

        if ('on' === (self::$settings['gdpr_enabled'] ?? 'off')) {
            $content .= '<p>' . __('You can exercise these rights by using the WordPress Privacy Tools (Tools → Export Personal Data / Erase Personal Data) or by contacting the site administrator.', 'wp-slimstat') . '</p>';
        }

        $content .= '<p><strong>' . __('Consent Management', 'wp-slimstat') . '</strong></p>';
        if ('on' !== (self::$settings['gdpr_enabled'] ?? 'off')) {
            $content .= '<p>' . __('Analytics does not wait for visitor consent on this site. The site owner must explain the applicable legal basis and how visitors can exercise their rights.', 'wp-slimstat') . '</p>';
        } elseif ('on' === (self::$settings['consent_strict'] ?? 'off')) {
            $content .= '<p>' . __('All SlimStat analytics waits for consent from the selected consent source. Declining or withdrawing consent stops new tracking; it does not erase previously stored records.', 'wp-slimstat') . '</p>';
        } else {
            $content .= '<p>' . __('Limited analytics may be recorded before consent or after it is declined. Identifying analytics requires permission from the selected consent source. Cookieless counting and daily hashes do not by themselves establish a legal exemption from consent.', 'wp-slimstat') . '</p>';
        }
        $content .= '<p>' . __('This suggested text describes SlimStat settings, not a completed privacy policy. Review your purposes, legal basis, recipients, retention, contact details and request process. Server logs, backups, downloaded reports and other plugins require separate review.', 'wp-slimstat') . '</p>';

        wp_add_privacy_policy_content('SlimStat Analytics', $content);
    }

    /**
     * Resolves a given IP address, by keeping a local cache of hostnames to avoid multiple requests to the DNS server
     */
    public static function gethostbyaddr($_ip = '')
    {
        $hostname = get_transient('slimstat_' . $_ip);

        if (empty($hostname)) {
            $hostname = gethostbyaddr($_ip);
            set_transient('slimstat_' . $_ip, $hostname, HOUR_IN_SECONDS);
        }

        return $hostname;
    }
    // end gethostbyaddr

    /**
     * Registers the Slimstat widget
     */
    public static function register_widget()
    {
        return register_widget('slimstat_widget');
    }

    /**
     * Plugin activation. Loads the admin bundle first, because it is not loaded here.
     *
     * `register_activation_hook()` fires on whatever request activated the plugin, and
     * that is routinely `wp plugin activate` — where `is_admin()` is false and
     * admin/index.php was never included. Naming `wp_slimstat_admin` directly in the
     * registration is what made the CLI path a silent no-op.
     *
     * `init_environment()` is deliberately allowed to run its DDL here: activation is
     * the one moment where creating tables is exactly what the user asked for.
     *
     * On a network activation WordPress fires this once with `$network_wide = true` — and
     * before D10 the parameter was not even declared, so `init_environment()` ran for the
     * CURRENT blog only and every subsite started tables-less, recording nothing until
     * someone happened to load its wp-admin. The walk includes archived and spam sites:
     * they keep their tables (only deletion drops them, via `wpmu_drop_tables`), so they
     * get them at activation too — symmetric with drop_tables(), which derives the same
     * list from the same manifest.
     *
     * AND THE WALK IS BUDGETED, BECAUSE AN UNBUDGETED ONE CANNOT ACTIVATE AT ALL. Core's
     * activate_plugin() fires `activate_{$plugin}` and only THEN writes
     * `active_sitewide_plugins` (wp-admin/includes/plugin.php). So a walk that exhausts
     * max_execution_time does not merely leave the later sites tables-less: the request dies
     * inside this hook, the option is never written, and the plugin is not network-activated.
     * It leaves tables and rewritten `.htaccess` files behind on the sites it did reach — for a
     * plugin that is not active — and the retry runs the same unbounded walk that just died.
     * Per site this does up to 6 CREATE TABLE plus ~13 CREATE INDEX and a HARD
     * flush_rewrite_rules(), which rewrites `.htaccess`.
     *
     * @param bool $network_wide True when activated across the network from the network
     *                           admin or `wp plugin activate --network`.
     */
    public static function on_activate($network_wide = false)
    {
        try {
            include_once plugin_dir_path(__FILE__) . 'admin/index.php';

            if ($network_wide && is_multisite()) {
                // THE SNAPSHOT IS TAKEN AND PERSISTED BEFORE ANY WORK. Sites created after
                // this point are covered by on_initialize_site(), so the list does not need
                // to stay live — it needs to survive the request, which is the thing the
                // previous version could not do.
                // The marker goes with it. A previous activation that died left its blog id
                // behind, and nothing else clears it — so without this line a RE-activation
                // starts with a fresh cursor and a stale marker, and skips whichever blog that
                // id names: either the one that died (which then gets no attempt at all) or a
                // perfectly healthy one, named in a degradation that never happened.
                delete_site_option(self::ACTIVATION_ATTEMPT_OPTION);

                update_site_option(
                    self::ACTIVATION_CURSOR_OPTION,
                    array_map('intval', get_sites([
                        'fields'                 => 'ids',
                        'number'                 => 0,
                        // get_sites() otherwise queues every id into the metadata
                        // lazyloader. Nothing here reads site meta, so nothing fires
                        // today — but the day something does, it is one IN() clause
                        // holding the whole network.
                        'update_site_meta_cache' => false,
                    ]))
                );

                self::walk_pending_activation_sites();
            } else {
                wp_slimstat_admin::init_environment();
                // Deactivation cleared the storage event; an open conversion must not wait for someone to open a SlimStat screen.
                // ponytail: single site only; network activation leaves each subsite to its own screen reminder.
                \SlimStat\StorageOptimization\SiteStorage::wake();
            }
        } catch (\Throwable $e) {
            // Fail soft, for the same reason update_tables_and_options() does. This runs
            // DDL on strictly more paths than before the registration was moved, and an
            // uncaught throw here either white-screens the plugins screen or aborts
            // `wp plugin activate` mid-DDL.
            //
            // The trade is real and worth naming: failing soft means activating with no
            // tables. That is the state the persisted degradation notice and the
            // tracker's own recovery path exist to cover, and it is strictly better than
            // a fatal on the screen the user is standing on.
            self::record_degradation('activation', $e);
        }
    }

    /**
     * Give the next batch of pending subsites their tables, and return how many remain.
     *
     * SEPARATED FROM on_activate() BECAUSE WordPress FIRES ACTIVATION ONCE. A cursor whose
     * only consumer is the hook that wrote it is a marker, not a resume: whatever the first
     * pass could not finish would never be finished by anything. This is reached from
     * on_activate() for the first pass and from continue_network_activation() on every later
     * network-admin request.
     *
     * The budget bounds how many sites one request STARTS, not how long one takes. A single
     * site's CREATE TABLE run is not interruptible, so a server slow enough to exceed the
     * request limit on ONE site is beyond anything here — but it is guaranteed to make
     * progress, because the deadline is not consulted before the first site. Without that
     * guarantee a slow server converts a bounded walk into a walk that starts nothing, every
     * pass, forever; ConvertTablesToUtf8mb4 has the same property for the same reason.
     *
     * @param float|null $budget_seconds Override the pass budget. Null takes
     *                                   ACTIVATION_PASS_SECONDS. Zero still starts one site,
     *                                   which is how tests reach the deadline branch without
     *                                   spending ten real seconds to do it.
     * @return int Sites still owed tables after this pass.
     */
    public static function walk_pending_activation_sites($budget_seconds = null)
    {
        // DEFAULTED TO false, NOT TO []. This method runs on every network-admin request, and
        // core's delete_network_option() issues `SELECT meta_id FROM sitemeta` before it can
        // decide there is nothing to delete — it has no notoptions short-circuit. Defaulting to
        // [] made the absent case indistinguishable from the empty one, so the steady state
        // paid that query on every page load, forever. The delete still runs for a value that
        // IS stored and useless, which is what it was there for.
        $pending = get_site_option(self::ACTIVATION_CURSOR_OPTION, false);

        if (!is_array($pending) || [] === $pending) {
            if (false !== $pending) {
                delete_site_option(self::ACTIVATION_CURSOR_OPTION);
                delete_site_option(self::ACTIVATION_ATTEMPT_OPTION);
            }

            return 0;
        }

        include_once plugin_dir_path(__FILE__) . 'admin/index.php';

        $deadline   = microtime(true) + (float) ($budget_seconds ?? self::ACTIVATION_PASS_SECONDS);
        $attempting = (int) get_site_option(self::ACTIVATION_ATTEMPT_OPTION, 0);

        while ([] !== $pending) {
            $blog_id = (int) array_shift($pending);

            if ($blog_id === $attempting) {
                // A killed request proves no completion. Report it without more DDL in
                // this pass, retaining the cursor so a later request can retry the site.
                switch_to_blog($blog_id);

                self::record_degradation(
                    'activation (blog ' . $blog_id . ')',
                    new \RuntimeException(
                        'setting up this site did not finish; it remains pending and will '
                            . 'be retried on a later network-admin request'
                    ),
                    self::DEGRADATION_OPERATIONAL
                );

                restore_current_blog();
                delete_site_option(self::ACTIVATION_ATTEMPT_OPTION);
                return count($pending) + 1;
            } else {
                // Recorded BEFORE the work, which is the only ordering that can survive the
                // request dying inside it: the pending list is written AFTER, so a blog whose
                // request died is still at the head when the next pass reads it, and this
                // marker is the only thing that can tell "died" from "not started yet".
                //
                // A prior killed request is reported before retrying on a later request.
                // A caught failure clears the marker immediately and stays pending.
                update_site_option(self::ACTIVATION_ATTEMPT_OPTION, $blog_id);

                switch_to_blog($blog_id);

                try {
                    if (false === wp_slimstat_admin::init_environment()) {
                        throw new \RuntimeException('Analytics schema setup did not complete.');
                    }
                } catch (\Throwable $e) {
                    // A returned/caught failure is retryable, unlike a killed request.
                    // Leave this site at the persisted cursor head for the next request.
                    self::record_degradation('activation (blog ' . $blog_id . ')', $e);
                    delete_site_option(self::ACTIVATION_ATTEMPT_OPTION);
                    restore_current_blog();
                    return count($pending) + 1;
                }

                restore_current_blog();
            }

            // PERSISTED INSIDE THE LOOP, AND AFTER THE WORK. Writing the shortened list only
            // once the site is done means a request killed mid-DDL retries that site rather
            // than skipping it — init_environment() is idempotent, so at-least-once is the
            // safe direction. Persisting after the whole loop is what made the previous
            // version record nothing at all when it died.
            if ([] === $pending) {
                delete_site_option(self::ACTIVATION_CURSOR_OPTION);
                delete_site_option(self::ACTIVATION_ATTEMPT_OPTION);
            } else {
                update_site_option(self::ACTIVATION_CURSOR_OPTION, $pending);
            }

            // CHECKED AT THE TAIL, which is what makes every pass start at least one site —
            // and it needs no sentinel to say so. Checking at the head instead required a
            // `$first` flag whose only job was to skip the check once; the two are the same
            // set of work, and this spelling cannot get the flag wrong.
            if (microtime(true) >= $deadline) {
                break;
            }
        }

        return count($pending);
    }

    /**
     * Is this plugin recorded as network-active right now?
     *
     * Keyed on the REAL basename, not the canonical literal: the option is keyed by wherever
     * the plugin actually lives, and a renamed install dir (beta ZIP, GitHub -master download)
     * would turn a literal into a silent every-time miss — the same silent-no-op shape the
     * subsite hook exists to close.
     *
     * Hand-rolled rather than core's is_plugin_active_for_network(): that lives in
     * wp-admin/includes/plugin.php, and on_initialize_site() fires on WP-CLI, REST and
     * programmatic wp_insert_site() paths where the admin bundle is not loaded at all.
     */
    private static function is_network_active()
    {
        $sitewide = get_site_option('active_sitewide_plugins');

        return !empty($sitewide[plugin_basename(SLIMSTAT_FILE)]);
    }

    /**
     * Is this a network-admin request by someone who could act on the answer?
     *
     * Capability BEFORE any option read, which is the ordering MigrationAdmin::registerPage()
     * was corrected to: a probe whose answer the caller cannot act on is a probe not worth
     * making. All three checks are free — is_multisite() and is_network_admin() read constants,
     * and 'site_admins' is in core's preloaded network-option set — so an ordinary admin page
     * on a single site or a subsite pays nothing at all.
     */
    private static function is_network_admin_request()
    {
        return is_multisite() && is_network_admin() && current_user_can('manage_network');
    }

    /**
     * Continue an interrupted network activation, from the network admin.
     *
     * Network admin only, deliberately. The walk is a burst of DDL and a hard rewrite flush;
     * running it on an ordinary site admin's page load would spend someone else's request on
     * it. Sites this never reaches are not stranded — admin/index.php's init() creates the
     * tables for any blog whose own wp-admin is loaded, and the tracker has its own repair
     * path — so this is the fast route, not the only one.
     */
    public static function continue_network_activation()
    {
        if (!self::is_network_admin_request() || !self::is_network_active()) {
            return;
        }

        try {
            self::walk_pending_activation_sites();
        } catch (\Throwable $e) {
            // OPERATIONAL, not a load failure: the plugin is running, and the admin notice's
            // load-failure group offers "reinstall the plugin" as the remedy, which is the
            // wrong instruction for a walk that ran and stopped.
            self::record_degradation(
                'network activation continuation',
                $e,
                self::DEGRADATION_OPERATIONAL
            );
        }
    }

    /** Tell the network admin that subsites are still waiting, and how many. */
    public static function network_activation_notice()
    {
        // THE SAME TWO CONDITIONS THE RESUME USES. A cursor left by an activation core never
        // recorded is one continue_network_activation() refuses to act on, so a notice asking
        // for a reload that does nothing would be worse than silence.
        if (!self::is_network_admin_request() || !self::is_network_active()) {
            return;
        }

        $pending = get_site_option(self::ACTIVATION_CURSOR_OPTION, []);

        if (!is_array($pending) || [] === $pending) {
            return;
        }

        printf(
            '<div class="notice notice-info"><p>%s</p></div>',
            esc_html(sprintf(
                /* translators: %s: a number of sites. */
                _n(
                    'SlimStat is still setting up %s site on this network. Reload this page to continue.',
                    'SlimStat is still setting up %s sites on this network. Reload this page to continue.',
                    count($pending),
                    'wp-slimstat'
                ),
                number_format_i18n(count($pending))
            ))
        );
    }

    /**
     * A site was just created — give it tables if this plugin is network-active (D10).
     *
     * Registered on `wp_initialize_site`, which fires on EVERY creation path: network
     * admin, WP-CLI `wp site create`, the REST sites endpoint, and any plugin calling
     * `wp_insert_site()`. Its predecessor `wpmu_new_blog` is fired by core only through a
     * compat shim guarded by `has_action()` — and the old registration lived in
     * admin/index.php behind `is_admin()`, so on precisely the requests that create sites
     * programmatically the shim found no callback and the subsite got no tables.
     *
     * Priority 200: after core has created the site's own tables and options (priority
     * range of `wp_initialize_site`'s own internals), so `switch_to_blog()` lands on a
     * fully-initialized site.
     *
     * Per-site-activated networks are deliberately NOT handled here: the plugin is not
     * active on the new subsite, so creating its tables would be writing schema for a
     * plugin the site does not run. Activation on that site creates them (on_activate).
     *
     * @param \WP_Site $new_site The site object core just initialized.
     */
    public static function on_initialize_site($new_site)
    {
        try {
            if (!self::is_network_active()) {
                return;
            }

            include_once plugin_dir_path(__FILE__) . 'admin/index.php';

            switch_to_blog((int) $new_site->blog_id);

            try {
                wp_slimstat_admin::init_environment();
            } finally {
                restore_current_blog();
            }
        } catch (\Throwable $e) {
            // Site creation must never fail because analytics could not make a table.
            // The degradation notice and the tracker's failed-INSERT recovery cover it.
            self::record_degradation('new subsite ' . (int) $new_site->blog_id, $e);
        }
    }

    /**
     * Fully-qualified name of one Slimstat table, optionally for another blog.
     *
     * The free half of the per-blog table API (F8): Pro's Network View executes per blog
     * and recombines in PHP (ratified P3), and Phase G's migration runner targets blogs
     * it is not currently on. Both need "blog N's slim_stats" WITHOUT switch_to_blog() —
     * which swaps the whole option/cache context to compute one string.
     *
     * Name resolution is the manifest's (Schema::tableName throws on a typo at call time
     * rather than at query time); prefix resolution is wpdb's own `get_blog_prefix()`,
     * because interpolating `$wpdb->prefix` is exactly what made init_tables() unable to
     * target a blog. `$blog_id` 0 means the CURRENT blog — get_blog_prefix() maps 0 to
     * the main site, which is the wrong default on a subsite, so 0 is translated to null
     * (wpdb's own "current blog") before the call.
     *
     * @param string $name    Table suffix as declared in the manifest, e.g. 'slim_stats'.
     * @param int    $blog_id Blog to resolve for; 0 = the current blog.
     * @return string
     * @throws \InvalidArgumentException when $name is not a declared table.
     */
    public static function table($name, $blog_id = 0)
    {
        return \SlimStat\Schema\Schema::tableName($name, self::get_blog_prefix_for($blog_id));
    }

    /**
     * Suffix => fully-qualified name for every Slimstat table, optionally for another blog.
     *
     * @param int $blog_id Blog to resolve for; 0 = the current blog.
     * @return array<string,string>
     */
    public static function tables($blog_id = 0)
    {
        return \SlimStat\Schema\Schema::tableNames(self::get_blog_prefix_for($blog_id));
    }

    /**
     * The prefix half of the API, written once because it is the subtle half: wpdb maps
     * blog id 0 (and 1) to the MAIN SITE's base prefix, so an untranslated 0 default
     * would silently point every current-blog call on a subsite at the main site — a bug
     * invisible on single-site and on blog 1. 0 becomes null, which is wpdb's own
     * spelling of "the current blog".
     *
     * @param int $blog_id 0 = the current blog.
     * @return string
     */
    private static function get_blog_prefix_for($blog_id)
    {
        return $GLOBALS['wpdb']->get_blog_prefix(0 === (int) $blog_id ? null : (int) $blog_id);
    }

    /**
     * Plugin deactivation. Same reason for the wrapper as on_activate().
     *
     * Unregistered on the CLI path, this left all five events declared in
     * src/cron-hooks.php scheduled against a deactivated plugin.
     */
    public static function on_deactivate()
    {
        try {
            // A pending activation walk is finished business the moment the plugin is turned
            // off. continue_network_activation() also refuses when the plugin is not
            // network-active, so this is belt and braces — but leaving the cursor behind
            // would mean a reactivation inherits a stale site list from before.
            delete_site_option(self::ACTIVATION_CURSOR_OPTION);
            delete_site_option(self::ACTIVATION_ATTEMPT_OPTION);

            include_once plugin_dir_path(__FILE__) . 'admin/index.php';

            wp_slimstat_admin::deactivate();
        } catch (\Throwable $e) {
            // Deactivation is the moment a user is trying to turn the plugin OFF. A
            // throw here — including a parse error anywhere in the 4,176-line admin
            // bundle this has to include — must not be what stops them.
            self::record_degradation('deactivation', $e);
        }
    }
    // end register_widget

    /**
     * Generates the key to see if a given host is listed as a search engine in the corresponding Json data file
     */
    public static function get_lossy_url($_url = '')
    {
        return preg_replace(
            [
                '/^(w+\d*|search)\./',
                '/(^|\.)m\./',
                '/(\.(com|org|net|co|it|edu))?\.(ad|ae|af|ag|ai|al|am|ao|aq|ar|as|at|au|aw|ax|az|ba|bb|bd|be|bf|bg|bh|bi|bj|bl|bm|bn|bo|bq|br|bs|bt|bv|bw|by|bz|ca|cc|cd|cf|cg|ch|ci|ck|cl|cm|cn|co|cr|cu|cv|cw|cx|cy|cz|de|dj|dk|dm|do|dz|ec|ee|eg|eh|er|es|et|fi|fj|fk|fm|fo|fr|ga|gb|gd|ge|gf|gg|gh|gi|gl|gm|gn|gp|gq|gr|gs|gt|gu|gw|gy|hk|hm|hn|hr|ht|hu|id|ie|il|im|in|io|iq|ir|is|it|je|jm|jo|jp|ke|kg|kh|ki|km|kn|kp|kr|kw|ky|kz|la|lb|lc|li|lk|lr|ls|lt|lu|lv|ly|ma|mc|md|me|mf|mg|mh|mk|ml|mm|mn|mo|mp|mq|mr|ms|mt|mu|mv|mw|mx|my|mz|na|nc|ne|nf|ng|ni|nl|no|np|nr|nu|nz|om|pa|pe|pf|pg|ph|pk|pl|pm|pn|pr|ps|pt|pw|py|qa|re|ro|rs|ru|rw|sa|sb|sc|sd|se|sg|sh|si|sj|sk|sl|sm|sn|so|sr|ss|st|sv|sx|sy|sz|tc|td|tf|tg|th|tj|tk|tl|tm|tn|to|tr|tt|tv|tw|tz|ua|ug|um|us|uy|uz|va|vc|ve|vg|vi|vn|vu|wf|ws|ye|yt|za|zm|zw)(\/|$)/',
                '/(^|\.)(ad|ae|af|ag|ai|al|am|ao|aq|ar|as|at|au|aw|ax|az|ba|bb|bd|be|bf|bg|bh|bi|bj|bl|bm|bn|bo|bq|br|bs|bt|bv|bw|by|bz|ca|cc|cd|cf|cg|ch|ci|ck|cl|cm|cn|co|cr|cu|cv|cw|cx|cy|cz|de|dj|dk|dm|do|dz|ec|ee|eg|eh|er|es|et|fi|fj|fk|fm|fo|fr|ga|gb|gd|ge|gf|gg|gh|gi|gl|gm|gn|gp|gq|gr|gs|gt|gu|gw|gy|hk|hm|hn|hr|ht|hu|id|ie|il|im|in|io|iq|ir|is|it|je|jm|jo|jp|ke|kg|kh|ki|km|kn|kp|kr|kw|ky|kz|la|lb|lc|li|lk|lr|ls|lt|lu|lv|ly|ma|mc|md|me|mf|mg|mh|mk|ml|mm|mn|mo|mp|mq|mr|ms|mt|mu|mv|mw|mx|my|mz|na|nc|ne|nf|ng|ni|nl|no|np|nr|nu|nz|om|pa|pe|pf|pg|ph|pk|pl|pm|pn|pr|ps|pt|pw|py|qa|re|ro|rs|ru|rw|sa|sb|sc|sd|se|sg|sh|si|sj|sk|sl|sm|sn|so|sr|ss|st|sv|sx|sy|sz|tc|td|tf|tg|th|tj|tk|tl|tm|tn|to|tr|tt|tv|tw|tz|ua|ug|um|us|uy|uz|va|vc|ve|vg|vi|vn|vu|wf|ws|ye|yt|za|zm|zw)\./',
            ],
            [
                '',
                '$1',
                '.{}$4',
                '$1{}.',
            ],
            $_url
        );
    }
    // end get_lossy_url

    /** Internal scope for report SQL and cached answers, including external databases. */
    public static function report_scope(): array
    {
        $author = 'on' === (self::$settings['restrict_authors_view'] ?? 'off') && !current_user_can('manage_options')
            ? (string) ($GLOBALS['current_user']->user_login ?? '') : '';
        $where = '' !== $author ? self::$wpdb->prepare('author = %s', $author) : '1=1';
        $context = [$GLOBALS['wpdb']->prefix, self::$wpdb->dbhost ?? '', self::$wpdb->dbname ?? '', $author];
        return ['where' => $where, 'humans' => '(' . $where . ') AND (browser_type IS NULL OR browser_type <> 1)', 'cache' => md5(serialize($context))];
    }

    /**
     * Whether Pro features may run: the Pro plugin is active AND its license is verified for this site.
     * Activation alone is not entitlement; see \SlimStat\Services\ProLicense.
     */
    public static function pro_is_installed($pluginSlug = 'wp-slimstat-pro/wp-slimstat-pro.php')
    {
        return self::pro_plugin_active($pluginSlug) && \SlimStat\Services\ProLicense::active();
    }

    /**
     * Whether the Pro plugin is active, licensed or not. Use it only for license and activation UI.
     */
    public static function pro_plugin_active($pluginSlug = 'wp-slimstat-pro/wp-slimstat-pro.php')
    {
        include_once(ABSPATH . 'wp-admin/includes/plugin.php');
        return (bool) is_plugin_active($pluginSlug);
    }

    /**
     * create upload directory
     */
    public static function create_upload_directory()
    {
        $upload_dir = self::$upload_dir;
        wp_mkdir_p($upload_dir);

        /**
         * Create .htaccess to avoid public access.
         */
        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_is_writable,WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- local upload protection must also work in background jobs without interactive filesystem credentials.
        if (is_dir($upload_dir) && is_writable($upload_dir)) {
            $htaccess_file = path_join($upload_dir, '.htaccess');

            if (!file_exists($htaccess_file) && $handle = @fopen($htaccess_file, 'w')) {
                fwrite($handle, "Deny from all\n");
                fclose($handle);
            }
        }
        // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_is_writable,WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    }

    public static function get_schedule_interval($schedule)
    {
        $schedulesInterval = wp_get_schedules();
        $timeInterval      = 86400;
        if (isset($schedulesInterval[$schedule]['interval'])) {
            $timeInterval = $schedulesInterval[$schedule]['interval'];
        }
        return $timeInterval;
    }
}

// end of class declaration

class slimstat_widget extends WP_Widget
{
    /**
     * Sets up the widgets name etc
     */
    public function __construct()
    {
        parent::__construct('slimstat_widget', 'Slimstat', [
            'classname'   => 'slimstat_widget',
            'description' => __('Add a SlimStat report to your sidebar', 'wp-slimstat'),
        ]);
    }

    /**
     * Outputs the content of the widget
     *
     * @param array $args
     * @param array $instance
     */
    public function widget($_args = [], $_instance = [])
    {
        $instance = shortcode_atts([
            'slimstat_widget_id'      => '',
            'slimstat_widget_title'   => '',
            'slimstat_widget_filters' => '',
        ], $_instance);
        $slimstat_widget_id = $instance['slimstat_widget_id'];
        $slimstat_widget_title = $instance['slimstat_widget_title'];
        $slimstat_widget_filters = $instance['slimstat_widget_filters'];

        if (!empty($slimstat_widget_title)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core register_sidebar supplies theme-owned wrapper HTML; the stored widget title is escaped here.
            echo (empty($_args['before_title']) ? '<h2 class="widget-title">' : $_args['before_title']) . esc_html($slimstat_widget_title) . (empty($_args['after_title']) ? '</h2>' : $_args['after_title']);
        }
        if (!empty($slimstat_widget_id)) {
            echo \SlimStat\Shortcodes\Shortcode::render(['f' => 'widget', 'w' => $slimstat_widget_id], $slimstat_widget_filters); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Shortcode renderer escapes its output.
        } else {
            echo '';
        }
    }

    /**
     * Outputs the options form on admin
     *
     * @param array $instance The widget options
     * @return string
     */
    public function form($_instance)
    {
        $instance = shortcode_atts([
            'slimstat_widget_id'      => '',
            'slimstat_widget_title'   => '',
            'slimstat_widget_filters' => '',
        ], $_instance);
        $slimstat_widget_id = $instance['slimstat_widget_id'];
        $slimstat_widget_title = $instance['slimstat_widget_title'];
        $slimstat_widget_filters = $instance['slimstat_widget_filters'];

        // Let's build the dropdown
        include_once(plugin_dir_path(__FILE__) . 'admin/view/wp-slimstat-reports.php');
        wp_slimstat_reports::init();
        $select_options = '';

        foreach (\SlimStat\Shortcodes\Shortcode::catalog() as $a_report_id => $a_report_info) {
            if (!in_array('widget', $a_report_info['modes'], true)) { continue; }
            $select_options .= sprintf("<option value='%s' ", esc_attr($a_report_id)) . (($slimstat_widget_id == $a_report_id) ? 'selected="selected"' : '') . sprintf('>%s</option>', esc_html($a_report_info[ 'label' ]));
        }
        ?>

        <p>
            <label for="<?php echo esc_attr($this->get_field_id('slimstat_widget_id')); ?>"><?php esc_html_e('Report', 'wp-slimstat') ?></label>
            <select class="widefat" id="<?php echo esc_attr($this->get_field_id('slimstat_widget_id')); ?>" name="<?php echo esc_attr($this->get_field_name('slimstat_widget_id')); ?>">
                <option value=""><?php esc_html_e('Select a report', 'wp-slimstat'); ?></option>
                <?php echo wp_kses($select_options, ['option' => ['value' => true, 'selected' => true]]); ?>
            </select>
        </p>

        <p>
            <label for="<?php echo esc_attr($this->get_field_id('slimstat_widget_title')); ?>"><?php esc_html_e('Title', 'wp-slimstat') ?></label>
            <input type="text" class="widefat" id="<?php echo esc_attr($this->get_field_id('slimstat_widget_title')); ?>" name="<?php echo esc_attr($this->get_field_name('slimstat_widget_title')); ?>" value="<?php echo esc_attr(trim(wp_strip_all_tags($slimstat_widget_title))) ?>">
        </p>

        <p>
            <label for="<?php echo esc_attr($this->get_field_id('slimstat_widget_filters')); ?>"><?php esc_html_e('Optional filters', 'wp-slimstat'); ?></label>
            <a href="<?php echo esc_url(\SlimStat\Utils\ProLinks::tag('https://wp-slimstat.com/resources/what-is-the-syntax-of-a-slimstat-shortcode-#slimstat-operators', 'shortcodes', 'operators-help')); ?>" target="_blank" rel="noopener noreferrer">[?]</a>
            <textarea class="widefat" id="<?php echo esc_attr($this->get_field_id('slimstat_widget_filters')); ?>" name="<?php echo esc_attr($this->get_field_name('slimstat_widget_filters')); ?>"><?php echo esc_textarea(trim(wp_strip_all_tags($slimstat_widget_filters))) ?></textarea>
        </p>
        <?php

        // WP_Widget::form() is declared string|null: core treats a returned 'noform' as
        // "nothing was rendered". This widget renders its own markup above, so the empty
        // string is the correct "I have already output the form" answer.
        return '';
    }

    /**
     * Processing widget options on save
     *
     * @param array $new_instance The new options
     * @param array $old_instance The previous options
     */
    public function update($_new_instance, $_old_instance)
    {
        $instance = $_old_instance;

        $instance['slimstat_widget_id']      = sanitize_key($_new_instance['slimstat_widget_id'] ?? '');
        $instance['slimstat_widget_title']   = sanitize_text_field(wp_unslash($_new_instance['slimstat_widget_title'] ?? ''));
        $instance['slimstat_widget_filters'] = sanitize_textarea_field(wp_unslash($_new_instance['slimstat_widget_filters'] ?? ''));
        return $instance;
    }
}

// Early initialize DB handle for add-ons that may access wp_slimstat::$wpdb before init() runs
if (empty(wp_slimstat::$wpdb) && isset($GLOBALS['wpdb'])) {
    wp_slimstat::$wpdb = $GLOBALS['wpdb'];
}

// Ok, let's go, Sparky!
if (function_exists('add_action')) {
    // Since we use sendBeacon, this function sends raw POST data, which does not populate the $_POST variable automatically
    $slimstat_http_content_type = isset($_SERVER['HTTP_CONTENT_TYPE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_CONTENT_TYPE'])) : '';
    $slimstat_content_type = isset($_SERVER['CONTENT_TYPE']) ? sanitize_text_field(wp_unslash($_SERVER['CONTENT_TYPE'])) : '';
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Beacon body routing only; the tracker validates consent, exclusions, payload and signed identities before writes.
    if ((!empty($slimstat_http_content_type) || !empty($slimstat_content_type)) && [] === $_POST) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Required for reading php://input stream
        $slimstat_raw_post_string = file_get_contents('php://input');
        parse_str($slimstat_raw_post_string, wp_slimstat::$raw_post_array);

        // Sanitize the action key from the raw body before using it
        if (!empty(wp_slimstat::$raw_post_array['action'])) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This is the already-prefixed wp_slimstat class static property, not an unprefixed global variable.
            wp_slimstat::$raw_post_array['action'] = sanitize_key(
                wp_unslash(wp_slimstat::$raw_post_array['action'])
            );
        }
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Beacon body routing only; the tracker validates consent, exclusions, payload and signed identities before writes.
    } elseif ([] !== $_POST) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound,WordPress.Security.NonceVerification.Missing -- Beacon body routing only; the tracker validates consent, exclusions, payload and signed identities before writes.
        wp_slimstat::$raw_post_array = $_POST;
    }

    // Init the Ajax listener
    if (!empty(wp_slimstat::$raw_post_array['action']) && 'slimtrack' == wp_slimstat::$raw_post_array['action']) {

        // This is needed because admin-ajax.php is reading $_REQUEST to fire the corresponding action
        // Use a hardcoded literal instead of passing the user-supplied value
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Beacon body routing only; the tracker validates consent, exclusions, payload and signed identities before writes.
        if (empty($_POST['action'])) {
            $_POST['action'] = 'slimtrack';
        }

        add_action('wp_ajax_nopriv_slimtrack', [\SlimStat\Tracker\Ajax::class, 'handle']);
        add_action('wp_ajax_slimtrack', [\SlimStat\Tracker\Ajax::class, 'handle']);
    }


    if (is_admin()) {
        include_once(plugin_dir_path(__FILE__) . 'admin/index.php');
    }

    // From the codex: You can't call register_activation_hook() inside a function hooked
    // to the 'plugins_loaded' or 'init' hooks (or any other hook). These hooks are called
    // before the plugin is loaded or activated.
    //
    // Registered UNCONDITIONALLY. These sat inside the is_admin() branch above, and
    // is_admin() returns WP_ADMIN — a constant defined in exactly one file,
    // wp-admin/admin.php, which WP-CLI never loads. So `wp plugin activate` created no
    // tables, no indexes and no visit-id counter and never flushed rewrite rules, while
    // `wp plugin deactivate` left all five cron events in src/cron-hooks.php scheduled
    // against a deactivated plugin — the exact thing that file exists to prevent.
    //
    // The callbacks go through wrappers rather than naming wp_slimstat_admin directly,
    // because that class lives in admin/index.php and is not loaded on the CLI path
    // these registrations were just moved onto.
    register_activation_hook(__FILE__, ['wp_slimstat', 'on_activate']);
    register_deactivation_hook(__FILE__, ['wp_slimstat', 'on_deactivate']);

    // Subsite creation (D10). Unconditional for the same reason as the two hooks above:
    // sites are created by WP-CLI, REST and programmatic wp_insert_site() calls, where
    // is_admin() is false and the admin bundle — home of the old wpmu_new_blog
    // registration — was never loaded. The callback itself checks network-active status
    // at fire time, so on single sites and per-site-activated networks this is a no-op.
    add_action('wp_initialize_site', ['wp_slimstat', 'on_initialize_site'], 200);

    // The consumer of the activation cursor. Registered here, beside the hook that WRITES
    // it, because WordPress fires activation once: a resume whose only caller is the
    // activation hook is a marker nothing ever resumes from. Both callbacks return
    // immediately outside the network admin, so on single sites this is two no-ops.
    add_action('admin_init', ['wp_slimstat', 'continue_network_activation']);
    add_action('network_admin_notices', ['wp_slimstat', 'network_activation_notice']);

    add_action('widgets_init', ['wp_slimstat', 'register_widget']);

    // Load textdomain at init (required by WordPress 6.7.0+)
    add_action('init', ['wp_slimstat', 'load_textdomain'], 1);

    // Add the appropriate actions
    \SlimStat\Services\ProLicense::register();
    add_action('plugins_loaded', ['wp_slimstat', 'init'], 20);
    // Add the action to fetch chart data
    add_action('wp_ajax_slimstat_fetch_chart_data', [\SlimStat\Modules\Chart::class, 'ajaxFetchChartData']);
}

add_action('wp_ajax_slimstat_clear_cache', 'wp_slimstat_clear_cache_handler');

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Authorized cache invalidation deletes plugin transient families on the WordPress connection; result caching is inapplicable.
function wp_slimstat_clear_cache_handler()
{
    if (!current_user_can('manage_options')) {
        wp_send_json_error(__('Permission denied', 'wp-slimstat'));
    }
    // Optional: check nonce if you add it to JS
    if (empty($_POST['security']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['security'])), 'slimstat_clear_cache')) {
        wp_send_json_error(__('Invalid nonce', 'wp-slimstat'));
    }

    global $wpdb;
    $transients = $wpdb->get_col(
        $wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
            $wpdb->esc_like('_transient_wp_slimstat_query_') . '%',
            $wpdb->esc_like('_transient_timeout_wp_slimstat_query_') . '%'
        )
    );
    $count = 0;
    foreach ($transients as $transient) {
        delete_option($transient);
        $count++;
    }
    /* translators: %d: number of cache items cleared. */
    wp_send_json_success(sprintf(__('SlimStat cache cleared (%d items)', 'wp-slimstat'), $count));
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
