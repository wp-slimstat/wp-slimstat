<?php
declare(strict_types=1);
if (getenv('SLIMSTAT_COMPACT_DISPOSABLE') !== '1' || !preg_match('/^compact_test_[a-f0-9]{12}$/D',getenv('SLIMSTAT_COMPACT_DATABASE')?:'')) { throw new RuntimeException('Disposable database required'); }
foreach (['ConnectionBound','MigrationState','Journal','MigrationDriver','MigrationEngine','MySqlPrimitives','MySqlJournal','MySqlGroupDriver'] as $file) { require_once dirname(__DIR__,2).'/src/StorageOptimization/'.$file.'.php'; }
use SlimStat\StorageOptimization\MySqlGroupDriver;
use SlimStat\StorageOptimization\MySqlJournal;
use SlimStat\StorageOptimization\MigrationEngine;
use SlimStat\StorageOptimization\MigrationDriver;
final class DropInterruptedPdo extends PDO {
    public $remainingDropFaults=0;
    public $dropFaults=0;
    #[\ReturnTypeWillChange]
    public function exec($statement) {
        $result=parent::exec($statement);
        if ($this->remainingDropFaults>0 && strpos($statement,'DROP TABLE `scm_')===0) {
            --$this->remainingDropFaults; ++$this->dropFaults;
            throw new RuntimeException('Injected interruption after individual DROP');
        }
        return $result;
    }
}
final class InterruptedDriver implements MigrationDriver, \SlimStat\StorageOptimization\ConnectionBound {
    private $inner;
    public $pending=['prepare'=>true,'copy'=>true,'cutover'=>true,'rollback'=>true,'cleanup'=>true];
    public function __construct(MigrationDriver $inner) { $this->inner=$inner; }
    public function connection(): PDO { return $this->inner->connection(); }
    public function preflight(array $e): array { return $this->inner->preflight($e); }
    public function step(string $operation,array $cp,int $limit): array {
        $result=$this->inner->step($operation,$cp,$limit);
        $physical=$operation==='prepare' ? (isset($cp['created']) && $cp['created']===0) : ($operation==='copy' || $result['done']);
        if (($this->pending[$operation]??false) && $physical) {
            $this->pending[$operation]=false;
            throw new RuntimeException('Injected interruption after durable physical operation: '.$operation);
        }
        return $result;
    }
    public function recover(array $s): array { return $this->inner->recover($s); }
}
function advance(MigrationEngine $e): void {
    try { $e->continue(); }
    catch (RuntimeException $error) {
        if (strpos($error->getMessage(),'Injected interruption')!==0) { throw $error; }
        expect($e->status()['intent']!==null,'interrupted operation retains durable intent');
        $e->repair();
        if (strpos($error->getMessage(),'individual DROP')!==false) {
            global $db;
            $db->exec('DELETE FROM gp WHERE id=1');
            $db->exec("INSERT INTO gp (payload) VALUES ('during-partial-cleanup')");
        }
    }
}
$db=new DropInterruptedPdo('mysql:host=127.0.0.1;port='.getenv('SLIMSTAT_COMPACT_PORT').';dbname='.getenv('SLIMSTAT_COMPACT_DATABASE'),'root','disposable',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
function expect(bool $ok,string $why): void { if (!$ok) { throw new RuntimeException($why); } }
$db->exec('CREATE TABLE gp (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, payload VARBINARY(100)) ENGINE=InnoDB AUTO_INCREMENT=900');
$db->exec('CREATE TABLE gc (id INT PRIMARY KEY, parent INT UNSIGNED, payload VARBINARY(100), CONSTRAINT gc_fk FOREIGN KEY(parent) REFERENCES gp(id) ON UPDATE CASCADE ON DELETE CASCADE) ENGINE=InnoDB');
$db->exec('CREATE TABLE gn (order_id BIGINT UNSIGNED, item_id INT UNSIGNED, parent INT UNSIGNED, PRIMARY KEY(order_id,item_id), CONSTRAINT gn_fk FOREIGN KEY(parent) REFERENCES gp(id) ON UPDATE CASCADE ON DELETE SET NULL) ENGINE=InnoDB');
$db->exec("INSERT INTO gp (id,payload) VALUES (1,'one'),(2,'two')");
$db->exec("INSERT INTO gc VALUES (1,1,'one'),(2,2,'two')");
$db->exec('INSERT INTO gn VALUES (18446744073709551614,1,2)');
$db->exec('CREATE TABLE deep_root (id INT PRIMARY KEY) ENGINE=InnoDB');
$db->exec('CREATE TABLE deep_parent (id INT PRIMARY KEY, root_id INT, FOREIGN KEY(root_id) REFERENCES deep_root(id)) ENGINE=InnoDB');
$db->exec('CREATE TABLE deep_child (id INT PRIMARY KEY, parent_id INT, FOREIGN KEY(parent_id) REFERENCES deep_parent(id)) ENGINE=InnoDB');
$deep=new MySqlGroupDriver($db,['deep_root','deep_parent','deep_child'],[],true);
$deepResult=$deep->preflight([]);
expect(!$deepResult['ready'] && strpos(implode(';',$deepResult['reasons']),'deeper than one parent')!==false,'unsupported recursive parent seeding rejected');
$d=new InterruptedDriver(new MySqlGroupDriver($db,['gp','gc','gn'],['gp','gc'],true));
$j=new MySqlJournal($db,'group_journal');
expect($j->read()===[],'status before journal exists');
$server=$db->query('SELECT @@server_uuid')->fetchColumn(); $now=time(); $name=getenv('SLIMSTAT_COMPACT_DATABASE');
$evidence=['rollback_days'=>1,'capacity'=>['server_id'=>$server,'database'=>$name,'checked_at'=>$now,'available_bytes'=>1024*1024*1024], 'backup'=>['server_id'=>$server,'database'=>$name,'checked_at'=>$now,'restore_verified'=>true,'reference'=>'disposable-synthetic-fixture'],'capabilities'=>['server_id'=>$server,'database'=>$name,'checked_at'=>$now,'passed'=>true]];
$wrongConnection=new PDO('mysql:host=127.0.0.1;port='.getenv('SLIMSTAT_COMPACT_PORT').';dbname='.getenv('SLIMSTAT_COMPACT_DATABASE'),'root','disposable',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
try { new MigrationEngine($d,new MySqlJournal($wrongConnection,'wrong_session')); throw new LogicException('Different PDO sessions accepted'); }
catch (RuntimeException $error) { expect(strpos($error->getMessage(),'share one dedicated')!==false,'driver/journal session binding enforced'); }
$wrongConnection=null;
$e=new MigrationEngine($d,$j); $e->start($evidence);
for ($i=0;$i<100 && $e->status()['phase']!=='active';++$i) {
    advance($e);
    if ($e->status()['phase']==='preparing') {
        $gap=100+$i;
        $db->exec("INSERT INTO gp (id,payload) VALUES ($gap,'between-trigger-steps')");
        $db->exec("INSERT INTO gc VALUES ($gap,$gap,'between-trigger-steps')");
        $db->exec("UPDATE gp SET id=id+200,payload='mutated' WHERE id=$gap");
        $db->exec('DELETE FROM gp WHERE id='.($gap+200));
    }
}
expect($e->status()['phase']==='active','cutover completed');
$db->exec("INSERT INTO gp (payload) VALUES ('post-cutover')");
expect((int)$db->lastInsertId()===900,'auto increment preserves reserved high-water');
$db->exec('DELETE FROM gp WHERE id=2');
$db->exec("UPDATE gc SET payload='changed' WHERE id=1");
$e->rollback();
for ($i=0;$i<100 && $e->status()['phase']!=='rolled_back';++$i) { advance($e); }
expect($e->status()['phase']==='rolled_back','rollback completed');
expect((int)$db->query('SELECT COUNT(*) FROM gp WHERE id=900')->fetchColumn()===1,'post-cutover tracking retained');
expect((int)$db->query('SELECT COUNT(*) FROM gc WHERE id=2')->fetchColumn()===0,'erasure never resurrected');
expect($db->query('SELECT parent FROM gn')->fetchColumn()===null,'SET NULL cascade preserved through rollback');
expect($db->query('SELECT payload FROM gc WHERE id=1')->fetchColumn()==='changed','post-cutover updates retained');
$db->remainingDropFaults=3;
$e->cleanup();
for ($i=0;$i<100 && $e->status()['phase']!=='complete';++$i) { advance($e); }
expect($e->status()['phase']==='complete','explicit cleanup after rollback');
expect($db->dropFaults===3,'restart tested between every individual child/parent DROP');
expect((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,4)='scm_'")->fetchColumn()===0,'no redundant physical copies retained');
$e2=new MigrationEngine(new MySqlGroupDriver($db,['gp','gc','gn'],['gp','gc'],true),new MySqlJournal($db,'group_journal_2'));
$evidence['capacity']['checked_at']=$evidence['backup']['checked_at']=$evidence['capabilities']['checked_at']=time();
$e2->start($evidence);
for ($i=0;$i<100 && $e2->status()['phase']!=='copying';++$i) { $e2->continue(); }
$e2->pause();
$db->exec('DELETE FROM gp WHERE id=1');
$db->exec("INSERT INTO gp (payload) VALUES ('while-paused')");
$pausedId=$db->lastInsertId();
$e2->cancel(); $e2->continue();
expect($e2->status()['phase']==='cancelled','safe cancel while capture is active');
expect((int)$db->query('SELECT COUNT(*) FROM gp WHERE id='.(int)$pausedId)->fetchColumn()===1,'cancel keeps later tracking');
expect((int)$db->query('SELECT COUNT(*) FROM gc WHERE id=1')->fetchColumn()===0,'cancel does not resurrect cascaded erasure');
expect((int)$db->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND LEFT(TRIGGER_NAME,4)='scm_'")->fetchColumn()===0,'capture removed only after redundant copies gone');
$db->exec('CREATE TABLE ga (id INT PRIMARY KEY, payload VARBINARY(100)) ENGINE=InnoDB');
$db->exec("INSERT INTO ga VALUES (1,'erase-after-verification')");
$evidence['capacity']['checked_at']=$evidence['backup']['checked_at']=$evidence['capabilities']['checked_at']=time();
$e3=new MigrationEngine(new MySqlGroupDriver($db,['ga'],['ga'],true),new MySqlJournal($db,'group_journal_3'));
$e3->start($evidence);
for ($i=0;$i<100 && $e3->status()['phase']!=='cutting_over';++$i) { $e3->continue(); }
$state=$e3->status(); $prefix='scm_'.$state['checkpoint']['run'].'_';
$deleteDdl=$db->query('SHOW CREATE TRIGGER `'.$prefix.'0`')->fetch(PDO::FETCH_ASSOC)['SQL Original Statement'];
$updateDdl=$db->query('SHOW CREATE TRIGGER `'.$prefix.'1`')->fetch(PDO::FETCH_ASSOC)['SQL Original Statement'];
$db->exec('DROP TRIGGER `'.$prefix.'0`');
$wrongEvent=str_replace('AFTER DELETE', 'AFTER UPDATE', $deleteDdl);
expect($wrongEvent!==$deleteDdl,'wrong-event fixture changes only trigger event');
$db->exec($wrongEvent);
try { $e3->continue(); throw new LogicException('Cutover accepted a DELETE trigger attached to UPDATE'); }
catch (RuntimeException $error) { expect(strpos($error->getMessage(),'capture definition changed')!==false,'capture audit validates event with unchanged body'); }
$db->exec('DROP TRIGGER `'.$prefix.'0`'); $db->exec($deleteDdl); $e3->repair();
for ($i=0;$i<100 && $e3->status()['phase']!=='cutting_over';++$i) { $e3->continue(); }
$db->exec('DROP TRIGGER `'.$prefix.'0`');
$db->exec('DELETE FROM ga WHERE id=1');
try { $e3->continue(); throw new LogicException('Cutover accepted missing capture'); }
catch (RuntimeException $error) { expect(strpos($error->getMessage(),'capture is incomplete')!==false,'cutover audits missing capture under lock'); }
$e3->repair(); expect($e3->status()['phase']==='verifying','repair invalidates prior verification after possible capture gap');
$db->exec($deleteDdl);
$db->exec('DROP TRIGGER `'.$prefix.'1`');
$db->exec('CREATE TRIGGER `'.$prefix.'1` AFTER UPDATE ON ga FOR EACH ROW SET @slimcompact_test_noop=1');
try { $e3->continue(); throw new LogicException('Changed trigger accepted'); }
catch (RuntimeException $error) { expect(strpos($error->getMessage(),'capture definition changed')!==false,'changed trigger is rejected'); }
$db->exec('DROP TRIGGER `'.$prefix.'1`'); $db->exec($updateDdl); $e3->repair();
try { $e3->continue(); throw new LogicException('Stale shadow accepted after restoring capture'); }
catch (RuntimeException $error) { expect(strpos($error->getMessage(),'Exact bidirectional verification failed')!==false,'capture repair cannot reuse stale verification'); }
$e3->repair(); $e3->cancel(); $e3->continue();
expect((int)$db->query('SELECT COUNT(*) FROM ga')->fetchColumn()===0,'safe cancellation after capture failure never resurrects erasure');
$clockNow=time();
$evidence['capacity']['checked_at']=$evidence['backup']['checked_at']=$evidence['capabilities']['checked_at']=time();
$cleanupDriver=new InterruptedDriver(new MySqlGroupDriver($db,['ga'],['ga'],true));
$cleanupDriver->pending=['cleanup'=>true];
$e4=new MigrationEngine($cleanupDriver,new MySqlJournal($db,'group_journal_4'),static function () use (&$clockNow): int { return $clockNow; });
$e4->start($evidence);
for ($i=0;$i<100 && $e4->status()['phase']!=='active';++$i) { advance($e4); }
$db->exec("INSERT INTO ga VALUES (8,'after-cutover-before-cleanup')");
$clockNow+=86400;
$e4->cleanup();
for ($i=0;$i<100 && $e4->status()['phase']!=='complete';++$i) { advance($e4); }
expect($e4->status()['phase']==='complete','active cleanup completes after rollback deadline');
expect((int)$db->query('SELECT COUNT(*) FROM ga WHERE id=8')->fetchColumn()===1,'active cleanup never drops current tracking');
expect((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,4)='scm_'")->fetchColumn()===0,'active cleanup leaves no redundant tables');
expect(!in_array(true,$d->pending,true),'all physical-operation interruption injections exercised');
$db->exec('CREATE TABLE gb (id INT PRIMARY KEY, payload VARBINARY(100)) ENGINE=InnoDB');
$insert=$db->prepare('INSERT INTO gb VALUES (?,?)');
for ($i=1;$i<=600;++$i) { $insert->execute([$i,'verification-prefix']); }
$evidence['capacity']['checked_at']=$evidence['backup']['checked_at']=$evidence['capabilities']['checked_at']=time();
$e5=new MigrationEngine(new MySqlGroupDriver($db,['gb'],['gb'],true),new MySqlJournal($db,'group_journal_5'));
$e5->start($evidence);
for ($i=0;$i<100 && $e5->status()['phase']!=='verifying';++$i) { $e5->continue(); }
$e5->continue();
$state=$e5->status();
expect($state['phase']==='verifying' && (int)$state['checkpoint']['verify_shadow']['after'][0]>1,'nonempty prefix verified before capture loss');
$trigger='scm_'.$state['checkpoint']['run'].'_0';
$ddl=$db->query('SHOW CREATE TRIGGER `'.$trigger.'`')->fetch(PDO::FETCH_ASSOC)['SQL Original Statement'];
$db->exec('DROP TRIGGER `'.$trigger.'`'); $db->exec('DELETE FROM gb WHERE id=1');
try { $e5->continue(); throw new LogicException('Verification accepted missing capture'); }
catch (RuntimeException $error) { expect(strpos($error->getMessage(),'capture is incomplete')!==false,'verification detects capture loss'); }
$db->exec($ddl); $e5->repair();
expect(!isset($e5->status()['checkpoint']['verify_shadow']),'repair discards the previously verified prefix after capture loss');
try { $e5->continue(); throw new LogicException('Stale prefix accepted after repairing capture'); }
catch (RuntimeException $error) { expect(strpos($error->getMessage(),'Exact bidirectional verification failed')!==false,'fresh verification detects an erased row in the old prefix'); }
$e5->repair(); $e5->cancel(); $e5->continue();
expect((int)$db->query('SELECT COUNT(*) FROM gb WHERE id=1')->fetchColumn()===0,'recovery does not resurrect the erased prefix row');
echo "PASS: experimental driver forward, rollback, cleanup, pause, live erasure, safe cancel and DDL/transaction interruption recovery\n";
