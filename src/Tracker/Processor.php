<?php

namespace SlimStat\Tracker;

use SlimStat\Utils\Query;
use SlimStat\Services\Browscap;
use SlimStat\Services\Privacy;
use SlimStat\Services\Geolocation\GeolocationService;
use SlimStat\Providers\IPHashProvider;
use SlimStat\Utils\Consent;
use SlimStat\Utils\OptionClaim;

class Processor
{
    /** Single-flight claim for the tracking path's schema repair. */
    private const REPAIR_CLAIM_OPTION = 'slimstat_schema_repair_claim';

    /** Seconds before another repair may be attempted. */
    private const REPAIR_COOLDOWN = 300;

    /**
     * Schemes accepted for the stored referer. Anything else is treated as an XSS
     * attempt and dropped. Used both as the protocols allow-list for esc_url_raw()
     * at ingestion (Ajax::sanitizeReferer + the HTTP_REFERER fallback below) and by
     * the post-storage scheme check in process(), so the list never drifts. `android-app`
     * is included so Google Discover / Android-app referers survive. See #306.
     */
    public const REFERER_ALLOWED_SCHEMES = ['http', 'https', 'android-app'];

	/** Shared by pageview tracking and commerce attribution. */
	public static function is_prefetch(): bool {
		foreach ( array( 'HTTP_SEC_PURPOSE', 'HTTP_PURPOSE', 'HTTP_X_MOZ', 'HTTP_X_PURPOSE' ) as $header ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Type-checked header is matched against fixed tokens only; never stored or rendered.
			$value = $_SERVER[ $header ] ?? '';
			$token = 'HTTP_X_PURPOSE' === $header ? 'preview' : 'prefetch';
			if ( is_string( $value ) && preg_match( '/(?:^|[;,\s])' . $token . '(?=$|[;,\s])/i', $value ) ) {
				return true;
			}
		}
		return false;
	}

	/** Server mode cannot observe whether a speculative document is later consumed. */
	public static function should_ignore_prefetch(): bool {
		if ( 'on' !== ( \wp_slimstat::$settings['ignore_prefetch'] ?? 'on' ) || ! self::is_prefetch() ) {
			return false;
		}
		if ( 'on' === ( \wp_slimstat::$settings['javascript_mode'] ?? 'on' ) ) {
			return true;
		}
		// Missing Fetch Metadata is not evidence that a modern prefetch will go unused.
		foreach ( array( 'HTTP_SEC_PURPOSE', 'HTTP_PURPOSE' ) as $header ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Fixed-token comparison only; never stored or rendered.
			$value = $_SERVER[ $header ] ?? '';
			if ( is_string( $value ) && preg_match( '/(?:^|[;,\s])prefetch(?=$|[;,\s])/i', $value ) ) {
				return false;
			}
		}
		return true;
	}

    /** Shared exclusion check for pageviews and consented commerce events. */
    public static function isIpExcluded(string $ip, string $otherIp): bool
    {
        foreach (\wp_slimstat::string_to_array(\wp_slimstat::$settings['ignore_ip']) as $ipRange) {
            $ipToIgnore = $ipRange;
            if (false !== strpos($ipToIgnore, '/')) {
                [$ipToIgnore, $cidr_mask] = explode('/', trim($ipToIgnore));
            } else {
                $cidr_mask = Utils::getMaskLength($ipToIgnore);
            }

            $longMaskedToIgnore  = substr(Utils::dtrPton($ipToIgnore), 0, $cidr_mask);
            $longMaskedUserIp    = substr(Utils::dtrPton($ip), 0, $cidr_mask);
            $longMaskedUserOther = substr(Utils::dtrPton($otherIp), 0, $cidr_mask);
            if ($longMaskedUserIp === $longMaskedToIgnore || $longMaskedUserOther === $longMaskedToIgnore) {
                return true;
            }
        }
        return false;
    }

    /** A request URI as stored in `resource`: decoded, sanitised, non-ASCII bytes as lowercase %xx. */
    public static function sanitizeResource(string $uri): string
    {
        // A plus is literal in a URL path; only query values use form decoding.
        $parts = explode('?', $uri, 2);
        $decoded = rawurldecode($parts[0]) . (isset($parts[1]) ? '?' . urldecode($parts[1]) : '');
        return (string) preg_replace_callback('/[^\x20-\x7E]/', static function ($m) {
            return '%' . bin2hex($m[0]);
        }, sanitize_text_field($decoded));
    }

    /**
     * Check if the current WordPress user should be excluded from tracking.
     *
     * Uses wp_get_current_user() defensively to ensure the user object is fully
     * resolved, even in edge-case environments where $GLOBALS['current_user']
     * may not be initialized by the 'wp' hook (e.g., object caching plugins,
     * multisite, or custom authentication flows).
     *
     * Returns null when the user is not excluded (or not logged in).
     * Returns the WP_User object when excluded, so callers can reuse
     * the resolved user without calling wp_get_current_user() again.
     *
     * @since 5.4.5
     * @return \WP_User|object|null The excluded user, or null if not excluded.
     */
    public static function getExcludedUser()
    {
        $user = function_exists('wp_get_current_user') ? wp_get_current_user() : null;

        if (empty($user) || empty($user->ID)) {
            return null;
        }

        // Check "Exclude all WP Users" toggle
        if ('on' == \wp_slimstat::$settings['ignore_wp_users']) {
            return $user;
        }

        // Check role/capability blacklist — matches both role slugs (e.g. "editor")
        // and capability keys (e.g. "manage_options", "edit_posts") so admins can
        // exclude users by either mechanism via the ignore_capabilities setting.
        $capSetting = \wp_slimstat::$settings['ignore_capabilities'] ?? '';
        if (!empty($capSetting)) {
            if (!empty($user->roles)) {
                foreach ($user->roles as $role) {
                    if (Utils::isBlacklisted($role, $capSetting)) {
                        return $user;
                    }
                }
            }

            if (!empty($user->allcaps) && is_array($user->allcaps)) {
                foreach ($user->allcaps as $cap => $granted) {
                    if ($granted && Utils::isBlacklisted($cap, $capSetting)) {
                        return $user;
                    }
                }
            }
        }

        // Check username blacklist
        if (!empty(\wp_slimstat::$settings['ignore_users'])
            && !empty($user->data->user_login)
            && Utils::isBlacklisted($user->data->user_login, \wp_slimstat::$settings['ignore_users'])) {
            return $user;
        }

        return null;
    }

    /**
     * @deprecated Use getExcludedUser() !== null instead.
     */
    public static function isUserExcluded(): bool
    {
        return self::getExcludedUser() !== null;
    }

    public static function process()
    {
        // Consent gate: delegate to external CMPs via filter; SlimStat does not manage consent.
        if (!Consent::canTrack()) {
            return Utils::logError(301);
        }

        // Get current stat with validation
        $stat = \wp_slimstat::get_stat();

        // now(), not date_i18n('U'), and this is a CLARITY change rather than a behavioural one.
        // Measured: core's date_i18n() short-circuits 'U' and returns current_time('timestamp'),
        // an int already — so now()'s cast is an identity here, and every downstream use
        // (`$stat['dt'] - $session_duration`, the `%d` in prepare(), the INT column) is unaffected
        // either way. An earlier version of this comment claimed date_i18n() "returns a STRING"
        // and that setProcessingTimestamp() "declares int|null"; neither is true, and both were
        // written from reading the call rather than from running it.
        //
        // What stands is that now() is the documented call for this — "the current timestamp in
        // the same format stored in the dt column" — and that it carries the type where
        // date_i18n()'s is conditional on the format string.
        $stat['dt'] = \wp_slimstat::now();
        if (empty($stat['notes'])) {
            $stat['notes'] = [];
        }

        // Set processing timestamp for Query builder caching (avoids race conditions at midnight)
        Query::setProcessingTimestamp($stat['dt']);

        $stat = apply_filters('slimstat_filter_pageview_stat_init', $stat);
        if ($stat === [] || empty($stat['dt'])) {
            // Clear processing timestamp context if processing is aborted
            Query::setProcessingTimestamp(null);
            return Utils::logError(302);
        }

        unset($stat['id']);

        // Remove legacy cookie-based opt-in/opt-out handling. CMPs should control tracking via hooks.

        [$stat['ip'], $stat['other_ip']] = Utils::getRemoteIp();
        if (empty($stat['ip']) || '0.0.0.0' == $stat['ip']) {
            Query::setProcessingTimestamp(null);
            return Utils::logError(202);
        }

        if (self::isIpExcluded($stat['ip'], $stat['other_ip'])) {
            Query::setProcessingTimestamp(null);
            return Utils::logError(304);
        }

        // Store original IP for GeoIP lookup (before hashing)
        $originalIpForGeo = !empty($stat['other_ip']) ? $stat['other_ip'] : $stat['ip'];

        // Only a verified Cloudflare edge may supply the visitor address.
        $cfIp = Utils::getCfClientIp();
        if ($cfIp) {
            $originalIpForGeo = $cfIp;
        }

        // Store original IP before processing (needed for consent upgrade lookup)
        $originalIpBeforeProcessing = $stat['ip'];
        $originalOtherIpBeforeProcessing = $stat['other_ip'] ?? '';

        // Check if this is a consent upgrade request (needed for session management)
        $data_js = \wp_slimstat::get_data_js();
        $isConsentUpgrade = !empty($data_js['consent_upgrade']) && '1' === $data_js['consent_upgrade'];

        // Determine if PII is allowed based on cookie and CMP consent
        // This ensures that after consent is granted, subsequent requests (without consent_upgrade=1)
        // still use full IP instead of hashing
        // Pass $isConsentUpgrade to piiAllowed so it knows this is an explicit consent signal
        // But also check if PII is already allowed via cookie/CMP (for subsequent requests)
        $piiAllowedForIp = Consent::piiAllowed($isConsentUpgrade);

        // Process IP address with anonymization and hashing (for GDPR compliance)
        // Pass explicit consent flag: true if this is a consent upgrade request OR if PII is already allowed via cookie/CMP
        // This ensures IP is not hashed in subsequent requests after consent is granted
        $explicitConsentForIp = $isConsentUpgrade || $piiAllowedForIp;
        $stat = IPHashProvider::processIp($stat, $explicitConsentForIp);

        if (!isset($stat['resource'])) {
            $stat['resource'] = \wp_slimstat::get_request_uri();
        }

        // Capture campaign values BEFORE legacy URL decoding changes encoded delimiters.
        $acquisitionParams = Acquisition::parameters((string) $stat['resource']);
        $stat['resource'] = self::sanitizeResource((string) $stat['resource']);
        $parsed_url = wp_parse_url($stat['resource']);
        if (!$parsed_url) {
            Query::setProcessingTimestamp(null);
            return Utils::logError(203);
        }


        $stat['resource'] = $parsed_url['path'] . (empty($parsed_url['query']) ? '' : '?' . $parsed_url['query']) . (empty($parsed_url['fragment']) ? '' : '#' . $parsed_url['fragment']);
        if (!empty(\wp_slimstat::$settings['ignore_resources']) && Utils::isBlacklisted($stat['resource'], \wp_slimstat::$settings['ignore_resources'])) {
            Query::setProcessingTimestamp(null);
            return Utils::logError(305);
        }
        // Acquisition was extracted above; exclusions still see the original resource.
        $stat['resource'] = Utils::normalizeResourceParameters($stat['resource']);

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Input shape is checked before unslashing and context-specific sanitization below.
        $http_referer = $_SERVER['HTTP_REFERER'] ?? '';
        // Ajax explicitly supplies an empty referrer for direct visits. Its HTTP header
        // identifies the tracked page, not that page's source; only fall back when absent.
        if (!isset($stat['referer']) && is_string($http_referer) && '' !== $http_referer) {
            // esc_url_raw() with android-app added to the allow-list: app-scheme referers
            // (android-app://com.google.android.googlequicksearchbox/, Google Discover) survive,
            // disallowed schemes (javascript:, data:) are emptied at the boundary, and — unlike
            // sanitize_text_field — percent-encoded query octets are preserved so getSearchTerms()
            // below can still decode non-Latin / spaced search terms. See #306.
            $stat['referer'] = esc_url_raw(wp_unslash($http_referer), self::REFERER_ALLOWED_SCHEMES);
        }


        $acquisitionReferer = $stat['referer'] ?? '';
        if (!empty($stat['referer'])) {
            $parsed_url = wp_parse_url($stat['referer'] ?? '');
            if (!$parsed_url) {
                Query::setProcessingTimestamp(null);
                return Utils::logError(201);
            }

            if (isset($parsed_url['scheme']) && ('' !== $parsed_url['scheme'] && '0' !== $parsed_url['scheme']) && !in_array(strtolower($parsed_url['scheme']), self::REFERER_ALLOWED_SCHEMES)) {
                /* translators: %s: referring URL rejected as an attempted XSS injection. */
                $stat['notes'][] = sprintf(__('Attempted XSS Injection: %s', 'wp-slimstat'), $stat['referer']);
                unset($stat['referer']);
            }

            if (!empty(\wp_slimstat::$settings['ignore_referers']) && Utils::isBlacklisted($stat['referer'], \wp_slimstat::$settings['ignore_referers'])) {
                Query::setProcessingTimestamp(null);
                return Utils::logError(306);
            }


            $stat['searchterms'] = Utils::getSearchTerms($stat['referer']);
            $parsed_site_url = wp_parse_url(get_site_url(), PHP_URL_HOST);
            if (isset($parsed_url['host']) && ('' !== $parsed_url['host'] && '0' !== $parsed_url['host']) && $parsed_url['host'] == $parsed_site_url && 'on' != \wp_slimstat::$settings['track_same_domain_referers']) {
                unset($stat['referer']);
            }
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Public analytics observation, not an admin mutation; caller enforces tracking consent/exclusions and signed visit IDs. Input shape is checked before unslashing and context-specific sanitization below.
        $posted_search = $_POST['s'] ?? '';
        if (empty($stat['searchterms']) && is_string($posted_search) && '' !== $posted_search) {
            $stat['searchterms'] = sanitize_text_field(str_replace('\\', '', wp_unslash($posted_search)));
        }

        if (!isset($stat['content_type'])) {
            $content_info = Utils::getContentInfo();

            if (is_array($content_info)) {
                $stat += $content_info;
            }
        }

        // Check content_type exclusions AFTER content_type is resolved — whether
        // from server-side detection (above) or from the JS tracker's ci payload
        // (Ajax.php). This ensures ignore_content_types works in both modes (#236).
        $ignore_content_types = \wp_slimstat::$settings['ignore_content_types'] ?? '';
        if ('' !== $ignore_content_types) {
            // Normalize legacy ignore_content_types=attachment to match the
            // cpt:attachment format introduced in the #236 fix.
            $ignore_content_types = self::normalizeLegacySetting($ignore_content_types);
        }

        if (!empty($ignore_content_types) && !empty($stat['content_type']) && Utils::isBlacklisted($stat['content_type'], $ignore_content_types)) {
            Query::setProcessingTimestamp(null);
            return Utils::logError(307);
        }

        if ((is_archive() || is_search()) && !empty($GLOBALS['wp_query']->found_posts)) {
            $stat['notes'][] = 'results:' . intval($GLOBALS['wp_query']->found_posts);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Public analytics observation, not an admin mutation; caller enforces tracking consent/exclusions and signed visit IDs. Input shape is checked before unslashing and context-specific sanitization below.
        $admin_page = $_GET['page'] ?? '';
        $admin_page = is_string($admin_page) ? sanitize_text_field(wp_unslash($admin_page)) : '';
        if ((isset($stat['resource']) && ($stat['resource'] !== '' && $stat['resource'] !== '0') && false !== strpos($stat['resource'], 'wp-admin/admin-ajax.php')) || ('' !== $admin_page && false !== strpos($admin_page, 'slimview'))) {
            Query::setProcessingTimestamp(null);
            return Utils::logError(308);
        }

        // Only collect PII (username, email) if consent allows it
        // If this is a consent upgrade request, pass explicit consent flag
        $piiAllowed = Consent::piiAllowed($isConsentUpgrade);

        // User exclusion: uses wp_get_current_user() defensively to ensure the
        // user object is resolved even in edge-case environments (#246).
        // getExcludedUser() returns the WP_User if excluded, null otherwise,
        // so we can reuse the resolved user object for PII collection below.
        $excludedUser = self::getExcludedUser();
        if ($excludedUser !== null || \SlimStat\Heatmap\Store::isPreview()) {
            Query::setProcessingTimestamp(null);
            return Utils::logError(309);
        }

        $user = function_exists('wp_get_current_user') ? wp_get_current_user() : null;
        if (!empty($user) && !empty($user->ID)) {
            // Only store username/email if PII is allowed (consent granted in anonymous mode)
            if ($piiAllowed) {
                $stat['username'] = $user->data->user_login;
                $stat['email']    = $user->data->user_email;
                $stat['notes'][]  = 'user:' . $user->data->ID;
            }
            $not_spam = true;
        } elseif ($piiAllowed && isset($_COOKIE['comment_author_' . COOKIEHASH])) {
            // Only check comment cookies if PII is allowed
            // Use original IP (before hashing) for spam check with Query builder
            // ->local(): wp_comments is a CORE table. The default Query handle is the
            // analytics connection, which under the custom-DB add-on is a different
            // database (often server) with no wp_comments — so on an external-DB install
            // a known commenter's username/email were never attached, silently, on every
            // one of their pageviews (F6/C44). DB_NAME still qualifies it, harmlessly,
            // since the local handle IS DB_NAME.
            $spam_comment = Query::select('comment_author, comment_author_email, COUNT(*) as comment_count')
                ->local()
                ->from(DB_NAME . '.' . $GLOBALS['wpdb']->comments)
                ->where('comment_author_IP', '=', $originalIpForGeo)
                ->where('comment_approved', '=', 'spam')
                ->groupBy('comment_author')
                ->limit(1)
                ->getRow();

            if (!empty($spam_comment)) {
                if ('on' == \wp_slimstat::$settings['ignore_spammers']) {
                    Query::setProcessingTimestamp(null);
                    return Utils::logError(317);
                }

                $stat['notes'][]  = 'spam:yes';
                $stat['username'] = $spam_comment->comment_author;
                $stat['email']    = $spam_comment->comment_author_email;
            } else {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Input shape is checked before unslashing and context-specific sanitization below.
                $comment_author = $_COOKIE['comment_author_' . COOKIEHASH] ?? '';
                if (is_string($comment_author) && '' !== $comment_author) {
                    $stat['username'] = sanitize_user(wp_unslash($comment_author));
                }

                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Input shape is checked before unslashing and context-specific sanitization below.
                $comment_email = $_COOKIE['comment_author_email_' . COOKIEHASH] ?? '';
                if (is_string($comment_email) && '' !== $comment_email) {
                    $stat['email'] = sanitize_email(wp_unslash($comment_email));
                }
            }
        }

        $stat['language'] = Utils::getLanguage();
        if (!empty($stat['language']) && !empty(\wp_slimstat::$settings['ignore_languages']) && false !== stripos(\wp_slimstat::$settings['ignore_languages'], (string) $stat['language'])) {
            Query::setProcessingTimestamp(null);
            return Utils::logError(310);
        }

        // GeoIP lookup requires PII consent (GeoIP data is PII)
        $provider = \wp_slimstat::resolve_geolocation_provider();
        if (false !== $provider && Consent::piiAllowed()) {
            try {
                $precision = \wp_slimstat::get_geolocation_precision();
                $geoService = new GeolocationService($provider, ['precision' => $precision]);
                $geolocation_data = $geoService->locate($originalIpForGeo);
            } catch (\Exception $e) {
                // GeoIP failure is non-fatal — record pageview without geo data.
                // Log the error for diagnostics but continue processing.
                // This prevents GeoIP issues (missing DB, filesystem errors, etc.)
                // from silently killing ALL tracking on the site.
                $geoip_message = Utils::getTrackerCodeLabel(205);
                if ('' === $geoip_message) {
                    $geoip_message = __('The geolocation database file is missing or damaged. In Settings > Tracker, click "Update Database" to download a fresh copy.', 'wp-slimstat');
                }
                Utils::logGeoIpError($geoip_message);
            }

            if (!empty($geolocation_data) && !empty($geolocation_data['country_code']) && 'xx' != $geolocation_data['country_code']) {
                $stat['country'] = strtolower($geolocation_data['country_code']);
                if (!empty($geolocation_data['city'])) {
                    $stat['city'] = $geolocation_data['city'];
                }

                if (!empty($geolocation_data['subdivision']) && !empty($stat['city'])) {
                    $stat['city'] .= ' (' . $geolocation_data['subdivision'] . ')';
                }

                if (!empty($geolocation_data['latitude']) && !empty($geolocation_data['longitude'])) {
                    $stat['location'] = $geolocation_data['latitude'] . ',' . $geolocation_data['longitude'];
                }
            }

            if (isset($stat['country']) && ($stat['country'] !== '' && $stat['country'] !== '0') && !empty(\wp_slimstat::$settings['ignore_countries']) && false !== stripos(\wp_slimstat::$settings['ignore_countries'], (string) $stat['country'])) {
                Query::setProcessingTimestamp(null);
                return Utils::logError(311);
            }
        }

		if ( self::is_prefetch() ) {
			if ( self::should_ignore_prefetch() ) {
                Query::setProcessingTimestamp(null);
                return Utils::logError(312);
            } else {
                $stat['notes'][] = 'pre:yes';
            }
        }

        $browser = Browscap::get_browser();
        if (Acquisition::aiAgent((string) $browser['user_agent'])) {
            $browser['browser_type'] = 1;
        }
        if ('on' == \wp_slimstat::$settings['ignore_bots'] && 1 == $browser['browser_type']) {
            Query::setProcessingTimestamp(null);
            return Utils::logError(313);
        }

        if (!empty(\wp_slimstat::$settings['ignore_browsers']) && Utils::isBlacklisted([$browser['browser'], $browser['user_agent']], \wp_slimstat::$settings['ignore_browsers'])) {
            Query::setProcessingTimestamp(null);
            return Utils::logError(314);
        }

        if (!empty(\wp_slimstat::$settings['ignore_platforms']) && Utils::isBlacklisted($browser['platform'], \wp_slimstat::$settings['ignore_platforms'])) {
            Query::setProcessingTimestamp(null);
            return Utils::logError(315);
        }

        $stat += $browser;
        if ('1' === get_option(Acquisition::readinessKey(), '0')) {
            $stat = array_merge($stat, array_intersect_key($acquisitionParams, array_flip(Acquisition::UTM_FIELDS)), Acquisition::classify(
                $acquisitionParams,
                (string) $acquisitionReferer,
                (string) $browser['user_agent'],
                (int) $browser['browser_type'],
                home_url()
            ));
        }

        // Update stat before ensureVisitId (which may need to read it)
        \wp_slimstat::set_stat($stat);
        // If this is a consent upgrade request, only force assignment if no cookie exists
        // If cookie exists, use it to maintain session continuity
        $forceVisitIdAssign = 'on' !== (\wp_slimstat::$settings['javascript_mode'] ?? 'on');
        if ($isConsentUpgrade && !isset($_COOKIE['slimstat_tracking_code'])) {
            // No cookie exists, force assignment to create new visit_id and set cookie
            $forceVisitIdAssign = true;
        }
        $cookie_has_been_set = Session::ensureVisitId($forceVisitIdAssign);
        $stat = \wp_slimstat::get_stat(); // Get updated stat after ensureVisitId
        if ([] === $stat) {
            Query::setProcessingTimestamp(null);
            return Utils::logError(500);
        }

        $stat = apply_filters('slimstat_filter_pageview_stat', $stat);
        do_action('slimstat_track_pageview', $stat);
        if ($stat === [] || empty($stat['dt'])) {
            Query::setProcessingTimestamp(null);
            return Utils::logError(316);
        }

        // Raw user_agent (~150B/row, 35-45% of slim_stats data) is only displayed when
        // "Show complete User-Agent tooltip" is enabled; omit it by default unless customized by a filter.
        if (
            'on' !== (\wp_slimstat::$settings['show_complete_user_agent_tooltip'] ?? 'no')
            && isset($stat['user_agent'], $browser['user_agent'])
            && $stat['user_agent'] === $browser['user_agent']
        ) {
            unset($stat['user_agent']);
        }

        // Clamp right-sized slim_stats fields before insert so strict-mode MySQL never rejects oversized filter/header inputs.
        if (isset($stat['searchterms']) && is_string($stat['searchterms']) && strlen($stat['searchterms']) > 255) {
            $stat['searchterms'] = function_exists('mb_substr') ? mb_substr($stat['searchterms'], 0, 255) : substr($stat['searchterms'], 0, 255);
        }
        if (isset($stat['user_agent']) && is_string($stat['user_agent']) && strlen($stat['user_agent']) > 512) {
            $stat['user_agent'] = function_exists('mb_substr') ? mb_substr($stat['user_agent'], 0, 512) : substr($stat['user_agent'], 0, 512);
        }
        if (isset($stat['country']) && is_string($stat['country']) && strlen($stat['country']) > 2) {
            $stat['country'] = substr($stat['country'], 0, 2);
        }

        if (isset($stat['notes']) && $stat['notes'] !== []) {
            $stat['notes'] = '[' . implode('][', $stat['notes']) . ']';
        }

        $stat = array_filter($stat, static function ($value, $key) {
            return in_array($key, Acquisition::COLUMNS, true) ? null !== $value && '' !== $value : (bool) $value;
        }, ARRAY_FILTER_USE_BOTH);

        // Update before insert
        \wp_slimstat::set_stat($stat);

        // consent_upgrade already checked above, reuse the variable

		// If this is a consent upgrade request, try to find and upgrade existing anonymous pageview
		try {
			if ($isConsentUpgrade) {
				$isAnonymousTracking = ('on' === (\wp_slimstat::$settings['anonymous_tracking'] ?? 'off'));

				$piiAllowed = Consent::piiAllowed(true);

				// Allow explicit visit_id from client to target original anonymous record
				// Security: Only accept visit_id with valid checksum to prevent targeting arbitrary records
				$requestedVisitId = 0;
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Public analytics observation, not an admin mutation; caller enforces tracking consent/exclusions and signed visit IDs. Input shape is checked before unslashing and context-specific sanitization below.
				$requestedVisitIdRaw = $_REQUEST['visit_id'] ?? '';
				if (is_scalar($requestedVisitIdRaw) && '' !== (string) $requestedVisitIdRaw) {
					$visitIdRaw = sanitize_text_field(wp_unslash((string) $requestedVisitIdRaw));
					$visitIdValue = Utils::getValueWithoutChecksum($visitIdRaw, Utils::DOMAIN_VISIT);
					if (false !== $visitIdValue) {
						$requestedVisitId = intval($visitIdValue);
					}
				} elseif (!empty($data_js['visit_id'])) {
					$visitIdValue = Utils::getValueWithoutChecksum($data_js['visit_id'], Utils::DOMAIN_VISIT);
					if (false !== $visitIdValue) {
						$requestedVisitId = intval($visitIdValue);
					}
				}

				if ($requestedVisitId > 0) {
					$stat['visit_id'] = $requestedVisitId;
					\wp_slimstat::set_stat($stat);
				}

				// Only upgrade if we're in anonymous mode and consent is now granted
				if ($isAnonymousTracking && $piiAllowed) {
					$table = $GLOBALS['wpdb']->prefix . 'slim_stats';

					// Use ID from request if available (most reliable for upgrade), otherwise fallback to visit_id
					$requestId = 0;
					if (!empty($data_js['id'])) {
						// ID in data_js usually has checksum, verify and strip it
						$requestId = Utils::getValueWithoutChecksum($data_js['id'], Utils::DOMAIN_PAGEVIEW);
					}

					$query = Query::select('id, ip, visit_id, fingerprint, username, email, notes')
						->from($table);
					if ($requestId > 0) {
						// Lookup by specific Pageview ID
						$query->where('id', '=', $requestId);
					} else {
						// Fallback: Lookup by session attributes (less reliable if VisitID changed)
						$session_duration = !empty(\wp_slimstat::$settings['session_duration']) ? intval(\wp_slimstat::$settings['session_duration']) : 1800;
						$min_timestamp    = $stat['dt'] - $session_duration;

						$shouldFilterByVisitId = !empty($stat['visit_id']) && !$isConsentUpgrade;

						if ($requestedVisitId > 0) {
							$query->where('visit_id', '=', $requestedVisitId);
						} elseif ($shouldFilterByVisitId) {
							$query->where('visit_id', '=', $stat['visit_id']);
						}

						// Filter by IP to ensure we find the correct record
						// We need to reconstruct the IP as it was stored (hashed in anonymous mode)
						$searchIp = $stat['ip'];
						$hashedIp = '';

						// If IP is not hashed (looks like real IP), hash it to match anonymous records
						if (!empty($searchIp) && strlen($searchIp) < 30) {
							$hashedStat = ['ip' => $originalIpBeforeProcessing, 'other_ip' => $originalOtherIpBeforeProcessing];
							$hashedStat = IPHashProvider::hashIP($hashedStat, $originalIpBeforeProcessing, $originalOtherIpBeforeProcessing);
							$hashedIp = $hashedStat['ip'] ?? '';
							$searchIp = $hashedIp;
						}

						// Re-derive the anonymous IDENTITY (vid_hash), not a visit id: since
						// D68 the visit id is sequential and cannot be recomputed, while the
						// hash is deterministic for the same person on the same day — which
						// is exactly the window a consent upgrade happens in. It also finds
						// the whole anonymous session regardless of how many visit ids the
						// old code had split it across.
						// Column-gated: before AddVisitIdentity runs, MySQL rejects the whole OR'd
						// lookup on the unknown column (1054) and the ip/visit_id match goes with it.
						$anonymousVidHash = Session::generateAnonymousVidHash($stat);

						// Build complex WHERE clause: (ID match) OR (VisitID match) OR (IP match)
						// Note: We effectively group conditions here

						$whereClause = [];

						if ($requestedVisitId > 0) {
							$whereClause[] = $GLOBALS['wpdb']->prepare("visit_id = %d", $requestedVisitId);
						} elseif ($shouldFilterByVisitId) {
							$whereClause[] = $GLOBALS['wpdb']->prepare("visit_id = %d", $stat['visit_id']);
						}

						$vidHashMatch = self::vidHashMatch($table, $anonymousVidHash);
						if (null !== $vidHashMatch) {
							$whereClause[] = $vidHashMatch;
						}

						if (!empty($searchIp)) {
							$whereClause[] = $GLOBALS['wpdb']->prepare("ip = %s", $searchIp);
						}

						// Apply the OR conditions for Identity
						if (!empty($whereClause)) {
							$query->whereRaw('(' . implode(' OR ', $whereClause) . ')');
						}

						if (!empty($stat['resource'])) {
							$query->where('resource', '=', $stat['resource']);
						}

						$query->where('dt', '>=', $min_timestamp)
							->where('dt', '<=', $stat['dt']);

						// If fingerprint is available, also check it
						if (!empty($stat['fingerprint'])) {
							$query->where('fingerprint', '=', $stat['fingerprint']);
						}
					}

                    $existing_record = $query->orderBy('dt', 'DESC')
                        ->limit(1)
                        ->getRow();

                    if (!empty($existing_record)) {
                        // Found existing anonymous pageview - upgrade it
                        $existing_id = intval($existing_record->id);

                       	// Use visit_id from existing record if not provided in request
                       	if (empty($requestedVisitId) && !empty($existing_record->visit_id)) {
                       		$stat['visit_id'] = intval($existing_record->visit_id);
                       		\wp_slimstat::set_stat($stat);
                       	}

                        // Get real IP (before hashing) for upgrade
                        [$realIp, $realOtherIp] = Utils::getRemoteIp();

                        // Prepare update data
                        $update_data = [];

                        // Check hash_ip setting to determine if we should upgrade IP
                        $hashIpEnabled = ('on' === (\wp_slimstat::$settings['hash_ip'] ?? 'off'));
                        $anonymizeIpEnabled = ('on' === (\wp_slimstat::$settings['anonymize_ip'] ?? 'off'));

                        // In anonymous mode, IP was hashed. After consent, we upgrade to real IP
                        // UNLESS hash_ip setting is explicitly enabled (user wants to keep hashing even with consent)
                        if (!$hashIpEnabled) {
                            // Upgrade from hash to real IP (or anonymized if anonymize_ip is enabled)
                            if ($anonymizeIpEnabled) {
                                // Anonymize IP if setting is enabled
                                $update_data['ip'] = IPHashProvider::anonymizeIP($realIp);
                                if (!empty($realOtherIp)) {
                                    $update_data['other_ip'] = IPHashProvider::anonymizeIP($realOtherIp);
                                } else {
                                    $update_data['other_ip'] = '';
                                }
                            } else {
                                // Store full real IP (consent granted, no anonymization needed)
                                $update_data['ip'] = $realIp;
                                if (!empty($realOtherIp)) {
                                    $update_data['other_ip'] = $realOtherIp;
                                } else {
                                    $update_data['other_ip'] = '';
                                }
                            }
                        }

                        // Add username and email if logged in and PII allowed
                        // Use wp_get_current_user() defensively (#246) — $GLOBALS['current_user']
                        // may not be resolved in edge-case environments (object caching, multisite).
                        $upgradeUser = function_exists('wp_get_current_user') ? wp_get_current_user() : null;
                        if (!empty($upgradeUser) && !empty($upgradeUser->ID)) {
                            $update_data['username'] = $upgradeUser->data->user_login;
                            $update_data['email']    = $upgradeUser->data->user_email;
                            $user_note = '[user:' . $upgradeUser->data->ID . ']';
                            if (empty($existing_record->notes) || false === strpos($existing_record->notes, $user_note)) {
                                $update_data['notes'] = $user_note;
                            }
                        }

                        // Update fingerprint if available (may not have been sent in anonymous mode)
                        if (!empty($stat['fingerprint'])) {
                            $update_data['fingerprint'] = $stat['fingerprint'];
                        }

                        // Perform GeoIP lookup if enabled and PII allowed
                        // Only do GeoIP lookup if we're updating IP (not keeping hash)
                        if (!$hashIpEnabled && !empty($update_data['ip'])) {
                            $provider = \wp_slimstat::resolve_geolocation_provider();
                            if (false !== $provider) {
                                try {
                                    $precision = \wp_slimstat::get_geolocation_precision();
                                    // Prefer CF-Connecting-IP (verified by Cloudflare) when available,
                                    // else fall back to the best proxy-header IP, then REMOTE_ADDR.
                                    $geoIp = Utils::getCfClientIp() ?? (!empty($realOtherIp) ? $realOtherIp : $realIp);

                                    $geoService = new GeolocationService($provider, ['precision' => $precision]);
                                    $geolocation_data = $geoService->locate($geoIp);
                                    if (!empty($geolocation_data) && !empty($geolocation_data['country_code']) && 'xx' != $geolocation_data['country_code']) {
                                        $update_data['country'] = substr(strtolower($geolocation_data['country_code']), 0, 2);
                                        if (!empty($geolocation_data['city'])) {
                                            $update_data['city'] = $geolocation_data['city'];
                                        }
                                        if (!empty($geolocation_data['subdivision']) && !empty($update_data['city'])) {
                                            $update_data['city'] .= ' (' . $geolocation_data['subdivision'] . ')';
                                        }
                                        if (!empty($geolocation_data['latitude']) && !empty($geolocation_data['longitude'])) {
                                            $update_data['location'] = $geolocation_data['latitude'] . ',' . $geolocation_data['longitude'];
                                        }
                                    }
                                } catch (\Exception $e) {
                                    // Ignore GeoIP errors
                                }
                            }
                        }

                        // Consent enriches the existing session; it must not allocate a new visit.
                        $stat['visit_id'] = intval($existing_record->visit_id);

                        // Update the existing record
                        if (!empty($update_data)) {
                            $update_query = Query::update($table);

                            // Handle notes separately (append if needed)
                            if (!empty($update_data['notes'])) {
                                $notes_to_append = $update_data['notes'];
                                unset($update_data['notes']);
                                $update_query->setRaw('notes', "CONCAT(IFNULL(notes, ''), %s)", [$notes_to_append]);
                            }

                            if (!empty($update_data)) {
                                $update_query->set($update_data);
                            }

                            $session_duration = !empty(\wp_slimstat::$settings['session_duration']) ? intval(\wp_slimstat::$settings['session_duration']) : 1800;
                            $update_min_ts = $stat['dt'] - $session_duration;

                            if (!empty($existing_record->visit_id) && $existing_record->visit_id > 0) {
                                // Upgrade ALL records for this session (same visit_id + same anonymous IP)
                                $update_query->where('visit_id', '=', intval($existing_record->visit_id));
                                $update_query->where('ip', '=', $existing_record->ip);
                                $update_query->where('dt', '>=', $update_min_ts);
                            } else {
                                // Fallback: Upgrade only this specific record
                                $update_query->where('id', '=', $existing_id);
                            }

                            $update_query->execute();

                            // Return existing ID (upgraded record)
                            $stat['id'] = $existing_id;
                            \wp_slimstat::set_stat($stat);
                            Query::setProcessingTimestamp(null);

                            // Match the cookie to the preserved session after ensureVisitId's provisional allocation.
                            if (!empty($stat['visit_id'])) {
                                Session::setTrackingCookie($stat['visit_id'], 'visit');
                            } elseif (!empty($stat['id'])) {
                                Session::setTrackingCookie($stat['id'], 'id', 2678400);
                            }

                            if ($isConsentUpgrade) {
                                /**
                                 * Fires when a consent upgrade request is processed.
                                 *
                                 * @param int   $pageview_id Upgraded pageview ID.
                                 * @param array $stat        Current tracking stat array.
                                 */
                                do_action('slimstat_consent_granted', $stat['id'], $stat);
                            }

                            return $stat['id'];
                        } else {
                            // No update data but record found - just return existing ID
                            $stat['id'] = $existing_id;
                            \wp_slimstat::set_stat($stat);
                            Query::setProcessingTimestamp(null);
                            if ($isConsentUpgrade) {
                                do_action('slimstat_consent_granted', $stat['id'], $stat);
                            }
                            return $stat['id'];
                        }
                    }
                    // If no existing record found, continue with normal insert flow below
                }
            }
		} catch (\Exception $e) {
			// Ignore consent upgrade errors to avoid breaking tracking.
        }

        // Duplicate check for anonymous mode without PII (no cookies available).
        // Skip when $cookie_has_been_set is true: ensureVisitId() just minted a brand-new
        // sequential visit_id from the atomic counter, so no existing row can share it.
        $isAnonymousTracking = ('on' === (\wp_slimstat::$settings['anonymous_tracking'] ?? 'off'));
        $piiAllowed = Consent::piiAllowed();
        if (!$cookie_has_been_set && $isAnonymousTracking && !$piiAllowed && !empty($stat['visit_id']) && !empty($stat['resource'])) {
            // Use session_duration (default 30 minutes) to match normal tracking behavior
            // In normal mode, cookies persist for session_duration, so we replicate that here
            $session_duration = !empty(\wp_slimstat::$settings['session_duration']) ? intval(\wp_slimstat::$settings['session_duration']) : 1800;
            $table = $GLOBALS['wpdb']->prefix . 'slim_stats';
            $min_timestamp = $stat['dt'] - $session_duration;

            // Check for duplicate within session duration
            $query = Query::select('id, dt')
                ->from($table)
                ->where('visit_id', '=', $stat['visit_id'])
                ->where('resource', '=', $stat['resource'])
                ->where('dt', '>=', $min_timestamp)
                ->where('dt', '<=', $stat['dt']);

            if (!empty($stat['fingerprint'])) {
                $query->where('fingerprint', '=', $stat['fingerprint']);
            }

            $existing_record = $query->orderBy('dt', 'DESC')
                ->limit(1)
                ->getRow();

            if (!empty($existing_record)) {
                $stat['id'] = intval($existing_record->id);
                \wp_slimstat::set_stat($stat);
                Query::setProcessingTimestamp(null);
                return $stat['id'];
            }
        }

        $write = Storage::insertRow($stat, $GLOBALS['wpdb']->prefix . 'slim_stats');

        // The error is passed rather than re-read from $wpdb->last_error: insertRow() can
        // run a column probe and a retry after the failing statement, each of which resets
        // it, so the global no longer describes the write being classified.
        if ($write->isFailed() && self::repairSchemaOnce($write->error())) {
            $write = Storage::insertRow($stat, $GLOBALS['wpdb']->prefix . 'slim_stats');
        }

        // One exit for "nothing was stored". isFailed() is a strict subset of !isStored():
        // an INSERT IGNORE that matched an existing row, or a row an FK refused, stored
        // nothing without erroring — and that used to be a `0` that passed `false === $id`
        // and propagated as $stat['id'] = 0, whose event insert then violated the FK and
        // was silently dropped. One lost pageview beats a lost pageview plus a lost event
        // plus a diagnostic saying everything is fine.
        if (!$write->isStored()) {
            Query::setProcessingTimestamp(null);
            Utils::recordErrorDetail($write->isFailed()
                ? $write->error()
                : 'insert stored no row (duplicate or constraint) — not a database error');
            return Utils::logError(200);
        }

        $stat['id'] = $write->id();

        // Clear stale DB error detail on successful insert.
        Utils::clearErrorDetail();

        // Update stat after getting ID
        \wp_slimstat::set_stat($stat);

        // Handle cookie setting using centralized Session class
        // Cookies are ONLY set when consent allows (handled internally by Session::setTrackingCookie)
        if (empty($stat['visit_id']) && !empty($stat['id'])) {
            // No visit ID assigned yet - set cookie with pageview ID
            // Cookie expires in 31 days (2678400 seconds)
            Session::setTrackingCookie($stat['id'], 'id', 2678400);
        } elseif (!$cookie_has_been_set && 'on' == \wp_slimstat::$settings['extend_session'] && $stat['visit_id'] > 0) {
            // Extend existing session cookie
            Session::setTrackingCookie($stat['visit_id'], 'visit');
        }

        // Clear processing timestamp context after successful processing
        Query::setProcessingTimestamp(null);

        if ($isConsentUpgrade) {
            do_action('slimstat_consent_granted', $stat['id'], $stat);
        }

        return $stat['id'];
    }

    public static function updateContentType($status = 301, $location = '')
    {
        if ($status >= 300 && $status < 400) {
            $stat = \wp_slimstat::get_stat();
            $stat['content_type'] = 'redirect:' . intval($status);
            \wp_slimstat::set_stat($stat);
            // Login hooks or concurrent requests may have enriched the stored row.
            Storage::updateRow(['id' => $stat['id'] ?? 0, 'content_type' => $stat['content_type']]);
        }

        return $status;
    }

    /**
     * Normalize a legacy ignore_content_types setting so bare "attachment"
     * also matches the "cpt:attachment" content_type format (#236).
     *
     * @param string $setting Comma-separated content type exclusion list.
     * @return string Normalized comma-separated list.
     */
    public static function normalizeLegacySetting($setting)
    {
        return implode(',', array_unique(array_merge(
            \wp_slimstat::string_to_array($setting),
            array_map(
                function ($v) { return 'cpt:' . $v; },
                array_filter(
                    \wp_slimstat::string_to_array($setting),
                    function ($v) { return 'attachment' === $v; }
                )
            )
        )));
    }


    /**
     * Rebuild the schema from the tracking path — narrowly, and once.
     *
     * This exists because a site can genuinely have no tables: before C38 both
     * lifecycle registrations sat inside `if (is_admin())`, which is false under
     * WP-CLI, so `wp plugin activate` created nothing and this was the only thing that
     * ever did. C38 fixed activation, which is what makes this the abnormal path again
     * — and abnormal paths that run four CREATE TABLEs, five CREATE INDEXes and
     * flush_rewrite_rules() from an anonymous front-end request need gating.
     *
     * Two gates, because the old code had neither:
     *
     *   - THE TRIGGER. It fired on ANY insert failure. A deadlock, a lock-wait timeout,
     *     a full disk, an oversized packet — every one of them ran the whole DDL and
     *     retried, and almost none of them is a missing table. Only an
     *     ER_NO_SUCH_TABLE (1146) means the thing this repairs.
     *   - SINGLE-FLIGHT. On a busy site a transient failure is not one failure, it is
     *     every concurrent request failing at once. Each would have run the DDL
     *     together, against the database that was already the thing in trouble. The
     *     claim row also serves as the cooldown: it is left behind deliberately and
     *     expires, so a site whose tables cannot be created does not retry forever.
     *
     * @return bool Whether the schema was rebuilt and a retry is worth attempting.
     */
    private static function repairSchemaOnce($error = '')
    {
        $error = (string) $error;

        // MySQL 1146 / MariaDB: "Table 'db.wp_slim_stats' doesn't exist". Matched on the
        // text because wpdb exposes no error code, and on both spellings because the
        // apostrophe is typographic in some locales.
        if (!preg_match("/doesn'?t exist|no such table|1146/i", $error)) {
            return false;
        }

        // One repair per cooldown, whoever gets there first. A losing request skips the
        // DDL and reports the failure normally; it does not queue behind a rebuild.
        if (!OptionClaim::insert(self::REPAIR_CLAIM_OPTION, (string) time(), 'no')) {
            $held = (int) get_option(self::REPAIR_CLAIM_OPTION);

            if ($held > 0 && (time() - $held) < self::REPAIR_COOLDOWN) {
                return false;
            }

            // The claim is stale — the previous attempt died or its cooldown elapsed.
            if (!OptionClaim::compareAndSwap(
                self::REPAIR_CLAIM_OPTION,
                (string) $held,
                (string) time(),
                'no'
            )) {
                return false;
            }
        }

        try {
            include_once SLIMSTAT_ANALYTICS_DIR . 'admin/index.php';
            if (false === \wp_slimstat_admin::init_environment()) {
                return false;
            }
        } catch (\Throwable $e) {
            \wp_slimstat::record_degradation(
                'schema repair from the tracking path',
                $e,
                \wp_slimstat::DEGRADATION_OPERATIONAL
            );
            return false;
        }

        return true;
    }

    /**
     * The consent-upgrade identity predicate, or null while the column does not exist yet.
     * One memoised SHOW COLUMNS, and only on a consent-upgrade hit, never per pageview.
     */
    private static function vidHashMatch(string $table, string $vidHash): ?string
    {
        if ('' === $vidHash || !in_array('vid_hash', Storage::presentColumns($table), true)) {
            return null;
        }

        return $GLOBALS['wpdb']->prepare('vid_hash = UNHEX(%s)', $vidHash);
    }
}
