<?php
/** @license GPL-2.0-or-later */
namespace WpSlimstat\Tests\Unit\Admin;

use Brain\Monkey\Functions;
use SlimStat\Services\Admin\PostStats;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

class PostStatsTest extends WpSlimstatTestCase {
	public function test_current_url_preserves_query_and_subdirectory_without_host(): void {
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		$this->assertSame( '/blog/?p=42', PostStats::resource( 'https://example.test/blog/?p=42' ) );
		$this->assertSame( '/blog/caf%C3%A9/', PostStats::resource( 'https://example.test/blog/caf%C3%A9/#fragment' ) );
		$this->assertSame( '/', PostStats::resource( 'https://example.test' ) );
	}
}
