<?php
/** Store identity isolation on a disposable external analytics database, including earlier layouts. */
use SlimStat\Ecommerce\Integration;

if (!defined('WP_CLI') || !WP_CLI || !preg_match('/^(tests?[-_]|wordpress$)/', DB_NAME)) {
    throw new RuntimeException('Disposable database required.');
}
if (!function_exists('wc_create_order')) { throw new RuntimeException('WooCommerce required.'); }
global $wpdb;
$original = wp_slimstat::$wpdb;
$state = get_option(Integration::STATE, null);
$generation = get_option('slimstat_ecommerce_generation', null);
$database = 'test_slimstat_store_privacy_' . bin2hex(random_bytes(5));
$prefix = $wpdb->prefix;
$db = null;
$order = null;
$checks = [];
$check = static function ($condition, $name) use (&$checks) {
    if (!$condition) { throw new RuntimeException('FAILED: ' . $name); }
    $checks[] = $name;
};
$run = static function ($handle, $sql) {
    if (false === $handle->query($sql)) { throw new RuntimeException('Fixture SQL failed: ' . $handle->last_error); }
};
try {
    update_option(Integration::STATE, []);
    $order = wc_create_order();
    if (is_wp_error($order)) { throw new RuntimeException('Fixture order could not be created.'); }
    $email = 'privacy-' . bin2hex(random_bytes(5)) . '@example.test';
    $order->set_billing_email($email);
    $order->save();
    $wcId = (int) $order->get_id();
    $run($wpdb, "CREATE DATABASE {$database}");
    $db = new wpdb(DB_USER, DB_PASSWORD, $database, DB_HOST);
    $db->prefix = 'wrong_';
    wp_slimstat::$wpdb = $db;
    $stats = $prefix . 'slim_stats';
    $table = Integration::table();
    $run($db, "CREATE TABLE {$stats} (id BIGINT PRIMARY KEY, visit_id BIGINT NOT NULL, email VARCHAR(100), ip VARCHAR(40), KEY visit_id (visit_id), KEY email (email)) ENGINE=InnoDB");
    $run($db, $db->prepare("INSERT INTO {$stats} VALUES
        (1,0,%s,'192.0.2.1'), (2,0,'other@example.test','192.0.2.2'),
        (3,700,'','192.0.2.3'), (4,700,%s,'192.0.2.1'),
        (5,701,'other@example.test','192.0.2.2'),
        (6,-1,'other@example.test','192.0.2.2'), (7,-1,%s,'192.0.2.1')", $email, $email, $email));
    $run($db, "CREATE TABLE {$stats}_archive LIKE {$stats}");
    $run($db, $db->prepare("INSERT INTO {$stats}_archive VALUES (2,0,%s,'192.0.2.1')", $email));
    foreach (['current', 'earlier', 'copying'] as $layout) {
        $earlier = 'current' !== $layout;
        $extra = $earlier ? ', item_id BIGINT NOT NULL DEFAULT 0, kind INT NOT NULL DEFAULT 0'
            : ", country VARCHAR(2) DEFAULT 'DE', landing VARCHAR(255) DEFAULT '/entry', device VARCHAR(16) DEFAULT 'mobile', `returning` INT DEFAULT 1, cohort_id BIGINT DEFAULT 77";
        $run($db, "CREATE TABLE {$table} (order_id BIGINT PRIMARY KEY, stat_id BIGINT NULL, erased INT NOT NULL DEFAULT 0,
            channel VARCHAR(32) DEFAULT 'Organic', source VARCHAR(191) DEFAULT 'source', campaign VARCHAR(191) DEFAULT 'campaign', net DECIMAL(26,6) DEFAULT 12.345678 {$extra}) ENGINE=InnoDB");
        $tables = [$table];
        if ('copying' === $layout) {
            foreach (['_old', '_new'] as $suffix) { $run($db, "CREATE TABLE {$table}{$suffix} LIKE {$table}"); $tables[] = $table . $suffix; }
        }
        update_option(Integration::STATE, ['version' => $earlier ? 1 : Integration::VERSION]);
        foreach (['email', 'ip'] as $identifier) {
            foreach ($tables as $name) {
                $run($db, "DELETE FROM {$name}");
                $run($db, "INSERT INTO {$name} (order_id,stat_id) VALUES (90000001,1),(90000002,2),(90000003,3),(90000005,5),(90000006,6),({$wcId},NULL)");
            }
            $export = Integration::exportPersonalData($email);
            $ids = array_column($export['data'], 'item_id'); sort($ids);
            $wanted = ['slimstat-order-90000001', 'slimstat-order-90000003', 'slimstat-order-' . $wcId]; sort($wanted);
            $check($wanted === $ids && $export['done'], "{$layout}/{$identifier}: direct zero visit, positive visit and WC identity export; other zero/negative/archive IDs excluded");
            $before = get_option('slimstat_ecommerce_generation', '0');
            $result = Integration::erase('ip' === $identifier ? '192.0.2.1' : $email, 1, $identifier);
            $check($result['done'] && $result['items_removed'], "{$layout}/{$identifier}: erasure completes");
            $check(get_option('slimstat_ecommerce_generation') !== $before, "{$layout}/{$identifier}: derived cache invalidated");
            foreach ($tables as $name) {
                $rows = $db->get_results("SELECT * FROM {$name} ORDER BY order_id", ARRAY_A);
                $check('' === $db->last_error && count($rows) === 6, "{$layout}/{$identifier}: no historical order rows deleted from {$name}");
                foreach ($rows as $row) {
                    $owned = in_array((int) $row['order_id'], [90000001, 90000003], true) || ('email' === $identifier && (int) $row['order_id'] === $wcId);
                    $check((int) $row['erased'] === (int) $owned && '12.345678' === $row['net'], "{$layout}/{$identifier}: correct subject and preserved money {$row['order_id']}");
                    if ($owned) {
                        foreach (array_intersect_key(Integration::ERASED, $row) as $column => $value) {
                            $check(null === $value ? null === $row[$column] : (string) $value === $row[$column], "{$layout}/{$identifier}: cleared {$column}");
                        }
                    }
                }
            }
        }
        foreach (array_reverse($tables) as $name) { $run($db, "DROP TABLE {$name}"); }
    }
    $db->suppress_errors(true);
    foreach (['exportPersonalData', 'erase'] as $method) {
        $refused = false;
        try { Integration::$method($email); } catch (RuntimeException $error) { $refused = true; }
        $check($refused, "{$method}: database failure refuses incomplete results");
    }
    echo wp_json_encode(['result' => 'pass', 'server' => $db->get_var('SELECT VERSION()'), 'checks' => count($checks), 'scenarios' => ['zero/direct/positive/negative visits', 'WC identity without visit', 'email/IP', 'current/earlier/copying', 'all dimensions and copies', 'archive ID collision', 'external analytics', 'DB failure']]) . "\n";
} finally {
    wp_slimstat::$wpdb = $original;
    update_option(Integration::STATE, []);
    if ($order && !is_wp_error($order)) { $order->delete(true); }
    foreach ([Integration::STATE => $state, 'slimstat_ecommerce_generation' => $generation] as $key => $value) {
        null === $value ? delete_option($key) : update_option($key, $value);
    }
    if ($db) { $db->close(); }
    $wpdb->query("DROP DATABASE IF EXISTS {$database}");
}
