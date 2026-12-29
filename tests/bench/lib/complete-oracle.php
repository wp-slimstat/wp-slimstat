<?php
// Untimed native reads plus independent fixture/SQL oracles; never substitute their values into reports.
function slimstat_complete_checksums(): array {
    $state = get_option('slimstat_benchmark_complete');
    if (!$state) { return []; }
    $db = wp_slimstat::$wpdb; $prefix = $GLOBALS['wpdb']->prefix;
    $tables = $db->get_col($db->prepare('SHOW TABLES LIKE %s', $db->esc_like($prefix.'slim_').'%'));
    if ($db->last_error) { throw new RuntimeException('Cannot enumerate corpus tables'); }
    $result=[];
    foreach ($tables as $table) {
        if (!preg_match('/\A[a-zA-Z0-9_]+\z/',$table)) { throw new RuntimeException('Unexpected corpus table'); }
        $row=$db->get_row("CHECKSUM TABLE `{$table}`",ARRAY_A);
        if ($db->last_error || !isset($row['Checksum'])) { throw new RuntimeException('Complete corpus checksum unavailable'); }
        $result[$table]=(string)$row['Checksum'];
    }
    ksort($result);return $result;
}
function slimstat_complete_oracle(string $cell, string $filters): array {
    $state=get_option('slimstat_benchmark_complete');
    if (!$state) { return ['status'=>'NOT_CONFIGURED']; }
    if (empty($state['complete'])) { throw new RuntimeException('Incomplete fixture cannot qualify a capture'); }
    $db=wp_slimstat::$wpdb; $prefix=$GLOBALS['wpdb']->prefix; $stats=$prefix.'slim_stats';
    $range=wp_slimstat_db::$filters_normalized['utime']; $start=(int)$range['start'];$end=(int)$range['end'];
    $filtered=substr($cell,-9)==='-filtered';$scope=$filtered?'browser_type = 0':'1=1';$now=(int)$state['capture_epoch'];
    $capabilities=['forms_report'=>class_exists('SlimStat\\Forms\\Report'), 'forms_store'=>class_exists('SlimStat\\Forms\\Store'),
        'store_overview'=>method_exists('SlimStat\\Ecommerce\\Report','overview')];
    if (in_array(false,$capabilities,true)) {
        // Retain the native rendered census for older artifacts. An absent feature is never a successful oracle.
        return ['status'=>'UNAVAILABLE_NATIVE_CAPABILITY','checks'=>[],'facts'=>['capabilities'=>$capabilities],
            'fixture_sha256'=>hash('sha256',wp_json_encode($state)),'range'=>$range,'columns'=>wp_slimstat_db::$filters_normalized['columns']];
    }
    $checks=[];$facts=[];
    $check=static function(string $name,$expected,$actual)use(&$checks){$checks[$name]=['expected'=>$expected,'actual'=>$actual,'pass'=>$expected===$actual];};
    $query=static function(string $sql)use($db){$rows=$db->get_results($sql,ARRAY_A);if($db->last_error){throw new RuntimeException($db->last_error);}return $rows;};
    $check('tracking_enabled','on',wp_slimstat::$settings['is_tracking']);
    $check('selected_whole_days',0,((int)$range['range']+1)%DAY_IN_SECONDS);
    $check('selected_start_midnight',0,$start%DAY_IN_SECONDS);
    $check('exact_original_plus_supplement_rows',(int)$state['final_rows'],(int)$db->get_var("SELECT COUNT(*) FROM {$stats}"));
    $check('no_future_observations',0,(int)$db->get_var("SELECT COUNT(*) FROM {$stats} WHERE dt > {$now} OR dt_out > {$now}"));
    $check('canonical_120_manifest_unchanged',$state['canonical_orders_sha256'],hash('sha256',wp_json_encode(get_option('slimstat_benchmark_orders'))));
    $forms=['loaded'=>0,'seen'=>0,'started'=>0,'submitted'=>0,'invalid'=>0,'spam'=>0,'failed'=>0,'converted'=>0,'completed_starts'=>0,'timed'=>0,'duration'=>0];
    $journey=array_fill_keys(['visits','buyers','products','carts','checkouts','completed'],0);
    $eligible=[];
    foreach ($state['observations'] as $visit) {
        if ($visit['dt']<$start || $visit['dt']>$end || ($filtered && $visit['browser_type']!==0)) { continue; }
        $eligible[]=$visit;
        $entry=$query('SELECT visit_id,dt,browser_type,notes FROM '.$stats.' WHERE id='.(int)$visit['entry'])[0]??[];
        $check('entry_visit_'.$visit['visit'],(int)$visit['visit'],(int)($entry['visit_id']??0));
        $check('entry_time_'.$visit['visit'],(int)$visit['dt'],(int)($entry['dt']??0));
        $check('entry_device_'.$visit['visit'],(int)$visit['browser_type'],(int)($entry['browser_type']??-1));
        $check('entry_eligible_'.$visit['visit'],true,strpos($entry['notes']??'','[ec:eligible]')!==false);
        $check('entry_product_'.$visit['visit'],$visit['kind']!=='seen-only',strpos($entry['notes']??'','[ec:product]')!==false);
        if ($visit['kind']!=='seen-only') {
            $events=$prefix.'slim_events';
            $check('cart_membership_'.$visit['visit'],1,(int)$db->get_var($db->prepare("SELECT COUNT(*) FROM {$events} WHERE id=%d AND dt=%d AND notes='[ec:cart]'",$visit['entry'],$visit['cart_at'])));
        }
        if ($visit['kind']==='buyer') {
            $checkout=$query('SELECT visit_id,dt,notes FROM '.$stats.' WHERE id='.(int)$visit['checkout'])[0]??[];
            $check('checkout_membership_'.$visit['visit'],true,(int)($checkout['visit_id']??0)===$visit['visit'] && (int)($checkout['dt']??0)===$visit['checkout_at'] && strpos($checkout['notes']??'','[ec:checkout]')!==false);
            $order=array_values(array_filter($state['orders'],static fn($order)=>$order['order_id']===$visit['order_id']));
            $check('purchase_membership_'.$visit['visit'],true,count($order)===1 && $order[0]['stat_id']===$visit['entry'] && $order[0]['dt']===$visit['purchase_at']);
        }
        ++$forms['loaded'];++$forms['seen'];++$journey['visits'];
        if ($visit['kind']!=='seen-only') { ++$forms['started'];++$journey['products'];++$journey['carts']; }
        if ($visit['kind']==='buyer') {
            foreach (['submitted','converted','completed_starts','timed'] as $k) { ++$forms[$k]; }
            $forms['duration']+=60;
            foreach (['buyers','checkouts','completed'] as $k) { ++$journey[$k]; }
            $check('ordered_journey_'.$visit['visit'],true,$visit['dt']<$visit['cart_at'] && $visit['cart_at']<$visit['checkout_at'] && $visit['checkout_at']<$visit['purchase_at']);
        }
    }
    $formData=\SlimStat\Forms\Report::load();
    $check('native_forms_ready',true,\SlimStat\Forms\Store::ready());
    $check('native_forms_provider_active',true,isset(\SlimStat\Forms\Registry::active()['mw']));
    $check('native_form_population',1,count($formData['forms']));
    foreach ($forms as $metric=>$expected) { $check('forms_'.$metric,$expected,(int)($formData['forms'][0][$metric]??-1)); }
    $facts['forms']=$formData;
    $store=(new \SlimStat\Ecommerce\Report())->overview([],true)->data();
    foreach ($journey as $metric=>$expected) { $check('store_journey_'.$metric,$expected,(int)($store['journey'][$metric]??-1)); }
    $check('store_pending_groups',[],array_keys(array_filter($store['group_pending']??[])));
    $check('store_group_errors',[],array_keys(array_filter($store['group_errors']??[])));
    foreach (['country','returning','category','campaign','device','customer','landing','coupon'] as $dimension) {
        $check('store_subsection_'.$dimension,true,array_key_exists($dimension,$store['groups']));
    }
    $orders=array_merge($state['canonical_orders']['orders'],$state['orders']);$count=0;$cents=0;$categoryCents=[];$categoryLabels=[];
    foreach ($orders as $order) {
        if ($order['dt']<$start || $order['dt']>$end) { continue; }
        $device=(int)$db->get_var($db->prepare("SELECT browser_type FROM {$stats} WHERE id=%d",$order['stat_id']));
        if ($filtered && $device!==0) { continue; }
        ++$count;$cents+=(int)$order['cents'];
        foreach (wc_get_product_term_ids($order['product_id'],'product_cat') as $termId) {
            $term=get_term($termId,'product_cat');
            if (!$term || is_wp_error($term)) { throw new RuntimeException('Canonical product category missing'); }
            $categoryCents[$termId]=($categoryCents[$termId]??0)+(int)$order['cents'];
            $categoryLabels[$termId]=$term->name;
        }
    }
    $check('native_order_count',$count,(int)$store['current']['orders']);
    $check('native_order_net_cents',$cents,(int)round($store['current']['net']*100));
    $actualCategories=[];$expectedLabels=[];
    foreach ($store['groups']['category'] as $row) { $actualCategories[(int)$row['dimension']]=(int)round($row['net']*100); }
    ksort($categoryCents);ksort($actualCategories);
    $check('native_category_net_cents',$categoryCents,$actualCategories);
    foreach ($categoryCents as $id=>$net) { $expectedLabels[$categoryLabels[$id]]=$net; }
    if (count($expectedLabels)!==count($categoryCents) || count($categoryCents)>5) { throw new RuntimeException('Category label/top-five fixture is ambiguous'); }
    $facts['category']=['expected_cents_by_label'=>$expectedLabels,'semantics'=>'Each product category receives its item net; multi-category totals intentionally overlap.'];
    $facts['store']=$store;
    // Acquisition oracle uses declared synthetic tags, then independently verifies persisted fields.
    $campaigns=[];
    foreach ($eligible as $visit) { $campaign='complete-'.$visit['period'];$campaigns[$campaign]=($campaigns[$campaign]??0)+1; }
    foreach ($campaigns as $campaign=>$expected) {
        $n=(int)$db->get_var($db->prepare("SELECT COUNT(*) FROM {$stats} WHERE dt BETWEEN %d AND %d AND {$scope} AND utm_campaign=%s AND traffic_channel='email' AND traffic_source='benchmark'",$start,$end,$campaign));
        $check('acquisition_'.$campaign,$expected,$n);
    }
    $facts['legacy_unassigned']=(int)$db->get_var("SELECT COUNT(*) FROM {$stats} WHERE id<=1000000 AND dt BETWEEN {$start} AND {$end} AND {$scope} AND COALESCE(traffic_channel,'')='' ");
    $facts['campaign_expected']=$campaigns;
    // Live scope is current eligible activity, independently of historical UI filters.
    $threshold=(int)floor($now/60)*60-29*60;
    $humans="browser_type IN (0,2) AND visit_id>0 AND (dt>={$threshold} OR (dt<{$threshold} AND dt_out>={$threshold}))";
    $liveExpected=$query("SELECT COUNT(DISTINCT visit_id) users,COUNT(DISTINCT NULLIF(resource,'')) pages,COUNT(DISTINCT CASE WHEN country REGEXP '^[a-zA-Z]{2}$' AND LOWER(country)<>'xx' THEN LOWER(country) END) countries FROM {$stats} WHERE {$humans}")[0];
    $live=(new \SlimStat\Reports\Types\Analytics\LiveAnalyticsReport())->get_all_live_counts();
    foreach (['users','pages','countries'] as $metric) { $check('live_'.$metric,(int)$liveExpected[$metric],(int)$live[$metric]); }
    $facts['live']=['expected'=>$liveExpected,'actual'=>$live,'cutoff'=>$threshold,'scope'=>'Current human visit activity, independent of selected historical cells'];
    $facts['explicit_empty_oracles']=['internal_search'=>(int)$db->get_var("SELECT COUNT(*) FROM {$stats} WHERE dt BETWEEN {$start} AND {$end} AND {$scope} AND content_type='search' AND COALESCE(searchterms,'')<>''"),
        'bots'=>(int)$db->get_var("SELECT COUNT(*) FROM {$stats} WHERE dt BETWEEN {$start} AND {$end} AND {$scope} AND browser_type=1")];
    $boundary=$state['outbound_boundary'];
    $stored=$query('SELECT dt,dt_out FROM '.$stats.' WHERE id='.(int)$boundary['id'])[0];
    $check('outbound_boundary_parent',(int)$boundary['parent_dt'],(int)$stored['dt']);
    $check('outbound_boundary_display',(int)$boundary['display_dt_out'],(int)$stored['dt_out']);
    $facts['outbound_temporal_contract']=$boundary+['selected_by_parent_dt'=>$boundary['parent_dt']>=$start && $boundary['parent_dt']<=$end];
    // Explicit native Query scope is the independent consumer oracle for the old Digest wiring defect.
    $bound=$filtered?'t1.browser_type = 0':'1=1';
    $ranked=array_slice(\SlimStat\Heatmap\Query::pages($start,$end,'',$bound),0,10);
    $raw=\WpSlimstatPro\Heatmap\Digest::raw();$expectedRaw=[];
    foreach ($ranked as $page) {
        $dead=0;$rage=0;$depth=[];
        foreach ($state['heatmap'] as $capture) {
            if ($capture['page']===$page['page'] && $capture['dt']>=$start && $capture['dt']<=$end && (!$filtered || $capture['browser_type']===0)) {
                $dead+=$capture['dead'];$rage+=$capture['rage'];$depth[]=$capture['scroll'];
            }
        }
        $check('heatmap_measured_'.$page['page'],true,count($depth)>0);
        $check('heatmap_dead_'.$page['page'],$dead,(int)$page['dead']);
        $check('heatmap_rage_'.$page['page'],$rage,(int)$page['rage']);
        $check('heatmap_scroll_'.$page['page'],(int)round(array_sum($depth)/max(1,count($depth))),(int)$page['scroll']);
        $insight=\WpSlimstatPro\Heatmap\Digest::insight($page);
        $check('heatmap_insight_rule_'.$page['page'],true,$rage>0?strpos($insight,'rage')!==false:($dead>0?strpos($insight,'click')!==false:($page['scroll']<50?strpos($insight,'higher')!==false:$insight==='')));
        $expectedRaw[]=['resource'=>$page['page'],'addon_hm_clicks'=>$page['clicks'],'addon_hm_pageviews'=>$page['pageviews'],
            'addon_hm_dead'=>$page['dead'],'addon_hm_rage'=>$page['rage'],'addon_hm_scroll'=>$page['scroll'],'addon_hm_insight'=>$insight];
    }
    $check('heatmap_digest_bound_scope',$expectedRaw,$raw);
    $shortcode=\SlimStat\Shortcodes\Shortcode::render(['f'=>'widget','w'=>'slim_heatmap_01'],$filters);
    $check('heatmap_native_shortcode_scope',\SlimStat\Shortcodes\Shortcode::table($expectedRaw),$shortcode);
    $columns=array_keys($expectedRaw[0]??[]);
    $email=\WpSlimstatPro\Addon\Addons\EmailReportsAddon::get_report_output($raw,$columns,'Heatmap',true);
    $expectedEmail=\WpSlimstatPro\Addon\Addons\EmailReportsAddon::get_report_output($expectedRaw,$columns,'Heatmap',true);
    $check('heatmap_native_email_renderer_scope',$expectedEmail,$email);
    $facts['heatmap']=['explicit_bound_native_query'=>$ranked,'actual_digest'=>$raw,'actual_shortcode'=>$shortcode,'actual_email'=>$email,
        'email_contract'=>'Actual filtered raw callback plus native email renderer; no mail delivery invoked.'];
    return ['status'=>count(array_filter($checks,static fn($x)=>!$x['pass']))?'FAIL':'PASS','checks'=>$checks,'facts'=>$facts,
        'fixture_sha256'=>hash('sha256',wp_json_encode($state)),'range'=>$range,'columns'=>wp_slimstat_db::$filters_normalized['columns']];
}
