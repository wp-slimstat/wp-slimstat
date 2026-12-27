<?php
/**
 * Unit tests for Wave 5 frontend boot & tracker hot-path optimizations:
 * - Utils::clearErrorDetail() skips wp_options SELECT when absent from alloptions
 * - Utils::getSearchTerms() fast-exits on no-query referers and decodes search queries
 * - RestApiManager defers controller instantiation until register_routes()
 *
 * @package WpSlimstat
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace WpSlimstat\Tests\Unit\Tracker;

use Brain\Monkey\Functions;
use SlimStat\Providers\RestApiManager;
use SlimStat\Tracker\Utils;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

class TrackerHotPathOptimizationsTest extends WpSlimstatTestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['wp_object_cache']);
        parent::tearDown();
    }

    public function testClearErrorDetailSkipsGetOptionWhenAbsentFromAlloptions(): void
    {
        $getOptionCalls             = 0;
        $GLOBALS['wp_object_cache'] = new \stdClass();

        Functions\stubs([
            'wp_cache_get' => static fn(string $key, string $group = '') => ('alloptions' === $key && 'options' === $group)
                ? ['slimstat_options' => 'a:0:{}']
                : false,
            'get_option' => static function () use (&$getOptionCalls) {
                $getOptionCalls++;
                return '';
            },
        ]);

        Utils::clearErrorDetail();

        $this->assertSame(0, $getOptionCalls, 'Healthy sites without slimstat_tracker_error_detail in alloptions must not query wp_options');
    }

    public function testClearErrorDetailReadsOptionWhenPresentInAlloptions(): void
    {
        $getOptionCalls             = 0;
        $GLOBALS['wp_object_cache'] = new \stdClass();

        Functions\stubs([
            'wp_cache_get' => static fn(string $key, string $group = '') => ('alloptions' === $key && 'options' === $group)
                ? ['slimstat_tracker_error_detail' => 'Table missing']
                : false,
            'get_option' => static function (string $key, $default = false) use (&$getOptionCalls) {
                $getOptionCalls++;
                return 'slimstat_tracker_error_detail' === $key ? 'Table missing' : $default;
            },
        ]);

        Utils::clearErrorDetail();

        $this->assertSame(1, $getOptionCalls, 'When slimstat_tracker_error_detail exists in alloptions, clearErrorDetail must inspect and clear it');
    }

    public function testGetSearchTermsReturnsEmptyWithoutQueryAndExtractsSearchParam(): void
    {
        Functions\stubs([
            'wp_parse_url'        => static fn(string $url) => parse_url($url),
            'sanitize_text_field' => static fn(string $str): string => trim($str),
        ]);

        $this->assertSame('', Utils::getSearchTerms(''));
        $this->assertSame('', Utils::getSearchTerms('https://www.google.com/'));
        $this->assertSame('', Utils::getSearchTerms('https://example.org/blog/post/'));
        $this->assertSame('wordpress analytics', Utils::getSearchTerms('https://www.google.com/search?q=wordpress+analytics'));
        $this->assertSame('slimstat', Utils::getSearchTerms('https://example.org/?s=slimstat'));
    }

    public function testRestApiManagerDefersControllerInstantiationUntilRegisterRoutes(): void
    {
        $filterCalls = 0;
        $registered  = [];

        Functions\stubs([
            'add_action'          => static fn(): bool => true,
            'register_rest_route' => static function (string $ns, string $route) use (&$registered): bool {
                $registered[] = $ns . $route;
                return true;
            },
            'apply_filters' => static function (string $hook, $value = null) use (&$filterCalls) {
                if ('slimstat_rest_controllers' === $hook) {
                    $filterCalls++;
                }
                return $value;
            },
        ]);

        RestApiManager::run();
        $this->assertSame(0, $filterCalls, 'RestApiManager::run() must not eagerly instantiate REST controllers on non-REST requests');

        RestApiManager::register_routes();
        $this->assertSame(1, $filterCalls, 'RestApiManager::register_routes() must load controllers once on rest_api_init');
        $this->assertNotEmpty($registered);
    }

    public function testRoutingResolvesHashedAssetUrlEvenWithoutRewriteQueryVar(): void
    {
        $hash = md5('https://example.testslimstat');

        $fromUri = \SlimStat\Tracker\Routing::resolveRequestedHash('', "/{$hash}.js/?ver=6.1.5");
        $this->assertSame($hash, $fromUri['hash'], 'Hashed JS path must resolve even when rewrite query var is empty');

        $fromCss = \SlimStat\Tracker\Routing::resolveRequestedHash('', "/subsite/{$hash}.css");
        $this->assertSame($hash, $fromCss['hash'], 'Hashed CSS path must resolve on subdirectory installs');

        $fromQueryVar = \SlimStat\Tracker\Routing::resolveRequestedHash($hash, '/?slimstat_tracker=' . $hash);
        $this->assertSame($hash, $fromQueryVar['hash'], 'Explicit rewrite query var takes precedence');

        $ordinary = \SlimStat\Tracker\Routing::resolveRequestedHash('', '/blog/hello-world/');
        $this->assertSame('', $ordinary['hash'], 'Ordinary public pages must not match a hashed tracker asset');
    }
}
