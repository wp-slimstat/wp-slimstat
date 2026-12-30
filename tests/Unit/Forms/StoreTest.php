<?php
/** @license GPL-2.0-or-later */
namespace WpSlimstat\Tests\Unit\Forms;

use Brain\Monkey\Functions;
use SlimStat\Forms\Store;
use SlimStat\StorageOptimization\SiteStorage;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

class StoreTest extends WpSlimstatTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		Functions\stubTranslationFunctions();
		// A mock without expectations fails on any call, so a case that must not reach the database proves it.
		$GLOBALS['wpdb']         = \Mockery::mock(\wpdb::class);
		$GLOBALS['wpdb']->prefix = 'wp_';
		$GLOBALS['wpdb']->last_error = '';
	}

	protected function tearDown(): void
	{
		$GLOBALS['slimstat_test_options'] = [];
		\wp_slimstat::$wpdb              = null;
		parent::tearDown();
	}

	/** A second filter call could open another connection, outside the tracker's transaction. */
	public function test_uses_the_connection_the_tracker_already_opened(): void
	{
		self::assertSame($GLOBALS['wpdb'], Store::db());
		\wp_slimstat::$wpdb = \Mockery::mock(\wpdb::class);
		self::assertSame(\wp_slimstat::$wpdb, Store::db());
	}

	/** An update never starts new collection: only a saved choice turns form tracking on. */
	public function test_form_tracking_is_off_until_it_is_turned_on(): void
	{
		$GLOBALS['slimstat_test_options'] = [];
		self::assertFalse(Store::enabled(), 'an updated site without a choice');
		$GLOBALS['slimstat_test_options'] = ['slimstat_forms_enabled' => 'on'];
		self::assertTrue(Store::enabled());
		$GLOBALS['slimstat_test_options'] = ['slimstat_forms_enabled' => 'off'];
		self::assertFalse(Store::enabled());
	}

	/** A failed repair stops collection; what is already stored must stay exportable and erasable. */
	public function test_privacy_tools_follow_the_stored_data_not_the_setup_state(): void
	{
		$GLOBALS['slimstat_test_options'] = [Store::STATE => ['error' => true, 'since' => 1]];
		$GLOBALS['wpdb']->shouldReceive('suppress_errors')->andReturn(false);
		$GLOBALS['wpdb']->shouldReceive('esc_like')->andReturnArg(0);
		$GLOBALS['wpdb']->shouldReceive('prepare')->andReturn('SHOW TABLE STATUS');
		$GLOBALS['wpdb']->shouldReceive('get_row')->andReturn(['Engine' => 'InnoDB'], ['Engine' => 'InnoDB'], null);
		self::assertFalse(Store::ready());
		self::assertArrayHasKey('slimstat-forms', Store::exporters([]));
		self::assertArrayHasKey('slimstat-forms', Store::erasers([]));
		self::assertSame([], Store::exporters([]), 'no table, nothing to export');
		self::assertSame([], Store::erasers([]), 'no table, nothing to erase');
	}

	/** Silence here would leave a visitor's form activity out of an export or an erasure. */
	public function test_a_failed_table_check_never_counts_as_no_data(): void
	{
		$GLOBALS['wpdb']->shouldReceive('suppress_errors')->andReturn(false);
		$GLOBALS['wpdb']->shouldReceive('esc_like')->andReturnArg(0);
		$GLOBALS['wpdb']->shouldReceive('prepare')->andReturn('SHOW TABLE STATUS');
		$GLOBALS['wpdb']->shouldReceive('get_row')->andReturn(null);
		$GLOBALS['wpdb']->last_error = 'MySQL server has gone away';
		self::assertTrue(Store::stored());
		self::assertArrayHasKey('slimstat-forms', Store::exporters([]));
		self::assertArrayHasKey('slimstat-forms', Store::erasers([]));
		$GLOBALS['wpdb']->last_error = '';
		self::assertFalse(Store::stored());
	}

	/** A new table would point at the pageview table that the conversion is about to replace. */
	public function test_setup_waits_for_an_open_storage_conversion_without_recording_an_error(): void
	{
		$GLOBALS['slimstat_test_options'] = [SiteStorage::OPTION => ['phase' => 'copying']];
		self::assertFalse(Store::setup());
		self::assertArrayNotHasKey(Store::STATE, $GLOBALS['slimstat_test_options'], 'the next admin visit tries again by itself');
	}

	/** Pageviews without a person have an empty address, so an invalid one must not match them. */
	public function test_privacy_requests_need_a_valid_address(): void
	{
		Functions\when('is_email')->justReturn(false);
		foreach (['', 'not-an-address', null, ['a@example.com']] as $email) {
			self::assertSame(['data' => [], 'done' => true], Store::export($email));
			self::assertSame(['items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true], Store::erase($email));
		}
	}
}
