<?php
/**
 * Emit SQL only. Preprovision empty InnoDB tables before activation on a qualified server.
 * Example: php tests/perf/compact-ddl.php wp_ utf8mb4_unicode_520_ci
 */
if ('cli' !== PHP_SAPI) {
    exit;
}

use SlimStat\Schema\Schema;

require dirname(__DIR__, 2) . '/src/Schema/Schema.php';
if (3 !== $argc || !preg_match('/^[a-zA-Z0-9_]{1,34}$/D', $argv[1])
    || !preg_match('/^utf8mb4_[a-zA-Z0-9_]+$/D', $argv[2])) {
    fwrite(STDERR, "Usage: php compact-ddl.php <prefix> <utf8mb4 collation>\n");
    exit(2);
}

echo "SET SESSION innodb_strict_mode = ON;\n";
foreach (['slim_stats', 'slim_events', 'slim_stats_archive', 'slim_events_archive'] as $suffix) {
    // A pre-existing table must stop provisioning instead of silently mixing layouts.
    $sql = Schema::createTableSql($suffix, $argv[1], $argv[2], [], true);
    echo str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TABLE', $sql), ";\n";
}
