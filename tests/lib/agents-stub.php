<?php

namespace SlimStat\Schema;

/** A site that keeps browser texts in the pageview row, for scripts that load one class by hand. */
class Agents
{
    public static function pack(string $table, array $data): array { return $data; }
    public static function sql(string $alias = ''): string { return ('' === $alias ? '' : rtrim($alias, '.') . '.') . 'user_agent'; }
    public static function column(string $column, string $alias = ''): string { return ('' === $alias ? '' : $alias . '.') . $column; }
    public static function select(string $column): string { return $column; }
    public static function where(callable $test, string $alias = ''): string { return $test(self::sql($alias)); }
    public static function forget(string $table = '', array $ids = []): void {}
    public static function sync(): void {}
    public static function mark(bool $on): void {}
}
