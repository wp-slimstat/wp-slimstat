<?php
declare(strict_types=1);
namespace WpSlimstat\Tests\Unit\Reports;

use Brain\Monkey\Functions;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

final class ReportLookupTest extends WpSlimstatTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 3) . '/admin/view/wp-slimstat-reports.php';
        Functions\when('get_current_blog_id')->justReturn(1);
        Functions\when('sanitize_user')->alias(static fn($login, $strict = false) => (string) $login);
        Functions\when('wp_cache_get')->justReturn(false);
        if (property_exists('wp_slimstat_reports', 'user_login_results')) {
            $property = new \ReflectionProperty('wp_slimstat_reports', 'user_login_results');
            $property->setAccessible(true);
            $property->setValue(null, []);
        }
    }

    public function test_batch_priming_includes_network_users_without_restricting_unicode_logins(): void
    {
        Functions\expect('get_users')->once()->with([
            'blog_id' => 0, 'login__in' => ['Élodie', 'user'],
            'fields' => 'all_with_meta', 'count_total' => false,
        ])->andReturn([]);
        \wp_slimstat_reports::prime_users_by_login(['Élodie', 'user', 'Élodie', '', null]);
        self::assertTrue(true);
    }

    public function test_misses_are_cached_only_after_native_lookup_and_keep_case_sensitive_keys(): void
    {
        $user = (object) ['ID' => 5, 'user_login' => 'Case'];
        Functions\expect('get_user_by')->once()->with('login', 'case')->andReturn(false);
        Functions\expect('get_user_by')->once()->with('login', 'Case')->andReturn($user);
        self::assertFalse(\wp_slimstat_reports::resolve_user_by_login('case'));
        self::assertFalse(\wp_slimstat_reports::resolve_user_by_login('case'));
        self::assertSame($user, \wp_slimstat_reports::resolve_user_by_login('Case'));
        self::assertSame($user, \wp_slimstat_reports::resolve_user_by_login('Case'));
    }

    public function test_batch_results_do_not_infer_absence_from_php_collation(): void
    {
        $user = (object) ['ID' => 6, 'user_login' => 'Élodie'];
        Functions\expect('get_users')->once()->andReturn([$user]);
        Functions\expect('get_user_by')->once()->with('login', 'elodie')->andReturn($user);
        \wp_slimstat_reports::prime_users_by_login(['elodie']);
        self::assertSame($user, \wp_slimstat_reports::resolve_user_by_login('elodie'));
    }
}
