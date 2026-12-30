<?php
/** @license GPL-2.0-or-later */
namespace WpSlimstat\Tests\Unit\Ecommerce;

use PHPUnit\Framework\TestCase;
use SlimStat\Ecommerce\Integration;

class SyncStateTest extends TestCase
{
	public function test_retry_keeps_other_failures_and_bounds_the_recovery_queue(): void
	{
		$method = new \ReflectionMethod(Integration::class, 'importFailureState');
		if (PHP_VERSION_ID < 80100) { $method->setAccessible(true); }
		$state = [];
		for ($id = 1; $id <= 21; $id++) { $state = $method->invoke(null, $state, $id, 'Read failed'); }
		self::assertCount(20, $state['failed_orders']);
		self::assertTrue($state['failed_overflow']);
		$state = $method->invoke(null, $state, 1, null);
		self::assertSame(2, $state['failed_order']);
		self::assertTrue($state['error']);
		self::assertArrayNotHasKey(1, $state['failed_orders']);
		$state = $method->invoke(null, ['failed_order' => 12, 'failed_reason' => 'Legacy failure'], 12, null);
		self::assertFalse($state['error']);
		self::assertSame(0, $state['failed_order']);
	}

	/** A failed order after the import finished is its own message; the totals are not provisional. */
	public function test_only_an_unfinished_import_makes_figures_provisional(): void
	{
		self::assertTrue(Integration::provisional([]));
		self::assertTrue(Integration::provisional(['complete' => false, 'error' => false]));
		self::assertTrue(Integration::provisional(['complete' => false, 'error' => true]));
		self::assertFalse(Integration::provisional(['complete' => true, 'error' => true, 'failed_order' => 8275]));
		self::assertFalse(Integration::provisional(['complete' => true, 'error' => false]));
	}
}
