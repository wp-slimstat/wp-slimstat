<?php
/** @license GPL-2.0-or-later */
namespace SlimStat\Services;

/**
 * Read-only summaries for the Settings screen: what the saved settings do, in plain words.
 *
 * Nothing here writes a setting. Fallbacks match the readers that act on each key
 * (Consent, Processor, the privacy notice), so a key missing on an upgraded site is
 * described the way it behaves, not the way a fresh install would set it.
 *
 * Each row: label, value, state ('ok', 'attention' or 'neutral'), tab and anchor to fix it.
 */
final class SettingsStatus
{
	/** Consent is required for identifiers, but no source can answer on this site. */
	public static function consentSourceMissing(array $s, bool $has_source): bool
	{
		return !$has_source && 'on' === ($s['gdpr_enabled'] ?? 'off') && ('on' === ($s['consent_strict'] ?? 'off') || \SlimStat\Utils\Consent::collectsIdentifiers($s));
	}

	/** Browser-only bridges can work without a server-side type, so ask for a test, not a tracking change. */
	private static function consentBannerUnverified(array $s, bool $has_source): bool
	{
		return $has_source && 'on' === ($s['gdpr_enabled'] ?? 'off')
			&& in_array($s['consent_integration'] ?? '', ['wp_consent_api', 'real_cookie_banner'], true)
			&& (!function_exists('wp_get_consent_type') || !\wp_get_consent_type());
	}

	/** Upgraded sites lack the key until an administrator marks the review complete. */
	public static function privacyReviewPending(array $s): bool
	{
		return 'no' !== ($s['privacy_review_notice'] ?? 'yes');
	}

	/**
	 * The privacy values a new install starts with. An upgraded site keeps what it saved and
	 * gets these only when an administrator asks for them on the Privacy tab.
	 */
	public const SAFE_PRIVACY = ['gdpr_enabled' => 'on', 'anonymize_ip' => 'on', 'set_tracker_cookie' => 'off', 'do_not_track' => 'on', 'mask_personal_data' => 'on'];

	/**
	 * Keys of SAFE_PRIVACY that behave differently on this site. Readers take anything but 'on'
	 * as off (the Settings form stores 'no'), and a missing key as the opposite of the safe value.
	 */
	public static function privacyDifferences(array $s): array
	{
		return array_keys(array_filter(self::SAFE_PRIVACY, static function ($safe, $key) use ($s) {
			return !isset($s[$key]) || ('on' === $s[$key]) !== ('on' === $safe);
		}, ARRAY_FILTER_USE_BOTH));
	}

	public static function privacyRows(array $s, bool $has_source): array
	{
		$sources = [
			'slimstat_banner'    => __('SlimStat consent banner', 'wp-slimstat'),
			'wp_consent_api'     => __('WP Consent API', 'wp-slimstat'),
			'real_cookie_banner' => __('WP Consent API', 'wp-slimstat'),
		];
		$source = (string) ($s['consent_integration'] ?? '');
		$unverified = self::consentBannerUnverified($s, $has_source);
		if ('on' !== ($s['gdpr_enabled'] ?? 'off')) {
			$consent = [__('Off: tracking does not check consent', 'wp-slimstat'), 'neutral'];
		} elseif ('on' === ($s['consent_strict'] ?? 'off') && !$has_source) {
			$consent = [__('Required for all analytics; no working consent source: no visits are counted', 'wp-slimstat'), 'attention'];
		} elseif (self::consentSourceMissing($s, $has_source)) {
			$consent = [__('Required, but no working consent source: only limited counts are collected', 'wp-slimstat'), 'attention'];
		} elseif ($unverified) {
			$consent = [__('WP Consent API is active; connect and test your consent banner', 'wp-slimstat'), 'attention'];
		} elseif ($has_source) {
			/* translators: %s: consent source name, such as SlimStat consent banner. */
			$consent = [sprintf(__('Required, through %s', 'wp-slimstat'), $sources[$source] ?? $source), 'neutral'];
		} else {
			$consent = [__('Required; no consent source, so tracking stays cookieless', 'wp-slimstat'), 'neutral'];
		}

		if ('on' === ($s['hash_ip'] ?? 'off')) {
			$ip = __('Daily hash stored instead of the IP; still a pseudonymous identifier', 'wp-slimstat');
		} elseif ('on' === ($s['anonymize_ip'] ?? 'off')) {
			$ip = __('Anonymized: the last part is removed', 'wp-slimstat');
		} else {
			$ip = __('Stored in full', 'wp-slimstat');
		}

		$provider = (string) ($s['geolocation_provider'] ?? 'disable');
		if ('disable' === $provider || '' === $provider) {
			$location = [__('Off', 'wp-slimstat'), 'third-party-libraries'];
		} else {
			$location = ['on' === ($s['geolocation_country'] ?? 'on') ? __('Country only', 'wp-slimstat') : __('City', 'wp-slimstat'), 'geolocation_country'];
		}

		return [
			self::row(__('Visitor consent', 'wp-slimstat'), $consent[0], $consent[1], 9, $unverified ? 'consent_integration' : 'gdpr_enabled'),
			self::row(__('Before consent or after decline', 'wp-slimstat'), 'on' !== ($s['gdpr_enabled'] ?? 'off')
				? __('Tracking does not wait for consent', 'wp-slimstat')
				: ('on' === ($s['consent_strict'] ?? 'off') ? __('No analytics recorded', 'wp-slimstat') : __('Limited counts may continue; review your consent requirements', 'wp-slimstat')), 'neutral', 9, 'consent_strict'),
			self::row(__('IP addresses', 'wp-slimstat'), $ip, 'neutral', 9, 'anonymize_ip'),
			self::row(__('Returning visitors', 'wp-slimstat'), 'on' === ($s['set_tracker_cookie'] ?? 'on') ? __('Recognized with a cookie', 'wp-slimstat') : __('Cookieless: estimated', 'wp-slimstat'), 'neutral', 9, 'set_tracker_cookie'),
			self::row(__('Do Not Track and GPC', 'wp-slimstat'), 'on' === ($s['do_not_track'] ?? 'off') ? __('Respected: no tracking', 'wp-slimstat') : __('Not checked', 'wp-slimstat'), 'neutral', 9, 'do_not_track'),
			self::row(__('Personal data in reports', 'wp-slimstat'), 'on' === ($s['mask_personal_data'] ?? 'off') ? __('Masked for viewers who cannot manage options', 'wp-slimstat') : __('Visible to everyone who can see reports', 'wp-slimstat'), 'neutral', 9, 'mask_personal_data'),
			self::row(__('Visitor location', 'wp-slimstat'), $location[0], 'neutral', 2, $location[1]),
			self::row(__('Retention', 'wp-slimstat'), self::retention($s), 'neutral', 9, 'auto_purge'),
			self::row(__('When the plugin is deleted', 'wp-slimstat'), 'on' === ($s['delete_data_on_uninstall'] ?? 'no') ? __('All SlimStat data is erased', 'wp-slimstat') : __('Data and settings are kept', 'wp-slimstat'), 'neutral', 6, 'delete_data_on_uninstall'),
		];
	}

	/**
	 * @param array $tracker_error slimstat_tracker_error option: [code, time] or empty.
	 */
	public static function setupRows(array $s, array $tracker_error, bool $geoip_error, bool $has_source): array
	{
		$tracking = 'on' === ($s['is_tracking'] ?? 'on');
		$code     = (int) ($tracker_error[0] ?? 0);
		if ([] === $tracker_error) {
			$tracker = [__('No errors', 'wp-slimstat'), 'ok'];
		} elseif (($code >= 300 && $code < 400) || 429 === $code) {
			$tracker = [__('Working: some pageviews were skipped on purpose', 'wp-slimstat'), 'ok'];
		} else {
			$tracker = [__('A pageview could not be recorded', 'wp-slimstat'), 'attention'];
		}

		$provider = (string) ($s['geolocation_provider'] ?? 'disable');
		if ('disable' === $provider || '' === $provider) {
			$location = [__('Off', 'wp-slimstat'), 'neutral'];
		} elseif ($geoip_error) {
			$location = [__('The location database reported an error', 'wp-slimstat'), 'attention'];
		} else {
			$location = ['on' === ($s['geolocation_country'] ?? 'on') ? __('Country only', 'wp-slimstat') : __('City', 'wp-slimstat'), 'ok'];
		}

		$unverified = self::consentBannerUnverified($s, $has_source);
		if (self::consentSourceMissing($s, $has_source)) {
			$privacy = [__('No working consent source', 'wp-slimstat'), 'attention'];
		} elseif ($unverified) {
			$privacy = [__('Check your consent banner connection', 'wp-slimstat'), 'attention'];
		} elseif (self::privacyReviewPending($s)) {
			$privacy = [__('Not reviewed yet', 'wp-slimstat'), 'attention'];
		} else {
			$privacy = [__('Reminder dismissed; consent behavior is not verified', 'wp-slimstat'), 'neutral'];
		}

		return [
			self::row(__('Tracking', 'wp-slimstat'), $tracking ? __('On', 'wp-slimstat') : __('Off: no new visits are recorded', 'wp-slimstat'), $tracking ? 'ok' : 'attention', 1, 'is_tracking'),
			self::row(__('Tracker', 'wp-slimstat'), $tracker[0], $tracker[1], 6, 'last_tracker_error'),
			self::row(__('Visitor location', 'wp-slimstat'), $location[0], $location[1], 2, 'third-party-libraries'),
			self::row(__('Privacy review', 'wp-slimstat'), $privacy[0], $privacy[1], 9, $unverified ? 'consent_integration' : ''),
		];
	}

	private static function retention(array $s): string
	{
		$days    = (int) ($s['auto_purge'] ?? 0);
		$archive = (int) ($s['archive_retention_days'] ?? 0);
		// wp_slimstat_purge() expires archives on every run, whether or not live data is purged.
		$archives = $archive > 0
			/* translators: %d: number of days. */
			? sprintf(_n('archives deleted after %d day', 'archives deleted after %d days', $archive, 'wp-slimstat'), $archive)
			: __('archives kept indefinitely', 'wp-slimstat');
		if ($days <= 0) {
			$live = __('Kept indefinitely', 'wp-slimstat');
		} elseif ('no' === ($s['auto_purge_delete'] ?? 'on')) {
			// Same test as wp_slimstat_purge(): anything but 'no' archives.
			/* translators: %d: number of days. */
			$live = sprintf(_n('Deleted after %d day', 'Deleted after %d days', $days, 'wp-slimstat'), $days);
		} else {
			/* translators: %d: number of days. */
			return sprintf(_n('Archived after %d day', 'Archived after %d days', $days, 'wp-slimstat'), $days) . '; ' . $archives;
		}
		// Disabling archiving never removes historical archive tables.
		return $live . '; ' . $archives;
	}

	private static function row(string $label, string $value, string $state, int $tab, string $anchor): array
	{
		return ['label' => $label, 'value' => $value, 'state' => $state, 'tab' => $tab, 'anchor' => $anchor];
	}
}
