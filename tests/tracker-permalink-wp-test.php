<?php
/**
 * Run with wp eval-file on a disposable WordPress installation.
 * Exercises the real enqueue path without changing options or analytics rows.
 *
 * @license GPL-2.0-or-later
 */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) {
    exit(1);
}

$settings = wp_slimstat::$settings;
$scripts = $GLOBALS['wp_scripts'] ?? null;
$stored = get_option('slimstat_options');
$assertions = 0;
$check = static function ($condition, $message) use (&$assertions) {
    ++$assertions;
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$structure = '';
$permalinks = static function () use (&$structure) { return $structure; };
add_filter('pre_option_permalink_structure', $permalinks);

try {
    foreach (['', '/%postname%/'] as $structure) {
        foreach (['adblock_bypass', 'adblock', 'ajax', 'rest'] as $configured) {
            foreach (['on', 'off'] as $relative) {
                $GLOBALS['wp_scripts'] = new WP_Scripts();
                wp_slimstat::$settings = array_merge($settings, [
                    'tracking_request_method' => $configured,
                    'javascript_mode' => 'on',
                    'gdpr_enabled' => 'on',
                    'consent_strict' => 'on',
                    'anonymous_tracking' => 'off',
                    'use_slimstat_banner' => 'on',
                    'ajax_relative_path' => $relative,
                ]);
                $before = wp_slimstat::$settings;
                wp_slimstat::enqueue_tracker();
                $script = wp_scripts()->registered['wp_slimstat'] ?? null;
                $check(null !== $script, 'Tracker is registered');
                $data = wp_scripts()->get_data('wp_slimstat', 'data');
                $check(1 === preg_match('/var SlimStatParams = (.+);/', (string) $data, $match), 'Tracker parameters are localized');
                $params = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
                $bypass = in_array($configured, ['adblock_bypass', 'adblock'], true);
                $expected = $bypass ? ('' === $structure ? 'ajax' : 'adblock_bypass') : $configured;
                $case = $configured . '/' . ('' === $structure ? 'plain' : 'pretty') . '/relative=' . $relative;
                $check($expected === $params['transport'], $case . ': effective transport');
                $check($expected === $params['gdpr_consent_method'], $case . ': consent uses the effective transport');
                $check($before === wp_slimstat::$settings, $case . ': configured preference is preserved');
                $check('on' === $params['gdpr_enabled'] && 'on' === $params['consent_strict'] && 'off' === $params['anonymous_tracking'], $case . ': privacy settings are preserved');
                $check(false !== \SlimStat\Tracker\Utils::getValueWithoutChecksum($params['ci'], \SlimStat\Tracker\Utils::DOMAIN_CONTENT), $case . ': content context is signed');
                if ('adblock_bypass' === $expected) {
                    $url = home_url('request/' . \SlimStat\Providers\RestApiManager::getSecureAdblockHash() . '/');
                    $check($url === $params['ajaxurl'] && $url === $params['ajaxurl_adblock'] && $url === $params['gdpr_consent_endpoint'], $case . ': bypass endpoints are preserved');
                    $check(home_url('/' . md5(site_url() . 'slimstat') . '.js/') === $script->src, $case . ': hashed script is preserved');
                } else {
                    $check(!isset($params['ajaxurl_adblock']), $case . ': no unavailable bypass fallback');
                    $check(plugins_url('/wp-slimstat.min.js', SLIMSTAT_FILE) === $script->src, $case . ': direct script URL');
                    $ajax = 'on' === $relative ? admin_url('admin-ajax.php', 'relative') : admin_url('admin-ajax.php');
                    $check(('ajax' === $expected ? $ajax : rest_url('slimstat/v1/hit')) === $params['ajaxurl'], $case . ': tracking endpoint');
                    $check(('ajax' === $expected ? $ajax : rest_url('slimstat/v1/gdpr/consent')) === $params['gdpr_consent_endpoint'], $case . ': consent endpoint');
                }
            }
        }
    }
    $check($stored === get_option('slimstat_options'), 'No persisted settings changed');
    echo "PASS: tracker permalink transport matrix ($assertions assertions)\n";
} finally {
    remove_filter('pre_option_permalink_structure', $permalinks);
    wp_slimstat::$settings = $settings;
    $GLOBALS['wp_scripts'] = $scripts;
}
