<?php
// This example must fail closed even when a stale WP Consent API grant remains.
define('ABSPATH', __DIR__);
define('DAY_IN_SECONDS', 86400);
function add_filter(...$args) {}
function add_action(...$args) {}
function wp_unslash($value) { return stripslashes($value); }
require __DIR__ . '/adapters/zest-wp-consent.php';
$valid = ['version'=>'1.0', 'timestamp'=>time()*1000, 'categories'=>['analytics'=>true]];
$cases = [
    'missing'=>['', false],
    'invalid'=>['invalid-json', false],
    'array cookie'=>[[], false],
    'grant'=>[json_encode($valid), true],
    'denied'=>[json_encode(array_replace($valid, ['categories'=>['analytics'=>false]])), false],
    'string grant'=>[json_encode(array_replace($valid, ['categories'=>['analytics'=>'true']])), false],
    'missing category'=>[json_encode(array_replace($valid, ['categories'=>[]])), false],
    'unknown version'=>[json_encode(array_replace($valid, ['version'=>'2.0'])), false],
    'old'=>[json_encode(array_replace($valid, ['timestamp'=>(time()-366*DAY_IN_SECONDS)*1000])), false],
    'future'=>[json_encode(array_replace($valid, ['timestamp'=>(time()+600)*1000])), false],
    'string time'=>[json_encode(array_replace($valid, ['timestamp'=>(string)(time()*1000)])), false],
];
foreach ($cases as $name=>[$cookie,$expected]) {
    $_COOKIE['zest_consent'] = is_string($cookie) ? addslashes($cookie) : $cookie;
    if (slimstat_zest_analytics_consent() !== $expected) { throw new RuntimeException($name); }
}
echo "PASS: Zest server mapping requires a valid, current, explicit analytics choice\n";
