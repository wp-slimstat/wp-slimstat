<?php
declare(strict_types=1);
// What the storage check finds on a real database server. Run it only through
// compat-capability-run.py, which starts a server of its own for it and removes it again.
//   mysql8      MySQL 8.0.13+ with 16 KB pages: offered, and every refusal is the right one.
//   page-large  MySQL 8 with 32 or 64 KB pages: compact refused, the way back offered.
//   unsupported MySQL 5.x or MariaDB: "not available", before any table is made.
require __DIR__ . '/compact-migration-lib.php';
use SlimStat\StorageOptimization\MySqlJournal;
use SlimStat\StorageOptimization\MySqlPrimitives;

$db = connect();
$database = getenv('SLIMSTAT_COMPACT_DATABASE');
$account = static function (PDO $db, string $database, string $grants): void {
    $db->exec("DROP USER IF EXISTS site@'%'");
    $db->exec("CREATE USER site@'%' IDENTIFIED BY 'disposable'");
    $db->exec("GRANT {$grants} ON `{$database}`.* TO site@'%'");
};
$ordinary = 'SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, INDEX, ALTER, REFERENCES, LOCK TABLES, TRIGGER';
$withoutStrict = static function (PDO $db, callable $run) {
    $db->exec('SET GLOBAL innodb_strict_mode=OFF');
    try {
        return $run();
    } finally {
        $db->exec('SET GLOBAL innodb_strict_mode=ON');
    }
};
switch ($argv[1] ?? '') {
    case 'mysql8':
        $p = new MySqlPrimitives($db);
        check($p->probe() === '' && $p->probe(true) === '' && leftovers($db) === 0, 'offered both ways, nothing left behind');
        // Probes cut off by a fatal error: one before its rename, one after (the child then holds a key to the renamed parent).
        $db->exec('CREATE TABLE slimcompact_probe_0123456789ab_c (id INT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
        $db->exec('CREATE TABLE slimcompact_probe_0123456789ab_a (id INT UNSIGNED NOT NULL PRIMARY KEY, FOREIGN KEY (id) REFERENCES slimcompact_probe_0123456789ab_c (id)) ENGINE=InnoDB');
        $db->exec('CREATE TABLE slimcompact_probe_ba9876543210_a (id INT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
        $db->exec('CREATE TABLE slimcompact_probe_ba9876543210_b (id INT UNSIGNED NOT NULL PRIMARY KEY, FOREIGN KEY (id) REFERENCES slimcompact_probe_ba9876543210_a (id)) ENGINE=InnoDB');
        $db->exec("CREATE TABLE slimcompact_probe_keep (id INT PRIMARY KEY) ENGINE=InnoDB");
        check($p->probe() === '', 'left-over probe tables do not block the next probe');
        check($db->query("SELECT GROUP_CONCAT(TABLE_NAME) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE 'slimcompact%'")->fetchColumn() === 'slimcompact_probe_keep', 'the next probe removes exactly the tables probes left behind');
        $db->exec('DROP TABLE slimcompact_probe_keep');
        // An ordinary hosting account: everything on its own database, nothing on the server.
        $db->exec('SET GLOBAL log_bin_trust_function_creators=1');
        $account($db, $database, $ordinary);
        check((new MySqlPrimitives(connect('site')))->probe() === '', 'an ordinary account is offered the layout');
        $db->exec("REVOKE REFERENCES ON `{$database}`.* FROM site@'%'");
        check((new MySqlPrimitives(connect('site')))->probe() === 'permissions' && leftovers($db) === 0, 'an account that may not create foreign keys is refused before anything starts');
        $db->exec("GRANT REFERENCES ON `{$database}`.* TO site@'%'");
        // A server with strict mode off, and an account that may not switch it on for itself.
        $withoutStrict($db, static function () {
            $site = connect('site');
            check(0 === (int) $site->query('SELECT @@SESSION.innodb_strict_mode')->fetchColumn(), 'strict mode is off for this account');
            $p = new MySqlPrimitives($site);
            check($p->probe() === '' && $p->probe(true) === '', 'strict mode off does not read as missing rights');
        });
        check(leftovers($db) === 0, 'nothing left behind');
        break;
    case 'page-large':
        $size = (int) $db->query('SELECT @@innodb_page_size')->fetchColumn();
        check($size > 16384, 'this server has large pages: ' . $size);
        $p = new MySqlPrimitives($db);
        check($p->probe() === 'page_size' && leftovers($db) === 0, 'compact refused before any table is made');
        check($p->probe(true) === '' && leftovers($db) === 0, 'the way back is still offered');
        createSlimstat($db, 'big_');
        $db->exec("INSERT INTO big_slim_stats (id,resource) VALUES (1,'/kept')");
        check(in_array('page_size', slimstatEngine($db, 'big_')->preflight(evidence())['reasons'], true), 'the settings page is told why');
        check(slimstatEngine($db, 'big_')->preflight(evidence(['standard' => true]))['reasons'] === ['already'], 'standard tables need no way back');
        // Without the page check: MySQL swaps ROW_FORMAT=COMPRESSED for DYNAMIC when strict mode is off.
        $account($db, $database, $ordinary);
        $withoutStrict($db, static function () {
            $site = connect('site');
            $s = new MySqlPrimitives($site);
            $s->strict();
            $ddl = 'CREATE TABLE fallback_probe (id INT PRIMARY KEY) ENGINE=InnoDB ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=4';
            $site->exec($ddl);
            $stored = $site->query("SELECT ROW_FORMAT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fallback_probe'")->fetchColumn();
            check($stored === 'Dynamic', 'the server stored another format: ' . $stored);
            check($s->formatHeld('fallback_probe', $ddl) === false, 'the stored format is checked, not the statement');
            $site->exec('DROP TABLE fallback_probe');
        });
        check($db->query('SELECT resource FROM big_slim_stats')->fetchAll(PDO::FETCH_COLUMN) === ['/kept'] && leftovers($db) === 0, 'live data untouched, nothing left behind');
        break;
    case 'unsupported':
        try {
            new MySqlPrimitives($db);
            check(false, 'this server is not offered the layout: ' . $db->query('SELECT VERSION()')->fetchColumn());
        } catch (RuntimeException $error) {
            check($error->getCode() === MySqlJournal::UNSUPPORTED, 'refused as not available, not as a failure: ' . $error->getMessage());
        }
        check(0 === (int) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")->fetchColumn(), 'nothing made');
        break;
    default:
        throw new RuntimeException('Unknown case.');
}
echo "PASS: capability case {$argv[1]}\n";
