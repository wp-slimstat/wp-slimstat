<?php
/** Optional WP-CLI signatures for static analysis only. Never loaded at runtime. */
namespace {
	class WP_CLI {
		/** @param callable|object|string $callable */
		public static function add_command(string $name, $callable, array $args = []): bool {}
		public static function line(string $message = ''): void {}
		public static function log(string $message): void {}
		public static function success(string $message): void {}
		/** @param bool|int $exit */
		public static function error(string $message, $exit = true): void {}
	}
}
namespace WP_CLI\Utils {
	/**
	 * @param array<int,array<string,mixed>> $items
	 * @param string|string[]                $fields
	 */
	function format_items(string $format, array $items, $fields): void {}
}
