<?php
declare(strict_types=1);

namespace SlimStat\Services;

/**
 * GDPR Consent Management Service
 *
 * Handles GDPR consent banner functionality and cookie management
 * for SlimStat's internal banner system.
 *
 * @since 5.4.0
 */
class GDPRService
{
	/**
	 * @var array
	 */
	private $settings;

	/**
	 * @var string
	 */
	public const CONSENT_COOKIE_NAME = 'slimstat_gdpr_consent';

	/**
	 * @var int Cookie duration (1 year)
	 */
	private const COOKIE_DURATION = 365 * DAY_IN_SECONDS;

	public function __construct(array $settings)
	{
		$this->settings = $settings;
	}

	/** Gate WooCommerce before its first cookie write; read consent in the browser for cached pages. */
	public static function enqueueWooCommerceConsent(): void
	{
		if (!wp_script_is('wc-order-attribution', 'enqueued')) {
			return;
		}
		wp_add_inline_script('wc-order-attribution', <<<'JS'
(function(w,d){
 var wc=w.wc_order_attribution;
 if(!wc || !wc.params) return;
 wc.slimstatConsentAllowed=function(){
  var hasConsent=w.wp_has_consent;
  return /(?:^|;\s*)slimstat_gdpr_consent=accepted(?:;|$)/.test(d.cookie)
   && (typeof hasConsent!=='function' || hasConsent('statistics'));
 };
 wc.slimstatOriginalAllow=wc.params.allowTracking;
 wc.params.allowTracking=wc.slimstatOriginalAllow && wc.slimstatConsentAllowed();
})(window,document);
JS
		, 'before');
		wp_add_inline_script('wc-order-attribution', <<<'JS'
(function(w,d){
 var wc=w.wc_order_attribution;
 if(!wc || typeof wc.setOrderTracking!=='function' || !wc.slimstatConsentAllowed) return;
 var consent=wc.slimstatConsentAllowed, permitted=wc.slimstatOriginalAllow, requested=permitted, set=wc.setOrderTracking;
 delete wc.slimstatConsentAllowed; delete wc.slimstatOriginalAllow;
 wc.setOrderTracking=function(allow){requested=Boolean(allow);return set.call(wc, Boolean(requested && permitted && consent()));};
 d.addEventListener('slimstat_banner_consent',function(){wc.setOrderTracking(requested);});
})(window,document);
JS
		, 'after');
	}

	/**
	 * Check if SlimStat banner is enabled
	 *
	 * NOTE: this reports the `use_slimstat_banner` setting alone. A banner only actually
	 * appears when GDPR mode is on as well — see shouldRenderBanner(), which is the
	 * complete answer. Left as-is here because the consent-health REST endpoint exposes
	 * this value and narrowing it would change a published field's meaning.
	 *
	 * @return bool
	 */
	public function isBannerEnabled(): bool
	{
		return isset($this->settings['use_slimstat_banner']) &&
			   'on' === $this->settings['use_slimstat_banner'];
	}

	/**
	 * Check if user has given consent
	 *
	 * @return bool
	 */
	public function hasConsent(): bool
	{
		return isset($_COOKIE[self::CONSENT_COOKIE_NAME]) &&
			   'accepted' === sanitize_text_field(wp_unslash($_COOKIE[self::CONSENT_COOKIE_NAME]));
	}

	/**
	 * Check if user has denied consent
	 *
	 * @return bool
	 */
	public function hasDeniedConsent(): bool
	{
		return isset($_COOKIE[self::CONSENT_COOKIE_NAME]) &&
			   'denied' === sanitize_text_field(wp_unslash($_COOKIE[self::CONSENT_COOKIE_NAME]));
	}

	/**
	 * Check if user has made any consent decision
	 *
	 * @return bool
	 */
	public function hasConsentDecision(): bool
	{
		return isset($_COOKIE[self::CONSENT_COOKIE_NAME]);
	}

	/**
	 * Get current consent status
	 *
	 * @return string 'accepted', 'denied', or 'not_set'
	 */
	public function getConsentStatus(): string
	{
		if (!isset($_COOKIE[self::CONSENT_COOKIE_NAME])) {
			return 'not_set';
		}
		return sanitize_text_field(wp_unslash($_COOKIE[self::CONSENT_COOKIE_NAME]));
	}

	/**
	 * Set consent cookie
	 *
	 * @param string $consent 'accepted' or 'denied'
	 * @return bool
	 */
	public function setConsent(string $consent): bool
	{
		if (!in_array($consent, ['accepted', 'denied'], true)) {
			return false;
		}

		$cookieOptions = [
			'expires'  => time() + self::COOKIE_DURATION,
			'path'     => COOKIEPATH,
			'domain'   => COOKIE_DOMAIN,
			'secure'   => is_ssl(),
			'httponly' => false,
			'samesite' => 'Lax',
		];

		$result = setcookie(self::CONSENT_COOKIE_NAME, $consent, $cookieOptions);

		if ($result) {
			// Force set the cookie in $_COOKIE array for immediate access
			$_COOKIE[self::CONSENT_COOKIE_NAME] = $consent;
		}

		return $result;
	}

	/**
	 * Clear consent cookie
	 *
	 * @return bool
	 */
	public function clearConsent(): bool
	{
		$cookieOptions = [
			'expires'  => time() - 3600,
			'path'     => COOKIEPATH,
			'domain'   => COOKIE_DOMAIN,
			'secure'   => is_ssl(),
			'httponly' => false,
			'samesite' => 'Lax',
		];

		$result = setcookie(self::CONSENT_COOKIE_NAME, '', $cookieOptions);

		if ($result) {
			unset($_COOKIE[self::CONSENT_COOKIE_NAME]);
		}

		return $result;
	}

	/**
	 * Translate a dynamic string via WPML or Polylang if available.
	 *
	 * @param string $value The string to translate
	 * @param string $name  The string identifier
	 * @return string Translated string, or original if no translation plugin active
	 */
	private function translateString(string $value, string $name): string
	{
		// WPML and WPML-compatible plugins (including Polylang with WPML API)
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML compatibility API requires this exact external hook name.
		$translated = apply_filters('wpml_translate_single_string', $value, 'wp-slimstat', $name);
		if ($translated !== $value) {
			return $translated;
		}

		// Native Polylang fallback
		if (function_exists('pll__')) {
			return pll__($value);
		}

		return $value;
	}

	/**
	 * Whether consent controls and their stylesheet are needed on this request.
	 * Decided visitors can reopen the initially hidden banner to change their choice.
	 *
	 * @return bool
	 */
	public function shouldRenderBanner(): bool
	{
		// Both settings, not just isBannerEnabled(). The banner only ever appears when
		// GDPR mode is on too — wp-slimstat.php registers its hooks on that pair — and
		// that condition was previously spelled out independently at each call site, so
		// nothing stopped them drifting. This is the complete answer; isBannerEnabled()
		// deliberately remains the narrower one it has always been, because a REST field
		// publishes it.
		return 'on' === ($this->settings['gdpr_enabled'] ?? 'off')
			&& $this->isBannerEnabled();
	}

	/** A reusable, keyboard-accessible way to change an earlier decision. */
	public static function privacySettingsButton(): string
	{
		if ('on' !== (\wp_slimstat::$settings['gdpr_enabled'] ?? 'off') || 'on' !== (\wp_slimstat::$settings['use_slimstat_banner'] ?? 'off')) {
			return '';
		}
		return self::buttonHtml();
	}

	private static function buttonHtml(): string
	{
		return '<button type="button" class="slimstat-privacy-settings" aria-controls="slimstat-gdpr-banner" aria-expanded="false">' . esc_html(__('Privacy settings', 'wp-slimstat')) . '</button>';
	}

	/**
	 * Get consent banner HTML
	 *
	 * @return string HTML markup for the banner
	 */
	public function getBannerHtml(): string
	{
		// The same authority controls markup and the stylesheet.
		if (!$this->shouldRenderBanner()) {
			return '';
		}

		// Get banner message from settings (with fallback)
		$message = stripslashes($this->settings['opt_out_message'] ?? '');

		// Apply WPML/Polylang translation if available
		if (!empty($message)) {
			$message = $this->translateString($message, 'opt_out_message');
		}

		// If message is empty, use default message
		if (empty($message)) {
			$message = __('We would like to use analytics cookies to understand how you use this site. Accept or decline below. You can change your choice at any time using Privacy settings.', 'wp-slimstat');
		}

		// Allow only basic HTML tags for formatting while maintaining security
		$allowed_tags = [
			'p'      => [],
			'br'     => [],
			'b'      => [],
			'i'      => [],
			'strong' => [],
			'em'     => [],
			'a'      => [
				'href' => [],
			],
		];
		$message = wp_kses($message, $allowed_tags);

		// Strip links that don't point to real URLs (legacy accept/deny controls)
		// Keeps: https://..., http://..., /path, //protocol-relative
		// Strips: #, #fragment, empty, whitespace-only — preserves inner text
		$message = preg_replace_callback(
			'/<a\s[^>]*href\s*=\s*["\']([^"\']*)["\'][^>]*>(.*?)<\/a>/is',
			function ($matches) {
				$href = trim($matches[1]);
				if (preg_match('#^(https?://|/)#i', $href)) {
					return $matches[0]; // Real URL — keep the link
				}
				return $matches[2]; // Not a real URL — keep text, strip tag
			},
			$message
		);

		// Get button text from settings
		$acceptText = empty($this->settings['gdpr_accept_button_text'])
			? __('Accept', 'wp-slimstat')
			: $this->translateString($this->settings['gdpr_accept_button_text'], 'gdpr_accept_button_text');
		$denyText = empty($this->settings['gdpr_decline_button_text'])
			? __('Decline', 'wp-slimstat')
			: $this->translateString($this->settings['gdpr_decline_button_text'], 'gdpr_decline_button_text');

		$acceptButton = sprintf(
			'<button type="button" class="slimstat-gdpr-accept" data-consent="accepted">%s</button>',
			esc_html($acceptText)
		);

		$denyButton = sprintf(
			'<button type="button" class="slimstat-gdpr-deny" data-consent="denied">%s</button>',
			esc_html($denyText)
		);

		$theme_mode = $this->settings['gdpr_theme_mode'] ?? 'auto';
		$classes    = in_array( $theme_mode, ['dark', 'light'], true ) ? ' gdpr-' . esc_attr( $theme_mode ) . '-mode' : '';

		return self::buttonHtml() . sprintf(
			'<div id="slimstat-gdpr-banner" class="slimstat-gdpr-banner%s" hidden>
				<div class="slimstat-gdpr-content">
					<div class="slimstat-gdpr-message">%s <strong class="slimstat-gdpr-choice" role="status" data-accepted="%s" data-denied="%s"></strong></div>
					<div class="slimstat-gdpr-buttons">%s%s</div>
				</div>
			</div>',
			$classes,
			wp_kses_post($message),
			esc_attr(__('You previously accepted analytics cookies.', 'wp-slimstat')),
			esc_attr(__('You previously declined analytics cookies.', 'wp-slimstat')),
			$denyButton,
			$acceptButton
		);
	}
}
