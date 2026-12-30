<?php
// Disposable, versioned supplement to the immutable common-1m corpus. No report output is synthesized.
use SlimStat\Forms\Store as Forms;
use SlimStat\Forms\Integration as FormIntegration;
use SlimStat\Heatmap\Store as Heatmap;
use SlimStat\Heatmap\Query as HeatmapQuery;
use SlimStat\Ecommerce\Integration as Commerce;
use SlimStat\Tracker\Acquisition;
use SlimStat\Tracker\Storage;
use SlimStat\Tracker\Utils;

if (!defined('WP_CLI') || !WP_CLI || DB_NAME !== 'wordpress'
    || getenv('SLIMSTAT_REPORT_FIXTURE') !== '1' || !defined('SLIMSTAT_E2E_TESTING') || !SLIMSTAT_E2E_TESTING) {
    throw new RuntimeException('Explicit disposable complete fixture required');
}
require_once __DIR__ . '/frozen-clock.php';
$clock = slimstat_bench_frozen_clock();
$db = wp_slimstat::$wpdb;
$stats = $GLOBALS['wpdb']->prefix . 'slim_stats';
$key = 'slimstat_benchmark_complete';
$mode = $args[0] ?? '';
$period = $args[1] ?? '';
$state = get_option($key);
function complete_check($ok, string $message): void { if (!$ok) { throw new RuntimeException($message); } }
function complete_save(array $state): void {
    update_option('slimstat_benchmark_complete', $state, false);
    complete_check(get_option('slimstat_benchmark_complete') === $state, 'Complete fixture state not persisted');
}
function complete_page(array $row): int {
    $params = Acquisition::parameters($row['resource']);
    $row += $params + Acquisition::classify($params, $row['referer'] ?? '', '', (int)$row['browser_type'], home_url());
    $row['resource'] = Utils::normalizeResourceParameters(\SlimStat\Tracker\Processor::sanitizeResource($row['resource']));
    $row = Commerce::markPageview($row);
    $row['notes'] = '[' . implode('][', $row['notes'] ?? []) . ']';
    $row += ['ip'=>'127.0.0.1','dt_out'=>$row['dt'],'platform'=>'MacOSX','country'=>'us','language'=>'en-US',
        'browser'=>'Chrome','browser_version'=>'120','resolution'=>'1280x800'];
    $result = Storage::insertRow($row, $GLOBALS['wpdb']->prefix . 'slim_stats');
    complete_check($result->isStored(), 'Native pageview storage refused supplemental observation');
    $id = $result->id();
    complete_check($id > 0, 'Supplemental page ID missing');
    return $id;
}
function complete_context(array $visit): void {
    wp_set_current_user(0);
    $_COOKIE['slimstat_tracking_code'] = Utils::getValueWithChecksum((string)$visit['visit'], Utils::DOMAIN_VISIT);
    $_SERVER['HTTP_REFERER'] = home_url($visit['resource']);
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
}
foreach (['is_tracking'=>'on','tracking'=>'on','gdpr_enabled'=>'off','anonymous_tracking'=>'off',
    'ignore_wp_users'=>'off','ignore_ips'=>'','set_tracker_cookie'=>'on','heatmap_capture'=>'full','heatmap_rate'=>10000,'auto_purge'=>0] as $setting=>$value) {
    wp_slimstat::$settings[$setting] = $value;
}
wp_slimstat::$is_programmatic_tracking = false;
complete_check($clock && class_exists('MW_WP_Form', false) && isset(\SlimStat\Forms\Registry::active()['mw']), 'Pinned native MW provider required');
complete_check(\SlimStat\Services\ProLicense::active(), 'Native Pro entitlement required');

if ($mode === 'init') {
    complete_check(!$state, 'Refuse an already repaired corpus');
    $canonical = get_option('slimstat_benchmark_orders');
    complete_check(($canonical['format'] ?? '') === 'slimstat-canonical-commerce-v1' && count($canonical['orders']) === 120, 'Original 120 canonical orders required');
    complete_check((int)$db->get_var("SELECT COUNT(*) FROM {$stats}") === 1000000, 'Original logical base must contain exactly 1M rows');
    complete_check((int)$canonical['clock'] === $clock['epoch'], 'Original clock must remain fixed');
    wp_set_current_user(get_user_by('login','admin')->ID);
    complete_check(Forms::setup(), 'Native Forms setup failed');
    Heatmap::setup();
    complete_check(Acquisition::checkSchema(), 'Native acquisition schema not ready');
    $options = get_option('slimstat_options', []);
    foreach (['is_tracking','tracking','gdpr_enabled','anonymous_tracking','ignore_wp_users','ignore_ips','set_tracker_cookie','heatmap_capture','heatmap_rate','auto_purge'] as $name) { $options[$name] = wp_slimstat::$settings[$name]; }
    update_option('slimstat_options', $options);
    wp_clear_scheduled_hook('wp_slimstat_purge');
    $form = wp_insert_post(['post_type'=>'mw-wp-form','post_status'=>'publish','post_title'=>'Complete benchmark native form',
        'post_content'=>'<label>Name [mwform_text name="qa_name"]</label>[mwform_submitButton name="send" confirm_value="Review" submit_value="Send"]'], true);
    complete_check(!is_wp_error($form), 'Native form post could not be created');
    $formSettings = new MW_WP_Form_Setting($form);
    $formSettings->sets(['mail_to'=>'qa@example.test','admin_mail_subject'=>'Synthetic benchmark','admin_mail_content'=>'Synthetic benchmark','complete_message'=>'Recorded']);
    $formSettings->save();
    $checkout = wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Benchmark checkout','post_content'=>'[woocommerce_checkout]']);
    update_option('woocommerce_checkout_page_id', $checkout);
    $term = wp_insert_term('Benchmark complete category', 'product_cat');
    complete_check(!is_wp_error($term), 'Supplemental product category failed');
    // Reuse a canonical product so native top-five product reports retain their complete partition.
    $product = wc_get_product($canonical['orders'][0]['product_id']);
    complete_check($product && (float)$product->get_price() === 10.0, 'Expected original first product price');
    $priorCategories = $product->get_category_ids();
    $product->set_category_ids(array_unique(array_merge($priorCategories, [(int)$term['term_id']]))); $product->save();
    $coupon = new WC_Coupon(); $coupon->set_code('complete-fixture-five'); $coupon->set_discount_type('fixed_cart'); $coupon->set_amount(5); $coupon->save();
    $customers = [];
    foreach ([0,2] as $device) {
        $customer = wp_insert_user(['user_login'=>'complete-buyer-'.$device,'user_email'=>'complete-'.$device.'@benchmark.invalid','user_pass'=>wp_generate_password(),'role'=>'customer']);
        complete_check(!is_wp_error($customer), 'Supplemental native customer failed'); $customers[$device] = $customer;
    }
    $future = $db->get_results($db->prepare("SELECT id,dt,dt_out FROM {$stats} WHERE dt_out > %d ORDER BY id", $clock['epoch']), ARRAY_A);
    complete_check(!$db->last_error && count($future) <= 5000, 'Future timestamp repair must stay bounded');
    foreach ($future as &$row) {
        complete_check((int)$row['dt'] <= $clock['epoch'], 'Base pageview itself is in the future');
        $row['new_dt_out'] = $clock['epoch'];
        complete_check(false !== $db->update($stats, ['dt_out'=>$row['new_dt_out']], ['id'=>$row['id']]), 'Timestamp normalization failed');
    } unset($row);
    $state = ['format'=>'slimstat-complete-fixture-v1','capture_epoch'=>$clock['epoch'],'base_rows'=>1000000,
        'canonical_orders_sha256'=>hash('sha256',wp_json_encode($canonical)), 'canonical_orders'=>$canonical,
        'future_dt_out_originals'=>$future,'form'=>(int)$form,'product'=>$product->get_id(),'category'=>(int)$term['term_id'],
        'product_category_originals'=>$priorCategories,'coupon'=>$coupon->get_code(),'checkout'=>(int)$checkout,'customers'=>$customers,
        'next_visit'=>(int)$db->get_var("SELECT MAX(visit_id) FROM {$stats}")+1000,'observations'=>[], 'orders'=>[], 'heatmap'=>[], 'completed'=>[]];
    complete_save($state);
} else {
    complete_check(($state['format'] ?? '') === 'slimstat-complete-fixture-v1', 'Repaired fixture initialization missing');
    $capture = (int)$state['capture_epoch'];
    $offsets = ['historical'=>3*DAY_IN_SECONDS,'recent'=>DAY_IN_SECONDS];
    if (isset($offsets[$period])) {
        $steps = ['observe'=>0,'cart'=>60,'checkout'=>120,'purchase'=>180];
        complete_check(isset($steps[$mode]) && $clock['epoch'] === $capture-$offsets[$period]+$steps[$mode], 'Observation clock does not match native stage');
        complete_check(!in_array($period.':'.$mode,$state['completed'],true), 'Do not replay a non-idempotent observation stage');
        $previous = ['cart'=>'observe','checkout'=>'cart','purchase'=>'checkout'];
        if (isset($previous[$mode])) { complete_check(in_array($period.':'.$previous[$mode],$state['completed'],true), 'Previous native stage missing'); }
        foreach ([0,2] as $device) { foreach (['buyer','partial','seen-only'] as $kind) {
            $name = $period.'-'.$device.'-'.$kind;
            if ($mode === 'observe') {
                $resource = '/complete-fixture/'.$period.'/'.$device.'/'.$kind.'/?utm_source=benchmark&utm_medium=email&utm_campaign=complete-'.$period;
                $visit = ['visit'=>++$state['next_visit'],'browser_type'=>$device,'kind'=>$kind,'period'=>$period,'resource'=>$resource,'dt'=>$clock['epoch']];
                complete_context($visit);
                $visit['entry'] = complete_page(['visit_id'=>$visit['visit'],'dt'=>$clock['epoch'],'resource'=>$resource,'browser_type'=>$device,
                    'content_type'=>$kind==='seen-only'?'page':'cpt:product','content_id'=>$state['product']]);
                $flags = $kind==='seen-only'?3:7;
                complete_check(1===Forms::ingest($visit['entry'],wp_json_encode(['v'=>1,'forms'=>[['token'=>FormIntegration::token('mw:'.$state['form']),'flags'=>$flags]]])), 'Native form behavior rejected');
                $visit['form_flags']=$flags; $state['observations'][$name]=$visit;
            } else {
                $visit = $state['observations'][$name]; complete_context($visit);
                if ($mode==='cart' && $kind!=='seen-only') {
                    Commerce::cart('synthetic-native-cart',$state['product']);
                    $events=$GLOBALS['wpdb']->prefix.'slim_events';
                    complete_check((int)$db->get_var($db->prepare("SELECT COUNT(*) FROM {$events} WHERE id=%d AND notes='[ec:cart]' AND dt=%d",$visit['entry'],$clock['epoch']))===1,'Native successful cart evidence missing');
                    $visit['cart_at']=$clock['epoch'];
                    if ($kind==='buyer') {
                        do_action('mwform_start_main_process','mw-wp-form-'.$state['form']);
                        $_POST['_slimstat_context']=Utils::getValueWithChecksum((string)$visit['entry'],Utils::DOMAIN_PAGEVIEW);
                        do_action('mwform_after_send_mw-wp-form-'.$state['form']);
                        $visit['submitted_at']=$clock['epoch'];
                    }
                }
                if ($mode==='checkout' && $kind==='buyer') {
                    $visit['checkout']=complete_page(['visit_id'=>$visit['visit'],'dt'=>$clock['epoch'],'resource'=>'/complete-checkout/',
                        'browser_type'=>$device,'content_type'=>'page','content_id'=>$state['checkout']]);
                    $visit['checkout_at']=$clock['epoch'];
                }
                if ($mode==='purchase' && $kind==='buyer') {
                    $_SERVER['HTTP_REFERER']=home_url('/complete-checkout/');
                    $order=wc_create_order(['created_via'=>'slimstat-complete-fixture','customer_id'=>$state['customers'][$device]]);
                    complete_check(!is_wp_error($order),'Native supplemental order failed');
                    $order->set_currency('USD'); $order->set_billing_country($device===0?'US':'DE');
                    $item=$order->add_product(wc_get_product($state['product']),3); $order->apply_coupon($state['coupon']);
                    $order->set_date_created($clock['epoch']); $order->set_date_paid($clock['epoch']); $order->set_date_completed($clock['epoch']);
                    $order->set_status('completed'); $order->update_meta_data('_slimstat_benchmark','complete-v1'); $order->calculate_totals(false); $order->save();
                    complete_check((int)round($order->get_total()*100)===2500,'Native coupon/order money differs from fixed oracle');
                    $state['orders'][]=['order_id'=>$order->get_id(),'stat_id'=>$visit['entry'],'dt'=>$clock['epoch'],'currency'=>'USD','status'=>'completed',
                        'cents'=>2500,'quantity'=>3,'item_id'=>$item,'product_id'=>$state['product'],'meta'=>'complete-v1'];
                    $visit['order_id']=$order->get_id(); $visit['purchase_at']=$clock['epoch'];
                }
                $state['observations'][$name]=$visit;
            }
        } }
        $state['completed'][]=$period.':'.$mode; complete_save($state);
    } elseif ($mode==='finalize') {
        complete_check($clock['epoch']===$capture && count($state['completed'])===8 && count($state['orders'])===4, 'Incomplete native stage census');
        require_once __DIR__.'/reports-bootstrap.php';
        slimstat_bench_bootstrap_reports();
        // Cover every currently ranked page, in both filter cohorts and date windows.
        $pages=[];
        foreach ([$capture-2*DAY_IN_SECONDS,$capture] as $end) {
            foreach ([false,true] as $filtered) {
                $filter=sprintf('day equals %d&&&month equals %d&&&year equals %d&&&interval equals -30',gmdate('j',$end),gmdate('n',$end),gmdate('Y',$end));
                if ($filtered) { $filter.='&&&browser_type equals 0'; }
                wp_slimstat_db::init($filter); $range=wp_slimstat_db::$filters_normalized['utime'];
                $scope=$filtered?'t1.browser_type = 0':'1=1';
                foreach (array_slice(HeatmapQuery::pages($range['start'],$range['end'],'',$scope),0,20) as $page) { $pages[$page['page']]=true; }
            }
        }
        complete_check(count($pages)>0 && count($pages)<=80,'Bounded ranked-page Heatmap population required');
        foreach (array_keys($pages) as $page) { foreach (['historical'=>3*DAY_IN_SECONDS,'recent'=>DAY_IN_SECONDS] as $window=>$offset) { foreach ([0,2] as $device) {
            wp_set_current_user(0); $_SERVER['REMOTE_ADDR']='127.0.0.1'; $_SERVER['HTTP_REFERER']=home_url($page);
            $id=complete_page(['visit_id'=>++$state['next_visit'],'dt'=>$capture-$offset,'resource'=>$page,'browser_type'=>$device,'content_type'=>'page']);
            // These are Heatmap observations, not shopping visits; remove only their generated commerce eligibility marker.
            complete_check(false!==$db->update($stats,['notes'=>'[complete:heatmap]'],['id'=>$id]),'Could not distinguish Heatmap control from commerce');
            $width=$device===0?1280:390; $depth=$device===0?250:750;
            $payload=['v'=>2,'vw'=>$width,'vh'=>800,'s'=>[['button.complete','Synthetic action']],
                'r'=>[[0,3,0,100,100,10,20],[1,$device===0?1:5,0,100,100,30,40]],'sc'=>[$depth,1000]];
            complete_check(3===Heatmap::ingest($id,wp_json_encode($payload)),'Full native Heatmap observations rejected');
            $state['heatmap'][]=['id'=>$id,'page'=>$page,'dt'=>$capture-$offset,'browser_type'=>$device,'clicks'=>2,'dead'=>1,'rage'=>$device===0?0:1,'scroll'=>$device===0?25:75];
        } } }
        foreach ([['kind'=>'active','type'=>0,'delta'=>60],['kind'=>'mobile','type'=>2,'delta'=>120],['kind'=>'idle','type'=>0,'delta'=>3600],['kind'=>'bot','type'=>1,'delta'=>60]] as $control) {
            $id=complete_page(['visit_id'=>++$state['next_visit'],'dt'=>$capture-$control['delta'],'resource'=>'/complete-live/'.$control['kind'].'/',
                'browser_type'=>$control['type'],'content_type'=>'page']);
            $db->update($stats,['notes'=>'[complete:live]'],['id'=>$id]); $state['live'][]=$control+['id'=>$id,'visit_id'=>$state['next_visit']];
        }
        // An event displayed after the historical cutoff may still belong to an in-window parent pageview.
        $historicalEnd=(int)(floor(($capture-2*DAY_IN_SECONDS)/DAY_IN_SECONDS)*DAY_IN_SECONDS)+DAY_IN_SECONDS-1;
        $boundary=complete_page(['visit_id'=>++$state['next_visit'],'dt'=>$historicalEnd-120,'dt_out'=>$historicalEnd+60,
            'resource'=>'/complete-outbound-boundary/','outbound_resource'=>'https://example.invalid/boundary','browser_type'=>0,'content_type'=>'page']);
        $db->update($stats,['notes'=>'[complete:boundary]'],['id'=>$boundary]);
        $state['outbound_boundary']=['id'=>$boundary,'parent_dt'=>$historicalEnd-120,'display_dt_out'=>$historicalEnd+60,'historical_end'=>$historicalEnd,
            'semantics'=>'Native pageview cohort: inclusive parent dt filter, displayed dt_out may exceed historical cutoff but never capture clock.'];
        $state['final_rows']=(int)$db->get_var("SELECT COUNT(*) FROM {$stats}");
        $state['distinct_resources']=(int)$db->get_var("SELECT COUNT(DISTINCT resource) FROM {$stats}");
        $state['supplemental_rows']=16+count($state['heatmap'])+4+1;
        complete_check($state['final_rows']===1000000+$state['supplemental_rows'],'Exact original-plus-supplement row census changed');
        complete_check((int)$db->get_var($db->prepare("SELECT COUNT(*) FROM {$stats} WHERE dt > %d OR dt_out > %d",$capture,$capture))===0,'Impossible future observation remains');
        complete_check(hash('sha256',wp_json_encode(get_option('slimstat_benchmark_orders')))===$state['canonical_orders_sha256'],'Original 120-order manifest changed');
        $state['complete']=true; complete_save($state); wp_slimstat::bump_data_version(); Heatmap::invalidate();
    } else { throw new RuntimeException('Unknown complete fixture stage'); }
}
slimstat_bench_assert_capture_clock($clock);
$export = get_option($key);
$export['native_state_sha256'] = hash('sha256', wp_json_encode($export));
echo wp_json_encode($export,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
