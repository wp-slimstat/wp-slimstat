<?php
declare(strict_types=1);
// Shared by the compact-migration-*.php scripts. Run them only through compact-migration-run.py,
// which starts a database server of its own for them and removes it again.
if (getenv('SLIMSTAT_COMPACT_DISPOSABLE') !== '1' || !preg_match('/^compact_test_[a-f0-9]{12}$/D', getenv('SLIMSTAT_COMPACT_DATABASE') ?: '')) {
    throw new RuntimeException('Unique disposable database required.');
}
foreach (['ConnectionBound','MigrationState','Journal','MigrationDriver','MigrationEngine','MySqlPrimitives','MySqlJournal','MySqlGroupDriver'] as $file) {
    require_once dirname(__DIR__, 2) . '/src/StorageOptimization/' . $file . '.php';
}
// The little of WordPress that Agents::move() asks for.
define('ABSPATH', __DIR__ . '/');
final class wp_slimstat { public static $wpdb; }
$GLOBALS['wpdb'] = (object) ['prefix' => ''];
$GLOBALS['options'] = [];
function update_option(string $name, $value): bool {
    $GLOBALS['options'][$name] = $value;
    if ($file = getenv('SLIMSTAT_SCALE_MARK')) { file_put_contents($file, $value); } // Read by the tracking writers, other processes.
    return true;
}
require_once dirname(__DIR__, 2) . '/src/Schema/Schema.php';
require_once dirname(__DIR__, 2) . '/src/Schema/Agents.php';
use SlimStat\Schema\Agents;
use SlimStat\Schema\Schema;
use SlimStat\StorageOptimization\MigrationEngine;
use SlimStat\StorageOptimization\MySqlGroupDriver;
use SlimStat\StorageOptimization\MySqlJournal;

define('GROUP', Schema::compactTables());

function check(bool $ok, string $why): void { if (!$ok) { throw new RuntimeException('FAILED: ' . $why); } }
function connect(string $user = 'root', string $class = 'PDO'): PDO {
    $dsn = 'mysql:host=127.0.0.1;port=' . getenv('SLIMSTAT_COMPACT_PORT') . ';charset=utf8mb4;dbname=' . getenv('SLIMSTAT_COMPACT_DATABASE');
    // The driver's own fetch mode: PHP 7.4 otherwise returns numbers as strings.
    return new $class($dsn, $user, 'disposable', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
}
/** What a person confirms on the settings page. */
function evidence(array $more = []): array {
    return $more + ['rollback_days' => 1, 'backup_confirmed' => true, 'space_confirmed' => PHP_INT_MAX];
}
/** A smaller layout for plain test tables; SlimStat's own comes from the schema class. */
function plainLayout(): callable {
    return static function (string $table, string $ddl, bool $standard): string {
        return str_replace(' ROW_FORMAT=COMPACT', '', $ddl) . ($standard ? '' : ' ROW_FORMAT=COMPACT');
    };
}
function slimstatEngine(PDO $db, string $prefix, ?callable $clock = null, ?callable $space = null): MigrationEngine {
    $tables = array_map(static function (string $suffix) use ($prefix): string { return $prefix . $suffix; }, GROUP);
    $layout = static function (string $table, string $ddl, bool $standard) use ($prefix): string {
        $suffix = substr($table, strlen($prefix));
        return $standard ? Schema::standardTableSql($suffix, $prefix, $ddl) : Schema::compactTableSql($suffix, $prefix, $ddl);
    };
    $texts = static function (PDO $db, bool $store, array $at, int $limit) use ($prefix): array { return Agents::move($db, $prefix, $store, $at, $limit); };
    return new MigrationEngine(new MySqlGroupDriver($db, $tables, $layout, $texts), new MySqlJournal($db, $prefix . 'slim_storage_journal'), $clock, $space ?? freeSpace());
}
/** Measures the disk like SiteStorage does when the database runs on the same machine; needs a command that prints `df -Pk`. */
function freeSpace(): ?callable {
    $command = getenv('SLIMSTAT_COMPACT_DF');
    return $command ? static function () use ($command): int { return 1024 * (int) preg_split('/\s+/', trim((string) shell_exec($command . ' | tail -1')))[3]; } : null;
}
/** A site from before this version: no table for browser texts yet. */
function createSlimstat(PDO $db, string $prefix): void {
    foreach (array_diff(Schema::creationOrder(), [Agents::SUFFIX]) as $suffix) { $db->exec(Schema::createTableSql($suffix, $prefix, 'utf8mb4_unicode_ci')); }
}
function runTo(MigrationEngine $e, string $phase, int $steps = 400): void {
    for ($i = 0; $i < $steps && $e->status()['phase'] !== $phase; ++$i) { $e->advance(); }
    check($e->status()['phase'] === $phase, 'reaches ' . $phase . ', not ' . $e->status()['phase']);
}
/** The key column of a browser text stays after a change was undone, empty. */
function ddl(PDO $db, string $table): string {
    return preg_replace(['/ AUTO_INCREMENT=\d+/', '/^  `agent_id`.*\n/m'], '', $db->query('SHOW CREATE TABLE ' . $table)->fetch(PDO::FETCH_NUM)[1]);
}
/** @return array[] every row of every named table, each with its browser text wherever that is stored */
function rows(PDO $db, array $tables): array {
    $out = $texts = [];
    foreach ($db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE '%slim\_stats\_agents'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $texts += $db->query("SELECT hash, user_agent FROM {$table}")->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    foreach ($tables as $table) {
        $rows = $db->query('SELECT * FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            if (isset($row['agent_id'])) {
                check($row['user_agent'] === '' && isset($texts[$row['agent_id']]), 'one browser text for one row');
                $row['user_agent'] = $texts[$row['agent_id']];
            }
            unset($row['agent_id']);
            ksort($row);
        }
        unset($row);
        usort($rows, static function (array $a, array $b): int { return serialize($a) <=> serialize($b); });
        $out[$table] = $rows;
    }
    return $out;
}
/** Copies and triggers a conversion left behind. */
function leftovers(PDO $db): int {
    return (int) $db->query("SELECT (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND (LEFT(TABLE_NAME,4)='scm_' OR LEFT(TABLE_NAME,12)='slimcompact_')) + (SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE())")->fetchColumn();
}
