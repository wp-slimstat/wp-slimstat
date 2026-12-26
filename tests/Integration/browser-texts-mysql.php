<?php
/** Browser texts stored once: tracking, reports, export, clean-up and moving existing rows, against a real database. */
global $wpdb;
if (!defined('WP_CLI') || !WP_CLI || !preg_match('/^(tests?[-_]|wordpress$)/', DB_NAME)) {
    throw new RuntimeException('A disposable WordPress test database is required.');
}
require_once dirname(__DIR__, 2) . '/admin/view/wp-slimstat-db.php';

use SlimStat\Schema\Agents;
use SlimStat\Schema\Schema;
use SlimStat\Tracker\Storage;

$base           = 'slimstat_text_' . bin2hex(random_bytes(4)) . '_';
$originalPrefix = $wpdb->prefix;
$originalDb     = wp_slimstat::$wpdb;
$check  = static function ($ok, $message) { if (!$ok) { throw new RuntimeException('FAILED: ' . $message); } };
$run    = static function ($sql) use ($wpdb) { if (false === $wpdb->query($sql)) { throw new RuntimeException($wpdb->last_error . ' in ' . $sql); } };
$one    = static function ($sql) use ($wpdb) { $value = $wpdb->get_var($sql); if ($wpdb->last_error) { throw new RuntimeException($wpdb->last_error); } return $value; };
$create = static function ($prefix, $lean) use ($wpdb, $run) {
    if ($lean) {
        Schema::ensure($wpdb, $prefix, static function () { return 'utf8mb4_unicode_520_ci'; });
    } else {
        foreach (array_diff(Schema::creationOrder(), [Agents::SUFFIX]) as $suffix) {
            $run(Schema::createTableSql($suffix, $prefix, 'utf8mb4_unicode_520_ci'));
        }
    }
    $wpdb->prefix = $prefix;
    Agents::sync();
};
$raw   = static function ($id) use ($wpdb) { return $wpdb->get_row($wpdb->prepare("SELECT user_agent, HEX(agent_id) AS agent_id FROM {$wpdb->prefix}slim_stats WHERE id = %d", $id)); };
$agent = static function ($number, $length = 0) { return str_pad("Mozilla/5.0 (Test {$number}" . ($number % 2 ? '' : '; é 測試') . ") Browser/{$number}", $length, 'x'); };
$insert = static function ($text, $dt = 0) use ($wpdb) {
    return Storage::insertRow(array_filter(['resource' => '/page', 'dt' => $dt ?: time(), 'user_agent' => $text, 'browser' => 'Chrome', 'visit_id' => 1]), $wpdb->prefix . 'slim_stats')->id();
};
$writes = static function () use ($wpdb) {
    $sum = 0;
    foreach ($wpdb->get_results("SHOW SESSION STATUS WHERE Variable_name IN ('Com_insert','Com_update','Com_delete')", ARRAY_N) as $row) { $sum += $row[1]; }
    return $sum;
};

try {
    wp_slimstat::$wpdb = $wpdb;
    $wpdb->suppress_errors(true);

    // ------------------------------------------------------------------ tracking
    $create($base . 'new_', true);
    $texts = $wpdb->prefix . Agents::SUFFIX;
    $check('1' === get_option(Agents::optionKey()), 'a new site stores browser texts once');

    $before = $writes();
    $initial = Storage::insertRow(['resource' => '/first', 'dt' => time(), 'user_agent' => $agent(1)], $wpdb->prefix . 'slim_stats', false)->id();
    $check(1 === $writes() - $before && $initial > 0, 'a pageview that initialized the salt needs only its own insert');
    $check($raw($initial)->user_agent === $agent(1) && null === $raw($initial)->agent_id, 'initial text remains complete inline');

    $first = $insert($agent(1));
    $check($first > 0 && '' === $raw($first)->user_agent && 16 === strlen($raw($first)->agent_id), 'the row holds a key');
    $resolved = $wpdb->get_col("SELECT " . Agents::sql('s') . " FROM {$wpdb->prefix}slim_stats s ORDER BY id");
    $check([$agent(1), $agent(1)] === $resolved, 'the inline and keyed pageviews resolve to the same full text');
    $check($agent(1) === $one("SELECT user_agent FROM {$texts}"), 'the table holds the text, byte for byte');
    $before = $writes();
    $second = $insert($agent(1));
    $check(1 === $writes() - $before, 'a known text costs one write, the pageview itself');
    $check($raw($second)->agent_id === $raw($first)->agent_id && 1 === (int) $one("SELECT COUNT(*) FROM {$texts}"), 'the same text has the same key');
    $run("UPDATE {$texts} SET last_used = 5");
    $insert($agent(1));
    $check((int) $one("SELECT last_used FROM {$texts}") >= time() - 5, 'an old date is renewed');

    $check($raw($insert($agent(2, 2048)))->user_agent === '', 'the longest text that fits is stored once');
    $collision = $agent(3);
    $run($wpdb->prepare("INSERT INTO {$texts} VALUES (UNHEX(%s), 2, 'another text')", substr(md5($collision), 0, 16)));
    $id = $insert($collision);
    $check($raw($id)->user_agent === $collision && null === $raw($id)->agent_id, 'two texts with one key: the row keeps its own');
    $id = $insert('');
    $check($id > 0 && null === $raw($id)->user_agent && null === $raw($id)->agent_id, 'no text, no key');

    // A text longer than the column is cut by the column exactly like before, and never gets a key.
    $id = $insert($agent(4, 3000));
    $check(!$id || null === $raw($id)->agent_id, 'an oversized text never enters the table');

    // Whatever is missing, the pageview is stored with its text.
    $run("RENAME TABLE {$texts} TO {$texts}_away");
    $id = $insert($agent(5));
    $check($id > 0 && $raw($id)->user_agent === $agent(5), 'no text table: the row keeps its text');
    $check('0' === get_option(Agents::optionKey()), 'and later pageviews do not ask again');
    $run("RENAME TABLE {$texts}_away TO {$texts}");
    Agents::sync();
    $run("ALTER TABLE {$wpdb->prefix}slim_stats DROP COLUMN agent_id");
    $id = $insert($agent(6));
    $check($id > 0 && $agent(6) === $one("SELECT user_agent FROM {$wpdb->prefix}slim_stats WHERE id = " . (int) $id), 'no key column: the row keeps its text');

    // ------------------------------------------------------------------ the same rows in both layouts
    $now  = time();
    $rows = [];
    for ($i = 1; $i <= 60; ++$i) {
        $rows[] = [$i, '/p' . ($i % 7), $i % 11 ? ($i % 13 ? $agent($i % 9) : '') : null, $i % 2 ? 'Chrome' : 'Firefox', $i % 4 ? null : 'person@example.test', (int) ceil($i / 3), $now - $i * 60];
    }
    foreach (['inline_' => false, 'once_' => true] as $name => $lean) {
        $create($base . $name, $lean);
        foreach ($rows as $row) {
            $values = array_map(static function ($value) use ($wpdb) { return null === $value ? 'NULL' : $wpdb->prepare('%s', $value); }, $row);
            $run("INSERT INTO {$wpdb->prefix}slim_stats (id,resource,user_agent,browser,email,visit_id,dt) VALUES (" . implode(',', $values) . ')');
        }
    }
    $pdo = new PDO(preg_match('/^(.+):(\d+)$/', DB_HOST, $m) ? "mysql:host={$m[1]};port={$m[2]};dbname=" . DB_NAME . ';charset=utf8mb4' : 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $prefix = $base . 'once_';
    for ($at = [], $steps = 0; empty($at['done']) && $steps < 100; ++$steps) { $at = Agents::move($pdo, $prefix, true, $at, 7); }
    // One row that kept its own text, as a tracker write during a clash would leave it.
    $run("UPDATE {$prefix}slim_stats SET user_agent = '" . esc_sql($agent(1)) . "', agent_id = NULL WHERE id = 1");
    $check((int) $one("SELECT COUNT(*) FROM {$prefix}slim_stats WHERE agent_id IS NOT NULL") > 40, 'existing rows moved');
    $check((int) $one("SELECT COUNT(*) FROM {$prefix}slim_stats WHERE user_agent <> ''") === 1, 'and gave up their texts');

    // Filters on browser texts need the permission to see personal data.
    $originalUser = get_current_user_id();
    wp_set_current_user((int) (get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0] ?? 0));
    $answers = static function ($name) use ($wpdb, $base, $agent, $check) {
        $wpdb->prefix = $base . $name;
        $some = $agent(3);
        $out  = [];
        $filters = ['none' => ''];
        foreach (['equals', 'is_not_equal_to', 'contains', 'includes_in_set', 'does_not_contain', 'starts_with', 'ends_with', 'sounds_like', 'is_empty', 'is_not_empty', 'is_greater_than', 'is_less_than', 'matches', 'does_not_match'] as $operator) {
            $value = ['contains' => 'Test 3', 'does_not_contain' => 'Test 3', 'starts_with' => 'Mozilla/5.0 (Test 3', 'ends_with' => 'Browser/3', 'matches' => 'Test [2-4]', 'does_not_match' => 'Test [2-4]', 'includes_in_set' => $agent(3) . ',' . $agent(4)][$operator] ?? $some;
            $filters[$operator] = 'user_agent ' . $operator . ' ' . $value;
        }
        foreach ($filters as $operator => $filter) {
            wp_slimstat_db::init('interval equals -30' . ('' === $filter ? '' : '&&&' . $filter), false, false);
            $check('' === $filter || isset(wp_slimstat_db::$filters_normalized['columns']['user_agent']), 'the filter is understood: ' . $operator);
            foreach (['id', 'user_agent', 'resource'] as $column) { $out["count {$column} | {$operator}"] = wp_slimstat_db::count_records($column); }
            foreach (['user_agent', 'browser'] as $column) {
                $top = (array) wp_slimstat_db::get_top($column);
                usort($top, static function ($a, $b) { return serialize($a) <=> serialize($b); });
                $out["top {$column} | {$operator}"] = $top;
            }
            $out["top aggregate | {$operator}"] = wp_slimstat_db::get_top_aggr('visit_id', '', 'resource', 'MAX');
            $out["recent | {$operator}"] = array_map(static function ($row) { return [$row['id'] ?? null, $row['resource'] ?? null, $row['user_agent'] ?? null]; }, (array) wp_slimstat_db::get_recent('*'));
            $out["recent texts | {$operator}"] = array_map(static function ($row) { return $row['user_agent'] ?? null; }, (array) wp_slimstat_db::get_recent('user_agent'));
        }
        foreach ([1, 2] as $page) {
            $export = \SlimStat\Services\Privacy\DataExporter::exportPageviews('person@example.test', $page);
            $check(is_array($export) && false !== json_encode($export), 'the export is readable');
            $out['export ' . $page] = $export;
        }
        $check('' === $wpdb->last_error, 'no database error: ' . $wpdb->last_error);
        return $out;
    };
    $inline = $answers('inline_');
    $once   = $answers('once_');
    foreach ($inline as $question => $answer) {
        $check($answer === $once[$question], "{$question}\n" . substr(json_encode($answer), 0, 600) . "\n" . substr(json_encode($once[$question]), 0, 600));
    }
    $check($inline['count id | none'] > $inline['count id | equals'] && $inline['count id | equals'] > 0 && count($inline['top user_agent | none']) >= 9 && count(array_filter(array_column($inline['recent | none'], 2))) > 40, 'the questions have answers');
    $check(false !== strpos(json_encode($inline['export 1']), 'Test 4'), 'the export holds the browser text');

    // The network view asks every site with the same SQL; each site answers the way it stores texts.
    foreach (['inline_' => 't1.user_agent', 'once_' => ''] as $name => $expected) {
        $lookup = "IF(t1.agent_id IS NULL,t1.user_agent,(SELECT a.user_agent FROM {$base}{$name}" . Agents::SUFFIX . ' a WHERE a.hash=t1.agent_id))';
        $check(Agents::resolve("SELECT {$lookup} FROM x") === 'SELECT ' . ($expected ?: $lookup) . ' FROM x', 'network query for ' . $name);
    }
    $wpdb->prefix = $prefix;
    $chart = new ReflectionMethod(\SlimStat\Modules\Chart::class, 'validateSqlExpression');
    $chart->setAccessible(true);
    $check('9' === $one('SELECT ' . $chart->invoke(new \SlimStat\Modules\Chart(), 'COUNT( DISTINCT user_agent )') . " FROM {$prefix}slim_stats WHERE agent_id IS NOT NULL OR user_agent <> ''"), 'charts count browser texts');

    // Looking the text up again for every pageview made filtered reports twice as slow.
    foreach (['contains', 'does_not_match', 'is_not_empty'] as $operator) {
        $clause = wp_slimstat_db::get_single_where_clause('user_agent', $operator, 'Test 3', 't1');
        $check(false === strpos($clause, 'a.hash=') && 1 === substr_count($clause, 'SELECT'), 'a filter tests each stored text once: ' . $clause);
    }
    $check(false === strpos(wp_slimstat_db::get_combined_where('', 'user_agent', false), 'a.hash='), 'and so does the top list of browser texts');
    if (false === stripos($wpdb->get_var('SELECT VERSION()'), 'maria')) {
        $clause = wp_slimstat_db::get_single_where_clause('user_agent', 'contains', 'Test 3', 't1');
        $kept   = (float) $wpdb->get_row("EXPLAIN SELECT t1.id FROM {$wpdb->prefix}slim_stats t1 WHERE {$clause}", ARRAY_A)['filtered'];
        $check($kept < 50, "the database expects the filter to leave rows out, not to keep {$kept} %");
    }

    // ------------------------------------------------------------------ clean-up
    $wpdb->prefix = $prefix;
    $agents = $prefix . Agents::SUFFIX;
    $kept   = (int) $one("SELECT COUNT(*) FROM {$agents}");
    $run("INSERT INTO {$agents} VALUES (UNHEX('00000000000000AA'), 100, 'long gone')");
    Agents::purge();
    $check($kept === (int) $one("SELECT COUNT(*) FROM {$agents}"), 'a text older than every pageview goes, the others stay');
    $gone = $wpdb->get_col($wpdb->prepare("SELECT s.id FROM {$prefix}slim_stats s JOIN {$agents} a ON a.hash = s.agent_id WHERE a.user_agent = %s", $agent(5)));
    // One of its pageviews is in the archive: still in use.
    $run("INSERT INTO {$prefix}slim_stats_archive SELECT * FROM {$prefix}slim_stats WHERE id = " . (int) $gone[0]);
    Agents::forget("{$prefix}slim_stats", $gone);
    $check(1 === (int) $one("SELECT COUNT(*) FROM {$agents} WHERE last_used = 0"), 'only the text of the deleted pageviews is looked at');
    $run("DELETE FROM {$prefix}slim_stats WHERE id IN (" . implode(',', array_map('intval', $gone)) . ')');
    Agents::purge();
    $check($kept === (int) $one("SELECT COUNT(*) FROM {$agents}"), 'the first clean-up after a deletion only marks');
    Agents::purge();
    $check($kept === (int) $one("SELECT COUNT(*) FROM {$agents}") && 0 === (int) $one("SELECT COUNT(*) FROM {$agents} WHERE last_used < 2"), 'a text only the archive uses stays');
    $run("DELETE FROM {$prefix}slim_stats_archive");
    Agents::forget();
    Agents::purge();
    update_option(Agents::optionKey(), '1');
    wp_cache_delete('alloptions', 'options');
    $id = $insert($agent(77));                  // a new text while the others wait
    $renewed = $insert($agent(4));              // and a waiting text used again
    Agents::purge();
    $check($kept === (int) $one("SELECT COUNT(*) FROM {$agents}"), 'the unused text is gone, the new one is there'); // -1 +1
    $check('0' === $one($wpdb->prepare("SELECT COUNT(*) FROM {$agents} WHERE user_agent = %s", $agent(5))), 'the erased text left no copy');
    $check(0 === (int) $one("SELECT COUNT(*) FROM {$prefix}slim_stats s LEFT JOIN {$agents} a ON a.hash = s.agent_id WHERE s.agent_id IS NOT NULL AND a.hash IS NULL"), 'no pageview lost its text');
    // Deletions between every two clean-ups must not keep an unused text.
    $run("DELETE FROM {$prefix}slim_stats WHERE id IN (" . (int) $id . ',' . (int) $renewed . ')');
    for ($i = 0; $i < 3; ++$i) {
        Agents::forget();
        Agents::purge();
    }
    $check('0' === $one($wpdb->prepare("SELECT COUNT(*) FROM {$agents} WHERE user_agent = %s", $agent(77))), 'an unused text goes although pageviews keep being deleted');

    // ------------------------------------------------------------------ back into the rows, interrupted anywhere
    $read = static function ($prefix) use ($wpdb) {
        $wpdb->prefix = $prefix;
        return $wpdb->get_results("SELECT id, resource, dt, " . Agents::sql('s') . " AS text FROM {$prefix}slim_stats s ORDER BY id", ARRAY_A);
    };
    $expected = $read($prefix);
    foreach ([false, true, false] as $store) {
        for ($at = [], $steps = 0; empty($at['done']) && $steps < 100; ++$steps) {
            $next = Agents::move($pdo, $prefix, $store, $at, 5);
            // A worker that stops before it saved its progress repeats the step.
            if ($steps % 3) { $at = $next; } elseif (!$at) { $at = Agents::move($pdo, $prefix, $store, $at, 5); }
            $check($expected === $read($prefix), 'every text reads the same after every step');
            if ($steps % 3 === 0) { $at = Agents::move($pdo, $prefix, $store, $at, 5); }
        }
        $check(!empty($at['done']), 'the move ends');
        $column = $store ? 'user_agent' : 'agent_id';
        $check(0 === (int) $one("SELECT COUNT(*) FROM {$prefix}slim_stats WHERE {$column} <> ''"), 'nothing is left behind in ' . $column);
        $check(($store ? '1' : '0') === get_option(Agents::optionKey()), 'the tracker is told');
    }
    WP_CLI::success('Browser texts stored once: ' . count($inline) . ' answers equal, tracking, export, clean-up and both moves.');
} finally {
    $wpdb->prefix = $originalPrefix;
    if (isset($originalUser)) { wp_set_current_user($originalUser); }
    wp_slimstat::$wpdb = $originalDb;
    $run('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($base) . '%')) as $table) { $run("DROP TABLE `{$table}`"); }
    $run('SET FOREIGN_KEY_CHECKS = 1');
    foreach (['new_', 'inline_', 'once_'] as $name) {
        $wpdb->prefix = $base . $name;
        delete_option(Agents::optionKey());
        $wpdb->prefix = $originalPrefix;
    }
}
