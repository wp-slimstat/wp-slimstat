<?php
declare(strict_types=1);
// Run only through compact-migration-run.py, which creates a unique disposable container.
if (getenv('SLIMSTAT_COMPACT_DISPOSABLE') !== '1' || !preg_match('/^compact_test_[a-f0-9]{12}$/D', getenv('SLIMSTAT_COMPACT_DATABASE') ?: '')) {
    throw new RuntimeException('Unique disposable database required.');
}
$root = dirname(__DIR__, 2) . '/src/StorageOptimization/';
foreach (['ConnectionBound','MigrationState','Journal','MySqlPrimitives','MySqlJournal'] as $file) { require $root . $file . '.php'; }
use SlimStat\StorageOptimization\MySqlPrimitives;
use SlimStat\StorageOptimization\MySqlJournal;
$db = new PDO('mysql:host=127.0.0.1;port=' . getenv('SLIMSTAT_COMPACT_PORT') . ';dbname=' . getenv('SLIMSTAT_COMPACT_DATABASE'), 'root', 'disposable');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
function check(bool $ok, string $message): void { if (!$ok) { throw new RuntimeException($message); } }
$p = new MySqlPrimitives($db);
$probe = $p->probe('slimcompact_probe_' . bin2hex(random_bytes(6)));
echo json_encode($probe), "\n";
$db->exec('CREATE TABLE source (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, payload VARBINARY(100), text_value VARCHAR(100) COLLATE utf8mb4_general_ci) ENGINE=InnoDB');
$db->exec('CREATE TABLE target LIKE source');
$q = $db->prepare('INSERT INTO source VALUES (?,?,?)');
for ($i=1; $i<=301; ++$i) { $q->execute([$i, $i % 3 ? "a\x00b " : null, $i % 2 ? 'Case ' : 'case']); }
$cp = $p->copyRange('source','target','id',0,100);
check($cp['after'] === 100 && $cp['rows'] === 100, 'bounded checkpoint');
$db->exec("UPDATE source SET payload='changed' WHERE id=2");
$db->exec('DELETE FROM source WHERE id=3');
$p->copyRange('source','target','id',0,100);
check((int) $db->query('SELECT COUNT(*) FROM target WHERE id=3')->fetchColumn() === 0, 'retry removes deleted rows');
check($db->query('SELECT payload FROM target WHERE id=2')->fetchColumn() === 'changed', 'retry copies current bytes');
$cursor=0;
do { $cp=$p->copyRange('source','target','id',$cursor,100); $cursor=$cp['after']; } while (!$cp['done']);
check($db->query('SELECT * FROM source ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) === $db->query('SELECT * FROM target ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'exact all-column identity');
$j=new MySqlJournal($db,'journal'); $j->install(); $j->lock(); $j->write(['phase'=>'copying','checkpoint'=>['after'=>100],'batch'=>100,'rollback_days'=>7,'intent'=>null,'last_error'=>null]);
$db2=new PDO('mysql:host=127.0.0.1;port=' . getenv('SLIMSTAT_COMPACT_PORT') . ';dbname=' . getenv('SLIMSTAT_COMPACT_DATABASE'),'root','disposable');
$other=new MySqlJournal($db2,'different_journal');
try { $other->lock(); throw new LogicException('Different journal bypassed the database lock'); } catch (RuntimeException $expected) {}
$j2=new MySqlJournal($db2,'journal');
try { $j2->lock(); throw new LogicException('Second owner acquired lock'); } catch (RuntimeException $expected) {}
$j->unlock(); $other->lock();
try { $other->write($j->read()); throw new LogicException('Second journal took persistent ownership between batches'); } catch (RuntimeException $expected) {}
$other->unlock(); $j2->lock(); check($j2->read()['checkpoint']['after'] === 100,'restart checkpoint'); $j2->write(array_replace($j2->read(),['phase'=>'cancelled'])); $j2->unlock();
$db->exec('CREATE TABLE child (id INT PRIMARY KEY, parent INT UNSIGNED, FOREIGN KEY (parent) REFERENCES source(id) ON DELETE CASCADE) ENGINE=InnoDB');
check(count($p->describe('source')['incoming']) === 1,'incoming foreign key detected');
try { $p->copyRange('source','target','id',0,100); throw new LogicException('Unsafe FK copy accepted'); } catch (RuntimeException $expected) {}
echo "PASS: bounded exact copy, retry, metadata, session locking and durable journal\n";
