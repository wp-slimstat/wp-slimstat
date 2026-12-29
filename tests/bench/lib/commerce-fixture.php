<?php
// Canonical synthetic Woo orders; each artifact builds its own native reporting layout.
if (!defined('WP_CLI') || !WP_CLI || DB_NAME !== 'wordpress'
    || getenv('SLIMSTAT_REPORT_FIXTURE') !== '1' || !defined('SLIMSTAT_E2E_TESTING') || !SLIMSTAT_E2E_TESTING) {
    throw new RuntimeException('Explicit disposable report fixture required');
}
require_once __DIR__ . '/frozen-clock.php';
$clock = slimstat_bench_frozen_clock();
if (!$clock || !function_exists('wc_create_order') || !\SlimStat\Services\ProLicense::active()) {
    throw new RuntimeException('Frozen clock, WooCommerce and valid fixture entitlement are required');
}
$key = 'slimstat_benchmark_orders';
$db = wp_slimstat::$wpdb;
$manifest = get_option($key);
$mode = $args[0] ?? '';
if ('seed' === $mode && !$manifest) {
    if (wc_get_orders(['limit' => 1, 'return' => 'ids'])) {
        throw new RuntimeException('Refusing to seed over existing Woo orders');
    }
    update_option('woocommerce_currency', 'USD');
    $products = [];
    for ($i = 0; $i < 5; ++$i) {
        $product = new WC_Product_Simple();
        $product->set_name('Benchmark product ' . ($i + 1));
        $product->set_status('publish');
        $product->set_regular_price((string) (10 + $i));
        $product->set_virtual(true);
        $product->set_tax_status('none');
        $product->save();
        $products[] = $product;
    }
    $orders = [];
    // Two tracked orders per day, across both current and previous report periods.
    for ($day = 1; $day <= 60; ++$day) {
        $start = $clock['epoch'] - $day * DAY_IN_SECONDS;
        $pages = $db->get_results($db->prepare(
            "SELECT id, dt FROM {$db->prefix}slim_stats WHERE dt BETWEEN %d AND %d AND browser_type = 0 AND visit_id > 0 ORDER BY dt, id LIMIT 2",
            $start, $start + DAY_IN_SECONDS - 1
        ), ARRAY_A);
        if ($db->last_error || count($pages) !== 2) { throw new RuntimeException('Insufficient canonical tracked pages'); }
        foreach ($pages as $page) {
            $index = count($orders);
            $quantity = 1 + $index % 2;
            $created = (int) $page['dt'] + 60;
            $order = wc_create_order(['created_via' => 'slimstat-benchmark']);
            if (is_wp_error($order)) { throw new RuntimeException($order->get_error_message()); }
            $order->set_currency('USD');
            $order->set_billing_country('US');
            $itemId = $order->add_product($products[$index % 5], $quantity);
            $order->set_date_created($created);
            $order->set_date_paid($created);
            $order->set_date_completed($created + 1);
            $order->set_status('completed');
            $order->update_meta_data('_slimstat_benchmark', 'canonical-v1');
            $order->calculate_totals(false);
            $order->save();
            $orders[] = ['order_id' => $order->get_id(), 'stat_id' => (int) $page['id'],
                'dt' => $created, 'currency' => 'USD', 'status' => 'completed',
                'cents' => (10 + $index % 5) * 100 * $quantity, 'quantity' => $quantity,
                'item_id' => $itemId, 'product_id' => $products[$index % 5]->get_id()];
        }
    }
    $manifest = ['format' => 'slimstat-canonical-commerce-v1', 'clock' => $clock['epoch'], 'orders' => $orders];
    update_option($key, $manifest, false);
}
if (!is_array($manifest) || ($manifest['format'] ?? '') !== 'slimstat-canonical-commerce-v1'
    || ($manifest['clock'] ?? 0) !== $clock['epoch'] || count($manifest['orders'] ?? []) !== 120) {
    throw new RuntimeException('Canonical commerce fixture is absent or belongs to another clock');
}
$sourceCanonicalHash = hash('sha256', wp_json_encode($manifest));
$complete = get_option('slimstat_benchmark_complete');
if (is_array($complete)) {
    if (empty($complete['complete']) || ($complete['format'] ?? '') !== 'slimstat-complete-fixture-v1'
        || count($complete['orders'] ?? []) !== 4
        || hash('sha256', wp_json_encode($manifest)) !== $complete['canonical_orders_sha256']) {
        throw new RuntimeException('Complete supplemental fixture or original 120 orders changed');
    }
    $manifest['orders'] = array_merge($manifest['orders'], $complete['orders']);
}
$expectedOrderCount = $complete ? 124 : 120;
foreach ($manifest['orders'] as $expected) {
    $order = wc_get_order($expected['order_id']);
    if (!$order || $order->get_meta('_slimstat_benchmark') !== ($expected['meta'] ?? 'canonical-v1')
        || (int) round((float) $order->get_total() * 100) !== $expected['cents']
        || $order->get_currency() !== $expected['currency'] || $order->get_status() !== $expected['status']
        || $order->get_date_created()->getTimestamp() !== $expected['dt']) {
        throw new RuntimeException('Canonical Woo order changed');
    }
    $items = $order->get_items();
    $item = $items[$expected['item_id']] ?? null;
    if (count($items) !== 1 || !$item || $item->get_product_id() !== $expected['product_id']
        || (float) $item->get_quantity() !== (float) $expected['quantity']
        || (int) round((float) $item->get_total() * 100) !== $expected['cents']) {
        throw new RuntimeException('Canonical Woo order item changed');
    }
}
if ('project' === $mode) {
    $table = \SlimStat\Ecommerce\Integration::table();
    // The caller dropped only the two derived tables before this fresh WordPress process.
    if ($db->get_var($db->prepare('SHOW TABLES LIKE %s', $db->esc_like($table)))) {
        throw new RuntimeException('Projection preparation requires absent derived tables');
    }
    delete_option(\SlimStat\Ecommerce\Integration::STATE);
    \SlimStat\Ecommerce\Integration::setup();
    for ($attempt = 0; $attempt < 10 && empty(get_option(\SlimStat\Ecommerce\Integration::STATE, [])['complete']); ++$attempt) {
        \SlimStat\Ecommerce\Integration::import();
    }
    if (!\SlimStat\Ecommerce\Integration::ready()
        || empty(get_option(\SlimStat\Ecommerce\Integration::STATE, [])['complete'])) {
        throw new RuntimeException('Native commerce projection did not finish');
    }
    $columns = $db->get_col("SHOW COLUMNS FROM {$table}");
    $wide = in_array('kind', $columns, true);
    foreach ($manifest['orders'] as $expected) {
        // Synthetic association belongs to the fixture, not to an HTTP tracking claim.
        if (false === $db->update($table, ['stat_id' => $expected['stat_id']], ['order_id' => $expected['order_id']])) {
            throw new RuntimeException('Cannot apply canonical synthetic association');
        }
    }
    $rows = $db->get_results("SELECT order_id, stat_id, dt, currency, status, net FROM {$table}" . ($wide ? ' WHERE kind = 0' : '') . ' ORDER BY order_id', ARRAY_A);
    if ($db->last_error || count($rows) !== $expectedOrderCount) { throw new RuntimeException('Native projection has the wrong order population'); }
    $expectedRows = $manifest['orders'];
    usort($expectedRows, static function ($a, $b) { return $a['order_id'] <=> $b['order_id']; });
    foreach ($rows as $index => $row) {
        $expected = $expectedRows[$index];
        foreach (['order_id', 'stat_id', 'dt', 'currency', 'status'] as $field) {
            if ((string) $row[$field] !== (string) $expected[$field]) { throw new RuntimeException('Native projection identity/date/currency changed'); }
        }
        if ((int) round((float) $row['net'] * 100) !== $expected['cents']) { throw new RuntimeException('Native projection money changed'); }
    }
    $itemsTable = $wide ? $table : \SlimStat\Ecommerce\Integration::itemsTable();
    $items = $db->get_results("SELECT order_id, item_id, product_id, quantity, net FROM {$itemsTable} WHERE kind = 1 ORDER BY order_id, item_id", ARRAY_A);
    if ($db->last_error || count($items) !== $expectedOrderCount) { throw new RuntimeException('Native projection has the wrong product population'); }
    foreach ($items as $index => $item) {
        $expected = $expectedRows[$index];
        foreach (['order_id', 'item_id', 'product_id'] as $field) {
            if ((int) $item[$field] !== $expected[$field]) { throw new RuntimeException('Native product identity changed'); }
        }
        if ((float) $item['quantity'] !== (float) $expected['quantity']
            || (int) round((float) $item['net'] * 100) !== $expected['cents']) {
            throw new RuntimeException('Native product quantity or money changed');
        }
    }
    if ((int) apply_filters('slimstat_max_funnels', 0) < 1 || !get_option('slimstat_funnels')) {
        throw new RuntimeException('Licensed funnel context is not answering');
    }
    $heatmapPreparation = ['status' => 'NOT_CONFIGURED'];
    if ($complete) {
        // Restored fixtures keep their original rows. Let each installed arm verify
        // its own Heatmap schema marker before report reads, outside all timing.
        $heatmapDb = \SlimStat\Heatmap\Query::db();
        $inspectHeatmap = static function () use ($heatmapDb): array {
            $snapshot = [];
            foreach (['slim_heatmap_elements', 'slim_heatmap'] as $suffix) {
                $name = \SlimStat\Heatmap\Store::table($suffix);
                if (!preg_match('/\A[a-zA-Z0-9_]+\z/', $name)) {
                    throw new RuntimeException('Unexpected Heatmap fixture table');
                }
                $create = $heatmapDb->get_row("SHOW CREATE TABLE `{$name}`", ARRAY_A);
                if ($heatmapDb->last_error || empty($create['Create Table'])) {
                    throw new RuntimeException('Heatmap fixture schema cannot be inspected');
                }
                $count = $heatmapDb->get_var("SELECT COUNT(*) FROM `{$name}`");
                if ($heatmapDb->last_error || !is_numeric($count) || (int) $count < 1) {
                    throw new RuntimeException('Heatmap fixture population is absent');
                }
                $checksum = $heatmapDb->get_row("CHECKSUM TABLE `{$name}`", ARRAY_A);
                if ($heatmapDb->last_error || !isset($checksum['Checksum'])) {
                    throw new RuntimeException('Heatmap fixture checksum is unavailable');
                }
                $snapshot[$name] = ['create_sql' => $create['Create Table'],
                    'schema_sha256' => hash('sha256', $create['Create Table']),
                    'rows' => (int) $count, 'checksum' => (string) $checksum['Checksum']];
            }
            return $snapshot;
        };
        $heatmapBefore = $inspectHeatmap();
        $stateBefore = get_option(\SlimStat\Heatmap\Store::STATE, []);
        if (!isset($stateBefore['since']) || !is_int($stateBefore['since']) || $stateBefore['since'] <= 0) {
            throw new RuntimeException('Heatmap fixture has no native since timestamp');
        }
        $readyBefore = \SlimStat\Heatmap\Store::ready();
        $setupCalled = !$readyBefore || (int) ($stateBefore['schema'] ?? 0) !== \SlimStat\Heatmap\Store::SCHEMA;
        if ($setupCalled) { \SlimStat\Heatmap\Store::setup(); }
        $stateAfter = get_option(\SlimStat\Heatmap\Store::STATE, []);
        $readyAfter = \SlimStat\Heatmap\Store::ready();
        $heatmapAfter = $inspectHeatmap();
        if (!$readyAfter || (int) ($stateAfter['schema'] ?? 0) !== \SlimStat\Heatmap\Store::SCHEMA
            || ($stateAfter['since'] ?? null) !== $stateBefore['since']
            || ($stateAfter['error'] ?? null) !== '' || $heatmapBefore !== $heatmapAfter) {
            throw new RuntimeException('Native Heatmap setup changed the fixture or did not finish');
        }
        $heatmapPreparation = ['format' => 'slimstat-native-heatmap-preparation-v1', 'status' => 'PASS',
            'state_option' => \SlimStat\Heatmap\Store::STATE, 'native_schema' => \SlimStat\Heatmap\Store::SCHEMA,
            'store_source_sha256' => hash_file('sha256', SLIMSTAT_ANALYTICS_DIR . 'src/Heatmap/Store.php'),
            'ready_before' => $readyBefore, 'setup_called' => $setupCalled, 'ready_after' => $readyAfter,
            'state_before' => $stateBefore, 'state_after' => $stateAfter,
            'tables_before' => $heatmapBefore, 'tables_after' => $heatmapAfter];
    }
    echo wp_json_encode(['layout' => $wide ? 'wide' : 'normalized', 'verified_orders' => count($rows), 'verified_items' => count($items),
        'net_cents' => array_sum(array_column($manifest['orders'], 'cents')),
        'canonical_sha256' => $sourceCanonicalHash, 'supplemental_orders' => $expectedOrderCount - 120, 'projection_manifest_sha256' => hash('sha256', wp_json_encode($manifest)),
        'extraheatmap_preparation' => $heatmapPreparation]) . "\n";
} elseif ('seed' === $mode) {
    echo wp_json_encode(['canonical_orders' => 120, 'clock' => $clock['epoch'],
        'canonical_sha256' => $sourceCanonicalHash, 'supplemental_orders' => $expectedOrderCount - 120, 'projection_manifest_sha256' => hash('sha256', wp_json_encode($manifest))]) . "\n";
} else {
    throw new RuntimeException('Unknown commerce fixture action');
}
