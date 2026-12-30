<?php
declare(strict_types=1);
require __DIR__ . '/compact-migration-lib.php';
use SlimStat\StorageOptimization\MySqlGroupDriver;
use SlimStat\StorageOptimization\MySqlJournal;
use SlimStat\StorageOptimization\MySqlPrimitives;

$db = connect();
$p = new MySqlPrimitives($db);
check($p->probe() === '', 'a full account on this server can convert');
check(leftovers($db) === 0, 'the capability test removes its own tables');

// Nothing starts on a guess: every missing confirmation or unsafe table has its own reason.
$db->exec('CREATE TABLE source (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, payload VARBINARY(100)) ENGINE=InnoDB');
$source = new MySqlGroupDriver($db, ['source', 'missing_optional_table'], plainLayout());
$reasons = static function (MySqlGroupDriver $driver, array $evidence): array { return $driver->preflight($evidence)['reasons']; };
check($reasons($source, evidence()) === [], 'ready with both confirmations');
check($reasons($source, []) === ['space_unconfirmed', 'backup'], 'both confirmations are needed');
check($reasons($source, evidence(['backup_confirmed' => 1])) === ['backup'], 'a confirmation is exactly true');
$need = $source->preflight([])['required_bytes'];
check($need >= 67108864, 'small sites still need room to work');
check($reasons($source, evidence(['space_confirmed' => (int) ($need / 2)])) === ['space_unconfirmed'], 'a confirmation counts for the size that was shown');
check($reasons($source, evidence(['available_bytes' => $need - 1])) === ['space_low'], 'a measured lack of space wins over the confirmation');
check($reasons($source, evidence(['standard' => true])) === ['already'], 'nothing to do');
foreach ([
    'structure' => ['CREATE TABLE unsafe (id INT PRIMARY KEY, email VARCHAR(20), UNIQUE KEY (email)) ENGINE=InnoDB', 'CREATE TABLE unsafe (id VARCHAR(20) PRIMARY KEY) ENGINE=InnoDB', 'CREATE TABLE unsafe (id INT) ENGINE=InnoDB', 'CREATE TABLE unsafe (id INT PRIMARY KEY, twice INT GENERATED ALWAYS AS (id*2)) ENGINE=InnoDB', 'CREATE TABLE unsafe (id INT PRIMARY KEY, source_id INT UNSIGNED, FOREIGN KEY (source_id) REFERENCES source(id)) ENGINE=InnoDB'],
    'engine'    => ['CREATE TABLE unsafe (id INT PRIMARY KEY) ENGINE=MyISAM'],
] as $reason => $tables) {
    foreach ($tables as $ddl) {
        $db->exec($ddl);
        check($reasons(new MySqlGroupDriver($db, ['unsafe'], plainLayout()), evidence()) === [$reason], $reason . ': ' . $ddl);
        $db->exec('DROP TABLE unsafe');
    }
}
$db->exec('CREATE TABLE foreign_owner (id INT PRIMARY KEY, source_id INT UNSIGNED, FOREIGN KEY (source_id) REFERENCES source(id)) ENGINE=InnoDB');
check($reasons($source, evidence()) === ['structure'], 'a table of someone else depends on ours');
$db->exec('DROP TABLE foreign_owner');
$db->exec('CREATE TRIGGER someone_elses AFTER INSERT ON source FOR EACH ROW SET @x=1');
check($reasons($source, evidence()) === ['triggers'], 'another plugin watches the table');
$db->exec('DROP TRIGGER someone_elses');
$unknown = new MySqlGroupDriver($db, ['source'], static function (): string { throw new InvalidArgumentException('no layout'); });
check($reasons($unknown, evidence()) === ['structure'], 'a definition the schema cannot read is refused, not fatal');
$copy = 'scm_' . \SlimStat\Schema\Schema::storageSite('source') . 'abcdef_0_s';
$db->exec("CREATE TABLE $copy LIKE source");
check($reasons($source, evidence()) === ['leftovers'], 'copies of a lost conversion are reported');
$db->exec("DROP TABLE $copy");
$db->exec('CREATE TABLE deep_root (id INT PRIMARY KEY) ENGINE=InnoDB');
$db->exec('CREATE TABLE deep_parent (id INT PRIMARY KEY, root_id INT, FOREIGN KEY(root_id) REFERENCES deep_root(id)) ENGINE=InnoDB');
$db->exec('CREATE TABLE deep_child (id INT PRIMARY KEY, parent_id INT, FOREIGN KEY(parent_id) REFERENCES deep_parent(id)) ENGINE=InnoDB');
check($reasons(new MySqlGroupDriver($db, ['deep_root', 'deep_parent', 'deep_child'], plainLayout()), evidence()) === ['structure'], 'capture seeds one parent level only');

// The journal: one writer at a time in the whole database, and a restart reads what was written.
$state = ['phase' => 'copying', 'checkpoint' => ['after' => 100, 'plan_hash' => 'x', 'plan' => ['t' => ['ddl' => "it's"]]], 'batch' => 100, 'attempts' => 0, 'rollback_days' => 7, 'intent' => null, 'last_error' => null];
$j = new MySqlJournal($db, 'journal');
check($j->read() === [], 'reading creates nothing');
try { $j->write($state); throw new LogicException('Wrote without the lock'); } catch (RuntimeException $expected) {}
$j->lock(); $j->write($state);
$db2 = connect();
foreach (['journal', 'different_journal'] as $name) {
    try { (new MySqlJournal($db2, $name))->lock(); throw new LogicException('Second owner acquired the lock'); } catch (RuntimeException $expected) {}
}
$j->unlock();
$j2 = new MySqlJournal($db2, 'journal');
check($j2->read() == $state, 'a new connection reads the same state and plan');
$j2->lock();
$j2->write(array_replace($j2->read(), ['phase' => 'verifying']));
$j2->unlock();
check($j->read()['checkpoint']['plan'] === $state['checkpoint']['plan'], 'the plan survives a write that does not repeat it');
check((int) $db->query('SELECT COUNT(*) FROM journal')->fetchColumn() === 2, 'state and plan are separate rows');
$j2->lock();
$db->exec('KILL ' . (int) $db2->query('SELECT CONNECTION_ID()')->fetchColumn());
try { $j2->write($state); throw new LogicException('Wrote after the connection was lost'); } catch (PDOException $expected) {}
$j->lock(); $j->unlock();
$db->exec("UPDATE journal SET state='{\"phase\":\"nonsense\"}' WHERE id=1");
try { $j->read(); throw new LogicException('Read a damaged journal'); } catch (RuntimeException $expected) {}
echo "PASS: capability test, reasons, journal and database-wide lock\n";
