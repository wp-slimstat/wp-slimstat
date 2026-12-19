<?php
/** @license GPL-2.0-or-later */
namespace WpSlimstat\Tests\Integration;

use Brain\Monkey\Functions;
use SlimStat\Services\Admin\InsightPanel;

class InsightPromotionTest extends IntegrationTestCase {
    protected function setUp(): void {
        parent::setUp();
        Functions\stubs([
            'get_current_blog_id' => 1,
            'get_current_user_id' => 7,
            'get_user_meta' => [],
            'wp_create_nonce' => static fn($action) => hash('sha256', $action),
        ]);
        \Patchwork\redefine('SlimStat\\Utils\\ProLinks::activation', static fn() => '');
        \Patchwork\redefine('SlimStat\\Services\\ProLicense::action', static fn() => []);
    }

    private function render(string $placement = 'post-editor'): string {
        ob_start();
        try { InsightPanel::preview($placement, 'Benefit'); return ob_get_contents(); }
        finally { ob_end_clean(); }
    }

    public function test_each_invitation_keeps_its_context_and_attribution(): void {
        foreach (['post-editor' => 'Explore Pro page insights', 'dashboard-home' => 'See the Pro live chart', 'order-journey' => 'Explore Pro order insights'] as $placement => $label) {
            $html = $this->render($placement);
            $this->assertStringContainsString('page=slimpro', $html);
            $this->assertStringContainsString('utm_content=' . $placement . '#ss-pro-' . $placement, $html);
            $this->assertStringContainsString($label, $html);
            $this->assertStringContainsString('Hide Pro preview', $html);
        }
    }

    public function test_dismissal_is_for_the_current_user_site_and_placement(): void {
        Functions\when('get_user_meta')->alias(static function ($user, $key) {
            return $user === 7 && $key === 'slimstat_notice_dismissals_1'
                ? ['insight-post-editor' => ['stamp' => hash('sha256', 'insight-preview'), 'until' => 0]] : [];
        });
        $this->assertSame('', $this->render());
        $this->assertStringContainsString('See the Pro live chart', $this->render('dashboard-home'));
        Functions\when('get_current_user_id')->justReturn(8);
        $this->assertStringContainsString('Explore Pro page insights', $this->render());
        Functions\when('get_current_user_id')->justReturn(7);
        Functions\when('get_current_blog_id')->justReturn(2);
        $this->assertStringContainsString('Explore Pro page insights', $this->render());
    }

    public function test_notifications_off_and_non_buyers_do_not_get_promotions(): void {
        \wp_slimstat::$settings['display_notifications'] = 'off';
        $this->assertSame('', $this->render());
        \wp_slimstat::$settings['display_notifications'] = 'on';
        $this->capability = false;
        $this->assertSame('', $this->render());
    }

    public function test_inactive_plugin_offers_activation_not_another_purchase(): void {
        \Patchwork\redefine('SlimStat\\Utils\\ProLinks::activation', static fn() => 'https://example.test/wp-admin/plugins.php');
        $html = $this->render();
        $this->assertStringContainsString('Activate Pro', $html);
        $this->assertStringContainsString('plugins.php', $html);
        $this->assertStringNotContainsString('pricing', $html);
        $this->assertStringNotContainsString('Hide Pro preview', $html);
    }

    public function test_license_recovery_survives_promotional_dismissal_and_opt_out(): void {
        \wp_slimstat::$settings['display_notifications'] = 'off';
        \Patchwork\redefine('SlimStat\\Services\\ProLicense::action', static fn() => ['Open License settings', 'https://example.test/wp-admin/admin.php?page=slimconfig&tab=8', false]);
        $html = $this->render();
        $this->assertStringContainsString('Open License settings', $html);
        $this->assertStringNotContainsString('pricing', $html);
        $this->assertStringNotContainsString('Hide Pro preview', $html);
    }
}
