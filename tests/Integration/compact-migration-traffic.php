<?php
declare(strict_types=1);
// A visitor-side process: tracks, updates and erases pageviews until it is told to stop, then
// prints what must be in the tables. Any failed statement would be a lost pageview.
if (($argv[1] ?? '') !== '') {
    require __DIR__ . '/compact-migration-lib.php';
    $me = $argv[1];
    $db = connect();
    $stats = []; $events = []; $slowest = 0.0; $n = 0;
    stream_set_blocking(STDIN, false);
    mt_srand((int) $me);
    $insert = $db->prepare('INSERT INTO live_slim_stats (resource,visit_id,ip,browser,dt) VALUES (?,?,?,?,?)');
    $event  = $db->prepare('INSERT INTO live_slim_events (id,type,notes,dt) VALUES (?,1,?,?)');
    $update = $db->prepare('UPDATE live_slim_stats SET dt_out=?, notes=CONCAT(COALESCE(notes,\'\'),?) WHERE id=?');
    $delete = $db->prepare('DELETE FROM live_slim_stats WHERE id=?');
    while (fgets(STDIN) === false && !feof(STDIN)) { // The second part ends it when its parent is gone.
        $started = microtime(true); ++$n;
        $kind = $stats ? mt_rand(1, 10) : 1;
        $id = $kind > 4 ? array_rand($stats) : 0;
        if ($kind <= 4) {
            $insert->execute(["/$me/$n", $n, '192.0.2.1', 'Test', $n]);
            $stats[(int) $db->lastInsertId()] = ["/$me/$n", 0, ''];
        } elseif ($kind <= 6) {
            $event->execute([$id, "$me-$n", $n]);
            $events[(int) $db->lastInsertId()] = [$id, "$me-$n"];
        } elseif ($kind <= 9) {
            $update->execute([$n, "[$n]", $id]);
            $stats[$id][1] = $n; $stats[$id][2] .= "[$n]";
        } else {
            $delete->execute([$id]);
            unset($stats[$id]);
            $events = array_filter($events, static function (array $row) use ($id): bool { return $row[0] !== $id; });
        }
        $slowest = max($slowest, microtime(true) - $started);
        usleep(1000);
    }
    echo json_encode([$stats, $events, $n, $slowest], JSON_THROW_ON_ERROR);
    exit;
}
require __DIR__ . '/compact-migration-lib.php';
$db = connect();
createSlimstat($db, 'live_');
$q = $db->prepare('INSERT INTO live_slim_stats (resource,visit_id,dt) VALUES (?,?,?)');
$db->beginTransaction();
for ($i = 1; $i <= 6000; ++$i) { $q->execute(['/seed/' . $i, $i, $i]); }
$db->commit();
$visitors = [];
for ($i = 1; $i <= 3; ++$i) {
    $process = proc_open([PHP_BINARY, __FILE__, (string) $i], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
    $visitors[$i] = [$process, $pipes];
}
$now = 1000; $busy = 0;
$e = slimstatEngine($db, 'live_', static function () use (&$now): int { return $now; });
$to = static function (string $phase) use ($e, &$busy): void {
    for ($i = 0; $i < 3000 && $e->status()['phase'] !== $phase; ++$i) {
        try { $e->advance(); }
        catch (PDOException $error) { check($e->status()['last_error'] === 'busy', 'only lock waits may interrupt: ' . $error->getMessage()); ++$busy; }
    }
    check($e->status()['phase'] === $phase, 'reaches ' . $phase . ' while visitors are active, not ' . json_encode(array_diff_key($e->status(), ['checkpoint' => 1])));
};
$e->start(evidence()); $to('active');
usleep(300000);
$e->rollback(); $to('rolled_back');
usleep(300000);
$e->cleanup(); $to('complete');
$e->start(evidence()); $to('copying'); $e->cancel(); $to('cancelled');
$e->start(evidence()); $to('active');
usleep(300000);
$checkpoint = $e->status()['checkpoint'];
$expected = []; $events = []; $operations = 0; $slowest = 0;
foreach ($visitors as $i => [$process, $pipes]) {
    fwrite($pipes[0], "stop\n"); fclose($pipes[0]);
    $said = stream_get_contents($pipes[1]);
    check(proc_close($process) === 0, "no visitor saw an error: $said\n" . strstr($db->query('SHOW ENGINE INNODB STATUS')->fetch(PDO::FETCH_NUM)[2], 'LATEST DETECTED DEADLOCK'));
    [$stats, $more, $count, $slow] = json_decode($said, true, 8, JSON_THROW_ON_ERROR);
    $expected += $stats; $events += $more; $operations += $count; $slowest = max($slowest, $slow);
}
$live = $db->query("SELECT id, resource, dt_out, COALESCE(notes,'') FROM live_slim_stats WHERE resource NOT LIKE '/seed/%'")->fetchAll(PDO::FETCH_NUM);
check(count($live) === count($expected), 'no pageview is lost or brought back: ' . count($live) . ' of ' . count($expected));
foreach ($live as $row) { check($expected[$row[0]] === [$row[1], (int) $row[2], $row[3]], 'pageview ' . $row[0]); }
$live = $db->query('SELECT event_id, id, notes FROM live_slim_events')->fetchAll(PDO::FETCH_NUM);
check(count($live) === count($events), 'no event is lost or brought back');
foreach ($live as $row) { check($events[$row[0]] === [(int) $row[1], $row[2]], 'event ' . $row[0]); }
check((int) $db->query("SELECT COUNT(*) FROM live_slim_stats WHERE resource LIKE '/seed/%'")->fetchColumn() === 6000, 'older pageviews are all there');
foreach ($checkpoint['plan'] as $table => $p) {
    check(array_values(rows($db, [$table])) === array_values(rows($db, [$p['backup']])), 'the old copy is still equal: ' . $table);
}
$now += 86400; $e->cleanup(); $to('complete');
check(leftovers($db) === 0, 'nothing is left');
printf("PASS: %d visitor statements by 3 processes, none failed or lost; slowest %d ms; %d lock waits handled\n", $operations, $slowest * 1000, $busy);
