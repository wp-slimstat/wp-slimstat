<?php
/** Optional live/archive index cleanup, including interrupted upgrades and rollback. */
use SlimStat\Migration\Migrations\RemoveRedundantIndexes;
use SlimStat\Schema\Schema;

if (!defined('WP_CLI') || !WP_CLI || !preg_match('/^tests?[-_]/', DB_NAME)) {
    throw new RuntimeException('A disposable test database is required.');
}
$prefix = 'slim_idx_' . bin2hex(random_bytes(5)) . '_';
$db = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$core = clone $GLOBALS['wpdb'];
$core->prefix = $prefix;
$holder = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$db->suppress_errors(true);
$run = static function ($sql) use ($db) {
    if (false === $db->query($sql)) { throw new RuntimeException($db->last_error); }
};
$check = static function ($ok, $message) {
    if (!$ok) { throw new RuntimeException($message); }
};
$live = $prefix . 'slim_stats';
$archive = $live . '_archive';
try {
    $run(Schema::createTableSql('slim_stats', $prefix, 'utf8mb4_unicode_ci'));
    $run(Schema::createTableSql('slim_stats_archive', $prefix, 'utf8mb4_unicode_ci'));
    $migration = new RemoveRedundantIndexes($db, $core);
    $check($migration->isOptional() && !$migration->shouldRun(), 'Fresh installs need no cleanup');
    foreach (['slim_stats', 'slim_stats_archive'] as $suffix) {
        foreach (Schema::FALLBACK_INDEXES as $short => $composite) {
            $run(Schema::addIndexSql($suffix, $short, $prefix));
        }
        $run("INSERT INTO {$prefix}{$suffix} (resource, fingerprint) VALUES ('/東京/🍀', '01'), (NULL,NULL)");
    }
    $run("ALTER TABLE {$archive} DROP INDEX idx_goal_queries, ADD INDEX idx_goal_queries(dt)");
    $run('SET SESSION lock_wait_timeout=2');
    $holder->query('START TRANSACTION');
    $check('2' === $holder->get_var("SELECT COUNT(*) FROM {$archive}"), 'Archive lock');
    $check($migration->shouldRun() && !$migration->run(), 'Refuse blocking copy');
    $check('2' === $db->get_var('SELECT @@SESSION.lock_wait_timeout'), 'Restore timeout');
    $holder->query('ROLLBACK');
    $state = Schema::indexState($db, 'slim_stats', $prefix);
    $check(2 === count($state['covered'] ?? []), 'Live progress survived interruption');
    $run("UPDATE {$live} SET resource = '/updated/' WHERE id = 1");
    $run("DELETE FROM {$archive} WHERE id = 2");
    $run("INSERT INTO {$live} (resource) VALUES ('/new/')");
    $check($migration->run() && !$migration->shouldRun() && $migration->run(), 'Retry is idempotent');
    $state = Schema::indexState($db, 'slim_stats_archive', $prefix);
    $check(in_array($prefix . 'stats_resource_idx', $state['present'], true), 'Keep short key for malformed composite');
    $check(['{prefix}stats_fingerprint_idx'] === $state['covered'], 'Verify archive independently');
    foreach (Schema::FALLBACK_INDEXES as $short => $composite) {
        $check(false !== Schema::alterOnline($db, Schema::addIndexSql('slim_stats', $short, $prefix), false), 'Online rollback');
    }
    $check(['/updated/', null, '/new/'] === $db->get_col("SELECT resource FROM {$live} ORDER BY id"), 'Rollback preserves writes');
    $check(['/東京/🍀'] === $db->get_col("SELECT resource FROM {$archive} ORDER BY id"), 'Retry preserves erasure and Unicode');
    echo "PASS: optional cleanup, archive lock refusal, retry, malformed index, post-migration writes and rollback\n";
} finally {
    $holder->query('ROLLBACK');
    $db->query("DROP TABLE IF EXISTS {$archive}, {$live}");
    $holder->close();
    $db->close();
}
