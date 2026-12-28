<?php
declare(strict_types=1);
// What the storage check finds on a real database server. Run it only through
// compat-capability-run.py, which starts a server of its own for it and removes it again.
//   mysql8      MySQL 8.0.13+: offered, and every refusal is the right one.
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
switch ($argv[1] ?? '') {
    case 'mysql8':
        $p = new MySqlPrimitives($db);
        check($p->probe() === '' && leftovers($db) === 0, 'offered, nothing left behind');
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
        check(leftovers($db) === 0, 'nothing left behind');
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
