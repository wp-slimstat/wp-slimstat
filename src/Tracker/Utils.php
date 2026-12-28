<?php

namespace SlimStat\Tracker;

use SlimStat\Utils\Consent;
use SlimStat\Utils\Query;

class Utils
{
	/**
	 * How often an unchanged diagnostic refreshes its stored timestamp, in seconds.
	 *
	 * These records answer two questions: *what* went wrong, and *when* it last
	 * happened. The code is what support acts on, and it is written the instant it
	 * changes. The timestamp only has to separate "still happening" from "long over",
	 * so it is refreshed at most this often.
	 *
	 * Refreshing it per occurrence is what made these options a per-request write:
	 * the second ticks over, `update_option()`'s unchanged-value short-circuit stops
	 * firing, and every rejected hit writes `wp_options`. On a bot-exposed site that
	 * is roughly a quarter of all traffic. (D30)
	 *
	 * @var int
	 */
	private const DIAGNOSTIC_REFRESH = 900;

	/**
	 * Autoload policy for the diagnostic options.
	 *
	 * `null` leaves the decision to WordPress, which autoloads them — and that is the
	 * measured right answer, against first instinct. These four records total ~240
	 * bytes in an `alloptions` blob that a tracked hit loads anyway, so reading them
	 * costs nothing while they are autoloaded, and one non-autoloaded read is a
	 * dedicated `SELECT` on a path the tracker takes on every rejected hit.
	 *
	 * De-autoloading was aimed at the `alloptions` invalidation each write causes. The
	 * throttle above already removes almost all of those writes — at most one per code
	 * per DIAGNOSTIC_REFRESH — so the invalidation is no longer worth paying a query
	 * per hit to avoid. Fixing the write frequency was the fix; moving the rows was
	 * treating the symptom, and it made the hot path slower. Measured both ways with
	 * tests/bench/hit-cost.sh. (D30)
	 *
	 * @var bool|null
	 */
	private const DIAGNOSTIC_AUTOLOAD = null;

	/**
	 * Whether a diagnostic whose identity has not changed is due a fresh timestamp.
	 *
	 * Debug mode always refreshes, so support sees a live reproduction rather than a
	 * record that could be a quarter of an hour old.
	 *
	 * @param mixed $storedTime Timestamp currently on record.
	 * @param int   $now        Reading of the SAME clock that wrote it. These records
	 *                          do not agree on one: the tracker options carry
	 *                          date_i18n('U'), which is current_time('timestamp') and
	 *                          so includes the site's GMT offset, while the GeoIP
	 *                          option carries a plain UTC time() written from a dozen
	 *                          call sites. Mixing them would measure the offset
	 *                          instead of the elapsed interval.
	 * @return bool
	 */
	private static function diagnosticIsStale($storedTime, int $now): bool
	{
		if (self::isDebugMode()) {
			return true;
		}

		return ($now - (int) $storedTime) >= self::DIAGNOSTIC_REFRESH;
	}

	/**
	 * Record an `[identity, timestamp]` diagnostic, unless it says nothing new.
	 *
	 * The single mechanism behind every tracker diagnostic record, so that "only write
	 * when the condition actually changes" is implemented once. Callers outside the
	 * tracker — notably the Pro external-database add-on, whose failure path runs on
	 * *every* request through the `slimstat_custom_wpdb` filter — must come through
	 * here rather than carrying their own copy of the write.
	 *
	 * @param string     $option   Option name.
	 * @param int|string $identity The thing that must change to be worth recording:
	 *                             an error code for the tracker, a message for the
	 *                             database add-on.
	 * @return bool Whether the record was written.
	 */
	public static function recordDiagnostic(string $option, $identity): bool
	{
		$stored = \get_option($option, []);
		// One clock reading, used for both the staleness comparison and the stored
		// value, so "compared against the same clock that wrote it" is structural.
		$now = (int) \wp_slimstat::date_i18n('U');

		// Compared as strings so an int code and a string message go through the same
		// path without a loose comparison.
		$same = !empty($stored[0]) && (string) $stored[0] === (string) $identity;

		if ($same && !self::diagnosticIsStale($stored[1] ?? 0, $now)) {
			return false;
		}

		\wp_slimstat::update_option($option, [$identity, (string) $now], self::DIAGNOSTIC_AUTOLOAD);
		return true;
	}

	public static function logError($errorCode = 0)
	{
		// Only write when there is something new to say. This used to cover the 3xx
		// exclusion band alone, which left the codes that repeat hardest — 429 from
		// the rate limiter, 500 from a failing insert — writing on every occurrence.
		//
		// Code 200 means the insert itself failed, and Processor has just written the
		// database error into the detail — clearing it there would throw that away.
		if (self::recordDiagnostic('slimstat_tracker_error', (int) $errorCode) && 200 !== (int) $errorCode) {
			self::clearErrorDetail();
		}

		do_action('slimstat_track_exit_' . abs($errorCode), \wp_slimstat::get_stat());
		return -$errorCode;
	}

	/**
	 * Store a non-fatal tracker warning without marking the last pageview as failed.
	 *
	 * @param int $warningCode Warning code defined in languages/index.php.
	 * @return void
	 */
	public static function logWarning(int $warningCode): void
	{
		self::recordDiagnostic('slimstat_tracker_warning', $warningCode);
		do_action('slimstat_track_warning_' . abs($warningCode), \wp_slimstat::get_stat());
	}

	/**
	 * Store a GeoIP-specific warning without polluting tracker failure diagnostics.
	 *
	 * @param string $message Human-readable GeoIP error.
	 * @return void
	 */
	public static function logGeoIpError(string $message): void
	{
		$message = sanitize_text_field($message);
		if ('' === $message) {
			return;
		}

		$stored      = \get_option('slimstat_geoip_error', []);
		$sameMessage = isset($stored['error']) && $stored['error'] === $message;
		// A plain UTC clock here, not date_i18n('U'): a dozen call sites across the
		// GeoIP providers write this record with time(), so the stored value has to
		// stay comparable with theirs.
		$now = time();

		if ($sameMessage && !self::diagnosticIsStale($stored['time'] ?? 0, $now)) {
			return;
		}

		\wp_slimstat::update_option('slimstat_geoip_error', [
			'time'  => $now,
			'error' => $message,
		], self::DIAGNOSTIC_AUTOLOAD);
	}

	/**
	 * Wipe a `[code, timestamp]` diagnostic record. A record that is already empty
	 * is left alone, so clean sites pay no write.
	 *
	 * @param string $option Tracker error, warning, or GeoIP error option name.
	 * @return void
	 */
	public static function clearDiagnostic(string $option): void
	{
		if (!\get_option($option, [])) {
			return;
		}

		\wp_slimstat::update_option($option, [], self::DIAGNOSTIC_AUTOLOAD);
	}

	/**
	 * Drop any stale database-error detail left by a failed insert.
	 *
	 * Separate from clearDiagnostic() because the detail is a plain string everywhere
	 * it is read, not the `[code, timestamp]` array the other records use — writing
	 * `[]` here would hand the config screen and the health endpoint the wrong type.
	 *
	 * @return void
	 */
	public static function clearErrorDetail(): void
	{
		// slimstat_tracker_error_detail is always autoloaded when written (DIAGNOSTIC_AUTOLOAD).
		// When absent from WordPress's in-memory alloptions cache on a healthy site, skip
		// get_option() to avoid a live wp_options SELECT on every successful pageview hit.
		if (isset($GLOBALS['wp_object_cache']) && is_object($GLOBALS['wp_object_cache']) && function_exists('wp_cache_get')) {
			$alloptions = \wp_cache_get('alloptions', 'options');
			if (is_array($alloptions) && !empty($alloptions) && !array_key_exists('slimstat_tracker_error_detail', $alloptions)) {
				return;
			}
		}

		if ('' !== (string) \get_option('slimstat_tracker_error_detail', '')) {
			\wp_slimstat::update_option('slimstat_tracker_error_detail', '', self::DIAGNOSTIC_AUTOLOAD);
		}
	}

	/**
	 * Record why a write stored nothing, for the admin diagnostic.
	 *
	 * The counterpart to clearErrorDetail(), so both ends of this option have one owner and
	 * the same autoload flag.
	 *
	 * Writes only on CHANGE. When this fires it usually fires systemically — a user-added
	 * unique index refuses every repeat hit — so an unconditional update_option() would be
	 * a wp_options write and an alloptions invalidation on every anonymous pageview, which
	 * is the exact cost the tracker budget exists to hold at zero.
	 */
	public static function recordErrorDetail(string $detail): void
	{
		$detail = \sanitize_text_field($detail);

		if ($detail !== (string) \get_option('slimstat_tracker_error_detail', '')) {
			\wp_slimstat::update_option('slimstat_tracker_error_detail', $detail, self::DIAGNOSTIC_AUTOLOAD);
		}
	}

	/**
	 * Resolve a tracker code to a human-readable label when translations are loaded.
	 *
	 * @param int|null $code Tracker error or warning code.
	 * @return string
	 */
	public static function getTrackerCodeLabel(?int $code): string
	{
		if ($code === null || !class_exists('\wp_slimstat_i18n')) {
			return '';
		}

		\wp_slimstat_i18n::init_dynamic_strings();

		$lookupKey = 'e-' . $code;
		$rawLabel = \wp_slimstat_i18n::get_string($lookupKey);

		return ($rawLabel !== $lookupKey && $rawLabel !== '') ? $rawLabel : '';
	}

	/**
	 * Check if tracker debug mode is active.
	 *
	 * @return bool
	 */
	public static function isDebugMode(): bool
	{
		return (defined('WP_DEBUG') && WP_DEBUG)
			|| ('on' === (\wp_slimstat::$settings['slimstat_debug'] ?? 'off'));
	}

	/**
	 * Send debug response headers for tracking requests.
	 * Only emits when debug mode is active.
	 *
	 * @param string    $transport The transport method (rest, ajax, adblock_bypass).
	 * @param string|int $result   The tracking result.
	 */
	public static function sendTrackingHeaders(string $transport, $result): void
	{
		if (!self::isDebugMode() || headers_sent()) {
			return;
		}

		// $result may be a checksummed string like "123.<hmac>" — extract numeric prefix
		$numericResult = is_string($result) && strpos($result, '.') !== false
			? strstr($result, '.', true)
			: $result;
		$code = is_numeric($numericResult) ? (int) $numericResult : 0;
		header('X-SlimStat-Transport: ' . sanitize_text_field($transport));
		header('X-SlimStat-Outcome: ' . ($code > 0 ? 'success' : 'error'));

		if ($code <= 0) {
			header('X-SlimStat-Error-Code: ' . intval($code));
		}
	}

	/**
	 * The key both cookie checksum schemes are computed with.
	 *
	 * One resolver. There were four copies of this resolution and two had drifted: the
	 * legacy md5 branch below, and Tracker::_get_value_with_checksum(), which had no
	 * AUTH_KEY fallback at all. Both read `settings['secret']` raw, so an empty secret
	 * left them keyed on `md5($value . '')` — publicly computable, and enough to claim
	 * any visit id. What that grants is not read-only: Processor keys its UPDATE on
	 * visit_id AND ip across the session window, so a forged cookie widens a write.
	 *
	 * No shipped install reaches that state — init_options() mints a random secret on
	 * every invocation, so the stored value is never empty in the tree — which is why
	 * this was latent rather than live.
	 *
	 * NOT the same question as Session::getSecureKey() or IPHashProvider's key, and
	 * they must not be merged. Those derive a PSEUDONYMISATION key and fall back to
	 * per-call randomness; sign/verify needs a key that is stable across requests, and
	 * a random one would invalidate every cookie on the next hit. Conversely this
	 * resolver accepts whatever is in the options row, which those reject on purpose.
	 */
	private static function resolveSecret(): string
	{
		$secret = \wp_slimstat::$settings['secret'] ?? '';

		if (empty($secret)) {
			$secret = defined('AUTH_KEY') ? AUTH_KEY : 'slimstat_default_key';
		}

		return $secret;
	}

	/** Signing domains. A token signed for one domain never verifies in another. */
	public const DOMAIN_VISIT    = 'visit';
	public const DOMAIN_PAGEVIEW = 'pageview';
	public const DOMAIN_CONTENT  = 'content';

	/**
	 * Sign a value. With a domain the HMAC covers "domain|value", so a signature issued
	 * for a visit id can never be replayed as a pageview id with the same number. An
	 * empty domain keeps the original bare-value signature for add-ons.
	 */
	public static function getValueWithChecksum($value = 0, string $domain = '')
	{
		$message = '' === $domain ? (string) $value : $domain . '|' . $value;

		return $value . '.' . hash_hmac('sha256', $message, self::resolveSecret());
	}

	public static function getValueWithoutChecksum($valueWithChecksum = '', string $domain = '')
	{
		if (!is_scalar($valueWithChecksum)) {
			return false;
		}

		$valueWithChecksum = (string) $valueWithChecksum;
		$parts = explode('.', $valueWithChecksum);
		if (count($parts) !== 2) {
			return false;
		}
		[$value, $checksum] = $parts;
		$secret = self::resolveSecret();

		$message = '' === $domain ? $value : $domain . '|' . $value;
		if (hash_equals(hash_hmac('sha256', $message, $secret), $checksum)) {
			return $value;
		}

		// Tokens minted before domains existed (visit cookies, cached pages' content info)
		// carry a bare-value signature. Accept them for those two domains only. A pageview
		// id is never accepted this way: a bare signature is exactly what a visit cookie
		// hands out for any integer, so honouring it would let anyone claim another row.
		$legacyAllowed = '' === $domain || self::DOMAIN_VISIT === $domain || self::DOMAIN_CONTENT === $domain;
		if (!$legacyAllowed) {
			return false;
		}

		if ('' !== $domain && hash_equals(hash_hmac('sha256', (string) $value, $secret), $checksum)) {
			return $value;
		}

		// Legacy md5 scheme, keyed through the same resolver. It covers cookies from
		// before v5.4.2, so retiring it is not simply a matter of waiting out an upgrade
		// window. Sunset tracked as W7.
		if (hash_equals(md5($value . $secret), $checksum)) {
			return $value;
		}

		return false;
	}

	/** Remove explicitly configured query keys without decoding or rebuilding other values. */
	public static function normalizeResourceParameters(string $resource): string
	{
		$configured = trim((string) (\wp_slimstat::$settings['ignore_resource_parameters'] ?? ''));
		if ('' === $configured || false === strpos($resource, '?')) {
			return $resource;
		}
		$ignored = array_fill_keys(preg_split('/[\s,]+/', $configured, -1, PREG_SPLIT_NO_EMPTY), true);
		$parts = explode('#', $resource, 2);
		$fragment = isset($parts[1]) ? '#' . $parts[1] : '';
		$url = explode('?', $parts[0], 2);
		if (!isset($url[1])) {
			return $resource;
		}
		$kept = [];
		foreach (explode('&', $url[1]) as $parameter) {
			$key = urldecode(explode('=', $parameter, 2)[0]);
			if (!isset($ignored[$key])) {
				$kept[] = $parameter;
			}
		}
		$query = implode('&', $kept);
		return $url[0] . ('' === $query ? '' : '?' . $query) . $fragment;
	}

	public static function isBlacklisted($needles = [], $haystackString = '')
	{
		if (!is_array($needles)) {
			$needles = [$needles];
		}

		foreach (is_array($haystackString) ? $haystackString : \wp_slimstat::string_to_array($haystackString) as $item) {
			$pattern = str_replace(['\\*', '\\!'], ['(.*)', '.'], preg_quote($item, '@'));

			foreach ($needles as $needle) {
				if (preg_match(sprintf('@^%s$@i', $pattern), $needle)) {
					return true;
				}
			}
		}

		return false;
	}

	public static function isNewVisitor($fingerprint = '')
	{
		if ('on' == (\wp_slimstat::$settings['hash_ip'] ?? 'off')) {
			return false;
		}

		if ('on' == \wp_slimstat::$settings['anonymize_ip']) {
			return false;
		}

		// Optional wp_stats_fingerprint_idx is dropped when db_indexes is disabled; skip
		// the hot-path existence lookup rather than scanning the entire slim_stats table.
		if ('no' === (\wp_slimstat::$settings['db_indexes'] ?? 'on')) {
			return false;
		}

		// An existence probe, so the cost cannot grow with a visitor's history. This
		// counted every row the visitor had ever generated in order to learn whether
		// they had generated any, on every follow-up event. (D43)
		//
		// Not cached, deliberately: the builder's cache key hashes the prepared SQL,
		// which carries the fingerprint, so caching this wrote two wp_options rows per
		// distinct visitor from the tracking path — measured at 5 queries on a miss to
		// avoid a single 0.06 ms index lookup.
		$table = $GLOBALS['wpdb']->prefix . 'slim_stats';

		return !Query::select('id')
			->from($table)
			->where('fingerprint', '=', $fingerprint)
			->exists();
	}

	public static function dtrPton($ip)
	{
		if (empty($ip)) {
			return '';
		}

		$unpacked = false;

		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
			$unpacked = unpack('A4', inet_pton($ip));
		} elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) && defined('AF_INET6')) {
			$unpacked = unpack('A16', inet_pton($ip));
		}

		$binaryIp = '';
		if ([] !== $unpacked && false !== $unpacked) {
			$unpacked = str_split($unpacked[1]);
			foreach ($unpacked as $char) {
				$binaryIp .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
			}
		}

		return $binaryIp;
	}

	public static function getMaskLength($ip)
	{
		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
			return 32;
		} elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
			return 128;
		}

		return false;
	}

	public static function base64UrlEncode($input = '')
	{
		return strtr(base64_encode($input), '+/=', '._-');
	}

	public static function base64UrlDecode($input = '')
	{
		return wp_strip_all_tags(trim(base64_decode(strtr($input, '._-', '+/='))));
	}

	public static function getRemoteIp()
	{
		$ipArray = ['', ''];

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Input shape is checked before unslashing and context-specific sanitization below.
		$remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '';
		$remoteAddr = is_string($remoteAddr) ? sanitize_text_field(wp_unslash($remoteAddr)) : '';
		if (false !== filter_var($remoteAddr, FILTER_VALIDATE_IP)) {
			$ipArray[0] = $remoteAddr;
		}

		// Never trust a client-supplied forwarding header on a direct connection.
		// Other proxies can restore REMOTE_ADDR at the server, or explicitly opt in
		// below. Walk X-Forwarded-For from the nearest hop, stopping at an untrusted one.
		$cfIp = self::getCfClientIp();
		if ($cfIp && $cfIp !== $remoteAddr) {
			$ipArray[1] = $cfIp;
		} elseif (self::trustedProxy($remoteAddr)) {
			$forwarded = isset($_SERVER['HTTP_X_FORWARDED_FOR']) && is_string($_SERVER['HTTP_X_FORWARDED_FOR'])
				? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_FORWARDED_FOR'])) : '';
			foreach (array_reverse(explode(',', $forwarded)) as $candidate) {
				$candidate = trim($candidate);
				if (!filter_var($candidate, FILTER_VALIDATE_IP)) { break; }
				$ipArray[1] = $candidate;
				if (!self::trustedProxy($candidate)) { break; }
			}
		}

		return apply_filters('slimstat_filter_ip_address', $ipArray);
	}

	/**
	 * Returns the client IP only when the connecting peer is a Cloudflare edge.
	 *
	 * @return string|null Validated IP address, or null if not a CF request.
	 */
	public static function getCfClientIp(): ?string
	{
		if (!self::isCloudflareRequest() || empty($_SERVER['HTTP_CF_CONNECTING_IP']) || !is_string($_SERVER['HTTP_CF_CONNECTING_IP'])) {
			return null;
		}

		$cfIp = filter_var(
			sanitize_text_field(wp_unslash($_SERVER['HTTP_CF_CONNECTING_IP'])),
			FILTER_VALIDATE_IP
		);

		return $cfIp ?: null;
	}

	/** Explicit trust for a site's own forwarding proxies; never inferred from headers. */
	private static function trustedProxy(string $ip): bool
	{
		return false !== filter_var($ip, FILTER_VALIDATE_IP) && true === apply_filters('slimstat_trusted_proxy', false, $ip);
	}

	/** Cloudflare's published edge networks: https://www.cloudflare.com/ips/ */
	public static function isCloudflareRequest(): bool
	{
		$peer = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
		if (empty($_SERVER['HTTP_CF_RAY']) || !filter_var($peer, FILTER_VALIDATE_IP)) { return false; }
		$networks = array('173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
			'190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14',
			'172.64.0.0/13', '131.0.72.0/22', '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32');
		$packed = inet_pton($peer);
		foreach ($networks as $network) {
			[$address, $bits] = explode('/', $network);
			$base = inet_pton($address);
			$bytes = intdiv((int) $bits, 8);
			$remainder = (int) $bits % 8;
			if (strlen($packed) === strlen($base) && substr($packed, 0, $bytes) === substr($base, 0, $bytes)
				&& (!$remainder || (ord($packed[$bytes]) >> (8 - $remainder)) === (ord($base[$bytes]) >> (8 - $remainder)))) {
				return true;
			}
		}
		return false;
	}

	public static function getLanguage()
	{
		if (isset($_SERVER['HTTP_ACCEPT_LANGUAGE'])) {
			$acceptLanguage = sanitize_text_field(wp_unslash($_SERVER['HTTP_ACCEPT_LANGUAGE']));
			preg_match('/([^,;]*)/', $acceptLanguage, $arrayLanguages);
			return str_replace('_', '-', strtolower($arrayLanguages[0]));
		}

		return '';
	}

	public static function getSearchTerms($url = '')
	{
		if (empty($url) || !is_string($url) || false === strpos($url, '?')) {
			return '';
		}

		$parsed_url = wp_parse_url($url);
		if (empty($parsed_url) || empty($parsed_url['host']) || empty($parsed_url['query'])) {
			return '';
		}

		static $search_engines = null;
		if (null === $search_engines) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin file, WP_Filesystem not needed
			$raw            = @file_get_contents(SLIMSTAT_ANALYTICS_DIR . 'admin/assets/data/matomo-searchengine.json');
			$decoded        = is_string($raw) ? json_decode($raw, true) : null;
			$search_engines = is_array($decoded) ? $decoded : [];
		}

		if (empty($search_engines)) {
			return '';
		}

		$searchterms = '';
		$sek         = \wp_slimstat::get_lossy_url($parsed_url['host']);
		if (!empty($search_engines[$sek])) {
			$params = !empty($search_engines[$sek]['params']) ? $search_engines[$sek]['params'] : ['q'];

			foreach ($params as $param) {
				$searchterms = self::getParamFromQueryString($parsed_url['query'], $param);
				if (!empty($searchterms)) {
					break;
				}
			}

			if (!empty($searchterms) && (!empty($search_engines['charsets']) && function_exists('iconv'))) {
				$charset = $search_engines['charsets'][0];
				if (count($search_engines['charsets']) > 1 && function_exists('mb_detect_encoding')) {
					$charset = mb_detect_encoding($searchterms, $search_engines['charsets']);
					if (false === $charset) {
						$charset = $search_engines['charsets'][0];
					}
				}

				$new_searchterms = @iconv($charset, 'UTF-8//IGNORE', $searchterms);
				if (!('' === $new_searchterms || '0' === $new_searchterms || false === $new_searchterms)) {
					$searchterms = $new_searchterms;
				}
			}
		} else {
			foreach (['ask', 'k', 'q', 'qs', 'qt', 'query', 's', 'string'] as $param) {
				$searchterms = self::getParamFromQueryString($parsed_url['query'], $param);
				if (!empty($searchterms)) {
					break;
				}
			}
		}

		$searchterms = sanitize_text_field($searchterms);
		return self::truncateChars($searchterms, 255);
	}

	/**
	 * Truncate a UTF-8 string to at most $maxChars characters without splitting multibyte sequences.
	 */
	public static function truncateChars(string $value, int $maxChars): string
	{
		if ($maxChars <= 0 || '' === $value) {
			return '';
		}

		// Every UTF-8 character is at least 1 byte, so <= $maxChars bytes is guaranteed <= $maxChars chars.
		if (strlen($value) <= $maxChars) {
			return $value;
		}

		if (function_exists('mb_substr')) {
			return mb_substr($value, 0, $maxChars, 'UTF-8');
		}

		return self::truncateUtf8Fallback($value, $maxChars);
	}

	/**
	 * Character-safe UTF-8 prefix fallback when the mbstring extension is unavailable.
	 */
	public static function truncateUtf8Fallback(string $value, int $maxChars): string
	{
		if ($maxChars <= 0 || '' === $value) {
			return '';
		}

		if (1 === @preg_match('/\A.{0,' . $maxChars . '}/us', $value, $matches)) {
			return $matches[0];
		}

		// Invalid UTF-8 input: cut by bytes and strip any incomplete trailing UTF-8 sequence.
		$cut = substr($value, 0, $maxChars);
		return (string) preg_replace('/[\xC0-\xFF][\x80-\xBF]*\z|[\x80-\xBF]+\z/', '', $cut);
	}

	public static function getParamFromQueryString($query = '', $parameter = '')
	{
		if (empty($query)) {
			return '';
		}

		@parse_str($query, $values);
		return empty($values[$parameter]) ? '' : $values[$parameter];
	}

	public static function getContentInfo()
	{
		$content_info = ['content_type' => ''];
		if (is_404()) {
			$content_info['content_type'] = '404';
		} elseif (is_single()) {
			if (($post_type = get_post_type()) != 'post') {
				$post_type = 'cpt:' . $post_type;
			}

			$content_info['content_type'] = $post_type;
			$category_ids                 = [];
			foreach (get_object_taxonomies($GLOBALS['post']) as $taxonomy) {
				$terms = get_the_terms($GLOBALS['post']->ID, $taxonomy);
				if (is_array($terms)) {
					foreach ($terms as $term) {
						$category_ids[] = $term->term_id;
					}

					$content_info['category'] = implode(',', $category_ids);
				}
			}

			$content_info['content_id'] = $GLOBALS['post']->ID;
		} elseif (is_page()) {
			$content_info['content_type'] = 'page';
			$content_info['content_id']   = $GLOBALS['post']->ID;
		} elseif (is_attachment()) {
			$content_info['content_type'] = 'cpt:attachment';
		} elseif (is_singular()) {
			$content_info['content_type'] = 'singular';
		} elseif (is_post_type_archive()) {
			$content_info['content_type'] = 'post_type_archive';
		} elseif (is_tag()) {
			$content_info['content_type'] = 'tag';
			$list_tags                    = get_the_tags();
			if (is_array($list_tags)) {
				$tag_info = array_pop($list_tags);
				if (!empty($tag_info)) {
					$content_info['category'] = $tag_info->term_id;
				}
			}
		} elseif (is_tax()) {
			$content_info['content_type'] = 'taxonomy';
		} elseif (is_category()) {
			$content_info['content_type'] = 'category';
			$list_categories              = get_the_category();
			if (is_array($list_categories)) {
				$cat_info = array_pop($list_categories);
				if (!empty($cat_info)) {
					$content_info['category'] = $cat_info->term_id;
				}
			}
		} elseif (is_date()) {
			$content_info['content_type'] = 'date';
		} elseif (is_author()) {
			$content_info['content_type'] = 'author';
		} elseif (is_archive()) {
			$content_info['content_type'] = 'archive';
		} elseif (is_search()) {
			$content_info['content_type'] = 'search';
		} elseif (is_feed()) {
			$content_info['content_type'] = 'feed';
		} elseif (is_home() || is_front_page()) {
			$content_info['content_type'] = 'home';
		} elseif (!empty($GLOBALS['pagenow']) && 'wp-login.php' == $GLOBALS['pagenow']) {
			$content_info['content_type'] = 'login';
		} elseif (!empty($GLOBALS['pagenow']) && 'wp-register.php' == $GLOBALS['pagenow']) {
			$content_info['content_type'] = 'registration';
		} elseif (is_admin() && (!defined('DOING_AJAX') || !DOING_AJAX)) {
			$content_info['content_type'] = 'admin';
		}

		if (is_paged()) {
			$content_info['content_type'] .= ':paged';
		}

		if (is_singular()) {
			$author = get_the_author_meta('user_login', $GLOBALS['post']->post_author);
			if (!empty($author)) {
				$content_info['author'] = $author;
			}
		}

		return $content_info;
	}

	public static function getClientInfo($dataJs = [], $stat = [])
	{
		if (!empty($dataJs['bw'])) {
			$stat['resolution'] = wp_strip_all_tags(trim($dataJs['bw'] . 'x' . $dataJs['bh']));
		}

		if (!empty($dataJs['sw'])) {
			$stat['screen_width'] = intval($dataJs['sw']);
		}

		if (!empty($dataJs['sh'])) {
			$stat['screen_height'] = intval($dataJs['sh']);
		}

		if (!empty($dataJs['sl']) && $dataJs['sl'] > 0 && $dataJs['sl'] < 60000) {
			$stat['server_latency'] = intval($dataJs['sl']);
		}

		if (!empty($dataJs['pp']) && $dataJs['pp'] > 0 && $dataJs['pp'] < 60000) {
			$stat['page_performance'] = intval($dataJs['pp']);
		}

		if (!empty($dataJs['fh']) && 'on' != \wp_slimstat::$settings['anonymize_ip']) {
			// Store fingerprint in two cases:
			// 1. When PII is allowed (normal tracking with consent)
			// 2. When Anonymous Tracking Mode is enabled (for session detection without cookies)
			//    This allows tracking the same user across pages without cookies
			try {
				$isAnonymousTracking = ('on' === (\wp_slimstat::$settings['anonymous_tracking'] ?? 'off'));
				$piiAllowed = Consent::piiAllowed();

				if ($piiAllowed || $isAnonymousTracking) {
					// Guard against array injection (e.g. fh[]=...) from untrusted input
					$rawFh = is_scalar($dataJs['fh']) ? (string) $dataJs['fh'] : '';
					$fingerprint = preg_replace('/[^a-zA-Z0-9\-_]/', '', $rawFh);
					if (strlen($fingerprint) > 256) {
						$fingerprint = substr($fingerprint, 0, 256);
					}
					$stat['fingerprint'] = sanitize_text_field($fingerprint);
				}
			} catch (\Throwable $e) {
				// Fingerprint not stored when consent check fails (GDPR-safe default)
			}
		}

		if (!empty($dataJs['tz'])) {
			$stat['tz_offset'] = intval($dataJs['tz']);
		}

		return $stat;
	}
}
