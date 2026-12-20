<?php
/** @license GPL-2.0-or-later */
declare(strict_types=1);
namespace WpSlimstat\Tests\Integration;
use Brain\Monkey\Functions;

/** Release-specific copy, update-anchored expiry and administrator-only actions. */
class ReleaseNoticeTest extends IntegrationTestCase
{
    private array $meta = [];
    private array $scripts = [];
    private int $user = 1;
    protected function setUp(): void
    {
        parent::setUp();
        if (!defined('DAY_IN_SECONDS')) { define('DAY_IN_SECONDS', 86400); }
        Functions\when('get_current_user_id')->alias(fn() => $this->user);
        Functions\when('get_user_option')->alias(fn($key) => $this->meta[$this->user][$key] ?? false);
        Functions\when('get_user_meta')->alias(fn($id, $key) => $this->meta[$id][$key] ?? '');
        Functions\when('add_user_meta')->alias(function ($id, $key, $value) { if (!isset($this->meta[$id][$key])) { $this->meta[$id][$key] = $value; } return true; });
        Functions\when('update_user_meta')->alias(function ($id, $key, $value) { $this->meta[$id][$key] = $value; return true; });
        Functions\when('wp_enqueue_style')->justReturn(null);
        Functions\when('wp_enqueue_script')->alias(function ($handle) { $this->scripts[] = $handle; });
        Functions\when('wp_localize_script')->justReturn(null);
        Functions\when('get_current_screen')->justReturn((object) ['id' => 'dashboard']);
        Functions\when('get_current_blog_id')->justReturn(1);
        Functions\when('wp_create_nonce')->justReturn('n0nce');
        Functions\when('esc_attr__')->returnArg();
        Functions\when('current_user_can')->alias(fn() => $this->capability);
        \wp_slimstat::$settings['notice_latest_news'] = 'on';
        \wp_slimstat::$settings['display_notifications'] = 'on';
        \wp_slimstat::$settings['ignore_content_types'] = [];
        $this->optionStore['slimstat_release_notice_since'] = ['version' => SLIMSTAT_ANALYTICS_VERSION, 'since' => time()];
        \Patchwork\redefine('SlimStat\\Utils\\ProLinks::activation', static fn() => '');
    }
    protected function tearDown(): void
    {
        unset(\wp_slimstat::$settings['notice_latest_news']);
        parent::tearDown();
    }
    private function render(bool $pro = false, ?bool $migration = false, bool $commerce = true, string $placement = 'notice'): string
    {
        ob_start();
        try { \wp_slimstat_admin::show_latest_news($pro, $migration, $commerce, $placement); return (string) ob_get_contents(); }
        finally { ob_end_clean(); }
    }
    public function test_release_copy_and_links_distinguish_new_pro_features_from_free(): void
    {
        $html = $this->render();
        foreach (['New with SlimStat 6.1.5', 'Your stats, right where you work.', 'Today’s traffic', 'Dashboard', 'Page insights', 'Post editor', 'Order insights', 'WooCommerce', "Explore what's new", 'Discover Pro', 'role="status"', 'aria-labelledby="slimstat-release-title"', 'data-notice-key="release-6-1-5"'] as $copy) {
            $this->assertStringContainsString($copy, $html);
        }
        $this->assertStringNotContainsString('class="slimstat-release-feature"', $html);
        $this->assertSame(0, substr_count($html, 'class="slimstat-release-badge"'));
        $this->assertStringNotContainsString('28 days of traffic', $html);
        $this->assertStringContainsString('#ss-pro-new-insights', $html);
        $this->assertStringContainsString('https://wp-slimstat.com/pricing/?utm_source=wp-slimstat', $html);
        $this->assertStringContainsString('utm_campaign=release-6-1-5', $html);
        $this->assertStringNotContainsString('full path', $html);
        $this->assertStringNotContainsString('SlimStat 6 is here', $html);
        $this->assertSame('', $this->render(false, false, true, 'bar'));
        $this->assertContains('slimstat-promotions', $this->scripts);
    }
    public function test_feature_highlights_link_to_workflows_with_attribution(): void
    {
        foreach ([false, true] as $pro) {
            $html = $this->render($pro, false, false);
            $this->assertSame(3, substr_count($html, 'class="slimstat-release-feature-link"'));
            $this->assertStringContainsString('index.php#slimstat_dashboard_insights', $html);
            $this->assertStringContainsString('href="https://example.test/wp-admin/edit.php"', $html);
            $this->assertStringContainsString('#ss-pro-order-journey', $html);
            foreach (['post-editor', 'dashboard-home', 'order-journey'] as $placement) {
                $this->assertStringContainsString('data-promotion-content="' . $placement . '"', $html);
            }
        }
    }
    public function test_disabled_hidden_and_unavailable_features_link_to_their_guide(): void
    {
        \wp_slimstat::$settings['dashboard_summary'] = 'off';
        \wp_slimstat::$settings['editor_insights'] = 'off';
        $html = $this->render(false, false, false);
        $this->assertStringContainsString('#ss-pro-dashboard-home', $html);
        $this->assertStringContainsString('#ss-pro-post-editor', $html);
        $this->assertStringNotContainsString('index.php#slimstat_dashboard_insights', $html);
        \wp_slimstat::$settings['dashboard_summary'] = 'on';
        $this->meta[1]['metaboxhidden_dashboard'] = ['slimstat_dashboard_insights'];
        $this->assertStringContainsString('#ss-pro-dashboard-home', $this->render());
        \wp_slimstat::$settings['editor_insights'] = 'on';
        Functions\when('current_user_can')->alias(fn($cap) => 'edit_posts' !== $cap);
        $this->assertStringContainsString('edit.php?post_type=page', $this->render());
    }
    public function test_editor_links_respect_content_type_exclusions(): void
    {
        foreach ([false, true] as $pro) {
            foreach ([[['post'], 'edit.php?post_type=page'], [['page'], 'edit.php"'], [['post', 'page'], '#ss-pro-post-editor'], [['p*'], '#ss-pro-post-editor']] as [$excluded, $destination]) {
                \wp_slimstat::$settings['ignore_content_types'] = $excluded;
                $this->assertStringContainsString($destination, $this->render($pro));
            }
        }
        \wp_slimstat::$settings['ignore_content_types'] = ['post'];
        Functions\when('current_user_can')->alias(fn($cap) => 'edit_pages' !== $cap);
        $this->assertStringContainsString('#ss-pro-post-editor', $this->render());
    }
    public function test_customers_get_discovery_or_recovery_instead_of_a_purchase_pitch(): void
    {
        $html = $this->render(true);
        foreach (['Deeper insights, right where you work.', 'Explore your Pro features', 'Page trends', '28 days of traffic', 'Live activity', 'Last 30 minutes', 'Time to order', 'WooCommerce'] as $copy) {
            $this->assertStringContainsString($copy, $html);
        }
        $this->assertSame(3, substr_count($html, 'class="slimstat-release-badge"'));
        $this->assertStringNotContainsString('Today’s traffic', $html);
        $this->assertStringContainsString('Manage your Pro account', $html);
        $this->assertStringNotContainsString('Discover Pro', $html);
        \Patchwork\redefine('SlimStat\\Services\\ProLicense::action', static fn() => ['Activate license', 'https://example.test/wp-admin/admin.php?page=slimconfig&tab=8', false]);
        $locked = $this->render();
        $this->assertStringContainsString('Activate license', $locked);
        $this->assertStringContainsString('Today’s traffic', $locked);
        $this->assertStringNotContainsString('28 days of traffic', $locked);
        $this->assertStringContainsString("Explore what's new", $locked);
        $this->assertStringContainsString('page=slimconfig', $locked);
        $this->assertStringNotContainsString('Discover Pro', $locked);
    }
    public function test_inactive_pro_gets_activation_and_woocommerce_requirement_stays_visible(): void
    {
        \Patchwork\redefine('SlimStat\\Utils\\ProLinks::activation', static fn() => 'https://example.test/wp-admin/plugins.php');
        $html = $this->render(false, false, false);
        $this->assertStringContainsString('Activate Pro', $html);
        $this->assertStringContainsString('WooCommerce', $html);
        $this->assertStringNotContainsString('Discover Pro', $html);
    }
    public function test_render_never_starts_or_extends_the_update_window(): void
    {
        unset($this->optionStore['slimstat_release_notice_since']);
        $before = $this->optionStore;
        $this->assertSame('', $this->render());
        $this->assertSame($before, $this->optionStore);
        $this->assertSame([], $this->meta);
    }
    public function test_only_a_successfully_saved_new_version_starts_the_window_once(): void
    {
        unset($this->optionStore['slimstat_release_notice_since']);
        $this->optionStore['slimstat_options'] = ['version' => '6.1.4'];
        \wp_slimstat_admin::record_release_notice('6.1.4');
        $this->assertArrayNotHasKey('slimstat_release_notice_since', $this->optionStore);
        $this->optionStore['slimstat_options']['version'] = SLIMSTAT_ANALYTICS_VERSION;
        \wp_slimstat_admin::record_release_notice('6.1.4');
        $anchor = $this->optionStore['slimstat_release_notice_since'];
        $this->assertSame(SLIMSTAT_ANALYTICS_VERSION, $anchor['version']);
        $this->assertEqualsWithDelta(time(), $anchor['since'], 2);
        $this->optionStore['slimstat_release_notice_since']['since'] -= DAY_IN_SECONDS;
        $original = $this->optionStore['slimstat_release_notice_since'];
        \wp_slimstat_admin::record_release_notice('6.1.4');
        \wp_slimstat_admin::record_release_notice(SLIMSTAT_ANALYTICS_VERSION);
        $this->render();
        $this->assertSame($original, $this->optionStore['slimstat_release_notice_since']);
        $this->assertSame([], $this->meta);
    }
    public function test_fresh_install_and_downgrade_do_not_create_an_announcement(): void
    {
        unset($this->optionStore['slimstat_release_notice_since']);
        $this->optionStore['slimstat_options'] = ['version' => SLIMSTAT_ANALYTICS_VERSION];
        foreach (['', SLIMSTAT_ANALYTICS_VERSION, '99.0.0'] as $from) { \wp_slimstat_admin::record_release_notice($from); }
        $this->assertArrayNotHasKey('slimstat_release_notice_since', $this->optionStore);
    }
    public function test_expiry_is_fourteen_days_from_update_for_every_user(): void
    {
        $this->optionStore['slimstat_release_notice_since']['since'] = time() - 13 * DAY_IN_SECONDS;
        $this->assertStringContainsString('slimstat-release-notice', $this->render());
        $this->optionStore['slimstat_release_notice_since']['since'] = time() - 14 * DAY_IN_SECONDS;
        $this->assertSame('', $this->render());
        $this->user = 2;
        $this->assertSame('', $this->render());
        $this->optionStore['slimstat_release_notice_since']['since'] = time() + DAY_IN_SECONDS;
        $this->assertSame('', $this->render());
    }
    public function test_dismissal_is_scoped_to_user_site_and_version(): void
    {
        $this->meta[1]['slimstat_release_60_dismissed'] = 1;
        $this->meta[1]['slimstat_notice_dismissals_1_release-6-1-4'] = ['stamp' => hash('sha256', '6.1.4'), 'until' => 0];
        $this->assertNotSame('', $this->render());
        $this->meta[1]['slimstat_notice_dismissals_1_release-6-1-5'] = ['stamp' => hash('sha256', SLIMSTAT_ANALYTICS_VERSION), 'until' => 0];
        $this->assertSame('', $this->render());
        $this->user = 2;
        $this->assertNotSame('', $this->render());
        $this->user = 1;
        Functions\when('get_current_blog_id')->justReturn(2);
        $this->assertNotSame('', $this->render());
    }
    public function test_outdated_content_and_hidden_or_unauthorized_notices_stay_hidden(): void
    {
        $this->optionStore['slimstat_release_notice_since']['version'] = '6.1.4';
        $this->assertSame('', $this->render());
        $this->optionStore['slimstat_release_notice_since']['version'] = SLIMSTAT_ANALYTICS_VERSION;
        $this->assertSame('', $this->render(false, true));
        \wp_slimstat::$settings['display_notifications'] = 'no';
        $this->assertSame('', $this->render());
        \wp_slimstat::$settings['display_notifications'] = 'on';
        $this->capability = false;
        $this->assertSame('', $this->render());
        $this->assertSame([], $this->meta);
        $this->assertSame([], $this->scripts);
    }
    public function test_badges_keep_their_independent_existing_window(): void
    {
        $m = new \ReflectionMethod('wp_slimstat_admin', 'new_badge');
        $this->optionStore['slimstat_test_since'] = time() - 8 * DAY_IN_SECONDS;
        $this->assertSame('', $m->invoke(null, 'slimstat_test_since', 7));
        $this->assertStringContainsString('New', $m->invoke(null, 'slimstat_test_since', 15));
        $this->assertSame(15, $m->getParameters()[1]->getDefaultValue());
    }
    public function test_staged_update_preserves_migration_information_and_adds_only_an_authorized_pro_link(): void
    {
        Functions\when('wp_strip_all_tags')->alias(static fn($value) => strip_tags($value));
        $render = static function ($response) { ob_start(); \wp_slimstat_admin::show_update_message([], $response); return (string) ob_get_clean(); };
        $this->assertSame('', $render((object) []), 'No pending notice means no invented update');
        $offer = (object) ['upgrade_notice' => '<b>Back up before migration.</b> Added columns remain compatible.'];
        $html = $render($offer);
        $this->assertStringContainsString('Back up before migration. Added columns remain compatible.', $html);
        $this->assertStringContainsString('utm_campaign=update-notice', $html);
        $this->capability = false;
        $this->assertStringNotContainsString('<a', $render($offer));
    }
}
