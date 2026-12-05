<?php
namespace WpSlimstat\Tests\Unit\Tracker;

use SlimStat\Tracker\AutomatedTraffic;
use Brain\Monkey\Functions;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

class AutomatedTrafficTest extends WpSlimstatTestCase
{
    public function test_never_enabled_site_does_not_query_a_missing_option_or_register_an_observer(): void
    {
        $local = $GLOBALS['wpdb'] ?? null;
        $analytics = \wp_slimstat::$wpdb;
        try {
            $GLOBALS['wpdb'] = (object) ['prefix' => 'wp_', 'dbhost' => 'test', 'dbname' => 'test'];
            \wp_slimstat::$wpdb = $GLOBALS['wpdb'];
            Functions\expect('wp_load_alloptions')->once()->andReturn([]);
            Functions\expect('get_option')->never();
            Functions\expect('add_action')->never();
            AutomatedTraffic::schedule(10);
        } finally {
            $GLOBALS['wpdb'] = $local;
            \wp_slimstat::$wpdb = $analytics;
        }
    }

    /** @dataProvider paths */
    public function test_path_matching(string $uri, string $pattern, bool $matches): void
    {
        $this->stubCommonWpFunctions();
        self::assertSame($matches, AutomatedTraffic::matchesPath($uri, $pattern));
    }

    public static function paths(): array
    {
        return [
            ['/.env', '/.env', true],
            ['/.ENV.local?source=home', '/.env*', true],
            ['/%2eenv', '/.env', true],
            ['/a+b', '/a+b', true],
            ['/a%20b', '/a b', true],
            ['/?file=/.env', '/.env', false],
            ['/article/.env-example', '/.env*', false],
            ['/environment', '/.env', false],
            ['/anything', '/(.*)', false],
            ['/%252eenv', '/.env', false],
            ['/%252eenv', '/%252eenv', true],
            ['/env', '/%252eenv', false],
            ['/report%2cprivate', '/report%2cprivate', true],
            ['/report', '/report%2cprivate', false],
            ['/file1', '/file!', true],
            ['/file12', '/file!', false],
        ];
    }

    public function test_rules_bound_work_and_only_accept_error_statuses(): void
    {
        $rules = AutomatedTraffic::rules([
            'automated_error_codes' => '404, 403, 500,200,302,404, 599,600,4xx',
            'automated_error_count' => '-1', 'automated_error_window' => '999999',
            'automated_paths' => "/.env\n/vendor/*",
        ]);
        self::assertSame([404, 403, 500, 599], $rules['codes']);
        self::assertSame(2, $rules['count']);
        self::assertSame(3600, $rules['window']);
        self::assertSame('/.env,/vendor/*', $rules['paths']);
        self::assertFalse(AutomatedTraffic::enabled([]));
        self::assertFalse(AutomatedTraffic::enabled(['automated_paths' => '  ']));
        self::assertTrue(AutomatedTraffic::enabled(['automated_errors' => 'on']));
    }
}
