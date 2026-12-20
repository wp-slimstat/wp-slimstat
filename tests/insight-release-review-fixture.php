<?php
/** Native database regression cases for the editor and order panels. GPL-2.0-or-later. */
if (!defined('WP_CLI') || !WP_CLI || DB_NAME !== 'tests-wordpress') {
    throw new RuntimeException('Disposable WordPress required');
}
require_once WP_PLUGIN_DIR . '/wp-slimstat/admin/index.php';
use SlimStat\Services\Admin\PostStats;
use SlimStat\Services\Admin\OrderJourney;
use SlimStat\Ecommerce\Integration;
$db = wp_slimstat::$wpdb;
$table = $GLOBALS['wpdb']->prefix . 'slim_stats';
wp_set_current_user(get_user_by('login', 'admin')->ID);
$settings = wp_slimstat::$settings;
$timezone = get_option('timezone_string');
$ids = [];
$order = null;
$post = null;
$hook = null;
$clock = null;
$permalink = null;
$assert = static function ($condition, $message) { if (!$condition) throw new RuntimeException($message); };
$render = static function ($class, $object) {
    $method = new ReflectionMethod($class, 'content');
    $method->setAccessible(true);
    ob_start();
    try { $method->invoke(null, $object, null); return ob_get_contents(); }
    finally { ob_end_clean(); }
};
$insert = static function ($row) use ($db, $table, &$ids) {
    if (false === $db->insert($table, $row)) throw new RuntimeException($db->last_error);
    $ids[] = $db->insert_id;
    return $db->insert_id;
};
try {
    wp_slimstat::$settings['is_tracking'] = 'on';
    wp_slimstat::$settings['auto_purge'] = 0;
    if ('case' === $scenario) {
        $resource = '/review-case/?edition=US+X';
        foreach ([$resource, '/review-case/?edition=us+X', '/review-case/?edition=US%20X'] as $url) {
            $insert(['resource'=>$url, 'dt'=>wp_slimstat::now()-10, 'visit_id'=>985001, 'browser_type'=>0]);
        }
        $query = new ReflectionMethod(PostStats::class, 'query');
        $query->setAccessible(true);
        $rows = $query->invoke(null, 'COUNT(*) AS views', $resource, wp_slimstat::now()-100, wp_slimstat::now()+1)->allowCaching(false)->getAll();
        $assert(1 === (int)$rows[0]['views'], 'Case-only query variants must not count');
        require_once WP_PLUGIN_DIR . '/wp-slimstat/admin/view/wp-slimstat-db.php';
        $post = get_post(wp_insert_post(['post_title'=>'Review exact report link', 'post_status'=>'publish']));
        $permalink = static function () use ($resource) { return home_url(str_replace('+', '%2B', $resource)); };
        add_filter('post_link', $permalink);
        $html = $render(PostStats::class, $post);
        $assert(1 === preg_match('/href="([^"]+)"[^>]*>Full report for this post<\/a>/', $html, $link), 'Editor must render its report link');
        parse_str((string) wp_parse_url(html_entity_decode($link[1], ENT_QUOTES, 'UTF-8'), PHP_URL_QUERY), $params);
        [$operator, $value] = explode(' ', rawurldecode($params['fs']['resource']), 2);
        $where = wp_slimstat_db::get_single_where_clause('resource', $operator, $value);
        $assert(1 === (int)$db->get_var('SELECT COUNT(*) FROM ' . $table . ' t1 WHERE ' . $where), 'Linked report must use the same case-exact resource');
    } elseif ('clock' === $scenario) {
        $post = get_post(wp_insert_post(['post_title'=>'Review clock', 'post_status'=>'publish']));
        $now = wp_slimstat::now();
        $fixed = $now;
        $clock = static function () use (&$fixed) { return ($fixed-time())/HOUR_IN_SECONDS; };
        add_filter('pre_option_gmt_offset', $clock);
        $insert(['resource'=>PostStats::resource(get_permalink($post)), 'dt'=>$now-20, 'visit_id'=>985002, 'browser_type'=>0]);
        $assert(false !== strpos($render(PostStats::class, $post), '<strong>1</strong>'), 'Initial cached read must count the visit');
        $fixed = $now-600;
        $assert(false !== strpos($render(PostStats::class, $post), 'No visits recorded'), 'Backward clock must exclude future rows, including cached totals');
    } else {
        $assert(Integration::ready(), 'Initialize disposable Ecommerce projection before this suite');
        $order = wc_create_order(['created_via'=>'checkout', 'status'=>'completed']);
        $fp = 'review-order-' . $order->get_id();
        if ('dst' === $scenario) {
            update_option('timezone_string', 'America/New_York');
            $order->set_date_created('2026-11-01T05:55:00+00:00');
            $order->save();
            $before = strtotime('2026-11-01 00:55:00 UTC');
            $after = strtotime('2026-11-01 01:05:00 UTC');
        } else { $before = wp_slimstat::now()-100; $after = wp_slimstat::now()-50; }
        Integration::sync($order->get_id());
        $anchor = $insert(['resource'=>'/review-before', 'dt'=>$before, 'visit_id'=>985003, 'fingerprint'=>$fp, 'browser_type'=>0]);
        $insert(['resource'=>'/review-ambiguous-after', 'dt'=>$after, 'visit_id'=>985003, 'fingerprint'=>$fp, 'browser_type'=>0]);
        $db->update(Integration::table(), ['stat_id'=>$anchor], ['order_id'=>$order->get_id(), 'item_id'=>0]);
        if ('background-requests' === $scenario) {
            foreach ([
                ['/uploads/woocommerce-placeholder.png', '404'],
                ['/uploads/theme-ogimage.JPG?ver=1', '404'],
                ['/checkout/order-received/123/undefinedwc/store/v1/cart/', 'page'],
                ['/wp-json/wc/store/v1/cart', 'page'],
                ['/missing-document/', '404'],
            ] as [$resource, $type]) {
                $insert(['resource'=>$resource, 'content_type'=>$type, 'notes'=>'[ec:eligible]', 'dt'=>$before-10, 'visit_id'=>985003, 'browser_type'=>0]);
            }
            $insert(['resource'=>'/undefined/', 'content_type'=>'page', 'dt'=>$after, 'visit_id'=>985003, 'browser_type'=>0]);
            $html = $render(OrderJourney::class, $order);
            foreach (['/uploads/', 'wc/store/v1/', '/missing-document/'] as $noise) {
                $assert(false === strpos($html, $noise), 'Stored background rows must not appear in the journey: ' . $noise);
            }
            $assert(false !== strpos($html, '/review-before') && false !== strpos($html, '/undefined/'), 'Real pages and legacy unmarked history remain visible');
            $assert(false !== strpos($html, '1 recorded visit.'), 'Filtered journey summary retains the verified visit');
        } elseif (in_array($scenario, ['shared-browser', 'anonymous-prior-day'], true)) {
            $unrelated = 'anonymous-prior-day' === $scenario ? $before-DAY_IN_SECONDS : $before-10;
            $insert(['resource'=>'/review-unrelated-private-page', 'dt'=>$unrelated, 'visit_id'=>985004, 'fingerprint'=>$fp, 'browser_type'=>0]);
            $html = $render(OrderJourney::class, $order);
            $assert(false !== strpos($html, '/review-before') && false !== strpos($html, '/review-ambiguous-after'), 'Verified checkout visit must retain its pageviews');
            $assert(false === strpos($html, '/review-unrelated-private-page'), 'A shared fingerprint must not disclose a separate visit');
            $assert(false !== strpos($html, '1 recorded visit.'), 'Summary must count only the verified checkout visit');
        } elseif ('dst' !== $scenario) {
            $hook = static function ($sql) use ($db, $order, $scenario, $ids) {
                static $reads = 0;
                $final = 0 === strpos($sql, 'SELECT 1 FROM ' . Integration::table()) && 2 === ++$reads;
                if (('erasure-final' === $scenario && $final) || ('erasure-final' !== $scenario && 0 === strpos($sql, 'SHOW INDEX'))) {
                    $db->update(Integration::table(), 'reassociation' === $scenario ? ['stat_id'=>end($ids)] : ['stat_id'=>null, 'erased'=>1], ['order_id'=>$order->get_id()]);
                }
                return $sql;
            };
            add_filter('query', $hook);
            $html = $render(OrderJourney::class, $order);
            $assert(false === strpos($html, '/review-'), 'Erased association must not disclose in-flight history');
            $assert(false !== strpos($html, 'No visit history'), 'Erasure must use the no-history state');
        } else {
            $html = $render(OrderJourney::class, $order);
            $assert(false !== strpos($html, '/review-before'), 'Unambiguous pre-order history must remain');
            $assert(false === strpos($html, '/review-ambiguous-after'), 'Fall-back hour cannot prove a pageview preceded an order');
        }
    }
    echo 'PASS ' . $scenario;
} finally {
    if ($hook) remove_filter('query', $hook);
    if ($clock) remove_filter('pre_option_gmt_offset', $clock);
    if ($permalink) remove_filter('post_link', $permalink);
    if ($order) { $db->delete(Integration::table(), ['order_id'=>$order->get_id()]); $order->delete(true); }
    foreach ($ids as $id) $db->delete($table, ['id'=>$id]);
    if ($post) wp_delete_post($post->ID, true);
    update_option('timezone_string', $timezone);
    wp_slimstat::$settings = $settings;
}
