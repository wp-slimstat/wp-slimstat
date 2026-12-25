<?php
declare(strict_types=1);

namespace WpSlimstat\Tests\Unit\Ecommerce;

use Brain\Monkey\Functions;
use SlimStat\Ecommerce\Integration;
use SlimStat\Tracker\Utils;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

class PrefetchAttributionTest extends WpSlimstatTestCase
{
    /** @dataProvider headers */
    public function test_prefetch_cannot_reuse_an_eligible_cookie(array $headers, string $exclude, bool $eligible): void
    {
        $server = $_SERVER;
        $cookies = $_COOKIE;
        $settings = \wp_slimstat::$settings;
        $db = $GLOBALS['wpdb'] ?? null;
        $analytics = \wp_slimstat::$wpdb;
        $programmatic = \wp_slimstat::$is_programmatic_tracking;
        try {
            $this->stubCommonWpFunctions();
            Functions\when('apply_filters')->returnArg(2);
            Functions\when('wp_get_current_user')->justReturn(null);
            Functions\when('home_url')->justReturn('https://example.test/');
            Functions\when('wp_parse_url')->alias('parse_url');
            Functions\when('esc_url_raw')->returnArg();
            Functions\when('get_option')->alias(static function ($key, $default = false) { return $default; });
            Functions\when('wp_parse_str')->justReturn(null); // These fixture URLs have no query string.
            Functions\when('wc_get_page_id')->justReturn(9);
            \wp_slimstat::$is_programmatic_tracking = false;
            \wp_slimstat::$settings = array_merge($settings, [
                'tracking' => 'on', 'set_tracker_cookie' => 'on', 'gdpr_enabled' => 'off',
                'use_slimstat_banner' => 'off', 'consent_integration' => '', 'anonymous_tracking' => 'off',
                'do_not_track' => 'off', 'ignore_prefetch' => $exclude, 'ignore_ip' => '',
            ]);
            $_SERVER = $headers + ['HTTP_REFERER' => 'https://example.test/checkout/', 'HTTP_USER_AGENT' => 'Mozilla/5.0', 'REMOTE_ADDR' => '192.0.2.1'];
            $_COOKIE = ['slimstat_tracking_code' => Utils::getValueWithChecksum(123, Utils::DOMAIN_VISIT)];
            $row = ['resource' => '/checkout/'];
            $mock = \Mockery::mock('wpdb');
            $mock->prefix = 'wp_';
            $mock->last_error = '';
            $mock->shouldReceive('prepare')->twice()->andReturn('eligible visit query');
            $mock->shouldReceive('get_row')->once()->with('eligible visit query', ARRAY_A)->andReturn($row);
            $GLOBALS['wpdb'] = \wp_slimstat::$wpdb = $mock;
            $method = new \ReflectionMethod(Integration::class, 'trackedPage');
            $method->setAccessible(true);
            self::assertSame($eligible ? $row : null, $method->invoke(null));
            $prefetched = ['visit_id' => 123, 'browser_type' => 0, 'resource' => '/product/', 'content_type' => 'cpt:product', 'notes' => ['pre:yes']];
            $pending = $prefetched;
            $pending['notes'][] = 'ec:pending';
            self::assertSame($pending, Integration::markPageview($prefetched), 'Speculative pageviews remain pending without commerce stage markers');
            $visited = $prefetched;
            $visited['notes'] = [];
            self::assertContains('ec:eligible', Integration::markPageview($visited)['notes']);
            self::assertContains('ec:product', Integration::markPageview($visited)['notes']);
            foreach ([
                ['content_type' => '404'],
                ['resource' => '/uploads/missing.png'],
                ['resource' => '/checkout/order-received/123/undefinedwc/store/v1/cart/'],
            ] as $noise) {
                foreach ([[], ['pre:yes']] as $notes) {
                    $hit = array_merge($visited, $noise, ['notes' => $notes]);
                    self::assertSame($hit, Integration::markPageview($hit), 'Non-pages cannot become eligible or pending commerce activity');
                }
            }
        } finally {
            $_SERVER = $server;
            $_COOKIE = $cookies;
            \wp_slimstat::$settings = $settings;
            $GLOBALS['wpdb'] = $db;
            \wp_slimstat::$wpdb = $analytics;
            \wp_slimstat::$is_programmatic_tracking = $programmatic;
        }
    }

    public static function headers(): array
    {
        return [
            [[], 'on', true],
            [['HTTP_SEC_PURPOSE' => 'prefetch;prerender'], 'on', false],
            [['HTTP_PURPOSE' => 'prefetch'], 'on', false],
            [['HTTP_X_MOZ' => 'prefetch'], 'on', false],
            [['HTTP_X_PURPOSE' => 'preview'], 'on', false],
            [['HTTP_SEC_PURPOSE' => 'prefetch'], 'off', true],
            [['HTTP_X_MOZ' => ['prefetch']], 'off', false],
            [['HTTP_X_PURPOSE' => ['preview']], 'on', false],
        ];
    }
}
