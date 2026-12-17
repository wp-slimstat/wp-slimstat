<?php
/** @license GPL-2.0-or-later */
namespace WpSlimstat\Tests\Unit\Admin;

use SlimStat\Services\Admin\OrderJourney;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

class OrderJourneyTest extends WpSlimstatTestCase {
	public function test_pagination_requires_two_positive_bounded_integers(): void {
		$this->assertSame( [ 1700000000, 42 ], OrderJourney::cursor( '1700000000:42' ) );
		foreach ( [ '', '0:42', '-1:42', '1:0', '1:2 OR 1=1', [], '999999999999999999999:1' ] as $value ) {
			$this->assertNull( OrderJourney::cursor( $value ) );
		}
	}
}
