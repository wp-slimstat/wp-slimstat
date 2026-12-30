<?php
/**
 * The shipped Pageviews chart and its default must count visits without an IP, and must give the
 * same answer whether it reads the whole table or only the ids of the selected dates.
 */
global $wpdb;
if (!defined('WP_CLI') || !WP_CLI || !preg_match('/^(tests?[-_]|wordpress$)/', DB_NAME)) { throw new RuntimeException('Disposable database required'); }
require_once WP_PLUGIN_DIR . '/wp-slimstat/admin/view/wp-slimstat-reports.php';
wp_slimstat_reports::init(false);
$db = wp_slimstat::$wpdb;
$originalPrefix = $wpdb->prefix;
$originalFilters = wp_slimstat_db::$filters_normalized;
$originalSettings = wp_slimstat::$settings;
$tables = [];
$run = static function ($sql) use ($db) { if (false === $db->query($sql)) { throw new RuntimeException($db->last_error); } };
$start = (int) floor(wp_slimstat::now() / DAY_IN_SECONDS) * DAY_IN_SECONDS - 3 * DAY_IN_SECONDS;
try {
    // Rows outside both periods decide how the window is read, never what it answers.
    foreach (['whole table'=>0, 'selected dates'=>40] as $access=>$outside) {
        $prefix = 'slimstat_chart_' . bin2hex(random_bytes(6)) . '_';
        $tables[] = $table = $prefix . 'slim_stats';
        $run("CREATE TABLE {$table} (id BIGINT PRIMARY KEY AUTO_INCREMENT, ip VARCHAR(39) NULL, outbound_resource TEXT NULL, browser_type INT, dt BIGINT, KEY (dt))");
        // One second before the previous period and one after the current period catch an off-by-one in the range.
        // With two older rows, five current rows fit the half-table cutoff but both periods (eight rows) do not.
        foreach ($outside ? array_merge(range(1, $outside), [-2 * DAY_IN_SECONDS]) : [1, 2] as $i) {
            if (!$db->insert($table, ['ip'=>'198.51.100.1', 'browser_type'=>0, 'dt'=>$start - DAY_IN_SECONDS - $i])) { throw new RuntimeException($db->last_error); }
        }
        // Previous-period values also retain their addressless pageviews.
        foreach ([null, '', '192.0.2.2'] as $i => $ip) {
            if (!$db->insert($table, ['ip'=>$ip, 'browser_type'=>0, 'dt'=>$i === 2 ? $start - 1 : $start - DAY_IN_SECONDS + $i])) { throw new RuntimeException($db->last_error); }
        }
        foreach ([null, null, '', '192.0.2.1', '192.0.2.1'] as $i => $ip) {
            // The last row sits on the period's final second.
            if (!$db->insert($table, ['ip'=>$ip, 'outbound_resource'=>$ip, 'browser_type'=>$i === 1 ? 1 : 0, 'dt'=>$i === 4 ? $start + DAY_IN_SECONDS - 1 : $start + $i])) { throw new RuntimeException($db->last_error); }
        }
        $wpdb->prefix = $prefix;
        wp_slimstat_db::$filters_normalized['utime'] = ['start'=>$start, 'end'=>$start + DAY_IN_SECONDS - 1, 'range'=>DAY_IN_SECONDS - 1];
        $chart = new \SlimStat\Modules\Chart();
        $normalize = new ReflectionMethod($chart, 'normalizeArgs'); $normalize->setAccessible(true);
        $fetch = new ReflectionMethod($chart, 'fetchChartData'); $fetch->setAccessible(true);
        $build = new ReflectionMethod($chart, 'buildSql'); $build->setAccessible(true);
        $previous = new ReflectionMethod($chart, 'calculatePreviousArgs'); $previous->setAccessible(true);
        foreach (['on', 'no'] as $comparison) {
            wp_slimstat::$settings['comparison_chart'] = $comparison;
            foreach ([false, true] as $filtered) {
                wp_slimstat_db::$filters_normalized['columns'] = $filtered ? ['browser_type'=>['equals', '0']] : [];
                // Current period has NULLs, an empty string and a duplicate. Previous period is entirely NULL.
                foreach (['hourly', 'monthly'] as $granularity) {
                    $args = wp_slimstat_reports::$reports['slim_p4_26_01']['callback_args'];
                    $args['granularity'] = $granularity;
                    $outbound = $fetch->invoke($chart, $normalize->invoke($chart, $args));
                    unset($args['chart_data']['where']);
                    $reference = $fetch->invoke($chart, $normalize->invoke($chart, $args));
                    if ($outbound['datasets'] !== $reference['datasets'] || $outbound['datasets_prev'] !== $reference['datasets_prev']
                        || $outbound['totals'] != $reference['totals'] || 3 !== $outbound['totals'][0]->v1 || 2 !== $outbound['totals'][0]->v2) {
                        throw new RuntimeException("{$access} {$granularity}: outbound counts, zero buckets or comparison totals changed");
                    }
                }
                foreach (['registered'=>wp_slimstat_reports::$reports['slim_p1_01']['callback_args'], 'default'=>[]] as $origin=>$args) {
                    foreach (['hourly', 'daily', 'weekly', 'monthly', 'yearly'] as $granularity) {
                        $args['granularity'] = $granularity;
                        $normal = $normalize->invoke($chart, $args);
                        // Without a comparison the previous period is outside the dates too.
                        $sql = $build->invoke($chart, $normal, $previous->invoke($chart, $normal))['query']->getSqlQuery();
                        if ((false !== strpos($sql, 'id >= ')) !== ('selected dates' === $access || 'no' === $comparison)) {
                            throw new RuntimeException("{$access}: the chart reads the other rows");
                        }
                        $result = $fetch->invoke($chart, $normal);
                        $label = "{$access} {$origin} {$granularity} comparison {$comparison}";
                        if ((int) $result['totals'][0]->v1 !== ($filtered ? 4 : 5) || ('on' === $comparison && (int) $result['totals'][1]->v1 !== 3)) {
                            throw new RuntimeException("{$label}: Pageviews must include NULL IP rows in current and previous periods");
                        }
                        if ((int) $result['totals'][0]->v2 !== 2 || ('on' === $comparison && (int) $result['totals'][1]->v2 !== 2)) {
                            throw new RuntimeException("{$label}: unique IP counts must retain their distinct non-NULL semantics");
                        }
                    }
                }
            }
        }
    }
    echo "PASS: registered/default Pageviews charts count NULL IP rows across five granularities, filters, previous periods and both table reads\n";
} finally {
    $wpdb->prefix = $originalPrefix;
    wp_slimstat_db::$filters_normalized = $originalFilters;
    wp_slimstat::$settings = $originalSettings;
    foreach ($tables as $table) { $db->query("DROP TABLE IF EXISTS {$table}"); }
}
