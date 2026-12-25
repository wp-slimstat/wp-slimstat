<?php

namespace SlimStat\Schema;

/** A site that keeps browser texts in the pageview row, for scripts that load one class by hand. */
class Agents
{
    public static function pack(string $table, array $data): array { return $data; }
    public static function sql(string $alias = ''): string { return ('' === $alias ? '' : rtrim($alias, '.') . '.') . 'user_agent'; }
    public static function forget(): void {}
    public static function sync(): void {}
    public static function mark(bool $on): void {}
}
