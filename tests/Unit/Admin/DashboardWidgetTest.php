<?php
/** @license GPL-2.0-or-later */
namespace WpSlimstat\Tests\Unit\Admin;

use Brain\Monkey\Functions;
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

	public function test_report_link_keeps_resource_literal_and_has_no_inherited_filters(): void {
		Functions\when( 'admin_url' )->alias( static function ( $path ) { return 'https://example.test/wp-admin/' . $path; } );
		Functions\when( 'add_query_arg' )->alias( static function ( $args, $url ) { return $url . '?' . http_build_query( $args ); } );
		$url = DashboardWidget::reportUrl( '/?p=42&name=a+b%26c&&&ip equals secret' );
		parse_str( parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( 'slimview2', $query['page'] );
		$this->assertSame( 'equals /?p=42&name=a+b%26c&&&ip equals secret', $query['fs']['resource'] );
		$this->assertArrayNotHasKey( 'ip', $query['fs'] );
	}
}
