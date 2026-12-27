<?php

declare(strict_types=1);

namespace WpSlimstat\Tests\Unit\Services;

use Brain\Monkey\Functions;
use SlimStat\Services\GDPRService;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

/**
 * Regression: GDPRService::getBannerHtml() must render cleanly without PHP notices
 * when `gdpr_theme_mode` is absent, and emit theme classes when set.
 */
class GDPRBannerThemeModeTest extends WpSlimstatTestCase
{
    /** @var array<string, mixed> */
    private array $savedCookie = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedCookie = $_COOKIE;
        $_COOKIE           = [];

        Functions\stubs([
            '__'                  => static fn($text, $domain = 'default') => $text,
            'esc_html'            => static fn($text) => $text,
            'esc_attr'            => static fn($text) => $text,
            'wp_kses'             => static fn($string, $allowed) => $string,
            'wp_kses_post'        => static fn($string) => $string,
            'sanitize_text_field' => static fn($str) => (string) $str,
            'wp_unslash'          => static fn($v) => $v,
            'apply_filters'       => static fn($hook, $value) => $value,
        ]);
    }

    protected function tearDown(): void
    {
        $_COOKIE = $this->savedCookie;
        parent::tearDown();
    }

    public function testBannerRendersWarningFreeWithoutThemeModeAndAppliesConfiguredTheme(): void
    {
        $diagnostics = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$diagnostics): bool {
            $diagnostics[] = $errstr;
            return true;
        });

        try {
            $service = new GDPRService(['gdpr_enabled' => 'on', 'use_slimstat_banner' => 'on']);
            $html    = $service->getBannerHtml();

            $this->assertSame([], $diagnostics, 'No PHP diagnostics emitted when gdpr_theme_mode is absent');
            $this->assertNotSame('', $html);
            $this->assertStringContainsString('slimstat-gdpr-banner', $html);
            $this->assertStringNotContainsString('gdpr-dark-mode', $html);
            $this->assertStringNotContainsString('gdpr-light-mode', $html);

            $serviceDark = new GDPRService([
                'gdpr_enabled'        => 'on',
                'use_slimstat_banner' => 'on',
                'gdpr_theme_mode'     => 'dark',
            ]);
            $htmlDark = $serviceDark->getBannerHtml();
            $this->assertStringContainsString('gdpr-dark-mode', $htmlDark);
        } finally {
            restore_error_handler();
        }
    }
}
