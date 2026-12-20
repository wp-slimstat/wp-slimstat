<?php

declare(strict_types=1);

namespace WpSlimstat\Tests\Unit\Services;

use Brain\Monkey\Functions;
use SlimStat\Services\SettingsStatus;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

/** The Settings summaries describe saved settings the way the tracker reads them, with upgrade fallbacks. */
class SettingsStatusTest extends WpSlimstatTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Functions\stubTranslationFunctions();
    }

    private function values(array $rows): array
    {
        return array_column($rows, 'value', 'label');
    }

    public function test_upgraded_site_without_new_keys_is_described_by_runtime_fallbacks(): void
    {
        // An upgraded site may lack every key added later: read it the way Consent and Processor do.
        $rows = $this->values(SettingsStatus::privacyRows([], false));
        $this->assertSame('Off: tracking does not check consent', $rows['Visitor consent']);
        $this->assertSame('Stored in full', $rows['IP addresses']);
        $this->assertSame('Recognized with a cookie', $rows['Returning visitors']);
        $this->assertSame('Kept indefinitely; archives kept indefinitely', $rows['Retention']);
        $this->assertSame('Data and settings are kept', $rows['When the plugin is deleted']);
        $this->assertTrue(SettingsStatus::privacyReviewPending([]));
        $this->assertFalse(SettingsStatus::privacyReviewPending(['privacy_review_notice' => 'no']));
    }

    public function test_missing_consent_source_needs_attention_only_when_identifiers_are_collected(): void
    {
        $gdpr = ['gdpr_enabled' => 'on', 'set_tracker_cookie' => 'on'];
        $this->assertTrue(SettingsStatus::consentSourceMissing($gdpr, false));
        $this->assertFalse(SettingsStatus::consentSourceMissing($gdpr, true));
        $cookieless = ['gdpr_enabled' => 'on', 'set_tracker_cookie' => 'no', 'hash_ip' => 'on'];
        $this->assertFalse(SettingsStatus::consentSourceMissing($cookieless, false));
        $this->assertSame('attention', SettingsStatus::privacyRows($gdpr, false)[0]['state']);
        $this->assertSame('neutral', SettingsStatus::privacyRows($cookieless, false)[0]['state']);
        $this->assertSame('Required, through SlimStat consent banner', SettingsStatus::privacyRows($gdpr + ['consent_integration' => 'slimstat_banner'], true)[0]['value']);
    }

    public function test_strict_consent_needs_a_source_even_for_cookieless_settings(): void
    {
        Functions\when('wp_get_consent_type')->justReturn('optin');
        $settings = ['gdpr_enabled' => 'on', 'consent_strict' => 'on', 'set_tracker_cookie' => 'off', 'anonymize_ip' => 'on'];
        self::assertTrue(SettingsStatus::consentSourceMissing($settings, false));
        self::assertSame('Required for all analytics; no working consent source: no visits are counted', SettingsStatus::privacyRows($settings, false)[0]['value']);
        self::assertSame('neutral', SettingsStatus::privacyRows($settings + ['consent_integration' => 'wp_consent_api'], true)[0]['state']);
    }

    public function test_api_without_a_registered_banner_needs_a_setup_check_even_after_review_is_dismissed(): void
    {
        Functions\when('wp_get_consent_type')->justReturn('');
        $settings = ['gdpr_enabled' => 'on', 'consent_strict' => 'on', 'privacy_review_notice' => 'no'];
        foreach (['wp_consent_api', 'real_cookie_banner'] as $source) {
            $saved = $settings + ['consent_integration' => $source];
            $privacy = SettingsStatus::privacyRows($saved, true)[0];
            self::assertSame('attention', $privacy['state']);
            self::assertSame('WP Consent API is active; connect and test your consent banner', $privacy['value']);
            self::assertSame('consent_integration', $privacy['anchor']);
            $setup = SettingsStatus::setupRows($saved, [], false, true)[3];
            self::assertSame('attention', $setup['state']);
            self::assertSame('Check your consent banner connection', $setup['value']);
            self::assertSame('consent_integration', $setup['anchor']);
        }
        self::assertSame('neutral', SettingsStatus::privacyRows($settings + ['consent_integration' => 'slimstat_banner'], true)[0]['state']);
        self::assertSame('neutral', SettingsStatus::privacyRows(['gdpr_enabled' => 'off', 'consent_integration' => 'wp_consent_api'], true)[0]['state']);
        self::assertSame('Required for all analytics; no working consent source: no visits are counted', SettingsStatus::privacyRows($settings + ['consent_integration' => 'wp_consent_api'], false)[0]['value']);
    }

    public function test_registered_consent_types_do_not_claim_that_a_banner_is_missing(): void
    {
        foreach (['optin', 'optout'] as $type) {
            Functions\when('wp_get_consent_type')->justReturn($type);
            $settings = ['gdpr_enabled' => 'on', 'consent_strict' => 'on', 'consent_integration' => 'wp_consent_api', 'privacy_review_notice' => 'no'];
            self::assertSame('Required, through WP Consent API', SettingsStatus::privacyRows($settings, true)[0]['value']);
            self::assertSame('neutral', SettingsStatus::setupRows($settings, [], false, true)[3]['state']);
        }
    }

    public function test_retention_matches_the_purge_job(): void
    {
        // wp_slimstat_purge() archives unless auto_purge_delete is exactly 'no'.
        $this->assertSame('Deleted after 30 days; archives kept indefinitely', $this->values(SettingsStatus::privacyRows(['auto_purge' => 30, 'auto_purge_delete' => 'no'], false))['Retention']);
        $this->assertSame('Archived after 30 days; archives kept indefinitely', $this->values(SettingsStatus::privacyRows(['auto_purge' => 30], false))['Retention']);
        $this->assertSame('Archived after 30 days; archives deleted after 90 days', $this->values(SettingsStatus::privacyRows(['auto_purge' => 30, 'auto_purge_delete' => 'on', 'archive_retention_days' => 90], false))['Retention']);
        // Archive expiry runs even when live data is kept or deleted outright.
        $this->assertSame('Kept indefinitely; archives deleted after 90 days', $this->values(SettingsStatus::privacyRows(['auto_purge' => 0, 'archive_retention_days' => 90], false))['Retention']);
        $this->assertSame('Deleted after 30 days; archives deleted after 7 days', $this->values(SettingsStatus::privacyRows(['auto_purge' => 30, 'auto_purge_delete' => 'no', 'archive_retention_days' => 7], false))['Retention']);
    }

    public function test_setup_rows_flag_real_problems_and_link_to_the_fix(): void
    {
        $ok = SettingsStatus::setupRows(['privacy_review_notice' => 'no'], [], false, false);
        $this->assertSame(['ok', 'ok', 'neutral', 'neutral'], array_column($ok, 'state'));
        $this->assertSame([1, 6, 2, 9], array_column($ok, 'tab'));

        $skipped = SettingsStatus::setupRows([], [301, time()], false, false);
        $this->assertSame('ok', $skipped[1]['state'], 'A bot or excluded IP is SlimStat working, not an error.');
        $failed = SettingsStatus::setupRows(['is_tracking' => 'no', 'geolocation_provider' => 'dbip'], [101, time()], true, false);
        $this->assertSame(['attention', 'attention', 'attention', 'attention'], array_column($failed, 'state'));
    }
}
