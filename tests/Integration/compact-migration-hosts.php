<?php
declare(strict_types=1);
// What different hosts allow. The runner picks the case that belongs to the server it started.
require __DIR__ . '/compact-migration-lib.php';
use SlimStat\StorageOptimization\MigrationEngine;
use SlimStat\StorageOptimization\MySqlPrimitives;

$db = connect();
switch ($argv[1] ?? '') {
    case 'account':
        // An ordinary hosting account: everything on its own database, nothing on the server.
        createSlimstat($db, 'host_');
        $db->exec("INSERT INTO host_slim_stats (id,resource) VALUES (1,'/kept')");
        $grants = 'SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, INDEX, ALTER, REFERENCES, LOCK TABLES, TRIGGER';
        $on = ' ON `' . getenv('SLIMSTAT_COMPACT_DATABASE') . '`.* ';
        $db->exec("CREATE USER site@'%' IDENTIFIED BY 'disposable'");
        $db->exec("GRANT $grants $on TO site@'%'");
        check(1 === (int) $db->query('SELECT @@log_bin')->fetchColumn(), 'this server writes a binary log');
        $reasons = static function (): array { return slimstatEngine(connect('site'), 'host_')->preflight(evidence())['reasons']; };
        check($reasons() === ['permissions'], 'triggers refused by the binary log setting are found before anything starts');
        $db->exec('SET GLOBAL log_bin_trust_function_creators=1');
        foreach (['TRIGGER', 'LOCK TABLES', 'CREATE', 'ALTER', 'DROP'] as $right) {
            $db->exec("REVOKE $right $on FROM site@'%'");
            check($reasons() === ['permissions'], 'missing right found before anything starts: ' . $right);
            $db->exec("GRANT $right $on TO site@'%'");
            foreach ($db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,12)='slimcompact_' ORDER BY TABLE_NAME DESC")->fetchAll(PDO::FETCH_COLUMN) as $table) { // Children first.
                check($right === 'DROP', 'only an account without DROP leaves its empty test tables');
                $db->exec("DROP TABLE `$table`");
            }
        }
        $now = 1000;
        $e = slimstatEngine(connect('site'), 'host_', static function () use (&$now): int { return $now; });
        foreach ([[], ['standard' => true]] as $direction) {
            $e->start(evidence($direction)); runTo($e, 'active');
            $now += 86400; $e->cleanup(); runTo($e, 'complete');
        }
        check($db->query('SELECT resource FROM host_slim_stats')->fetchAll(PDO::FETCH_COLUMN) === ['/kept'] && leftovers($db) === 0, 'both directions work without server rights');
        // A right that is taken away half way.
        $e->start(evidence()); runTo($e, 'cutting_over');
        $db->exec("REVOKE LOCK TABLES $on FROM site@'%'");
        $e = slimstatEngine(connect('site'), 'host_');
        $failures = 0;
        for ($i = 0; $i < 9; ++$i) { try { $e->advance(); } catch (PDOException $expected) { ++$failures; } }
        $state = $e->status();
        check($failures === 5 && $state['attempts'] === 5 && $state['last_error'] === 'permissions', 'stops after five tries and keeps the reason');
        $db->exec("INSERT INTO host_slim_stats (id,resource) VALUES (2,'/still-tracked')");
        // The person fixes the account and presses "Try again".
        $db->exec("GRANT LOCK TABLES $on TO site@'%'");
        $e = slimstatEngine(connect('site'), 'host_');
        $e->repair();
        check($e->status()['last_error'] === null, 'a person can start the step again');
        runTo($e, 'active');
        check($db->query('SELECT resource FROM host_slim_stats ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) === ['/kept', '/still-tracked'], 'nothing lost meanwhile');
        break;
    case 'no-compression':
        // Blocks as large as the database page: compression is accepted but saves nothing.
        $db->exec('CREATE TABLE plain_table (id INT PRIMARY KEY) ENGINE=InnoDB');
        check((new MySqlPrimitives($db))->probe() === 'compression', 'an ineffective format is found before anything starts');
        break;
    case 'full-disk':
        // Only where the disk can be measured. Elsewhere MySQL itself may abort first; see "Free disk space" in the README.
        check(freeSpace() !== null, 'the runner says how to measure the disk');
        createSlimstat($db, 'full_');
        $q = $db->prepare('INSERT INTO full_slim_stats (resource,referer,dt) VALUES (?,?,?)');
        for ($i = 0; $i < 60; ++$i) {
            $db->beginTransaction();
            for ($n = 0; $n < 250; ++$n) { $q->execute([bin2hex(random_bytes(1000)), bin2hex(random_bytes(1000)), $i]); }
            $db->commit();
        }
        $before = $db->query('SELECT COUNT(*), SUM(CRC32(CONCAT(id,resource,referer))) FROM full_slim_stats')->fetch(PDO::FETCH_NUM);
        $e = slimstatEngine($db, 'full_');
        $e->start(evidence());
        runTo($e, 'copying');
        runTo($e, 'cancelling', 2000);
        check($e->status()['completed_rows'] > 1000, 'the disk got too full while copying, not before');
        runTo($e, 'cancelled');
        check($e->status()['cancelled_for'] === 'space', 'the person can be told why');
        check(leftovers($db) === 0, 'the space is given back at once');
        check((freeSpace())() >= MigrationEngine::RESERVE, 'and is there again');
        check($before === $db->query('SELECT COUNT(*), SUM(CRC32(CONCAT(id,resource,referer))) FROM full_slim_stats')->fetch(PDO::FETCH_NUM), 'live data untouched');
        $q->execute(['/tracking', '/continues', 1]);
        break;
    default:
        throw new RuntimeException('Unknown case.');
}
echo "PASS: host case {$argv[1]}\n";
