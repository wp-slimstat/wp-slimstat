<?php
/** @license GPL-2.0-or-later */
namespace WpSlimstat\Tests\Unit\Admin;

use SlimStat\Services\Admin\DashboardWidget;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

/** Changes must describe measured data without inventing a baseline. */
class DashboardWidgetTest extends WpSlimstatTestCase {
	public function test_zero_baseline_has_no_percentage(): void {
		$this->assertNull( DashboardWidget::change( 12, 0 ) );
		$this->assertNull( DashboardWidget::change( 0, 0 ) );
	}

	public function test_changes_include_declines_and_unchanged_values(): void {
		$this->assertSame( 25.0, DashboardWidget::change( 125, 100 ) );
		$this->assertSame( -100.0, DashboardWidget::change( 0, 100 ) );
		$this->assertSame( 0.0, DashboardWidget::change( 100, 100 ) );
	}

}
