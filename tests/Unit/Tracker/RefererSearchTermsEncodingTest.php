<?php

declare(strict_types=1);

namespace WpSlimstat\Tests\Unit\Tracker;

use Brain\Monkey\Functions;
use SlimStat\Tracker\Ajax;
use SlimStat\Tracker\Utils;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

/**
 * Regression (#306 follow-up): Ajax::sanitizeReferer() preserves percent-encoded (%XX)
 * query octets for non-Latin / space-bearing search terms while allowing android-app://
 * and dropping disallowed schemes (javascript:, data:).
 */
class RefererSearchTermsEncodingTest extends WpSlimstatTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Functions\stubs([
            'sanitize_text_field' => static function ($str): string {
                $str = (string) $str;
                if (false !== strpos($str, '<')) {
                    $str = strip_tags($str);
                }
                $str = trim((string) preg_replace('/[\r\n\t ]+/', ' ', $str));
                while (preg_match('/%[a-f0-9]{2}/i', $str, $m)) {
                    $str = str_replace($m[0], '', $str);
                }
                return $str;
            },
            'esc_url_raw' => static function ($url, $protocols = null): string {
                $url     = strip_tags(trim((string) $url));
                $allowed = $protocols ?: ['http', 'https', 'ftp', 'ftps', 'mailto', 'news', 'irc', 'feed', 'telnet', 'mms', 'rtsp', 'svn', 'tel', 'fax', 'xmpp', 'webcal', 'urn'];
                if (preg_match('#^([a-z][a-z0-9+.\-]*):#i', $url, $m) && !in_array(strtolower($m[1]), $allowed, true)) {
                    return '';
                }
                return $url;
            },
            'wp_unslash' => static fn($v) => is_string($v) ? stripslashes($v) : $v,
        ]);
    }

    public function testPreservesPercentEncodedSearchTermsAndSchemeAllowList(): void
    {
        $yandex  = 'https://yandex.ru/search/?text=%D0%BF%D1%80%D0%B8%D0%B2%D0%B5%D1%82&lr=1';
        $space   = 'https://www.bing.com/search?q=wp%20slimstat';
        $android = 'android-app://com.google.android.googlequicksearchbox/';

        $out = Ajax::sanitizeReferer(Utils::base64UrlEncode($yandex));
        $this->assertIsString($out);
        $this->assertStringContainsString('%D0%BF', $out);
        parse_str((string) parse_url($out, PHP_URL_QUERY), $vals);
        $this->assertSame('привет', $vals['text'] ?? '');

        $outSpace = Ajax::sanitizeReferer(Utils::base64UrlEncode($space));
        parse_str((string) parse_url((string) $outSpace, PHP_URL_QUERY), $valsSpace);
        $this->assertSame('wp slimstat', $valsSpace['q'] ?? '');

        // Control: sanitize_text_field strips %XX octets.
        $stripped = sanitize_text_field($yandex);
        parse_str((string) parse_url($stripped, PHP_URL_QUERY), $strippedVals);
        $this->assertSame('', $strippedVals['text'] ?? '');

        $this->assertSame($android, Ajax::sanitizeReferer(Utils::base64UrlEncode($android)));
        $this->assertSame('', Ajax::sanitizeReferer(Utils::base64UrlEncode('javascript:alert(document.cookie)//')));
        $this->assertSame('', Ajax::sanitizeReferer(Utils::base64UrlEncode('data:text/html,<b>x</b>')));
    }
}
