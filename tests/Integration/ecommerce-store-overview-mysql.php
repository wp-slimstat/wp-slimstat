<?php
/** Store overview contracts against real WooCommerce/SQL. @license GPL-2.0-or-later */
use SlimStat\Ecommerce\Integration;
use SlimStat\Ecommerce\OrderData;
use SlimStat\Ecommerce\Report;
if (!defined('WP_CLI') || !WP_CLI || 'tests-wordpress' !== DB_NAME) { throw new RuntimeException('Disposable tests-wordpress required.'); }
wp_set_current_user(1);
require_once dirname(SLIMSTAT_FILE) . '/admin/index.php';
require_once dirname(SLIMSTAT_FILE) . '/admin/view/wp-slimstat-db.php';
add_filter('pre_wp_mail', '__return_true');
$ids = []; $statIds = []; $terms = []; $product = null; $checks = [];
$check = static function ($condition, $name) use (&$checks) { $checks[$name] = (bool) $condition; if (!$condition) { throw new RuntimeException($name); } };
$old = wp_slimstat::$settings;
$oldFilters = wp_slimstat_db::$filters_normalized;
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
    $saved = Integration::db()->get_row(Integration::db()->prepare('SELECT country, landing, device, `returning`, erased FROM ' . Integration::table() . ' WHERE order_id = %d AND kind = 0', $order->get_id()), ARRAY_A);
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
    $stored = Integration::db()->get_row(Integration::db()->prepare('SELECT base_net, fx_rate, net FROM ' . Integration::table() . ' WHERE order_id = %d AND kind = 0', $overflow->get_id()), ARRAY_A);
    $check(null === $stored['base_net'] && null === $stored['fx_rate'] && '999999999.000000' === $stored['net'], 'overflow conversion is unavailable while original money is retained');
    Integration::erase('cohort-' . $product->get_id() . '@example.test');
    foreach ($fxIds as $id) { Integration::sync($id); }
    $check([] === (new Report())->cohorts(), 'erasure removes customer grouping and rebuild cannot restore it');
    $check('260.000000' === (new Report())->data()['current']['net'], 'privacy erasure retains nonpersonal financial totals');
    // The highest order-count group is outside the initial five revenue leaders.
    $rankingStamp = strtotime('2026-05-15 12:00:00 UTC');
    foreach (['US', 'GB', 'CA', 'DE', 'FR', 'IT', 'JP', 'JP', 'JP'] as $i => $country) {
        $rank = wc_create_order(); $ids[] = $rank->get_id();
        $rank->set_date_created($rankingStamp); $rank->set_status('completed'); $rank->set_currency('USD');
        $rank->set_billing_country($country); $rank->set_total('JP' === $country ? '1' : (string) (80 + $i));
        $rank->save(); Integration::sync($rank->get_id());
    }
    wp_slimstat_db::$filters_normalized['utime'] = ['start' => $rankingStamp - 1, 'end' => $rankingStamp + 1];
    wp_slimstat_db::$filters_normalized['columns'] = [Report::CURRENCY_FILTER => ['equals', 'USD']];
    $rankings = (new Report())->overview([], false, ['country' => ['metric' => 'orders']])->data();
    $check('JP' === $rankings['groups']['country'][0]['dimension'] && 3 === (int) $rankings['groups']['country'][0]['orders'], 'metric sorting ranks the entire dataset before limiting');
    $rankings = (new Report())->overview([], false, ['country' => ['metric' => 'net', 'ascending' => true]])->data();
    $check('JP' === $rankings['groups']['country'][0]['dimension'] && '3.000000' === $rankings['groups']['country'][0]['net'], 'ascending ranking includes groups outside the initial top five');
    echo wp_json_encode(['result' => 'pass', 'checks' => $checks]);
} finally {
    foreach ($ids as $id) { $o = wc_get_order($id); if ($o) { $o->delete(true); } Integration::sync($id); }
    foreach ($statIds as $id) { Integration::db()->delete($GLOBALS['wpdb']->prefix . 'slim_stats', ['id' => $id]); }
    if ($product) { $product->delete(true); }
    foreach ($terms as $id) { wp_delete_term($id, 'product_cat'); }
    wp_slimstat::$settings = $old;
    wp_slimstat_db::$filters_normalized = $oldFilters;
    Integration::invalidate();
}
