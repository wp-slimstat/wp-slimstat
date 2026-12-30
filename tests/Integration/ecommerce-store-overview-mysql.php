<?php
/** Store overview contracts against real WooCommerce/SQL. @license GPL-2.0-or-later */
use SlimStat\Ecommerce\Integration;
use SlimStat\Ecommerce\OrderData;
use SlimStat\Ecommerce\Report;
use SlimStat\Services\ProLicense;
if (!defined('WP_CLI') || !WP_CLI || 'tests-wordpress' !== DB_NAME) { throw new RuntimeException('Disposable tests-wordpress required.'); }
wp_set_current_user(1);
require_once dirname(SLIMSTAT_FILE) . '/admin/index.php';
require_once dirname(SLIMSTAT_FILE) . '/admin/view/wp-slimstat-db.php';
add_filter('pre_wp_mail', '__return_true');
$ids = []; $statIds = []; $terms = []; $product = null; $checks = [];
$check = static function ($condition, $name) use (&$checks) { $checks[$name] = (bool) $condition; if (!$condition) { throw new RuntimeException($name); } };
$old = wp_slimstat::$settings;
$oldFilters = wp_slimstat_db::$filters_normalized;
// Several figures here belong to Pro. Without it (GitHub's Free lane) count as a licensed Pro site, for this process only.
$verdict = get_option(ProLicense::OPTION);
if (!wp_slimstat::pro_is_installed()) {
    add_filter('option_active_plugins', static function ($plugins) { return array_merge((array) $plugins, ['wp-slimstat-pro/wp-slimstat-pro.php']); });
    add_filter('option_slimstat_options', static function ($options) { return ['slimstat_pro_license_key' => 'test'] + (array) $options; });
    ProLicense::record('test', 'valid');
}
$check(wp_slimstat::pro_is_installed(), 'fixture counts as a licensed Pro site');
try {
    Integration::setup();
    $state = get_option(Integration::STATE); $state['complete'] = true; update_option(Integration::STATE, $state);
    wp_slimstat::$settings['auto_purge'] = 0;
    $stamp = strtotime('2026-03-15 12:00:00 UTC');
    $product = new WC_Product_Simple(); $product->set_name('Store overview fixture'); $product->set_regular_price('40'); $product->save();
    foreach (['Store overview A', 'Store overview B'] as $name) { $terms[] = wp_insert_term($name . ' ' . $product->get_id(), 'product_cat')['term_id']; }
    wp_set_object_terms($product->get_id(), $terms, 'product_cat');
    $order = wc_create_order(); $ids[] = $order->get_id();
    $order->set_date_created($stamp); $order->set_status('completed'); $order->set_currency('USD');
    $order->set_billing_country('GB'); $order->set_billing_email('store-overview@example.test');
    $order->add_product($product, 2); $order->set_total('80');
    $order->update_meta_data('_wc_order_attribution_source_type', 'typein');
    $order->update_meta_data('_wc_order_attribution_session_entry', 'https://someone:password@example.test/shop/?email=private@example.test#secret');
    $order->update_meta_data('_wc_order_attribution_device_type', 'Tablet'); $order->save();
    Integration::sync($order->get_id());
    $rows = OrderData::rows($order);
    $check('GB' === $rows[0]['country'] && '/shop/' === $rows[0]['landing'] && 'tablet' === $rows[0]['device'], 'country/device/path from order without identity');
    $categories = array_values(array_filter($rows, static function ($r) { return 3 === $r['kind']; }));
    $check(2 === count($categories) && '80.000000' === $categories[0]['net'] && '80.000000' === $categories[1]['net'], 'overlapping categories each contain item sales');
    wp_slimstat_db::init();
    $start = (int) $rows[0]['dt'] - 1;
    wp_slimstat_db::$filters_normalized['utime'] = ['start' => $start, 'end' => $start + 2];
    wp_slimstat_db::$filters_normalized['columns'] = [Report::CURRENCY_FILTER => ['equals', 'USD']];
    $data = (new Report())->data();
    $check('80.000000' === $data['current']['net'] && 1 === (int) $data['current']['orders'], 'category rows do not inflate order totals');
    wp_slimstat_db::$filters_normalized['columns']['addon_ecommerce_country'] = ['equals', 'GB'];
    $data = (new Report())->data();
    $check('80.000000' === $data['current']['net'], 'customer country includes unlinked orders');
    $check(0 === $data['journey']['visits'] && null === $data['series']['current'][0]['rate'], 'order filters do not invent conversion denominators');
    unset(wp_slimstat_db::$filters_normalized['columns']['addon_ecommerce_country']);
    wp_slimstat_db::$filters_normalized['columns']['country'] = ['equals', 'gb'];
    $data = (new Report())->data();
    $check(1 === $data['excluded_orders'] && 1 === $data['unlinked_orders'] && 0.0 === (float) $data['current']['net'], 'traffic filter explains excluded unlinked orders');
    $export = Integration::exportPersonalData('store-overview@example.test');
    $check(false !== strpos(wp_json_encode($export), 'GB'), 'unlinked order dimensions included in privacy export');
    Integration::erase('store-overview@example.test');
    Integration::sync($order->get_id());
    $saved = Integration::db()->get_row(Integration::db()->prepare('SELECT country, landing, device, `returning`, erased FROM ' . Integration::table() . ' WHERE order_id = %d', $order->get_id()), ARRAY_A);
    $check('' === $saved['country'] && '' === $saved['landing'] && '' === $saved['device'] && null === $saved['returning'] && 1 === (int) $saved['erased'], 'rebuild cannot restore erased dimensions');
    $check([] === Integration::exportPersonalData('store-overview@example.test')['data'], 'erased unlinked dimensions no longer exported');
    // Three historical currencies, one missing rate, and real WooCommerce customer history.
    $fxIds = [];
    foreach ([['USD', '80', []], ['EUR', '80', ['_wcpay_multi_currency_order_exchange_rate' => '0.8', '_wcpay_multi_currency_order_default_currency' => 'USD']], ['JPY', '10000', ['wmc_order_info' => ['USD' => ['is_main' => 1], 'JPY' => ['rate' => '125']]]], ['CAD', '70', []]] as $i => [$code, $total, $meta]) {
        $fx = wc_create_order(); $ids[] = $fx->get_id(); $fxIds[] = $fx->get_id();
        $fx->set_date_created($stamp + ($i + 1) * DAY_IN_SECONDS);
        $fx->set_status('completed'); $fx->set_currency($code);
        $fx->set_billing_country('US'); $fx->set_billing_email('cohort-' . $product->get_id() . '@example.test');
        $fx->add_product($product, 1, ['subtotal' => $total, 'total' => $total]); $fx->set_total($total);
        foreach ($meta as $key => $value) { $fx->update_meta_data($key, $value); }
        $fx->update_meta_data('_wc_order_attribution_source_type', 'typein'); $fx->save();
        \Automattic\WooCommerce\Admin\API\Reports\Orders\Stats\DataStore::sync_order($fx->get_id());
        Integration::sync($fx->get_id());
    }
    wp_slimstat_db::$filters_normalized['utime'] = ['start' => $stamp + DAY_IN_SECONDS, 'end' => $stamp + 5 * DAY_IN_SECONDS];
    wp_slimstat_db::$filters_normalized['columns'] = [Report::CURRENCY_FILTER => ['equals', Report::CONVERTED]];
    $data = (new Report())->data();
    $check('260.000000' === $data['current']['net'] && 3 === (int) $data['current']['orders'] && 1 === $data['unconverted_orders'], 'three currencies use historical rates; missing rate excluded and counted');
    $check('260.000000' === (new Report())->rows('product', 5)[0]['net'], 'converted product and summary money agree');
    $compact = (new Report())->overview([], false)->data();
    $full = (new Report())->overview(['product'], true)->data();
    $check($compact['current'] === $full['current'] && $compact['journey']['buyers'] === $full['journey']['buyers'] && $compact['journey']['visits'] === $full['journey']['visits'] && 5 === $compact['group_limits']['product'] && 1000 === $full['group_limits']['product'], 'lazy overview preserves KPIs and only expands requested rankings');

    $cohorts = (new Report())->cohorts();
    $check(1 === count($cohorts) && 1 === (int) $cohorts[0]['customers'] && 3 === (int) $cohorts[0]['orders'] && '260.000000' === $cohorts[0]['net'], 'cohort first customer and repeat purchases are exact');
    $check($cohorts === (new Report())->segment('product', (string) $product->get_id())->cohorts(), 'matching product preserves first purchases and cohort revenue');
    $check([] === (new Report())->segment('product', '0')->cohorts(), 'a different product excludes every first purchase');
    foreach ([0, 1, 2] as $i) {
        Integration::db()->insert($GLOBALS['wpdb']->prefix . 'slim_stats', ['dt' => $stamp + DAY_IN_SECONDS + 1, 'visit_id' => 990000 + $product->get_id() * 10 + $i, 'browser_type' => 0, 'resource' => '/product-category/fixture/', 'content_type' => 'taxonomy:product_cat', 'category' => (string) $terms[0], 'notes' => '[ec:eligible][ec:category:' . $terms[0] . ']']);
        $statIds[] = (int) Integration::db()->insert_id;
    }
    foreach ([1, 2] as $i) { Integration::db()->update(Integration::table(), ['stat_id' => $statIds[$i - 1]], ['order_id' => $fxIds[$i]]); }
    // Older versions could tag background requests eligible. Do not inflate denominators after an update.
    foreach ([['/uploads/missing.PNG', '404'], ['/missing-page/', '404'], ['/checkout/order-received/123/undefinedwc/store/v1/cart/', 'page']] as $i => [$resource, $type]) {
        Integration::db()->insert($GLOBALS['wpdb']->prefix . 'slim_stats', ['dt' => $stamp + DAY_IN_SECONDS + 1, 'visit_id' => 1990000 + $product->get_id() * 10 + $i, 'browser_type' => 0, 'resource' => $resource, 'content_type' => $type, 'notes' => '[ec:eligible][ec:category:' . $terms[0] . ']']);
        $statIds[] = (int) Integration::db()->insert_id;
    }
    Integration::invalidate();
    $clean = (new Report())->data();
    $check(3 === $clean['journey']['visits'], 'historical non-page rows do not inflate overview visit denominators');
    $categoryRates = array_column((new Report())->rows('category', 5), null, 'dimension');
    $check(3 === $categoryRates[$terms[0]]['visits'] && 2 === $categoryRates[$terms[0]]['buyers'] && abs($categoryRates[$terms[0]]['rate'] - 200 / 3) < 0.0001, 'category conversion counts distinct viewers who later buy');
    $check(null === $categoryRates[$terms[1]]['rate'], 'unobserved category conversion is unavailable');
    $report = new Report();
    $traffic = $report->trafficRows(['resource'], [['resource' => '/product-category/fixture/']]);
    $check(1 === count($traffic) && '180.000000' === $traffic[0]['net'] && 2 === (int) $traffic[0]['orders'] && abs($traffic[0]['rate'] - 200 / 3) < 0.0001, 'native traffic sales deduplicate visits and orders');
    $filtered = $report->withFilters(['resource' => ['equals', '/product-category/fixture/']])->data('auto', false);
    $check($filtered['current']['net'] === $traffic[0]['net'] && (int) $filtered['current']['orders'] === (int) $traffic[0]['orders'], 'native traffic sales equal applying the row filter');
    $ranked = $report->rows('category', 5, 'rate');
    $check((string) $terms[0] === (string) $ranked[0]['dimension'] && abs($ranked[0]['rate'] - 200 / 3) < 0.0001, 'conversion widget ranks observed categories');
    // The page filter skips its slow pattern for most addresses. The answer must be the tracker's, and the pattern's own.
    // Long s: newer databases read it as an s, the tracker does not, and no store API path has it.
    $visits = $GLOBALS['wpdb']->prefix . 'slim_stats';
    Integration::db()->insert($visits, ['dt' => 1, 'content_type' => 'page']); $statIds[] = $pageId = (int) Integration::db()->insert_id;
    foreach (['', '/', '/shop/', '/a.b/', '/v1.2/shop', '/x.JPG', '/x.jpeg?w=1', '/x.jpg.html', '/x.zip#a', '/x.woff2', '/a?f=x.pdf', '/a#x.pdf', '/WC/Store/V1/cart', '/wc/store/v1', '/wc/store/v', '/wc/store/', '/wc/store/v1x', '/a/undefinedwc/store/v2/cart/', '/xwc/store/v1/', '/?rest_route=/wc/store/v1/cart', '/?a=1&REST_ROUTE=/wc/store/v1&b', '/?rest_route=/wp/v2/posts', '/?q=wc/store/v1', '/straße/ü.PNG', '/wc/ſtore/v1/', null] as $address) {
        Integration::db()->update($visits, ['resource' => $address], ['id' => $pageId]);
        $answer = Integration::db()->get_row(Integration::db()->prepare('SELECT p.resource, (' . Integration::pageviewScope('p') . ") quick, LOWER(COALESCE(p.resource,'')) NOT REGEXP %s pattern FROM {$visits} p WHERE p.id = %d", \SlimStat\Tracker\Utils::NON_PAGE_RESOURCE_REGEX, $pageId), ARRAY_A);
        $check($address === $answer['resource'] && (int) $answer['quick'] === (int) !\SlimStat\Tracker\Utils::isNonPageResource((string) $address) && ('/wc/ſtore/v1/' === $address || $answer['quick'] === $answer['pattern']), 'page filter agrees with its pattern: ' . var_export($address, true));
    }
    // Repeat purchase in a later calendar month retains the original acquisition channel.
    $repeat = wc_create_order(); $ids[] = $repeat->get_id(); $fxIds[] = $repeat->get_id();
    $repeat->set_date_created(strtotime('2026-04-15 12:00:00 UTC')); $repeat->set_status('completed'); $repeat->set_currency('USD');
    $repeat->set_billing_email('cohort-' . $product->get_id() . '@example.test'); $repeat->set_total('40'); $repeat->save();
    \Automattic\WooCommerce\Admin\API\Reports\Orders\Stats\DataStore::sync_order($repeat->get_id()); Integration::sync($repeat->get_id());
    $range = wp_slimstat_db::$filters_normalized['utime'];
    wp_slimstat_db::$filters_normalized['utime']['end'] = strtotime('2026-04-30 23:59:59 UTC');
    $cohorts = (new Report())->cohorts();
    $check(2 === count($cohorts) && '300.000000' === $cohorts[0]['cohort_net'] && '300.000000' === $cohorts[1]['cohort_net'] && 1 === (int) $cohorts[1]['age'] && 1 === (int) $cohorts[1]['customers'], 'cross-month cohort totals remain exact with one returning customer');
    wp_slimstat_db::$filters_normalized['utime'] = $range;
    // Extreme but well-formed historical metadata must not silently clamp in non-strict MySQL.
    $overflow = wc_create_order(); $ids[] = $overflow->get_id();
    $overflow->set_date_created($stamp + 4 * DAY_IN_SECONDS); $overflow->set_status('completed'); $overflow->set_currency('AUD'); $overflow->set_total('999999999');
    $overflow->update_meta_data('_wcpay_multi_currency_order_default_currency', 'USD'); $overflow->update_meta_data('_wcpay_multi_currency_order_exchange_rate', '0.000000000001'); $overflow->save(); Integration::sync($overflow->get_id());
    $stored = Integration::db()->get_row(Integration::db()->prepare('SELECT base_net, fx_rate, net FROM ' . Integration::table() . ' WHERE order_id = %d', $overflow->get_id()), ARRAY_A);
    $check(null === $stored['base_net'] && null === $stored['fx_rate'] && '999999999.000000' === $stored['net'], 'overflow conversion is unavailable while original money is retained');
    Integration::erase('cohort-' . $product->get_id() . '@example.test');
    foreach ($fxIds as $id) { Integration::sync($id); }
    $check([] === (new Report())->cohorts(), 'erasure removes customer grouping and rebuild cannot restore it');
    $check('260.000000' === (new Report())->data()['current']['net'], 'privacy erasure retains nonpersonal financial totals');
    // Every part of the order total is present, in the order currency and in the converted one.
    $parts = wc_create_order(); $ids[] = $parts->get_id(); $partsStamp = strtotime('2026-05-01 12:00:00 UTC');
    $parts->set_date_created($partsStamp); $parts->set_status('completed'); $parts->set_currency('EUR'); $parts->add_product($product, 1, ['subtotal' => '100', 'total' => '100']);
    $delivery = new WC_Order_Item_Shipping(); $delivery->set_method_title('Fixture'); $delivery->set_total('6'); $parts->add_item($delivery);
    $parts->calculate_totals(false); $parts->set_cart_tax('4'); $parts->set_total('110');
    $parts->update_meta_data('_wcpay_multi_currency_order_exchange_rate', '0.5'); $parts->update_meta_data('_wcpay_multi_currency_order_default_currency', 'USD'); $parts->save();
    $refund = wc_create_refund(['order_id' => $parts->get_id(), 'amount' => 30, 'refund_payment' => false, 'restock_items' => false]);
    $check(!is_wp_error($refund), 'fixture refund'); Integration::sync($parts->get_id());
    wp_slimstat_db::$filters_normalized['utime'] = ['start' => $partsStamp - 1, 'end' => $partsStamp + 1];
    foreach (['EUR' => ['70.000000', '30.000000', '4.000000', '6.000000', '110.000000'], Report::CONVERTED => ['140.000000', '60.000000', '8.000000', '12.000000', '220.000000']] as $currency => $expected) {
        wp_slimstat_db::$filters_normalized['columns'] = [Report::CURRENCY_FILTER => ['equals', $currency]];
        $current = (new Report())->data()['current'];
        $check($expected === [$current['net'], $current['refund'], $current['tax'], $current['shipping'], $current['order_total']], 'order total is net, refund, tax and shipping: ' . $currency . ' ' . wp_json_encode($current));
    }
    // The highest order-count group is outside the initial five revenue leaders.
    $rankingStamp = strtotime('2026-05-15 12:00:00 UTC');
    foreach (['US', 'GB', 'CA', 'DE', 'FR', 'IT', 'JP', 'JP', 'JP'] as $i => $country) {
        $rank = wc_create_order(); $ids[] = $rank->get_id();
        $rank->set_date_created($rankingStamp); $rank->set_status('completed'); $rank->set_currency('USD');
        $rank->set_billing_country($country); $rank->add_product($product, 1); $rank->set_total('JP' === $country ? '1' : (string) (80 + $i));
        $rank->save(); Integration::sync($rank->get_id());
    }
    wp_slimstat_db::$filters_normalized['utime'] = ['start' => $rankingStamp - 1, 'end' => $rankingStamp + 1];
    wp_slimstat_db::$filters_normalized['columns'] = [Report::CURRENCY_FILTER => ['equals', 'USD']];
    $rankings = (new Report())->overview([], true, ['country' => ['metric' => 'orders']])->data();
    $check('JP' === $rankings['groups']['country'][0]['dimension'] && 3 === (int) $rankings['groups']['country'][0]['orders'], 'metric sorting ranks the entire dataset before limiting');
    $rankings = (new Report())->overview([], true, ['country' => ['metric' => 'net', 'ascending' => true]])->data();
    $check('JP' === $rankings['groups']['country'][0]['dimension'] && '3.000000' === $rankings['groups']['country'][0]['net'], 'ascending ranking includes groups outside the initial top five');
    // Countries, customer types and categories wait until "More reports" opens, which then asks only for what is missing.
    $log = []; $spy = static function ($sql) use (&$log) { $log[] = $sql; return $sql; };
    $asked = static function () use (&$log) {
        $found = [];
        foreach (['summary' => 'order_total FROM', 'trend' => ' bucket', 'channel' => "NULLIF(e.channel,'')", 'source' => 'e.source', 'product' => 'i.product_id dimension', 'country' => 'e.country dimension', 'returning' => "THEN 'returning'", 'category' => 'i.item_id dimension', 'device' => 'e.device'] as $name => $part) {
            if (preg_grep('/' . preg_quote($part, '/') . '/', $log)) { $found[] = $name; }
        }
        $log = []; return $found;
    };
    $lifetime = static function () { return (int) $GLOBALS['wpdb']->get_var("SELECT MAX(option_value) FROM {$GLOBALS['wpdb']->options} WHERE option_name REGEXP '^_transient_timeout_slimstat_ec_[0-9a-f]{32}(_more)?$'"); };
    // The page sends the order of every list, also the one it started with.
    $sent = ['channel' => ['metric' => 'net', 'ascending' => 'false'], 'country' => ['metric' => 'net', 'ascending' => 'false'], 'coupon' => ['metric' => 'discount', 'ascending' => 'false']];
    $late = ['country', 'returning', 'category'];
    add_filter('query', $spy); add_filter('slimstat_ecommerce_dimensions', $extra = static function () { return ['device']; });
    foreach (['all orders' => [], 'one customer country' => ['addon_ecommerce_country' => ['equals', 'JP']], 'one visitor country' => ['country' => ['equals', 'gb']]] as $name => $filter) {
        wp_slimstat_db::$filters_normalized['columns'] = [Report::CURRENCY_FILTER => ['equals', 'USD']] + $filter;
        Integration::invalidate(); $GLOBALS['wpdb']->query("DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE '%transient%slimstat\_ec\_%'"); wp_cache_flush(); $asked();
        $first = (new Report())->overview([], false)->data();
        $check(['summary', 'trend', 'channel', 'source', 'product'] === $asked(), $name . ': first view asks for no later list');
        $check(array_fill_keys(array_merge($late, ['device']), true) === $first['group_pending'] && [] === array_merge(...array_values(array_intersect_key($first['groups'], $first['group_pending']))), $name . ': later lists are marked as not loaded');
        $until = $lifetime(); sleep(2);
        $more = (new Report())->overview([], true, $sent)->data();
        $check(['country', 'returning', 'category', 'device'] === $asked(), $name . ': opening More reports asks only for the missing lists');
        $check($lifetime() <= $until + 1, $name . ': figures of the first view are not kept longer than a minute');
        (new Report())->overview([], true, $sent)->data();
        $check([] === $asked(), $name . ': the same view is not asked twice');
        Integration::invalidate();
        $fresh = (new Report())->overview([], true)->data();
        $check($fresh === $more && [] === $more['group_pending'], $name . ': both ways give the same report');
        $check($first['current'] === $more['current'] && $first['series'] === $more['series'] && ('one visitor country' === $name || ($more['groups']['country'] && $more['groups']['returning'] && 2 === count($more['groups']['category']))), $name . ': real rows, same totals');
        $one = (new Report())->overview(['country'], false)->data();
        $check(array_slice($one['groups']['country'], 0, 5) === $more['groups']['country'] && ['returning', 'category', 'device'] === array_keys($one['group_pending']), $name . ': one requested list loads without the others');
    }
    remove_filter('query', $spy); remove_filter('slimstat_ecommerce_dimensions', $extra);
    echo wp_json_encode(['result' => 'pass', 'checks' => $checks]);
} finally {
    false === $verdict ? delete_option(ProLicense::OPTION) : update_option(ProLicense::OPTION, $verdict, true);
    foreach ($ids as $id) { $o = wc_get_order($id); if ($o) { $o->delete(true); } Integration::sync($id); }
    foreach ($statIds as $id) { Integration::db()->delete($GLOBALS['wpdb']->prefix . 'slim_stats', ['id' => $id]); }
    if ($product) { $product->delete(true); }
    foreach ($terms as $id) { wp_delete_term($id, 'product_cat'); }
    wp_slimstat::$settings = $old;
    wp_slimstat_db::$filters_normalized = $oldFilters;
    Integration::invalidate();
}
