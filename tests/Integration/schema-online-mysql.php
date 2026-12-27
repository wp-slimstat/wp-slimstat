<?php
/** Real metadata-lock timeout and retry on owned tables in a disposable database. */
global $wpdb;
if (!defined('WP_CLI') || !WP_CLI || !preg_match('/^(tests?[-_]|wordpress$)/', DB_NAME)) {
    throw new RuntimeException('A disposable WordPress test database is required.');
}
$previousDegradations = get_option(\wp_slimstat::DEGRADATION_OPTION, []);
$table = 'slimstat_ddl_' . bin2hex(random_bytes(6));
$db = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$holder = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$db->suppress_errors(true);
$run = static function ($sql) use ($db) { if (false === $db->query($sql)) { throw new RuntimeException($db->last_error); } };
$check = static function ($ok, $message) { if (!$ok) { throw new RuntimeException($message); } };
try {
    $run("CREATE TABLE {$table} (id INT PRIMARY KEY, payload VARCHAR(100)) ENGINE=InnoDB");
    $run("INSERT INTO {$table} VALUES (1, 'must survive')");
    $run('SET SESSION lock_wait_timeout = 37');
    $holder->query('START TRANSACTION');
    $check('must survive' === $holder->get_var("SELECT payload FROM {$table} WHERE id = 1"), 'holder must acquire real metadata lock');
    $started = microtime(true);
    $result = \SlimStat\Schema\Schema::alterOnline($db, "ALTER TABLE {$table} ADD COLUMN fixture INT NULL", false);
    $elapsed = microtime(true) - $started;
    $error = $db->last_error;
    $check(false === $result && stripos($error, 'lock wait timeout') !== false, 'blocked DDL must fail with the original database error');
    $check($elapsed >= 4.5 && $elapsed < 8, 'one five-second lock wait, not a second fallback wait: ' . $elapsed);
    $check('37' === $db->get_var('SELECT @@SESSION.lock_wait_timeout'), 'restore original session timeout after refusal');
    $check(!$db->get_var("SHOW COLUMNS FROM {$table} LIKE 'fixture'"), 'timeout must not partially add the column');
    $check('must survive' === $db->get_var("SELECT payload FROM {$table} WHERE id = 1"), 'timeout preserves stored values');
    $holder->query('ROLLBACK');
    $check(false !== \SlimStat\Schema\Schema::alterOnline($db, "ALTER TABLE {$table} ADD COLUMN fixture INT NULL", false), 'retry after lock release succeeds');
    $check('37' === $db->get_var('SELECT @@SESSION.lock_wait_timeout'), 'restore session timeout after successful retry');
    $check('must survive' === $db->get_var("SELECT payload FROM {$table} WHERE id = 1"), 'online retry preserves stored values');
    $run("ALTER TABLE {$table} ADD INDEX idx_fixture_drop (payload(10))");
    $holder->query('START TRANSACTION');
    $check('must survive' === $holder->get_var("SELECT payload FROM {$table} WHERE id = 1"), 'holder must acquire metadata lock for drop test');
    $dropStart = microtime(true);
    $dropBlocked = \SlimStat\Schema\Schema::alterOnline($db, "ALTER TABLE `{$table}` DROP INDEX `idx_fixture_drop`", false);
    $dropElapsed = microtime(true) - $dropStart;
    $check(false === $dropBlocked && stripos($db->last_error, 'lock wait timeout') !== false, 'blocked online DROP INDEX must refuse with lock timeout');
    $check($dropElapsed >= 4.5 && $dropElapsed < 8, 'online DROP INDEX waits once for lock timeout: ' . $dropElapsed);
    $check('37' === $db->get_var('SELECT @@SESSION.lock_wait_timeout'), 'restore session timeout after blocked DROP INDEX');
    $holder->query('ROLLBACK');
    $check(false !== \SlimStat\Schema\Schema::alterOnline($db, "ALTER TABLE `{$table}` DROP INDEX `idx_fixture_drop`", false), 'online DROP INDEX succeeds after lock release');
    $check(empty($db->get_results("SHOW INDEX FROM `{$table}` WHERE Key_name = 'idx_fixture_drop'", ARRAY_A)), 'online DROP INDEX actually removed the index');
    $check('must survive' === $db->get_var("SELECT payload FROM {$table} WHERE id = 1"), 'online DROP INDEX preserves stored values');
    $run("DROP TABLE {$table}");
    $run("CREATE TABLE {$table} (id INT PRIMARY KEY, payload VARCHAR(100)) ENGINE=MyISAM");
    $run("INSERT INTO {$table} VALUES (1, 'must survive')");
    $check(false === \SlimStat\Schema\Schema::alterOnline($db, "ALTER TABLE {$table} ADD COLUMN fixture INT NULL", false), 'legacy MyISAM migration refuses a blocking copy');
    $check(!$db->get_var("SHOW COLUMNS FROM {$table} LIKE 'fixture'"), 'refused MyISAM migration leaves schema unchanged');
    $check('must survive' === $db->get_var("SELECT payload FROM {$table} WHERE id = 1"), 'refused MyISAM migration preserves stored values');
    $check(false !== \SlimStat\Schema\Schema::alterOnline($db, "ALTER TABLE {$table} ADD COLUMN fixture INT NULL"), 'non-migration compatibility caller can explicitly retain legacy behavior');
    $check('must survive' === $db->get_var("SELECT payload FROM {$table} WHERE id = 1"), 'compatibility path preserves values');
    $run("DROP TABLE {$table}");
    $run("CREATE TABLE {$table} (id INT PRIMARY KEY, payload VARCHAR(100)) ENGINE=InnoDB CHARACTER SET utf8 COLLATE utf8_general_ci");
    $run("INSERT INTO {$table} VALUES (1, 'café')");
    $migration = new class($db) extends \SlimStat\Migration\Migrations\ConvertTablesToUtf8mb4 {
        public function targetCollation(): string { return 'utf8mb4_unicode_ci'; }
    };
    $states = new ReflectionProperty(\SlimStat\Migration\Migrations\ConvertTablesToUtf8mb4::class, 'tableStatesCache');
    if (PHP_VERSION_ID < 80100) { $states->setAccessible(true); }
    $states->setValue($migration, [$table => ['total' => 2, 'stale' => 1]]);
    $holder->query('START TRANSACTION');
    $holder->get_var("SELECT payload FROM {$table} WHERE id = 1");
    $started = microtime(true);
    $check(!$migration->run(), 'manual charset conversion must refuse a held metadata lock');
    $check(microtime(true) - $started < 8, 'manual charset conversion must not wait 30 seconds');
    $check('37' === $db->get_var('SELECT @@SESSION.lock_wait_timeout'), 'manual conversion restores timeout after lock failure');
    $holder->query('ROLLBACK');
    $states->setValue($migration, [$table => ['total' => 2, 'stale' => 1]]);
    $check($migration->run(), 'manual charset copy succeeds after release');
    $check('37' === $db->get_var('SELECT @@SESSION.lock_wait_timeout'), 'manual conversion restores timeout after copy');
    $check('café' === $db->get_var("SELECT payload FROM {$table} WHERE id = 1"), 'manual conversion preserves bytes');
    $check('utf8mb4' === $db->get_var($db->prepare("SELECT CHARACTER_SET_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'payload'", $table)), 'manual conversion really changes the charset');
    echo "PASS: optional charset conversion held-lock refusal, successful copy, session restoration and values\n";
    echo 'PASS: metadata lock refused in ' . round($elapsed, 3) . "s; retry, session restoration, InnoDB/MyISAM values and compatibility verified\n";
} finally {
    $holder->query('ROLLBACK');
    $db->query("DROP TABLE IF EXISTS {$table}");
    $holder->close(); $db->close();
    // The failed conversion is intentional; restore only this fixture's notice.
    $degradations = get_option(\wp_slimstat::DEGRADATION_OPTION, []);
    if (isset($previousDegradations['utf8mb4 conversion'])) {
        $degradations['utf8mb4 conversion'] = $previousDegradations['utf8mb4 conversion'];
    } else {
        unset($degradations['utf8mb4 conversion']);
    }
    if ($degradations) {
        update_option(\wp_slimstat::DEGRADATION_OPTION, $degradations, false);
    } else {
        delete_option(\wp_slimstat::DEGRADATION_OPTION);
    }
}
