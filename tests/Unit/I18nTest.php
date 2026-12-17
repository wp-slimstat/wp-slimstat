<?php
/** @license GPL-2.0-or-later */

namespace SlimStat\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/languages/index.php';

final class I18nTest extends TestCase
{
	public function test_missing_labels_remain_missing_without_php_diagnostics(): void
	{
		$original = \wp_slimstat_i18n::$dynamic_strings;
		\wp_slimstat_i18n::$dynamic_strings = ['win' => 'Windows'];
		set_error_handler(static function ($severity, $message, $file, $line): void {
			throw new \ErrorException($message, 0, $severity, $file, $line);
		});
		try {
			self::assertNull(\wp_slimstat_i18n::get_string(null));
			self::assertSame('', \wp_slimstat_i18n::get_string(''));
			self::assertSame('Windows', \wp_slimstat_i18n::get_string('WIN'));
			self::assertSame('Unknown Platform', \wp_slimstat_i18n::get_string('Unknown Platform'));
		} finally {
			restore_error_handler();
			\wp_slimstat_i18n::$dynamic_strings = $original;
		}
	}
}
