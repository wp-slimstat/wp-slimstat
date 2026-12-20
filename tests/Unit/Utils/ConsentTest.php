<?php
declare(strict_types=1);

namespace WpSlimstat\Tests\Unit\Utils;

use Brain\Monkey\Functions;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;
use SlimStat\Utils\Consent;

/**
 * Unit tests for Consent::canTrack() and Consent::piiAllowed() SlimStat-banner guard.
 *
 * Regression for: visitors not tracked after upgrading from 5.3.x because
 * use_slimstat_banner defaulted to 'on' after the 5.4.0 GDPR changes, silently
 * blocking all anonymous visitors who had never seen or accepted the banner.
 *
 * @see wp-slimstat/src/Utils/Consent.php
 */
class ConsentTest extends WpSlimstatTestCase
{
    public function test_upgrade_flag_cannot_grant_consent(): void
    {
        foreach (['', 'slimstat_banner', 'real_cookie_banner'] as $integration) {
            \wp_slimstat::$settings['consent_integration'] = $integration;
            \wp_slimstat::$settings['anonymous_tracking'] = 'on';
            \wp_slimstat::$settings['use_slimstat_banner'] = 'on';
            $_COOKIE = ['slimstat_tracking_code' => 'old-tracking-cookie'];
            $this->assertFalse(Consent::piiAllowed(true), $integration . ': an upgrade flag or tracking cookie cannot replace current consent');
        }
    }

    public function test_cookieless_settings_do_not_authorize_other_identifiers(): void
    {
        \wp_slimstat::$settings['set_tracker_cookie'] = 'off';
        \wp_slimstat::$settings['anonymize_ip'] = 'on';
        $this->assertFalse(Consent::piiAllowed());
    }

    public function test_gpc_blocks_tracking_and_identifiers_even_with_gdpr_off(): void
    {
        \wp_slimstat::$settings['do_not_track'] = 'on';
        \wp_slimstat::$settings['gdpr_enabled'] = 'off';
        $_SERVER['HTTP_SEC_GPC'] = '1';
        self::assertFalse(Consent::canTrack());
        self::assertFalse(Consent::piiAllowed(true));
    }

    public function test_strict_consent_blocks_all_counts_until_granted_including_programmatic_calls(): void
    {
        Functions\when('apply_filters')->alias(static fn ($tag, $value) => $value);
        \wp_slimstat::$settings = array_merge($this->baseSettings, [
            'consent_strict' => 'on', 'set_tracker_cookie' => 'off',
            'anonymize_ip' => 'on', 'anonymous_tracking' => 'on',
        ]);
        foreach ([false, true] as $programmatic) {
            \wp_slimstat::$is_programmatic_tracking = $programmatic;
            foreach (['', 'slimstat_banner', 'wp_consent_api'] as $source) {
                \wp_slimstat::$settings['consent_integration'] = $source;
                \wp_slimstat::$settings['use_slimstat_banner'] = 'slimstat_banner' === $source ? 'on' : 'off';
                foreach (['', 'denied', 'accepted'] as $choice) {
                    $_COOKIE[\SlimStat\Services\GDPRService::CONSENT_COOKIE_NAME] = $choice;
                    $expected = 'slimstat_banner' === $source && 'accepted' === $choice;
                    self::assertSame($expected, Consent::canTrack(), $source . ':' . $choice);
                    self::assertSame($expected, Consent::piiAllowed());
                }
            }
        }
        \wp_slimstat::$is_programmatic_tracking = false;
        \wp_slimstat::$settings['consent_strict'] = 'off';
        self::assertTrue(Consent::canTrack(), 'Existing limited-count behavior remains available.');
    }

    /** @var array<string,mixed> */
    private array $baseSettings = [
        'gdpr_enabled'         => 'on',
        'consent_integration'  => 'slimstat_banner',
        'use_slimstat_banner'  => 'off',
        'set_tracker_cookie'   => 'on',   // PII-collecting (cookie on)
        'anonymize_ip'         => 'off',  // PII-collecting (full IP)
        'hash_ip'              => 'off',
        'anonymous_tracking'   => 'off',
        'do_not_track'         => 'off',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->stubCommonWpFunctions();

        \wp_slimstat::$settings              = $this->baseSettings;
        \wp_slimstat::$is_programmatic_tracking = false;

        $_COOKIE = [];
        unset($_SERVER['HTTP_DNT'], $_SERVER['HTTP_SEC_GPC']);
    }

    protected function tearDown(): void
    {
        $_COOKIE = [];
        unset($_SERVER['HTTP_DNT'], $_SERVER['HTTP_SEC_GPC']);
        parent::tearDown();
    }

    // -----------------------------------------------------------------------
    // canTrack() — banner guard
    // -----------------------------------------------------------------------

    /**
     * canTrack() must return true when the banner is disabled, even when PII-collecting
     * settings are active (cookies on, IPs not anonymized).
     *
     * This is the core upgrade regression: users migrating from 5.3.x kept cookies=on
     * but inherited use_slimstat_banner=on as a new default. With the fix, tracking is
     * only blocked when the banner is explicitly enabled — giving visitors a mechanism
     * to actually grant or deny consent.
     *
     * @test
     */
    public function test_can_track_allows_tracking_when_banner_disabled(): void
    {
        \wp_slimstat::$settings['use_slimstat_banner'] = 'off';

        // Pass the default value through unchanged.
        Functions\expect('apply_filters')
            ->with('slimstat_can_track', \Mockery::any(), \Mockery::any())
            ->once()
            ->andReturnUsing(static fn ($tag, $value) => $value);

        $this->assertTrue(
            Consent::canTrack(),
            'canTrack() must return true when use_slimstat_banner = off'
        );
    }

    /**
     * canTrack() must return false when the banner is enabled and no consent cookie is set.
     *
     * @test
     */
    public function test_can_track_blocks_when_banner_enabled_no_consent(): void
    {
        \wp_slimstat::$settings['use_slimstat_banner'] = 'on';
        $_COOKIE = [];

        Functions\expect('apply_filters')
            ->with('slimstat_can_track', \Mockery::any(), \Mockery::any())
            ->once()
            ->andReturnUsing(static fn ($tag, $value) => $value);

        $this->assertFalse(
            Consent::canTrack(),
            'canTrack() must return false when banner is on and no consent cookie is set'
        );
    }

    /**
     * canTrack() must return true when the banner is enabled and the visitor accepted.
     *
     * @test
     */
    public function test_can_track_allows_tracking_when_banner_enabled_consent_accepted(): void
    {
        \wp_slimstat::$settings['use_slimstat_banner'] = 'on';
        $_COOKIE[\SlimStat\Services\GDPRService::CONSENT_COOKIE_NAME] = 'accepted';

        Functions\expect('apply_filters')
            ->with('slimstat_can_track', \Mockery::any(), \Mockery::any())
            ->once()
            ->andReturnUsing(static fn ($tag, $value) => $value);

        $this->assertTrue(
            Consent::canTrack(),
            'canTrack() must return true when banner is on and visitor accepted consent'
        );
    }

    // -----------------------------------------------------------------------
    // piiAllowed() — banner guard
    // -----------------------------------------------------------------------

    /**
     * A disabled banner must permit only anonymous counts while GDPR mode is on.
     *
     * @test
     */
    public function test_pii_blocked_when_banner_disabled(): void
    {
        \wp_slimstat::$settings['use_slimstat_banner'] = 'off';

        $this->assertFalse(
            Consent::piiAllowed(),
            'A missing banner must never authorize identifiers'
        );
    }

    /**
     * piiAllowed() must return false when the banner is enabled and no consent cookie is set.
     *
     * @test
     */
    public function test_pii_blocked_when_banner_enabled_no_consent(): void
    {
        \wp_slimstat::$settings['use_slimstat_banner'] = 'on';
        $_COOKIE = [];

        $this->assertFalse(
            Consent::piiAllowed(),
            'piiAllowed() must return false when banner is on and no consent cookie is set'
        );
    }

    /**
     * piiAllowed() must return true when the banner is enabled and consent is accepted.
     *
     * @test
     */
    public function test_pii_allowed_when_banner_enabled_consent_accepted(): void
    {
        \wp_slimstat::$settings['use_slimstat_banner'] = 'on';
        $_COOKIE[\SlimStat\Services\GDPRService::CONSENT_COOKIE_NAME] = 'accepted';

        $this->assertTrue(
            Consent::piiAllowed(),
            'piiAllowed() must return true when banner is on and visitor accepted consent'
        );
    }
}
