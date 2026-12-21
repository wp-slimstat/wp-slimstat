<?php
declare(strict_types=1);
if (getenv('SLIMSTAT_COMPACT_DISPOSABLE') !== '1' || !preg_match('/^compact_test_[a-f0-9]{12}$/D',getenv('SLIMSTAT_COMPACT_DATABASE')?:'')) { throw new RuntimeException('Disposable database required'); }
foreach (['ConnectionBound','MigrationState','Journal','MigrationDriver','MigrationEngine','MySqlPrimitives','MySqlJournal','MySqlGroupDriver'] as $file) { require_once dirname(__DIR__,2).'/src/StorageOptimization/'.$file.'.php'; }
require_once dirname(__DIR__,2).'/src/Schema/Schema.php';
use SlimStat\Schema\Schema;
use SlimStat\StorageOptimization\MySqlGroupDriver;
use SlimStat\StorageOptimization\MySqlJournal;
use SlimStat\StorageOptimization\MigrationEngine;
$db=new PDO('mysql:host=127.0.0.1;port='.getenv('SLIMSTAT_COMPACT_PORT').';dbname='.getenv('SLIMSTAT_COMPACT_DATABASE'),'root','disposable',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false]);
// Match the driver's fetch mode before snapshots; PHP 7.4 otherwise changes numeric PHP types.
function verifyActual(bool $ok,string $why): void { if (!$ok) { throw new RuntimeException($why); } }
$prefix='actual_';
foreach (Schema::creationOrder() as $suffix) { $db->exec(Schema::createTableSql($suffix,$prefix,'utf8mb4_unicode_ci')); }
verifyActual(count(Schema::tables())===9,'fixture exercises the current nine-table manifest');
$db->exec("INSERT INTO actual_slim_stats (id,resource,username,ua_id) VALUES (1,'/before','fixture',UNHEX('0102030405060708')),(2,'/erase','fixture',UNHEX('0102030405060708'))");
$db->exec("INSERT INTO actual_slim_events (event_id,id,notes) VALUES (1,1,'before'),(2,2,'erase')");
$db->exec("INSERT INTO actual_slim_stats_archive (id,resource) VALUES (10,'/archive')");
$db->exec("INSERT INTO actual_slim_events_archive (event_id,id,notes) VALUES (10,10,'archive')");
$db->exec("INSERT INTO actual_slim_heatmap (id,kind,seq,page) VALUES (1,1,1,UNHEX('0102030405060708')),(2,1,1,UNHEX('0102030405060708'))");
$db->exec("INSERT INTO actual_slim_ecommerce (order_id,item_id,kind,stat_id,currency,net) VALUES (1,0,0,1,'USD',12.340000),(2,0,0,2,'USD',23.450000)");
$db->exec("INSERT INTO actual_slim_user_agents (ua_id,browser) VALUES (UNHEX('0102030405060708'),'Fixture browser')");
$db->exec("INSERT INTO actual_slim_meta (meta_key,meta_value) VALUES ('install_uuid','fixture-identity')");
$db->exec("INSERT INTO actual_slim_heatmap_elements (sel,selector,label) VALUES (UNHEX('0102030405060708'),'#fixture','Fixture element')");
$untouched=[];
foreach (['slim_user_agents','slim_meta','slim_heatmap_elements'] as $suffix) {
    $untouched[$suffix]=[$db->query('SHOW CREATE TABLE '.$prefix.$suffix)->fetch(PDO::FETCH_NUM)[1],$db->query('SELECT * FROM '.$prefix.$suffix)->fetchAll(PDO::FETCH_ASSOC)];
}
$group=array_map(static function(string $suffix) use ($prefix): string { return $prefix.$suffix; },['slim_stats','slim_stats_archive','slim_events','slim_events_archive','slim_heatmap','slim_ecommerce']);
$compressed=array_slice($group,0,4);
$server=$db->query('SELECT @@server_uuid')->fetchColumn(); $now=time(); $name=getenv('SLIMSTAT_COMPACT_DATABASE');
$evidence=['rollback_days'=>1,'capacity'=>['server_id'=>$server,'database'=>$name,'checked_at'=>$now,'available_bytes'=>1024*1024*1024], 'backup'=>['server_id'=>$server,'database'=>$name,'checked_at'=>$now,'restore_verified'=>true,'reference'=>'disposable-synthetic-schema-fixture'],'capabilities'=>['server_id'=>$server,'database'=>$name,'checked_at'=>$now,'passed'=>true]];
$e=new MigrationEngine(new MySqlGroupDriver($db,$group,$compressed,true),new MySqlJournal($db,'actual_migration_journal'));
$e->start($evidence);
for ($i=0;$i<250 && $e->status()['phase']!=='active';++$i) { $e->continue(); }
verifyActual($e->status()['phase']==='active','actual six-table FK group cutover');
$db->exec("INSERT INTO actual_slim_stats (id,resource) VALUES (3,'/after')");
$db->exec("INSERT INTO actual_slim_events (event_id,id,notes) VALUES (3,3,'after')");
$db->exec('DELETE FROM actual_slim_stats WHERE id=2');
$db->exec("UPDATE actual_slim_stats_archive SET resource='/archive-update' WHERE id=10");
$e->rollback();
for ($i=0;$i<250 && $e->status()['phase']!=='rolled_back';++$i) { $e->continue(); }
verifyActual($e->status()['phase']==='rolled_back','actual schema rollback');
verifyActual((int)$db->query('SELECT COUNT(*) FROM actual_slim_events WHERE event_id=3 AND id=3')->fetchColumn()===1,'actual later tracking retained');
verifyActual((int)$db->query('SELECT COUNT(*) FROM actual_slim_events WHERE id=2')->fetchColumn()===0,'actual event cascade retained');
verifyActual((int)$db->query('SELECT COUNT(*) FROM actual_slim_heatmap WHERE id=2')->fetchColumn()===0,'actual composite heatmap cascade retained');
verifyActual($db->query('SELECT stat_id FROM actual_slim_ecommerce WHERE order_id=2')->fetchColumn()===null,'actual composite ecommerce SET NULL retained');
verifyActual($db->query('SELECT resource FROM actual_slim_stats_archive WHERE id=10')->fetchColumn()==='/archive-update','actual archive updates retained');
$e->cleanup();
for ($i=0;$i<250 && $e->status()['phase']!=='complete';++$i) { $e->continue(); }
verifyActual($e->status()['phase']==='complete','actual group cleanup');
foreach ($untouched as $suffix=>$snapshot) {
    verifyActual($snapshot===[$db->query('SHOW CREATE TABLE '.$prefix.$suffix)->fetch(PDO::FETCH_NUM)[1],$db->query('SELECT * FROM '.$prefix.$suffix)->fetchAll(PDO::FETCH_ASSOC)],'unchanged binary/string-key auxiliary '.$suffix);
}
echo "PASS: actual nine-table SlimStat manifest, six-table FK-complete migration/rollback/cleanup, three unchanged auxiliary tables\n";
