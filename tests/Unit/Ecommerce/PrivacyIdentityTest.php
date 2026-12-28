<?php
declare(strict_types=1);
namespace WpSlimstat\Tests\Unit\Ecommerce;

use Brain\Monkey\Functions;
use SlimStat\Ecommerce\Integration;
use SlimStat\Ecommerce\SplitUpgrade;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

class PrivacyIdentityTest extends WpSlimstatTestCase
{
    /** @dataProvider identifiers */
    public function test_direct_identity_is_separate_from_positive_visit_identity(string $method, string $column, bool $legacy): void
    {
        $core = $GLOBALS['wpdb'] ?? null;
        $analytics = \wp_slimstat::$wpdb;
        $options = $GLOBALS['slimstat_test_options'] ?? [];
        $db = \Mockery::mock(\wpdb::class);
        $db->prefix = 'wp_';
        $db->last_error = '';
        $db->shouldReceive('prepare')->andReturnUsing(static function ($sql, ...$args) {
            if (isset($args[0]) && is_array($args[0])) { $args = $args[0]; }
            return vsprintf(str_replace('%s', "'%s'", $sql), $args);
        });
        $queries = [];
        $db->shouldReceive('get_results', 'get_col')->andReturnUsing(static function ($sql) use (&$queries) {
            $queries[] = $sql;
            return [];
        });
        Functions\stubTranslationFunctions();
        Functions\stubs(['wc_get_orders' => [], 'is_email' => true, 'update_option' => true]);
        try {
            $GLOBALS['wpdb'] = \wp_slimstat::$wpdb = $db;
            $GLOBALS['slimstat_test_options'][Integration::STATE] = ['version' => $legacy ? 1 : Integration::VERSION];
            if ($legacy) {
                class_exists(SplitUpgrade::class);
                \Patchwork\redefine(SplitUpgrade::class . '::orderTables', static function () {
                    return ['wp_slim_ecommerce' => ['order_id', 'item_id', 'kind', 'stat_id', 'erased', 'channel', 'source', 'campaign']];
                });
            }
            $identity = 'ip' === $column ? '192.0.2.1' : 'visitor@example.test';
            Integration::$method($identity, 1, $column);
            self::assertCount(1, $queries);
            self::assertStringContainsString('UNION', $queries[0]);
            [$direct, $visit] = explode('UNION', $queries[0], 2);
            self::assertStringContainsString("s.{$column} = '{$identity}'", $direct);
            self::assertStringNotContainsString('p.visit_id', $direct);
            self::assertStringContainsString('s.visit_id > 0', $visit);
            self::assertStringContainsString("p.{$column} = '{$identity}'", $visit);
            if ($legacy && 'exportPersonalData' === $method) {
                self::assertSame(2, substr_count($queries[0], 'e.kind = 0'));
                self::assertStringNotContainsString('e.`cohort_id`', $queries[0]);
            }
        } finally {
            $GLOBALS['wpdb'] = $core;
            \wp_slimstat::$wpdb = $analytics;
            $GLOBALS['slimstat_test_options'] = $options;
        }
    }

    public static function identifiers(): array
    {
        return [
            'export current' => ['exportPersonalData', 'email', false],
            'export earlier layout' => ['exportPersonalData', 'email', true],
            'erase email' => ['erase', 'email', false],
            'erase IP' => ['erase', 'ip', false],
        ];
    }
}
