<?php
/** Additive v1/partial upgrades and retry against a disposable store. @license GPL-2.0-or-later */
use SlimStat\Ecommerce\Integration;
use SlimStat\Schema\Schema;
use SlimStat\Utils\OptionClaim;
if (!defined('WP_CLI') || !WP_CLI || 'tests-wordpress' !== DB_NAME) { throw new RuntimeException('Disposable tests-wordpress required.'); }
add_filter('action_scheduler_allow_async_request_runner', '__return_false');
wp_set_current_user(1);
$db = Integration::db(); $table = Integration::table(); $backup = $table . '_upgrade_' . substr(wp_generate_uuid4(), 0, 8);
$state = get_option(Integration::STATE); $settings = get_option('slimstat_options'); $checks = [];
$check = static function ($condition, $name) use (&$checks) { if (!$condition) { throw new RuntimeException($name); } $checks[] = $name; };
$exec = static function ($sql) use ($db) { if (false === $db->query($sql)) { throw new RuntimeException('Upgrade fixture SQL failed: ' . $db->last_error); } };
$order = wc_create_order();
$order->set_status('completed'); $order->set_total('12.00'); $order->save();
Integration::sync($order->get_id());
$exec("RENAME TABLE {$table} TO {$backup}");
try {
    $exec("CREATE TABLE {$table} LIKE {$backup}");
    $exec("INSERT INTO {$table} SELECT * FROM {$backup}");
    $exec("DELETE FROM {$table} WHERE kind = 3");
    $indexes = $db->get_results("SHOW INDEX FROM {$table}", ARRAY_A);
    foreach (array_unique(array_column(array_filter($indexes, static function ($index) { return in_array($index['Column_name'], ['cohort_id', 'base_currency'], true); }), 'Key_name')) as $name) {
        $exec("ALTER TABLE {$table} DROP INDEX `{$name}`");
    }
    $columns = ['country','returning','landing','device','cohort_id','base_currency','fx_rate','fx_divide','fx_provider','base_net','base_refund','base_discount','base_tax','base_shipping'];
    $exec("ALTER TABLE {$table} DROP PRIMARY KEY, ADD PRIMARY KEY (order_id,item_id), " . implode(', ', array_map(static function ($name) { return "DROP COLUMN `{$name}`"; }, $columns)));
    $old = $state; $old['version'] = 1; update_option(Integration::STATE, $old);
    $check(!Integration::ready(), 'old version requests upgrade');
    $before = $db->get_results("SELECT order_id, item_id, kind, net, refund, tax, shipping, erased FROM {$table} ORDER BY order_id,item_id,kind", ARRAY_A);
    $existing = $order->get_id();
    $retained = $db->get_results($db->prepare("SELECT * FROM {$table} WHERE order_id = %d ORDER BY item_id", $existing), ARRAY_A);
    $check(!empty($retained), 'upgrade fixture contains a real retained order');
    Integration::sync($existing);
    $check($retained === $db->get_results($db->prepare("SELECT * FROM {$table} WHERE order_id = %d ORDER BY item_id", $existing), ARRAY_A), 'sync preserves existing orders until additive upgrade finishes');
    $lock = OptionClaim::acquire('slimstat_ec_import', 60);
    try { Integration::setup(); throw new LogicException('Concurrent setup unexpectedly ran'); }
    catch (RuntimeException $error) { $check(false !== strpos($error->getMessage(), 'already running'), 'setup lock blocks concurrent import'); }
    finally { OptionClaim::delete('slimstat_ec_import', $lock); }
    // An interrupted earlier upgrade added only one column; privacy must see that column.
    $exec(Schema::addColumnsSql('slim_ecommerce', ['country'], $GLOBALS['wpdb']->prefix));
    $fields = new ReflectionMethod(Integration::class, 'erasedFields');
    if (PHP_VERSION_ID < 80100) { $fields->setAccessible(true); }
    $actual = $fields->invoke(null);
    $check(array_key_exists('country', $actual) && !array_key_exists('landing', $actual), 'partial upgrade erases every column actually present');
    $attempts = 0;
    $deny = static function ($sql) use ($table, &$attempts) { if (0 === strpos($sql, 'ALTER TABLE ' . $table)) { ++$attempts; return 'ALTER TABLE slimstat_fixture_missing_table ADD COLUMN missing_test INT'; } return $sql; };
    $suppress = $db->suppress_errors(true); add_filter('query', $deny);
    try { Integration::setup(); throw new LogicException('Denied DDL unexpectedly succeeded'); }
    catch (RuntimeException $error) { $check($attempts > 0 && $attempts <= 2 && !Integration::ready(), 'denied DDL stops after bounded attempts without marking ready'); }
    finally { remove_filter('query', $deny); $db->suppress_errors($suppress); }
    Integration::setup();
    $columns = Schema::columnState($db, 'slim_ecommerce', $GLOBALS['wpdb']->prefix);
    $primary = $db->get_results("SHOW INDEX FROM {$table} WHERE Key_name = 'PRIMARY'", ARRAY_A);
    $check(Integration::ready() && !$columns['missing'] && !$columns['narrow'] && Schema::indexMatches($primary, 'order_id, item_id, kind', true), 'retry completes additive columns and category-safe primary key');
    $after = $db->get_results("SELECT order_id, item_id, kind, net, refund, tax, shipping, erased FROM {$table} ORDER BY order_id,item_id,kind", ARRAY_A);
    $check($before === $after, 'upgrade preserves every original financial row and erasure marker');
    $check(get_option('slimstat_options') === $settings, 'upgrade preserves existing privacy and retention choices');
    $next = get_option(Integration::STATE);
    $check(false === $next['recent_complete'] && abs($next['recent_since'] - (time() - 90 * DAY_IN_SECONDS)) < 30, 'upgrade starts with the recent ninety-day import');
    for ($i = 0; $i < 100 && empty(get_option(Integration::STATE)['complete']); $i++) { Integration::import(); }
    $check(!empty(get_option(Integration::STATE)['complete']), 'recent and full historical imports converge');
    echo wp_json_encode(['result' => 'pass', 'checks' => $checks]);
} finally {
    $exec("DROP TABLE IF EXISTS {$table}"); $exec("RENAME TABLE {$backup} TO {$table}");
    update_option(Integration::STATE, $state, true);
    $id = $order->get_id(); $order->delete(true); Integration::sync($id); Integration::invalidate();
}
