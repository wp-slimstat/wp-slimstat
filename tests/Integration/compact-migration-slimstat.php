<?php
declare(strict_types=1);
require __DIR__ . '/compact-migration-lib.php';
use SlimStat\Schema\Schema;

$db = connect();
$prefix = 'actual_';
createSlimstat($db, $prefix);
// Installs from before 4.8.4.1 still have the retired column with what it holds.
foreach (['slim_stats', 'slim_stats_archive'] as $suffix) { $db->exec("ALTER TABLE {$prefix}{$suffix} ADD plugins VARCHAR(255) DEFAULT NULL"); }
$all = array_values(array_diff(Schema::tableNames($prefix), [$prefix . 'slim_stats_agents']));
$group = array_map(static function (string $suffix) use ($prefix): string { return $prefix . $suffix; }, GROUP);
$moved = static function () use ($db, $prefix): void {
    foreach (GROUP as $suffix) {
        $now = ddl($db, $prefix . $suffix);
        check(Schema::compactTableSql($suffix, $prefix, $now) === $now, 'smaller layout of ' . $suffix);
    }
    // Every text is stored once. An empty one needs no key.
    foreach (['slim_stats', 'slim_stats_archive'] as $suffix) {
        check((int) $db->query("SELECT COUNT(*) FROM {$prefix}{$suffix} WHERE user_agent <> ''")->fetchColumn() === 0, 'no browser text left in the rows of ' . $suffix);
        check((int) $db->query("SELECT COUNT(*) FROM {$prefix}{$suffix} WHERE agent_id IS NOT NULL")->fetchColumn() > 0, 'browser texts of ' . $suffix . ' are keys');
    }
    check(end($GLOBALS['options']) === '1', 'the tracker stores texts once');
};
// Undone, or the standard layout again: the rows hold their texts, exactly as before.
$back = static function () use ($db, $prefix): void {
    foreach (['slim_stats', 'slim_stats_archive'] as $suffix) {
        check((int) $db->query("SELECT COUNT(*) FROM {$prefix}{$suffix} WHERE agent_id IS NOT NULL")->fetchColumn() === 0, 'every browser text is back in the rows of ' . $suffix);
    }
    check(end($GLOBALS['options']) === '0', 'the tracker stores texts in the row');
};

// Values a conversion could damage: nulls, zero, other scripts, bytes, the longest text each
// column takes (random, so nothing compresses) and the highest ids.
$db->exec("INSERT INTO actual_slim_stats (id,resource,username,ua_id,dt) VALUES (1,'/before','fixture',UNHEX('0102030405060708'),1),(2,'/erase','fixture',UNHEX('0102030405060708'),2),(4294967290,'/last',NULL,NULL,4294967295)");
$random = static function (int $length): string {
    $text = '';
    for ($i = 0; $i < $length; ++$i) { $text .= mb_chr(random_int(0x20000, 0x2A6DF)); } // four bytes each
    return $text;
};
$q = $db->prepare('INSERT INTO actual_slim_stats (id,resource,referer,searchterms,ip,city,vid_hash,fingerprint,email,notes) VALUES (?,?,?,?,?,?,?,?,?,?)');
$q->execute([4, '/' . $random(2000), 'https://example.com/?q=' . rawurlencode('جستجو'), 'آمار بازدید ۱۲۳ 😀', '2001:0db8:85a3:0000:0000:8a2e:0370:7334', "Köln ' \" \\", random_bytes(16), $random(256), $random(256), '']);
$db->exec("UPDATE actual_slim_stats SET plugins='flash,pdf,java' WHERE id IN (1,4)");
$db->exec("INSERT INTO actual_slim_events (event_id,id,notes) VALUES (1,1,'before'),(2,2,'erase')");
$q = $db->prepare('INSERT INTO actual_slim_events (event_id,id,event_description,notes,position) VALUES (4,4,?,?,?)');
$q->execute([$random(64), $random(256), $random(32)]);
$db->exec("INSERT INTO actual_slim_stats_archive (id,resource) VALUES (10,'/archive')");
$db->exec('INSERT INTO actual_slim_stats_archive SELECT * FROM actual_slim_stats WHERE id=4');
$db->exec("INSERT INTO actual_slim_events_archive (event_id,id,notes) VALUES (10,10,'archive')");
$db->exec("INSERT INTO actual_slim_heatmap (id,kind,seq,page) VALUES (1,1,1,UNHEX('0102030405060708')),(2,1,1,UNHEX('0102030405060708'))");
$db->exec("INSERT INTO actual_slim_ecommerce (order_id,stat_id,currency,net) VALUES (1,1,'USD',12.340000),(2,2,'USD',23.450000),(18446744073709551614,NULL,'JPY',-0.000001)");
$q = $db->prepare('INSERT INTO actual_slim_ecommerce (order_id,landing,source,campaign) VALUES (4,?,?,?)');
$q->execute([$random(255), $random(191), $random(191)]);
// Form visits: a page without a visit has a negative key, and one visit can use several forms.
$form = $db->prepare("INSERT INTO actual_slim_form_sessions (cohort,form_id,form,stat_id,dt,updated,day,fields) VALUES (?,CRC32(?),?,?,1,1,0,?)");
foreach ([[-1, 'cf7:1', 1, ''], [-2, 'cf7:1', 2, ''], [2, 'cf7:1', 2, ''], [4, 'wpforms:4', 4, $random(4000)], [9223372036854775807, 'cf7:1', 4294967290, '']] as [$cohort, $key, $stat, $fields]) {
    $form->execute([$cohort, $key, $key, $stat, $fields]);
}
$db->exec("INSERT INTO actual_slim_form_daily (day,form,loaded) VALUES (0,'cf7:1',5)");
$db->exec("INSERT INTO actual_slim_user_agents (ua_id,browser) VALUES (UNHEX('0102030405060708'),'Fixture browser')");
$db->exec("INSERT INTO actual_slim_meta (meta_key,meta_value) VALUES ('install_uuid','fixture-identity')");
$db->exec("INSERT INTO actual_slim_heatmap_elements (sel,selector,label) VALUES (UNHEX('0102030405060708'),'#fixture','Fixture element')");
// 21,600 rows under a key of three columns: many batches of at most 1,000.
$db->exec('INSERT INTO actual_slim_stats (id,dt) WITH RECURSIVE n (i) AS (SELECT 100 UNION ALL SELECT i+1 FROM n WHERE i<999) SELECT i,i FROM n');
$db->exec("INSERT INTO actual_slim_heatmap (id,kind,seq,page) SELECT s.id,k.kind,q.seq,UNHEX('0102030405060708') FROM actual_slim_stats s JOIN (SELECT 1 kind UNION SELECT 2) k JOIN (SELECT id-99 seq FROM actual_slim_stats WHERE id BETWEEN 100 AND 111) q WHERE s.id BETWEEN 100 AND 999");
// Forms that every visit saw: the second key column alone must not carry the copy.
$db->exec("INSERT INTO actual_slim_form_sessions (cohort,form_id,form,stat_id,dt,updated,day,fields) SELECT s.id,CRC32(k.form),k.form,s.id,s.dt,s.dt,0,'' FROM actual_slim_stats s JOIN (SELECT 'cf7:1' form UNION SELECT 'cf7:2' UNION SELECT 'wpforms:4') k WHERE s.id BETWEEN 100 AND 999");
// Browser texts: many rows with the same few, two that differ only in case, an empty one, one in the longest size and one with quotes.
$db->exec("UPDATE actual_slim_stats SET user_agent = CONCAT('Mozilla/5.0 (Fixture ', id % 7, ')') WHERE id >= 100");
$db->exec("UPDATE actual_slim_stats SET user_agent = 'MOZILLA/5.0 (fixture 1)' WHERE id = 1");
$db->exec("UPDATE actual_slim_stats SET user_agent = '' WHERE id = 2");
$q = $db->prepare('UPDATE actual_slim_stats SET user_agent = ? WHERE id = ?');
$q->execute([$random(2048), 4]);
$q->execute(["it's \"é\" \\ 測試", 4294967290]);
$db->exec("UPDATE actual_slim_stats_archive SET user_agent = 'Archived/1.0' WHERE id = 10");
$definitions = array_map(static function (string $table) use ($db): string { return ddl($db, $table); }, $all);
$before = rows($db, $all);

$now = 1000;
$e = slimstatEngine($db, $prefix, static function () use (&$now): int { return $now; });

// Given up while the texts are moving, and once more while the tables are copied: nothing has changed.
foreach (['preparing', 'copying'] as $phase) {
    $e->start(evidence());
    runTo($e, $phase);
    while ($phase === 'preparing' && !(int) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='actual_slim_stats' AND COLUMN_NAME='agent_id'")->fetchColumn()) { $e->advance(); }
    $e->advance();
    $e->advance();
    check($e->status()['phase'] === $phase, 'still ' . $phase . ', not ' . $e->status()['phase']);
    check(rows($db, $all) === $before, 'every value reads the same while ' . $phase);
    $e->cancel();
    runTo($e, 'cancelled');
    check(rows($db, $all) === $before, 'every value is the same after giving up while ' . $phase);
    $back();
    check(leftovers($db) === 0, 'nothing is left after giving up while ' . $phase);
    check(array_map(static function (string $table) use ($db): string { return ddl($db, $table); }, $all) === $definitions, 'the tables are the original ones after giving up while ' . $phase);
}

$e->start(evidence());
// Every batch continues from the last key. Reading from the first row again made the time grow with the square of the rows.
$read = static function () use ($db): int { return (int) $db->query("SHOW SESSION STATUS LIKE 'Handler_read_next'")->fetch(PDO::FETCH_NUM)[1]; };
$most = 0;
for ($i = 0; $i < 400 && $e->status()['phase'] !== 'active'; ++$i) {
    $e->advance();
    if (in_array($e->status()['phase'], ['copying', 'verifying'], true)) { $marks[] = $read(); }
}
check($e->status()['phase'] === 'active', 'reaches active, not ' . $e->status()['phase']);
for ($i = 1; $i < count($marks); ++$i) { $most = max($most, $marks[$i] - $marks[$i - 1]); }
check($most > 0 && $most < 6000, 'a batch reads its own rows a few times, not the table so far: ' . $most);
$moved();
check(rows($db, $all) === $before, 'every value in every table is the same after the switch');

$db->exec("INSERT INTO actual_slim_stats (id,resource) VALUES (3,'/after')");
$db->exec("INSERT INTO actual_slim_events (event_id,id,notes) VALUES (3,3,'after')");
$db->exec('DELETE FROM actual_slim_stats WHERE id=2');
$db->exec("UPDATE actual_slim_stats_archive SET resource='/archive-update' WHERE id=10");
$after = rows($db, $all);
$e->rollback();
runTo($e, 'rolled_back');
check(rows($db, $all) === $after, 'the way back keeps later tracking and erasures');
check((int) $db->query('SELECT COUNT(*) FROM actual_slim_events WHERE id=2')->fetchColumn() === 0, 'event cascade retained');
check((int) $db->query('SELECT COUNT(*) FROM actual_slim_heatmap WHERE id=2')->fetchColumn() === 0, 'composite heatmap cascade retained');
check($db->query('SELECT GROUP_CONCAT(cohort ORDER BY cohort) FROM actual_slim_form_sessions WHERE cohort<100 OR cohort>999')->fetchColumn() === '-1,4,9223372036854775807', 'form cascade retained, other form visits kept');
check($db->query('SELECT stat_id FROM actual_slim_ecommerce WHERE order_id=2')->fetchColumn() === null, 'composite ecommerce SET NULL retained');
check(array_map(static function (string $table) use ($db): string { return ddl($db, $table); }, $all) === $definitions, 'rolling back restores the original tables');
$e->cleanup();
runTo($e, 'complete');
check(leftovers($db) === 0, 'nothing is left after cleanup');
check(rows($db, $all) === $after, 'and nothing is lost');
$back();

// Convert again, remove the old copy after its period, then go back with a second conversion.
$e->start(evidence());
runTo($e, 'active');
$moved();
try { $e->cleanup(); throw new LogicException('Removed the old copy too early'); } catch (RuntimeException $expected) {}
$now += 86400;
$e->cleanup();
runTo($e, 'complete');
check(leftovers($db) === 0, 'only the smaller tables remain');
check(rows($db, $all) === $after, 'removing the old copy changes nothing');
check($e->preflight(evidence())['reasons'] === ['already'], 'a converted site is recognised');
$e->start(evidence(['standard' => true]));
runTo($e, 'active');
check(rows($db, $all) === $after, 'every value is the same in the standard layout');
$back();
$now += 86400;
$e->cleanup();
runTo($e, 'complete');
check(leftovers($db) === 0, 'only the standard tables remain');
// MySQL 8 repeats a column's character set once its collation was written out. It means the same.
$plain = static function (string $ddl): array {
    $ddl = preg_replace(['/ CHARACTER SET \w+(?= COLLATE )/', '/CONSTRAINT `[^`]+`/', "/ COMMENT='slimcompact:\\w+'/", '/ ROW_FORMAT=\w+/', '/,$/m'], ['', 'CONSTRAINT', '', '', ''], $ddl);
    $lines = explode("\n", $ddl);
    $other = preg_grep('/^  `/', $lines, PREG_GREP_INVERT); // The order of columns is kept, the order of keys may differ.
    sort($other);
    return [array_values(preg_grep('/^  `/', $lines)), $other];
};
foreach ($all as $i => $table) {
    check($plain(ddl($db, $table)) === $plain($definitions[$i]), 'the standard definition is back: ' . $table . "\n" . ddl($db, $table) . "\n" . $definitions[$i]);
}
echo "PASS: every SlimStat table, six moved with every value and browser text intact, given up twice, rolled back, moved again, cleaned and returned to standard\n";
