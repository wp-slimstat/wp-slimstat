<?php
/**
 * What the storage check proves about a database server before it offers the smaller layout.
 * No database: a scripted connection answers like MySQL 8, and each case changes one answer.
 * Every case fails when the check it names is removed from MySqlPrimitives or MySqlGroupDriver.
 */
declare(strict_types=1);

namespace SlimStat\Migration {
    final class MigrationService {}
}

namespace {
    use SlimStat\StorageOptimization\MySqlGroupDriver;
    use SlimStat\StorageOptimization\MySqlJournal;
    use SlimStat\StorageOptimization\MySqlPrimitives;

    if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') { http_response_code(403); exit(1); }
    define('ABSPATH', '/');
    function __($value, $domain = '') { return $value; }
    foreach (['ConnectionBound', 'MigrationState', 'Journal', 'MigrationDriver', 'MigrationEngine', 'MySqlPrimitives', 'MySqlJournal', 'MySqlGroupDriver'] as $file) {
        require_once dirname(__DIR__) . '/src/StorageOptimization/' . $file . '.php';
    }
    require_once dirname(__DIR__) . '/src/Schema/Schema.php';
    require_once dirname(__DIR__) . '/src/Services/Admin/StorageOptimization.php';

    /** A MySQL 8 server that does what it is asked, unless a rule says otherwise. */
    final class ScriptedPdo extends PDO {
        public $log = [];
        /** @var array Regex => answer: rows, a scalar, a Throwable to throw, or a Closure($sql, $params). */
        public $rules = [];
        private $tables = [];
        public function __construct(array $rules = []) { $this->rules = $rules; }
        #[\ReturnTypeWillChange]
        public function setAttribute($attribute, $value) { return true; }
        #[\ReturnTypeWillChange]
        public function exec($statement) { $this->answer($statement, []); return 0; }
        #[\ReturnTypeWillChange]
        public function query($statement, $mode = null, ...$args) { return new ScriptedRows($this->answer($statement, [])); }
        #[\ReturnTypeWillChange]
        public function prepare($statement, $options = []) { return new ScriptedRows(null, $this, $statement); }
        public function answer(string $sql, array $params) {
            $this->log[] = $sql;
            foreach ($this->rules as $pattern => $answer) {
                if (preg_match($pattern, $sql)) {
                    if ($answer instanceof Throwable) { throw $answer; }
                    return $answer instanceof Closure ? $answer($sql, $params) : $answer;
                }
            }
            if (preg_match('/^CREATE TABLE `(\w+)`/', $sql, $m)) { $this->tables[$m[1]] = $sql; return 0; }
            $server = [
                'SELECT VERSION()' => '8.0.40', "SELECT SUPPORT FROM information_schema.ENGINES WHERE ENGINE='InnoDB'" => 'DEFAULT',
                'SELECT @@server_uuid' => 'uuid-1',
                'SELECT DATABASE()' => 'wordpress',
            ];
            if (isset($server[$sql])) { return $server[$sql]; }
            foreach (['/^SELECT GET_LOCK/' => 1, '/^SELECT RELEASE_LOCK/' => 1, '/^SELECT value FROM/' => 'updated', '/^SELECT COUNT\(\*\) FROM `slimcompact_probe_/' => 1] as $pattern => $answer) {
                if (preg_match($pattern, $sql)) { return $answer; }
            }
            return null; // Statements, SHOW WARNINGS without warnings, and queries for tables that do not exist.
        }
        public function ran(string $pattern): array { return array_values(preg_grep($pattern, $this->log)); }
        public function first(string $pattern): ?int { $at = array_keys(preg_grep($pattern, $this->log)); return $at ? $at[0] : null; }
    }
    final class ScriptedRows {
        private $rows;
        private $db;
        private $sql;
        public function __construct($answer, ?ScriptedPdo $db = null, string $sql = '') { $this->rows = self::rows($answer); $this->db = $db; $this->sql = $sql; }
        private static function rows($answer): array {
            if ($answer === null) { return []; }
            return is_array($answer) ? array_map(static function ($row) { return is_array($row) ? $row : [$row]; }, $answer) : [[$answer]];
        }
        public function execute(array $params = []): bool { $this->rows = self::rows($this->db->answer($this->sql, $params)); return true; }
        public function fetchColumn() { return $this->rows ? reset($this->rows[0]) : false; }
        public function fetchAll($mode = null): array { return $mode === PDO::FETCH_COLUMN ? array_map(static function ($row) { return reset($row); }, $this->rows) : $this->rows; }
        public function fetch($mode = null) { return $this->rows[0] ?? false; }
    }

    $failures = 0;
    function check(bool $ok, string $what): void {
        global $failures;
        if (!$ok) { ++$failures; fwrite(STDERR, "FAIL {$what}\n"); }
    }
    function refused(int $code): PDOException {
        $error = new PDOException('SQLSTATE[HY000]: ' . $code);
        $error->errorInfo = ['HY000', $code, 'refused'];
        return $error;
    }
    /** @return array{0: string, 1: ScriptedPdo} */
    function probe(array $rules = []): array {
        $db = new ScriptedPdo($rules);
        return [(new MySqlPrimitives($db))->probe(), $db];
    }
    const CREATE = '/^CREATE TABLE /';

    // A server without information_schema_stats_expiry (MySQL 5.7, MariaDB) is "not available", not a failure.
    try {
        new MySqlPrimitives(new ScriptedPdo(['/information_schema_stats_expiry/' => refused(1193)]));
        check(false, 'MySQL 5.7 and MariaDB connect');
    } catch (RuntimeException $error) {
        check($error->getCode() === MySqlJournal::UNSUPPORTED, 'a missing information_schema_stats_expiry means unsupported, got code ' . $error->getCode());
    }
    try {
        new MySqlPrimitives(new ScriptedPdo(['/information_schema_stats_expiry/' => refused(2006)]));
        check(false, 'a lost connection passes as a server version');
    } catch (PDOException $error) {
        check(true, '');
    }

    // A server that works: every statement kind ran, children before parents on the way out.
    [$reason, $db] = probe();
    check($reason === '', "a working MySQL 8 passes, got '{$reason}'");
    foreach (['/FOREIGN KEY \(id\) REFERENCES/', '/^CREATE TRIGGER /', '/^INSERT INTO /', '/^UPDATE /', '/^SELECT value FROM /', '/^SELECT COUNT\(\*\) FROM `slimcompact_probe_/', '/^DELETE FROM /', '/^LOCK TABLES /', '/^RENAME TABLE /', '/^UNLOCK TABLES$/', '/^SELECT RELEASE_LOCK/'] as $statement) {
        check($db->ran($statement) !== [], "the probe runs {$statement}");
    }
    $drops = $db->ran('/^DROP TABLE IF EXISTS `slimcompact_probe_[a-f0-9]{12}_[abc]`$/');
    check(array_map(static function ($sql) { return substr($sql, -2, 1); }, $drops) === ['b', 'a', 'c'], 'the probe drops child, then parent, then the renamed parent: ' . implode(' | ', $drops));
    check(count($db->ran(CREATE)) === 2 && $db->ran('/^CREATE TABLE .*(ROW_FORMAT|COMPRESSION|KEY_BLOCK_SIZE)/') === [], 'the probe asks for plain tables, as both layouts do');
    // MySQL 9.7 has no SHA1() in SQL: the probe threw there and compact was never offered.
    check($db->ran('/\b(SHA1?|SHA2|MD5)\s*\(/i') === [] && $db->ran('/^SELECT GET_LOCK\(\?, 10\)$/') !== [], 'the probe lock is named in PHP, with no SQL hash function');

    // Vendor and version, from the server itself.
    foreach (['10.6.5-MariaDB-1:10.6.5+maria~focal' => 'version', '11.8.2-MariaDB' => 'version', '5.7.44' => 'version', '8.0.12' => 'version', '8.0.13' => '', '8.4.5' => '', '9.4.0' => '', '8.0.40-31' => ''] as $version => $expected) {
        [$reason, $db] = probe(['/^SELECT VERSION\(\)$/' => $version]);
        check($reason === $expected, "{$version} gives '{$expected}', got '{$reason}'");
        check($expected === '' || $db->ran(CREATE) === [], "{$version} creates nothing");
    }

    // InnoDB offered.
    foreach (['NO', 'DISABLED', null] as $support) {
        [$reason, $db] = probe(["/information_schema.ENGINES/" => $support]);
        check($reason === 'innodb' && $db->ran(CREATE) === [], 'InnoDB ' . var_export($support, true) . " gives 'innodb', got '{$reason}'");
    }

    // Rights and statements: each refusal, before or after the tables exist, is 'permissions'.
    foreach (['/FOREIGN KEY/' => 1142, '/^CREATE TRIGGER /' => 1419, '/^INSERT INTO /' => 1142, '/^UPDATE /' => 1142, '/^DELETE FROM /' => 1142, '/^LOCK TABLES /' => 1044, '/^RENAME TABLE /' => 1142] as $statement => $code) {
        [$reason, $db] = probe([$statement => refused($code)]);
        check($reason === 'permissions', "{$statement} refused with {$code} gives 'permissions', got '{$reason}'");
        check(count($db->ran('/^DROP TABLE IF EXISTS `slimcompact_probe_/')) === 3 && $db->ran('/^SELECT RELEASE_LOCK/') !== [], "{$statement} refused still cleans up");
    }
    [$reason] = probe(['/^SELECT value FROM /' => 'probe']);
    check($reason === 'permissions', "an UPDATE that changed nothing gives 'permissions', got '{$reason}'");
    [$reason] = probe(['/^SELECT COUNT\(\*\) FROM `slimcompact_probe_/' => 0]);
    check($reason === 'permissions', "a trigger that did not fire gives 'permissions', got '{$reason}'");
    [$reason, $db] = probe(['/^DROP TABLE IF EXISTS `slimcompact_probe_[a-f0-9]{12}_b`$/' => refused(1142)]);
    check($db->ran('/^SELECT RELEASE_LOCK/') !== [], 'a refused DROP in the cleanup still releases the lock');

    // Tables a probe cut off by a fatal error left behind are removed next time, children first, before new ones.
    $stale = ['slimcompact_probe_0123456789ab_b', 'slimcompact_probe_0123456789ab_a', 'slimcompact_probe_0123456789ab_c'];
    [$reason, $db] = probe(["/REGEXP '\\^slimcompact_probe_/" => $stale]);
    check($reason === '', "stale tables do not block, got '{$reason}'");
    check($db->ran("/ORDER BY FIELD\\(RIGHT\\(TABLE_NAME, 1\\), 'b', 'a', 'c'\\)/") !== [], 'stale tables are listed children first');
    foreach ($stale as $table) {
        $at = $db->first('/^DROP TABLE IF EXISTS `' . $table . '`$/');
        check($at !== null && $at < $db->first(CREATE), "{$table} is dropped before the new probe tables");
    }
    [$reason, $db] = probe(["/REGEXP '\\^slimcompact_probe_/" => $stale, '/^DROP TABLE IF EXISTS `slimcompact_probe_0123456789ab_/' => refused(1142)]);
    check($reason === 'permissions' && $db->ran(CREATE) === [], "an account that may not drop does not pile up more tables, got '{$reason}'");
    [$reason, $db] = probe(['/^SELECT GET_LOCK/' => 0, "/REGEXP '\\^slimcompact_probe_/" => $stale]);
    check($db->ran('/0123456789ab/') === [], 'tables of a probe still running are left alone');

    // The journal names its character set and collation: a server default such as MySQL 8's utf8mb4_0900_ai_ci
    // would travel in a dump to MariaDB or MySQL 5.7, which refuse it.
    $db = new ScriptedPdo();
    (new MySqlJournal($db, 'wp_slim_journal'))->install();
    check($db->ran('/^CREATE TABLE `wp_slim_journal` .*\\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin$/') !== [], 'the journal table names utf8mb4_bin, not the server default: ' . implode(' / ', $db->ran('/^CREATE TABLE `wp_slim_journal`/')));

    // Every reason the check can give has words on the settings page.
    $texts = (new ReflectionMethod(\SlimStat\Services\Admin\StorageOptimization::class, 'reasons'));
    if (PHP_VERSION_ID < 80100) { $texts->setAccessible(true); }
    $texts = $texts->invoke(null);
    foreach (['version', 'innodb', 'permissions'] as $code) {
        check(isset($texts[$code]) && $texts[$code] !== '' && stripos($texts[$code], 'hosting plan') === false, "the settings page explains '{$code}'");
    }

    if ($failures) { fwrite(STDERR, "{$failures} storage capability check(s) failed\n"); exit(1); }
    echo "PASS storage capability checks\n";
}
