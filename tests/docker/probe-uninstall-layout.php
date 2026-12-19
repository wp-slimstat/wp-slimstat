<?php
/** wp eval-file <this file> <uninstall.php>; all SQL writes use a fresh disposable schema. */
if (!preg_match('/^(?:tests[-_]|qualification_)/', DB_NAME)) { throw new RuntimeException('Disposable test database required'); }
$users = [900000001,900000002];
$core = $GLOBALS['wpdb'];
$original_blog = get_current_blog_id();
$source = file_get_contents($args[0]);
if (!preg_match('/function slimstat_uninstall\([^)]*\)\s*\{([\s\S]*)\}\s*$/', $source, $match)) {
    throw new RuntimeException('Uninstall function anchor missing');
}
$anchor = strpos($match[1], '// The goals/funnels/unique-visitor transients');
if (false === $anchor) { throw new RuntimeException('Layout cleanup anchor missing'); }
$cleanup = substr($match[1], $anchor);
$schema = 'qualification_uninstall_meta_' . bin2hex(random_bytes(6));
$failures = [];
if (false === $core->query("CREATE DATABASE `$schema`")) { throw new RuntimeException('Disposable schema creation failed'); }
try {
    $db = new wpdb(DB_USER, DB_PASSWORD, $schema, DB_HOST);
    $db->set_prefix('qual_');
    if (false === $db->query('CREATE TABLE qual_usermeta (umeta_id bigint unsigned AUTO_INCREMENT PRIMARY KEY, user_id bigint unsigned NOT NULL, meta_key varchar(255), meta_value longtext)')) {
        throw new RuntimeException('Disposable metadata table creation failed');
    }
    $GLOBALS['wpdb'] = $db;
    foreach ([1 => 'qual_', 2 => 'qual_2_'] as $blog => $prefix) {
        $GLOBALS['blog_id'] = $blog;
        $db->prefix = $prefix;
        $db->query('TRUNCATE TABLE qual_usermeta');
        $owned = ['meta-box-order_slimstat_page_slimlayout', $prefix . 'metaboxhidden_admin_page_slimview1',
            'closedpostboxes_slimstat_page_slimlayout-network', 'screen_layout_admin_page_slimview', 'mmetaboxhidden_slimstat_page_slimlayout'];
        $notice_prefix = 'slimstat_notice_dismissals_' . get_current_blog_id();
        $owned = array_merge($owned, [$notice_prefix . '_migration', $notice_prefix . '_insight-post-editor', $notice_prefix . '_release-6-1-5']);
        $unrelated = ['other_meta-box-order_slimstat_page_slimlayout', 'meta-box-order_slimstat_page_slimlayout_other',
            'metaboxhiddenXslimstat_page_slimlayout', 'closedpostboxes_slimstat_other', 'meta-box-order_dashboard',
            'qual_9_metaboxhidden_slimstat_page_slimlayout'];
        $unrelated = array_merge($unrelated, ['slimstat_notice_dismissals_' . (get_current_blog_id() + 1) . '_migration', $notice_prefix . '0_migration', 'slimstatXnoticeXdismissalsX' . get_current_blog_id() . 'Xmigration', 'another_' . $notice_prefix . '_migration']);
        foreach ($users as $user) foreach (array_merge($owned, $unrelated) as $key) {
            if (false === $db->insert('qual_usermeta', ['user_id'=>$user, 'meta_key' => $key, 'meta_value' => 'canary'])) {
                throw new RuntimeException('Canary insert failed');
            }
        }
        foreach ($users as $user) {
            wp_cache_delete($user, 'user_meta');
            foreach (array_merge($owned,$unrelated) as $key) {
                if ('canary' !== get_user_meta($user,$key,true)) throw new RuntimeException('Cache canary was not warmed');
            }
        }
        delete_metadata('user', 0, $notice_prefix, '', true); // No legacy shared row exists.
        eval($cleanup); // Execute the shipped cleanup SQL, not a restated candidate predicate.
        if ('' !== $db->last_error) { $failures[] = $prefix . ': cleanup SQL failed'; }
        foreach ($users as $user) {
            foreach ([$notice_prefix.'_migration',$notice_prefix.'_insight-post-editor',$notice_prefix.'_release-6-1-5'] as $key) {
                if ('' !== get_user_meta($user,$key,true)) $failures[] = 'Deleted preference survives in user_meta cache: '.$key;
            }
            foreach ($unrelated as $key) {
                if ('canary' !== get_user_meta($user,$key,true)) $failures[] = 'Unrelated preference changed: '.$key;
            }
        }
        $actual = $db->get_col('SELECT DISTINCT meta_key FROM qual_usermeta ORDER BY meta_key');
        sort($unrelated);
        sort($actual);
        if ($actual !== $unrelated) { $failures[] = ['prefix' => $prefix, 'expected' => $unrelated, 'actual' => $actual]; }
    }
} finally {
    foreach ($users as $user) wp_cache_delete($user,'user_meta');
    $GLOBALS['wpdb'] = $core;
    $GLOBALS['blog_id'] = $original_blog;
    if (false === $core->query("DROP DATABASE `$schema`")) { throw new RuntimeException('Disposable schema cleanup failed'); }
}
echo json_encode(['source_sha256' => hash('sha256', $source), 'php' => PHP_VERSION,
    'mysql' => $core->db_version(), 'failures' => $failures, 'status' => $failures ? 'FAIL' : 'PASS']) . "\n";
if ($failures) { throw new RuntimeException('Uninstall metadata ownership or cache invalidation failed'); }
