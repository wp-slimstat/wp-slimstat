<?php
/** @license GPL-2.0-or-later */
namespace WpSlimstat\Tests\Unit\Ecommerce;

use PHPUnit\Framework\TestCase;
use SlimStat\Ecommerce\Report;

class ReportAvailabilityTest extends TestCase
{
    public function test_missing_visits_are_unavailable_but_observed_zero_is_real(): void
    {
        self::assertNull(Report::purchaseRate(0, 0));
        self::assertNull(Report::purchaseRate(1, 0));
        self::assertSame(0.0, Report::purchaseRate(0, 100));
        self::assertSame(2.5, Report::purchaseRate(1, 40));
    }

    public function test_free_keeps_accuracy_warnings_without_revealing_locked_metrics(): void
    {
        $data = Report::freeData([
            'current' => ['net' => '42', 'orders' => 3],
            'previous' => ['net' => '20', 'orders' => 1],
            'excluded_orders' => 17, 'unlinked_orders' => 12,
            'groups' => ['channel' => [
                ['dimension' => 'direct', 'net' => '42', 'matched' => 2, 'orders' => 3],
            ]],
        ]);
        self::assertSame(17, $data['excluded_orders']);
        self::assertSame(12, $data['unlinked_orders']);
        self::assertArrayNotHasKey('orders', $data['current']);
        self::assertArrayNotHasKey('orders', $data['groups']['channel'][0]);
    }
}
