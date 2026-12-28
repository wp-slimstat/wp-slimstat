<?php
declare(strict_types=1);
if (getenv('SLIMSTAT_COMPACT_DISPOSABLE') !== '1' || !preg_match('/^compact_test_[a-f0-9]{12}$/D', getenv('SLIMSTAT_COMPACT_DATABASE') ?: '')) { throw new RuntimeException('Disposable database required'); }
$db=new PDO('mysql:host=127.0.0.1;port='.getenv('SLIMSTAT_COMPACT_PORT').';dbname='.getenv('SLIMSTAT_COMPACT_DATABASE'),'root','disposable',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
function must(bool $ok,string $why): void { if (!$ok) { throw new RuntimeException($why); } }
// Investigate symmetric FK-complete groups. Reserved-name existence changes atomically
// with RENAME, unlike a journal phase written before/after implicit-commit DDL.
foreach (['p','c'] as $name) {
    if ($name==='p') { $db->exec('CREATE TABLE p (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, value VARBINARY(100)) ENGINE=InnoDB'); }
    else { $db->exec('CREATE TABLE c (id INT PRIMARY KEY, parent INT, value VARBINARY(100), CONSTRAINT child_fk FOREIGN KEY(parent) REFERENCES p(id) ON DELETE CASCADE ON UPDATE CASCADE) ENGINE=InnoDB'); }
    $db->exec("CREATE TABLE {$name}_shadow LIKE $name");
}
$db->exec('ALTER TABLE c_shadow ADD CONSTRAINT shadow_fk FOREIGN KEY(parent) REFERENCES p_shadow(id) ON DELETE CASCADE ON UPDATE CASCADE');
$db->exec("INSERT INTO p VALUES (1,'old'),(2,'delete'),(3,'cascade')");
$db->exec("INSERT INTO c VALUES (1,1,'child'),(2,2,'erase'),(3,3,'cascade')");
foreach (['forward','reverse'] as $direction) {
    foreach (['p','c'] as $table) {
        $from=$direction==='forward' ? $table : $table.'_shadow';
        $to=$direction==='forward' ? $table.'_shadow' : $table.'_backup';
        $parent=$direction==='forward' ? 'p_shadow' : 'p_backup';
        $sourceParent='p';
        foreach (['INSERT','UPDATE','DELETE'] as $event) {
            $cols=$table==='p' ? 'id,value' : 'id,parent,value';
            $vals=$table==='p' ? 'NEW.id,NEW.value' : 'NEW.id,NEW.parent,NEW.value';
            $update=$table==='p' ? 'id=NEW.id,value=NEW.value' : 'id=NEW.id,parent=NEW.parent,value=NEW.value';
            $body='';
            if ($event!=='DELETE' && $table==='c') {
                // A mutated pre-existing child may precede baseline parent copying.
                $body="INSERT IGNORE INTO $parent SELECT * FROM $sourceParent WHERE id=NEW.parent; ";
            }
            if ($event==='DELETE') { $body.="DELETE FROM $to WHERE id=OLD.id;"; }
            elseif ($event==='UPDATE') { $body.="UPDATE $to SET $update WHERE id=OLD.id; INSERT INTO $to ($cols) VALUES ($vals) ON DUPLICATE KEY UPDATE $update;"; }
            else { $body.="INSERT INTO $to ($cols) VALUES ($vals) ON DUPLICATE KEY UPDATE $update;"; }
            $db->exec("CREATE TRIGGER {$direction}_{$table}_{$event} AFTER $event ON $from FOR EACH ROW BEGIN IF EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$to') THEN $body END IF; END");
        }
    }
}
$db->exec("UPDATE c SET value='before-copy' WHERE id=1");
$db->exec('INSERT IGNORE INTO p_shadow SELECT * FROM p');
$db->exec('INSERT IGNORE INTO c_shadow SELECT * FROM c');
$db->exec('DELETE FROM p WHERE id=2');
$db->exec('UPDATE p SET id=30 WHERE id=3');
function twins(PDO $db,string $right): void {
    foreach (['p','c'] as $table) { must($db->query("SELECT * FROM $table ORDER BY id")->fetchAll(PDO::FETCH_ASSOC)===$db->query("SELECT * FROM {$table}_$right ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),'exact twins '.$table.' '.$right); }
}
twins($db,'shadow');
$db->exec('LOCK TABLES p WRITE,c WRITE,p_shadow WRITE,c_shadow WRITE');
try {
    $db->exec('ALTER TABLE p_shadow AUTO_INCREMENT=900');
    $peer=new PDO('mysql:host=127.0.0.1;port='.getenv('SLIMSTAT_COMPACT_PORT').';dbname='.getenv('SLIMSTAT_COMPACT_DATABASE'),'root','disposable',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $peer->exec('SET SESSION lock_wait_timeout=1');
    try { $peer->query('SELECT * FROM p'); throw new RuntimeException('Sequence ALTER released source write fence'); }
    catch (PDOException $expected) { must((int)$expected->errorInfo[1]===1205,'source fence blocks second connection after ALTER'); }
    $peer=null;
    $db->exec('RENAME TABLE p TO p_backup,c TO c_backup,p_shadow TO p,c_shadow TO c');
}
finally { $db->exec('UNLOCK TABLES'); }
// Simulated process loss after DDL, before any journal update: reconnect.
$db=null;
$db=new PDO('mysql:host=127.0.0.1;port='.getenv('SLIMSTAT_COMPACT_PORT').';dbname='.getenv('SLIMSTAT_COMPACT_DATABASE'),'root','disposable',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("INSERT INTO p VALUES (9,'post-cutover')");
$db->exec("INSERT INTO c VALUES (9,9,'post-cutover')");
$db->exec("UPDATE c SET value='post-update' WHERE id=1");
$db->exec('DELETE FROM p WHERE id=30');
twins($db,'backup');
$db->exec('LOCK TABLES p WRITE,c WRITE,p_backup WRITE,c_backup WRITE');
try { $db->exec('RENAME TABLE p TO p_shadow,c TO c_shadow,p_backup TO p,c_backup TO c'); }
finally { $db->exec('UNLOCK TABLES'); }
$db->exec("INSERT INTO p VALUES (10,'post-rollback')");
$db->exec('DELETE FROM p WHERE id=1');
twins($db,'shadow');
echo "PASS: FK cascades, pre-copy child update, source WRITE fence retained after sequence ALTER, atomic bidirectional cutover, post-cutover writes/deletes, reconnect, rollback\n";
