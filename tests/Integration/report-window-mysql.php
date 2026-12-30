<?php
/** Reading only the ids of the selected dates must never change a report. Run with wp eval-file on a disposable site. */
if (!defined('WP_CLI') || !WP_CLI || !preg_match('/^(tests?[-_]|wordpress$)/', DB_NAME)) { throw new RuntimeException('Disposable database required'); }
require_once dirname(__DIR__, 2) . '/admin/view/wp-slimstat-db.php';
global $wpdb;
$db = wp_slimstat::$wpdb;
$original = [$wpdb->prefix, wp_slimstat_db::$filters_normalized, wp_slimstat::$settings];
$source = $wpdb->prefix . 'slim_stats';
$prefix = 'slimstat_window_' . bin2hex(random_bytes(6)) . '_';
$table = $prefix . 'slim_stats';
$run = static function ($sql) use ($db) { if (false === $db->query($sql)) { throw new RuntimeException($db->last_error); } };
$checks = 0;
$check = static function ($ok, $message) use (&$checks) { ++$checks; if (!$ok) { throw new RuntimeException($message); } };
$memo = new ReflectionProperty(wp_slimstat_db::class, 'window_ids'); $memo->setAccessible(true);
$private = static function ($name, ...$args) { $m = new ReflectionMethod(wp_slimstat_db::class, $name); $m->setAccessible(true); return $m->invoke(null, ...$args); };
$ranged = 0;
$capture = static function ($sql) use (&$ranged, $table) { $ranged += (int) (strpos($sql, $table) && strpos($sql, 'id >= ')); return $sql; };
$transients = [];
$remember = static function ($key) use (&$transients) { $transients[] = $key; };
$forget = static function () use (&$transients) { array_map('delete_transient', $transients); $transients = []; };
$now = wp_slimstat::now();
$start = $now - 20 * DAY_IN_SECONDS;
$end = $start + 5 * DAY_IN_SECONDS;
$row = static function ($i, $dt) {
    return ['dt'=>$dt, 'dt_out'=>$i % 4 ? $dt + 97 * $i : null, 'visit_id'=>1 + $i % 7, 'ip'=>$i % 6 ? '192.0.2.' . ($i % 9) : null,
        'country'=>$i % 3 ? 'gb' : 'de', 'browser_type'=>$i % 5 ? 0 : 1, 'language'=>$i % 2 ? 'fa-ir' : 'de-de', 'resource'=>'/صفحه-' . $i % 4, 'content_type'=>$i % 8 ? 'post' : '404', 'fingerprint'=>$i % 5 ? 'visitor-' . $i % 6 : null,
        'resolution'=>$i % 3 ? '1920x1080' : null, 'referer'=>$i % 2 ? 'https://example.org/' : null, 'username'=>$i % 3 ? '' : 'ali'];
};
$answers = static function () use ($private) {
    return [
        'top'=>wp_slimstat_db::get_top('language'), 'countries'=>wp_slimstat_db::get_top('country'), 'top where'=>wp_slimstat_db::get_top('resource', 'content_type = "post"'),
        'group'=>wp_slimstat_db::get_group_by(['group_by'=>'resource', 'column_group'=>'ip']),
        'latest'=>wp_slimstat_db::get_top_aggr('ip', '', 'resource', 'MAX'),
        'count'=>wp_slimstat_db::count_records('ip', 'browser_type <> 1'), 'having'=>wp_slimstat_db::count_records_having('ip', '', 'COUNT(id) = 1'),
        'bounce'=>wp_slimstat_db::count_bouncing_pages(), 'visitors'=>wp_slimstat_db::get_visitors_summary(),
        'sources'=>wp_slimstat_db::get_traffic_sources_summary(), 'durations'=>wp_slimstat_db::get_visits_duration(),
        'seconds'=>$private('visit_duration_counts'), 'events'=>wp_slimstat_db::get_recent_events(), 'top events'=>wp_slimstat_db::get_top_events(), 'pages per visit'=>wp_slimstat_db::get_max_and_average_pages_per_visit(),
    ];
};
add_filter('query', $capture);
add_action('setted_transient', $remember);
try {
    $run("CREATE TABLE {$table} LIKE {$source}");
    // Older pageviews, so that the window is less than a third of the table.
    for ($i = 0; $i < 400; $i++) { $check(false !== $db->insert($table, $row($i, $start - 20 * DAY_IN_SECONDS + $i)), 'Insert older pageview'); }
    // Late imports put old dates behind new ids, on both sides of the window.
    foreach ([-3, 0, 1, 2, 9, 4, 5, -8, 3, 12] as $block => $day) {
        for ($i = 0; $i < 12; $i++) { $check(false !== $db->insert($table, $row($block + $i, $start + $day * DAY_IN_SECONDS + $i)), 'Insert fixture'); }
    }
    foreach ([$start - 1, $start, $end, $end + 1] as $i => $edge) { $check(false !== $db->insert($table, $row($i + 1, $edge)), 'Insert boundary row'); }
    foreach ([30, 31, 60, 61, 180, 181, 300, 301, 420, 421, 600, 601] as $i => $seconds) {
        $check(false !== $db->insert($table, ['visit_id'=>100 + $i, 'browser_type'=>0, 'dt_out'=>$start + 50 + $seconds] + $row($i, $start + 50)), 'Insert a visit on the edge of a duration bucket');
    }
    $run("CREATE TABLE {$prefix}slim_events LIKE {$original[0]}slim_events");
    $run("INSERT INTO {$prefix}slim_events (id, dt, notes) SELECT id, id, CONCAT('event-', id % 5) FROM {$table} WHERE id % 3 = 0");
    $wpdb->prefix = $prefix;
    wp_slimstat_db::init();
    $check(array_sum(array_merge([], ...array_slice($private('visit_duration_counts'), 1))) <= $private('visit_duration_counts')[0], 'Buckets never exceed the visits');
    $cases = ['ended'=>[$start, $end, []], 'open'=>[$start, $now + 60, []], 'filtered'=>[$start, $end, ['language'=>['equals', 'fa-ir']]], 'one second'=>[$start, $start, []],
        'most visitors'=>[$start, $end, ['fingerprint'=>['is_not_empty', '']]], 'all but one'=>[$start, $end, ['language'=>['is_not_equal_to', 'fa-ir']]]];
    foreach ($cases as $label => [$from, $to, $columns]) {
        // A masked viewer cannot filter by fingerprint. Exercise both policies on the same rows.
        wp_slimstat::$settings['mask_personal_data'] = 'most visitors' === $label ? 'off' : ($original[2]['mask_personal_data'] ?? 'off');
        wp_slimstat_db::$filters_normalized['utime'] = ['start'=>$from, 'end'=>$to];
        wp_slimstat_db::$filters_normalized['columns'] = $columns;
        $memo->setValue(null, []);
        $ids = wp_slimstat_db::window_ids('resource');
        $check(0 === strpos($ids, 'id >= ') && ('open' === $label) === (false === strpos($ids, 'id <= ')), "{$label}: only an ended window has a last id");
        $check('' === wp_slimstat_db::window_ids('SELECT visit_id, browser FROM t WHERE dt > 1'), "{$label}: a report the date index answers keeps using it");
        $forget();
        $ranged = 0;
        $with = $answers();
        // A filter on a wide column makes pages per visit read the rows; one that keeps most visits lets events start from the dates.
        $check($ranged >= ('filtered' === $label || [] === $columns ? 13 : 15), "{$label}: reports must read only the selected dates, {$ranged} did");
        if ('most visitors' === $label) { $check(!empty($with['top events']), 'Filtered Top Custom Events must be populated'); }
        $forget();
        $memo->setValue(null, [$table . '|' . $from . '|' . $to => '']);
        $ranged = 0;
        $without = $answers();
        $check(0 === $ranged, "{$label}: the comparison run reads the whole table");
        foreach ($without as $report => $answer) { $check($answer === $with[$report], "{$label} {$report}: the answer changed"); }
        if ('most visitors' === $label && !current_user_can('manage_options')) {
            wp_slimstat::$settings['mask_personal_data'] = 'on';
            $forget();
            $memo->setValue(null, []);
            $check([] === wp_slimstat_db::get_top_events(), 'Masked visitors cannot be probed by fingerprint');
        }
    }
    // The old report asked once per bucket. That is the independent answer for the single query.
    wp_slimstat_db::$filters_normalized['utime'] = ['start'=>$start, 'end'=>$end];
    wp_slimstat_db::$filters_normalized['columns'] = [];
    $span = 'GREATEST( MAX( dt ), MAX( dt_out ) ) - MIN( dt )';
    $old = [];
    foreach ([[-1, 30], [30, 60], [60, 180], [180, 300], [300, 420], [420, 600], [600, PHP_INT_MAX]] as [$above, $upTo]) {
        $old[] = wp_slimstat_db::count_records_having('visit_id', 'visit_id > 0 AND browser_type <> 1', "{$span} > {$above} AND {$span} <= {$upTo}");
    }
    $check([(int) wp_slimstat_db::count_records('visit_id', 'visit_id > 0 AND browser_type <> 1'), $old] === $private('visit_duration_counts'), 'Visit durations differ from one query per bucket');
    $check(array_sum($old) > 0, 'The duration fixture must not be empty');

    // A pageview that arrives while an open window is on screen is counted.
    wp_slimstat_db::$filters_normalized['utime'] = ['start'=>$start, 'end'=>$now + 60];
    $memo->setValue(null, []);
    $before = wp_slimstat_db::count_records('ip', 'resource = "/new"');
    $db->insert($table, ['resource'=>'/new'] + $row(1, $now));
    $check($before + 1 === wp_slimstat_db::count_records('ip', 'resource = "/new"'), 'New pageviews stay visible');

    // No range: network reports, the whole history, an engine that stores rows in another order.
    // Without a range the lookup is pure cost, so it must stop at the first answer that rules one out.
    $none = static function ($from, $to, $message, $statements = null) use ($check, $memo, $db) {
        $memo->setValue(null, []);
        $asked = $db->num_queries;
        $check('' === wp_slimstat_db::window_ids('resource', $from, $to), $message);
        $check(null === $statements || $statements === $db->num_queries - $asked, "{$message}: " . ($db->num_queries - $asked) . ' statements');
    };
    add_filter('slimstat_network_merge_active', '__return_true');
    $none($start, $end, 'A network report covers more than one table', 0);
    remove_filter('slimstat_network_merge_active', '__return_true');
    $none($start - 30 * DAY_IN_SECONDS, $now + 60, 'The whole history has no range', 1);
    $most = $start - 20 * DAY_IN_SECONDS;
    $none($most + 40, $now + 60, 'Most of the history has no range', 1);
    $memo->setValue(null, []);
    $check(0 === strpos(wp_slimstat_db::window_ids('resource', $most, $most + 99), 'id >= 1 AND id <= 100'), 'A window that ended long ago keeps its range');
    $memo->setValue(null, []);
    $check('' !== wp_slimstat_db::window_ids('resource', $most + 200, $most + 399) && '' === wp_slimstat_db::window_ids('country', $most + 200, $most + 399), 'Countries alone keep their own index above a third of the table');
    $none($start + 6 * DAY_IN_SECONDS, $start + 7 * DAY_IN_SECONDS, 'An empty window has no range');
    wp_slimstat_db::$filters_normalized['columns'] = ['country'=>['equals', 'ir']];
    $none($start, $end, 'One country is read from its own index', 0);
    wp_slimstat_db::$filters_normalized['columns'] = [];
    $run("ALTER TABLE {$table} ENGINE=MyISAM");
    $none($start, $end, 'MyISAM does not store rows in id order', 2);
    echo "PASS: {$checks} checks, reports read only the selected dates and answer the same\n";
} finally {
    remove_filter('query', $capture);
    remove_filter('slimstat_network_merge_active', '__return_true');
    $forget();
    remove_action('setted_transient', $remember);
    [$wpdb->prefix, wp_slimstat_db::$filters_normalized, wp_slimstat::$settings] = $original;
    $memo->setValue(null, []);
    $db->query("DROP TABLE IF EXISTS {$table}, {$prefix}slim_events");
}
