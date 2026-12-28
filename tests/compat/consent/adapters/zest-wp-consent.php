<?php
/**
 * Plugin Name: Zest Analytics — WP Consent API bridge
 * Description: Optional bridge for a site using Zest as its only analytics consent manager.
 *
 * Copy this file to wp-content/mu-plugins only after following ../ADDED-PLUGINS.md.
 * Requires WP Consent API and Zest. This example is not loaded by SlimStat.
 */

defined('ABSPATH') || exit;

/** Read Zest's saved Analytics choice; never infer it from regional defaults. */
function slimstat_zest_analytics_consent(): bool
{
    $raw = $_COOKIE['zest_consent'] ?? '';
    if (!is_string($raw) || strlen($raw) > 4096) {
        return false;
    }
    $choice = json_decode(wp_unslash($raw), true);
    return is_array($choice)
        && ($choice['version'] ?? '') === '1.0'
        && (is_int($choice['timestamp'] ?? null) || is_float($choice['timestamp'] ?? null))
        && $choice['timestamp'] > (time() - 365 * DAY_IN_SECONDS) * 1000
        && $choice['timestamp'] <= (time() + 300) * 1000
        && ($choice['categories']['analytics'] ?? null) === true;
}

add_filter('wp_get_consent_type', static function () { return 'optin'; });
add_filter('wp_has_consent', static function ($allowed, $category) {
    if (in_array($category, ['statistics', 'statistics-anonymous'], true)) {
        return slimstat_zest_analytics_consent();
    }
    return $allowed;
}, 20, 2);

// Consent-choice cookies must remain writable when optional cookies are denied.
add_action('wp_enqueue_scripts', static function () {
    if (!class_exists('WP_Consent_API')) return;
    $prefix = \WP_Consent_API::$config->consent_cookie_prefix();
    $keys = [$prefix . '_statistics', $prefix . '_statistics-anonymous'];
    foreach (['zest-cmp', 'zest-engine'] as $handle) {
        if (wp_script_is($handle, 'enqueued')) {
            wp_add_inline_script($handle, 'window.ZestConfig = window.ZestConfig || {}; window.ZestConfig.essentialKeys = (window.ZestConfig.essentialKeys || []).concat(' . wp_json_encode($keys) . ');', 'before');
        }
    }
}, 20);

add_action('wp_enqueue_scripts', static function () {
    if (!wp_script_is('wp-consent-api', 'registered')) {
        return;
    }
    wp_enqueue_script('wp-consent-api');
    wp_add_inline_script('wp-consent-api', <<<'JS'
(function () {
    function syncAnalytics() {
        var proof = null;
        try {
            if (window.Zest && typeof window.Zest.getConsentProof === 'function') proof = window.Zest.getConsentProof();
        } catch (error) {}
        var now = Date.now();
        var allowed = !!proof && proof.version === '1.0' && typeof proof.timestamp === 'number'
            && proof.timestamp > now - 365 * 86400000 && proof.timestamp <= now + 300000
            && !!proof.categories && proof.categories.analytics === true;
        window.wp_consent_type = 'optin';
        window.wp_set_consent('statistics', allowed ? 'allow' : 'deny');
        window.wp_set_consent('statistics-anonymous', allowed ? 'allow' : 'deny');
        document.dispatchEvent(new CustomEvent('wp_consent_type_defined'));
    }
    ['zest:ready', 'zest:consent', 'zest:reject', 'zest:change'].forEach(function (name) {
        document.addEventListener(name, syncAnalytics);
    });
    syncAnalytics();
}());
JS
    );
}, PHP_INT_MAX - 50);
