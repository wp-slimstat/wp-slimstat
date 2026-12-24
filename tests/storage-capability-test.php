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
        /** @var Closure|null Changes the information_schema row of a table the probe just made. */
        public $stored;
        private $tables = [];
        public function __construct(array $rules = [], ?Closure $stored = null) { $this->rules = $rules; $this->stored = $stored; }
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
            if (strpos($sql, 'SELECT ENGINE, ROW_FORMAT, CREATE_OPTIONS FROM information_schema.TABLES') === 0) {
                $ddl = $this->tables[$params[0]] ?? null;
                if ($ddl === null) { return []; }
                $format = preg_match('/ROW_FORMAT=(\w+)/', $ddl, $f) ? ucfirst(strtolower($f[1])) : 'Dynamic';
                $row = ['ENGINE' => 'InnoDB', 'ROW_FORMAT' => $format, 'CREATE_OPTIONS' => trim(
                    (isset($f[1]) ? 'row_format=' . $f[1] : '') . (preg_match("/KEY_BLOCK_SIZE=(\\d+)/", $ddl, $k) ? ' KEY_BLOCK_SIZE=' . $k[1] : '')
                    . (preg_match("/COMPRESSION='(\\w+)'/", $ddl, $c) ? ' COMPRESSION="' . $c[1] . '"' : ''))];
                return [$this->stored ? ($this->stored)($params[0], $row) : $row];
            }
            $server = [
                'SELECT VERSION()' => '8.0.40', "SELECT SUPPORT FROM information_schema.ENGINES WHERE ENGINE='InnoDB'" => 'DEFAULT',
                'SELECT @@innodb_page_size' => 16384, 'SELECT @@SESSION.innodb_strict_mode' => 1, 'SELECT @@server_uuid' => 'uuid-1',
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
    function probe(array $rules = [], bool $standard = false, ?Closure $stored = null): array {
        $db = new ScriptedPdo($rules, $stored);
        return [(new MySqlPrimitives($db))->probe($standard), $db];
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
    check(count($db->ran("/ROW_FORMAT=DYNAMIC COMPRESSION='zlib'/")) === 1 && count($db->ran('/ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=4/')) === 1, 'the compact probe asks for both formats SlimStat uses');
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

    // Page size: 32 and 64 KB pages cannot hold ROW_FORMAT=COMPRESSED. The way back asks for no compression.
    foreach ([32768, 65536] as $size) {
        [$reason, $db] = probe(['/^SELECT @@innodb_page_size$/' => $size]);
        check($reason === 'page_size' && $db->ran(CREATE) === [], "{$size} byte pages give 'page_size', got '{$reason}'");
        [$reason, $db] = probe(['/^SELECT @@innodb_page_size$/' => $size], true);
        check($reason === '', "{$size} byte pages still allow the way back, got '{$reason}'");
        check(count($db->ran(CREATE)) === 2 && $db->ran('/^CREATE TABLE .*(ROW_FORMAT|COMPRESSION|KEY_BLOCK_SIZE)/') === [], 'the way back probes plain tables only');
    }
    [$reason] = probe(['/^SELECT @@innodb_page_size$/' => 4096]);
    check($reason === '', "4 KB pages are no page-size refusal (compression decides), got '{$reason}'");

    // The format the server really stored. With strict mode off MySQL swaps it silently.
    $cases = [
        'COMPRESSED stored as Dynamic' => static function ($table, $row) { return substr($table, -2) === '_b' ? ['ROW_FORMAT' => 'Dynamic', 'CREATE_OPTIONS' => 'row_format=COMPRESSED KEY_BLOCK_SIZE=4'] + $row : $row; },
        'page compression dropped' => static function ($table, $row) { return substr($table, -2) === '_a' ? ['CREATE_OPTIONS' => 'row_format=DYNAMIC'] + $row : $row; },
        'engine substituted' => static function ($table, $row) { return ['ENGINE' => 'MyISAM'] + $row; },
        'table missing' => static function ($table, $row) { return []; },
    ];
    foreach ($cases as $case => $stored) {
        [$reason, $db] = probe([], false, $stored);
        check($reason === 'compression', "{$case} gives 'compression', got '{$reason}'");
        check($db->ran('/^CREATE TRIGGER /') === [], "{$case} stops before the statements");
    }
    [$reason] = probe([], true, $cases['engine substituted']);
    check($reason === 'innodb', "a substituted engine blocks the way back as 'innodb', got '{$reason}'");
    [$reason] = probe([], true, $cases['COMPRESSED stored as Dynamic']);
    check($reason === '', "the way back does not care about compression, got '{$reason}'");
    [$reason] = probe(['/^SHOW WARNINGS$/' => [['Level' => 'Warning', 'Code' => 1478, 'Message' => 'InnoDB: Cannot create a COMPRESSED table when innodb_page_size > 16k. Assuming ROW_FORMAT=DYNAMIC.']]]);
    check($reason === 'compression', "warning 1478 gives 'compression', got '{$reason}'");
    [$reason] = probe(['/^SHOW WARNINGS$/' => [['Level' => 'Warning', 'Code' => 1287, 'Message' => 'deprecated']]]);
    check($reason === '', "a deprecation warning is no refusal, got '{$reason}'");

    // Strict mode: an account that may not switch it on is checked by the stored format instead.
    [$reason, $db] = probe(['/^SELECT @@SESSION.innodb_strict_mode$/' => 0, '/^SET SESSION innodb_strict_mode=ON$/' => refused(1227)]);
    check($reason === '', "an account without SESSION_VARIABLES_ADMIN on a strict-off server passes, got '{$reason}'");
    [$reason, $db] = probe(['/^SELECT @@SESSION.innodb_strict_mode$/' => 0]);
    check($db->ran('/^SET SESSION innodb_strict_mode=ON$/') !== [], 'strict mode is switched on when the account may');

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

    // The engine's check passes the direction on.
    $site = ['slim_stats'];
    foreach ([false, true] as $standard) {
        $driver = new MySqlGroupDriver(new ScriptedPdo(['/^SELECT @@innodb_page_size$/' => 65536]), $site, static function ($table, $ddl) { return $ddl; });
        $reasons = $driver->preflight(['standard' => $standard, 'backup_confirmed' => true, 'space_confirmed' => PHP_INT_MAX])['reasons'];
        check(in_array('page_size', $reasons, true) === !$standard, ($standard ? 'the way back' : 'the compact check') . ' on 64 KB pages: ' . implode(',', $reasons));
    }

    // A copy table the server stored in another format is removed again before any row is copied.
    $plan = ['slim_stats' => ['shadow' => 'scm_' . substr(hash('sha256', 'slim_stats'), 0, 6) . 'abcdef_0_s', 'backup' => 'scm_' . substr(hash('sha256', 'slim_stats'), 0, 6) . 'abcdef_0_b', 'schema' => [], 'ddl' => 'CREATE TABLE `slim_stats` (id INT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=4', 'keys' => ['id'], 'columns' => ['id']]];
    $cp = ['run' => substr(hash('sha256', 'slim_stats'), 0, 6) . 'abcdef', 'plan' => $plan, 'plan_hash' => hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR)), 'created' => 0, 'triggers' => 0, 'completed_rows' => 0, 'total_rows' => 0, 'server_id' => 'uuid-1', 'database' => 'wordpress'];
    $db = new ScriptedPdo([], static function ($table, $row) { return ['ROW_FORMAT' => 'Dynamic'] + $row; });
    try {
        (new MySqlGroupDriver($db, $site, static function ($table, $ddl) { return $ddl; }))->step('prepare', $cp, 0);
        check(false, 'a copy table in the wrong format is used');
    } catch (RuntimeException $error) {
        check($db->ran('/^DROP TABLE `scm_[a-f0-9]{12}_0_s`$/') !== [], 'a copy table in the wrong format is dropped: ' . $error->getMessage());
    }

    // The journal names its character set and collation: a server default such as MySQL 8's utf8mb4_0900_ai_ci
    // would travel in a dump to MariaDB or MySQL 5.7, which refuse it.
    $db = new ScriptedPdo();
    (new MySqlJournal($db, 'wp_slim_journal'))->install();
    check($db->ran('/^CREATE TABLE `wp_slim_journal` .*\\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin$/') !== [], 'the journal table names utf8mb4_bin, not the server default: ' . implode(' / ', $db->ran('/^CREATE TABLE `wp_slim_journal`/')));

    // Every reason the check can give has words on the settings page.
    $texts = (new ReflectionMethod(\SlimStat\Services\Admin\StorageOptimization::class, 'reasons'));
    if (PHP_VERSION_ID < 80100) { $texts->setAccessible(true); }
    $texts = $texts->invoke(null);
    foreach (['version', 'innodb', 'page_size', 'compression', 'permissions'] as $code) {
        check(isset($texts[$code]) && $texts[$code] !== '' && stripos($texts[$code], 'hosting plan') === false, "the settings page explains '{$code}'");
    }

    if ($failures) { fwrite(STDERR, "{$failures} storage capability check(s) failed\n"); exit(1); }
    echo "PASS storage capability checks\n";
}
