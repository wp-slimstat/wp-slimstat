<?php

namespace SlimStat\Tracker;

class Routing
{
	public static function addRewriteRules()
	{
		add_rewrite_tag('%slimstat_tracker%', '([a-f0-9]{32})');
		add_rewrite_rule('^([a-f0-9]{32})\\.js$', 'index.php?slimstat_tracker=$matches[1]', 'top');
		add_rewrite_rule('^([a-f0-9]{32})\\.css$', 'index.php?slimstat_tracker=$matches[1]', 'top');
		add_rewrite_rule('^([a-f0-9]{32})$', 'index.php?slimstat_tracker=$matches[1]', 'top');
	}

	/**
	 * Resolve the requested 32-hex tracker hash from either the WP rewrite query var
	 * or directly from REQUEST_URI (fallback when rewrite rules were flushed after
	 * switching away from adblock_bypass while cached HTML still references the hashed URL).
	 *
	 * @param string|null $query_var   Optional override for tests.
	 * @param string|null $request_uri Optional override for tests.
	 * @return array{hash:string, uri:string}
	 */
	public static function resolveRequestedHash($query_var = null, $request_uri = null): array
	{
		$uri = null !== $request_uri
			? (string) $request_uri
			: (isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '');

		$hash = null !== $query_var
			? (string) $query_var
			: (function_exists('get_query_var') ? (string) get_query_var('slimstat_tracker') : '');

		if ('' === $hash && '' !== $uri) {
			$path = (string) parse_url($uri, PHP_URL_PATH);
			if (preg_match('#(?:^|/)([a-f0-9]{32})\.(?:js|css)/?$#i', $path, $m)) {
				$hash = strtolower($m[1]);
			}
		}

		return ['hash' => $hash, 'uri' => $uri];
	}

	public static function outputTrackerJsIfRequested()
	{
		$resolved     = self::resolveRequestedHash();
		$tracker_hash = $resolved['hash'];
		$uri          = $resolved['uri'];

		if ($tracker_hash) {
			$expected_js_hash = md5(site_url() . 'slimstat');
			$expected_css_hash = md5(site_url() . 'slimstat_gdpr_banner_css');

			// Serve hashed JS
			if ($tracker_hash === $expected_js_hash && (false !== strpos($uri, '.js'))) {
				status_header(200);
				header('Content-Type: application/javascript');
				header('Cache-Control: public, max-age=31536000');
				header('Expires: ' . gmdate('D, d M Y H:i:s', time() + 31536000) . ' GMT');

				$js_path = SLIMSTAT_ANALYTICS_DIR . 'wp-slimstat.min.js';
				if (file_exists($js_path)) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streams a fixed, plugin-owned local asset to the response without buffering or filesystem credentials.
					readfile($js_path);
					exit;
				}

				status_header(404);
				echo '// Tracker not found';
				exit;
			}

			// Serve hashed GDPR CSS (used in adblock bypass mode)
			if ($tracker_hash === $expected_css_hash && (false !== strpos($uri, '.css'))) {
				status_header(200);
				header('Content-Type: text/css; charset=utf-8');
				header('Cache-Control: public, max-age=31536000');
				header('Expires: ' . gmdate('D, d M Y H:i:s', time() + 31536000) . ' GMT');

				$css_path = SLIMSTAT_ANALYTICS_DIR . 'assets/css/gdpr-banner.css';
				if (file_exists($css_path)) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streams a fixed, plugin-owned local asset to the response without buffering or filesystem credentials.
					readfile($css_path);
					exit;
				}

				status_header(404);
				echo '/* GDPR CSS not found */';
				exit;
			}
		}
	}
}
