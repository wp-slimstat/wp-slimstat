<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included by a report/admin rendering method; these are local template variables, not plugin globals.
/** Revenue-first dashboard; calculations live in Ecommerce\Report. @license GPL-2.0-or-later */
if (!defined('ABSPATH')) { exit; }
use SlimStat\Ecommerce\Integration;
use SlimStat\Ecommerce\Report;

$available = $available ?? false;
$data = $data ?? null;
$error = $error ?? '';
$state = $state ?? [];

/** Omit both actions and spacing when the shared privacy gate denies this view. */
$ai = static function (string $view, string $title): void {
    if (!is_admin()) { return; }
    $html = \SlimStat\Reports\AiPromptButton::html('slim_p10_01', ['title' => $title], wp_slimstat_db::$filters_normalized['columns'] ?? [], wp_slimstat::pro_is_installed());
    if ('' === $html) { return; }
    $label = 'summary' === $view ? __('Ask AI about this page', 'wp-slimstat') : $title;
    echo '<div class="ss-ec-ai" role="group" aria-label="' . esc_attr($label) . '" data-ec-view="' . esc_attr($view) . '">';
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Shared action renderer escapes attributes and labels.
    echo $html;
    echo '</div>';
};

$setup = static function ($label, bool $retry = false, bool $preferences = false) {
	if (!current_user_can('manage_woocommerce') && !current_user_can('manage_options')) { return; }
	?>
	<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
		<input type="hidden" name="action" value="slimstat_ecommerce_setup">
		<?php wp_nonce_field('slimstat_ecommerce_setup'); ?>
		<?php if ($retry) : ?><input type="hidden" name="ecommerce_retry" value="1"><?php endif; ?>
        <?php if ($preferences && current_user_can('manage_options')) : ?>
            <label for="ss-ec-linking"><?php esc_html_e('How should new orders connect to visits?', 'wp-slimstat'); ?></label>
            <select name="ecommerce_linking" id="ss-ec-linking">
                <option value="keep"><?php esc_html_e('Keep my current privacy settings', 'wp-slimstat'); ?></option>
                <option value="on"><?php esc_html_e('Use a session cookie when tracking permits', 'wp-slimstat'); ?></option>
                <option value="off"><?php esc_html_e('Sales only, without visit linking', 'wp-slimstat'); ?></option>
            </select>
            <p class="description"><?php esc_html_e('Linking follows your existing consent controls. Without it, sales work; visit conversion and the purchase journey may be unavailable.', 'wp-slimstat'); ?></p>
        <?php endif; ?>
		<button type="submit" class="button button-primary"><?php echo esc_html($label); ?></button>
	</form>
	<?php
};
?>
<div class="ss-ec" data-ecommerce>
	<div class="ss-ec-heading">
		<div class="ss-ec-refresh-line"><span class="ss-ec-updated"><?php esc_html_e('Updated just now', 'wp-slimstat'); ?></span> · <a href="#" class="refresh" aria-label="<?php esc_attr_e('Refresh Ecommerce reports', 'wp-slimstat'); ?>"><?php esc_html_e('Refresh', 'wp-slimstat'); ?></a></div>
	</div>
	<p class="ss-ec-copy-feedback" role="status" hidden></p>
	<p class="ss-ec-feedback screen-reader-text" role="status" aria-live="polite"></p>
	<?php if (!$available) : ?>
		<div class="ss-ec-state"><span class="dashicons dashicons-cart" aria-hidden="true"></span><h2><?php esc_html_e('Bring your store into focus', 'wp-slimstat'); ?></h2><p><?php esc_html_e('Activate WooCommerce 8.3 or later on 64-bit PHP to connect orders with your SlimStat traffic. Existing traffic reports continue to work.', 'wp-slimstat'); ?></p><?php if (current_user_can('activate_plugins')) : ?><a class="button" href="<?php echo esc_url(admin_url('plugins.php')); ?>"><?php esc_html_e('Manage plugins', 'wp-slimstat'); ?></a><?php endif; ?></div>
	<?php elseif (!Integration::ready() && '' !== $error) : ?>
		<div class="ss-ec-state" role="alert"><h2><?php esc_html_e('Setup did not finish', 'wp-slimstat'); ?></h2><p><?php echo esc_html($error); ?></p><?php $setup(__('Try setup again', 'wp-slimstat')); ?></div>
	<?php elseif ( ! Integration::ready() && ! empty( $state['upgrading'] ) ) : ?>
		<div class="ss-ec-state" role="status"><h2><?php esc_html_e( 'Updating your store reports', 'wp-slimstat' ); ?></h2><p><?php
			/* translators: 1: orders copied so far, 2: orders in total */
			echo esc_html( sprintf( __( '%1$s of %2$s orders are copied. The work goes on in the background; you can leave this page. Orders placed now appear when it is finished.', 'wp-slimstat' ), number_format_i18n( (int) $state['upgrading'][0] ), number_format_i18n( (int) $state['upgrading'][1] ) ) );
		?></p><?php $setup( __( 'Continue now', 'wp-slimstat' ) ); ?></div>
	<?php elseif (!Integration::ready()) : ?>
		<div class="ss-ec-state"><h2><?php echo esc_html(!empty($state['version']) ? __('Update your store reports', 'wp-slimstat') : __('Turn on store analytics', 'wp-slimstat')); ?></h2>
            <ol class="ss-ec-setup-steps"><li><?php esc_html_e('Import recent orders', 'wp-slimstat'); ?></li><li><?php esc_html_e('Choose visit linking', 'wp-slimstat'); ?></li><li><?php esc_html_e('Explore sales, products and customers', 'wp-slimstat'); ?></li></ol>
            <p><?php esc_html_e('The newest 90 days import first; older history follows in the background. Setup stores a reporting copy, including customer country and a WooCommerce customer reference for cohorts. Retention and erasure apply to this copy.', 'wp-slimstat'); ?></p>
            <p class="description"><?php esc_html_e('Adding reporting indexes can take time on a large store. Your WooCommerce orders stay unchanged.', 'wp-slimstat'); ?></p>
            <?php $setup(!empty($state['version']) ? __('Update reports', 'wp-slimstat') : __('Start store reports', 'wp-slimstat'), false, true); ?></div>
	<?php elseif ($error) : ?>
		<div class="ss-ec-state" role="alert"><h2><?php esc_html_e('This report needs attention', 'wp-slimstat'); ?></h2><p><?php echo esc_html($error); ?></p><?php $setup(__('Rebuild reports', 'wp-slimstat')); ?></div>
	<?php elseif (is_array($data)) :
        $pro = wp_slimstat::pro_is_installed();
        $filterNames = Report::filterNames();
        $defaults = array_fill_keys(['orders', 'matched', 'wc_attributed', 'product_net', 'refund'], 0);
        $current = $data['current'] + $defaults; $previous = $data['previous'] + $defaults;
        $journey = $data['journey'] ?? array_fill_keys(['visits', 'buyers', 'products', 'carts', 'checkouts', 'completed'], 0);
        $hasOrders = $pro ? !empty($current['orders']) : !empty($data['has_orders']);
		$currency = $data['currency']; $orders = (int) $current['orders'];
		$coverage = $orders ? 100 * (int) $current['matched'] / $orders : null;
		$rate = Report::purchaseRate((int) $journey['buyers'], (int) $journey['visits']);
		$provisional = Integration::provisional($state); $failed = !empty($state['error']);
		$retained = Integration::retentionStart() <= $data['previous_range'][0];
		$money = static function ($amount) use ($currency) { return wp_kses_post(Report::money($amount, $currency)); };
		$comparisonEligible = $pro ? min((int) $previous['orders'], (int) $current['orders']) >= 20 : !empty($data['comparison_eligible']);
		$delta = static function ($value, $before) use ($retained, $provisional, $comparisonEligible) {
			if (!$retained || $provisional) { return __('Comparison incomplete', 'wp-slimstat'); }
			if (!$comparisonEligible) { return __('Comparison needs 20+ orders in each period', 'wp-slimstat'); }
			if ((float) $before <= 0) { return __('No positive comparison baseline', 'wp-slimstat'); }
			$change = 100 * ((float) $value - (float) $before) / (float) $before;
			return ($change > 0 ? '+' : '') . number_format_i18n($change, 1) . '%';
		};
		$metrics = [
			'net' => [__('Net sales', 'wp-slimstat'), $money($current['net']), $delta($current['net'], $previous['net']), __('Sales after discounts and refunds, excluding tax and shipping.', 'wp-slimstat')],
			'orders' => [__('Orders', 'wp-slimstat'), number_format_i18n($orders), $delta($orders, $previous['orders']), __('Paid and refunded orders, by creation date.', 'wp-slimstat')],
			'aov' => [__('Average order', 'wp-slimstat'), $orders ? $money((float) $current['net'] / $orders) : __('Not available', 'wp-slimstat'), $delta($orders ? (float) $current['net'] / $orders : 0, (int) $previous['orders'] ? (float) $previous['net'] / (int) $previous['orders'] : 0), __('Net sales divided by included orders in each interval.', 'wp-slimstat')],
			'rate' => [__('Conversion rate', 'wp-slimstat'), null === $rate ? __('Not available', 'wp-slimstat') : number_format_i18n($rate, 2) . '%', sprintf(/* translators: 1: buying visit count, 2: eligible visit count. */ _n('%1$s buying visit / %2$s visits', '%1$s buying visits / %2$s visits', $journey['buyers'], 'wp-slimstat'), number_format_i18n($journey['buyers']), number_format_i18n($journey['visits'])), __('Share of measured visits that ended in an order.', 'wp-slimstat')],
		];
		$series = $data['series'];
		foreach (['current', 'previous'] as $period) {
			foreach ($series[$period] as &$point) {
				foreach (array_keys($metrics) as $metric) {
					$value = $point[$metric] ?? null;
                    if (!$pro && 'net' !== $metric) { continue; }
					if (null === $value) { $value = __('No data', 'wp-slimstat'); }
					elseif ('net' === $metric || 'aov' === $metric) { $value = Report::plainMoney($value, $currency); }
					else { $value = 'rate' === $metric ? number_format_i18n($value, 2) . '%' : number_format_i18n($value); }
					$point['formatted'][$metric] = $value;
				}
			}
			unset($point);
		}
		?>
		<div class="ss-ec-toolbar">
            <?php do_action('slimstat_ecommerce_toolbar', $data); ?>
            <?php $ai('summary', __('Store summary', 'wp-slimstat')); ?>
			<span><?php esc_html_e('Order creation date', 'wp-slimstat'); ?></span>
			<details class="ss-ec-currency" data-ec-filter="addon_ecommerce_currency" data-ec-label="<?php echo esc_attr($filterNames[Report::CURRENCY_FILTER][0]); ?>"><summary><?php echo esc_html(sprintf(/* translators: %s: currency code, e.g. USD */ __('Currency: %s', 'wp-slimstat'), $currency . (!empty($data['converted']) ? ' · ' . __('converted', 'wp-slimstat') : ''))); ?></summary><div><?php foreach ($data['currencies'] as $row) : ?><a class="slimstat-filter-link" href="<?php echo esc_url(wp_slimstat_reports::fs_url(Report::CURRENCY_FILTER . ' equals ' . rawurlencode($row['currency']))); ?>" <?php if (empty($data['converted']) && $currency === $row['currency']) { echo 'aria-current="true"'; } ?>><?php echo esc_html($row['currency']); ?></a><?php endforeach; ?><?php if ($pro) : ?><a class="slimstat-filter-link" href="<?php echo esc_url(wp_slimstat_reports::fs_url(Report::CURRENCY_FILTER . ' equals ' . Report::CONVERTED)); ?>" <?php if (!empty($data['converted'])) { echo 'aria-current="true"'; } ?>><?php esc_html_e('All currencies (converted)', 'wp-slimstat'); ?></a><?php endif; ?></div></details>
			<label class="ss-ec-compare"><input type="checkbox" data-compare checked> <?php esc_html_e('Compare previous period', 'wp-slimstat'); ?></label>
			<a href="#ss-ec-definitions" class="noslimstat"><?php esc_html_e('Metric definitions', 'wp-slimstat'); ?></a>
		</div>
		<section class="ss-ec-performance" aria-label="<?php esc_attr_e('Store performance', 'wp-slimstat'); ?>" data-series="<?php echo esc_attr(wp_json_encode($series)); ?>" data-currency="<?php echo esc_attr($currency); ?>">
			<div class="ss-ec-kpis" role="group" aria-label="<?php esc_attr_e('Choose a chart metric', 'wp-slimstat'); ?>">
			<?php foreach ($metrics as $key => [$label, $value, $change, $description]) : $lockedMetric = !$pro && 'net' !== $key; ?>
				<button type="button" class="ss-ec-kpi" data-chart-metric="<?php echo esc_attr($key); ?>" <?php if ($lockedMetric) { echo 'data-pro-locked="true" aria-describedby="ss-ec-unlock"'; } ?> data-description="<?php echo esc_attr($description); ?>" aria-pressed="<?php echo 'net' === $key ? 'true' : 'false'; ?>" aria-controls="ss-ec-chart"><span><?php echo esc_html($label); ?></span><strong data-metric="<?php echo esc_attr($key); ?>"><?php if ($lockedMetric) : ?><span class="ss-ec-pro-label"><?php esc_html_e('Available with Pro', 'wp-slimstat'); ?></span><?php else : echo wp_kses_post($value); endif; ?></strong><?php if ('rate' === $key) : ?><span class="ss-ec-rate-definition"><?php esc_html_e('Visits that ended in an order.', 'wp-slimstat'); ?></span><?php endif; ?><small><?php echo esc_html($lockedMetric ? __('Pro', 'wp-slimstat') : $change); ?></small></button>
			<?php endforeach; ?>
			</div>
            <?php if (!$pro) : ?><div id="ss-ec-unlock" tabindex="-1"><?php wp_slimstat_admin::get_template('pro-adds', ['text' => __('Understand order volume, basket value and purchase rates with Pro.', 'wp-slimstat'), 'action' => __('Unlock Ecommerce insights with Pro', 'wp-slimstat'), 'campaign' => 'ecommerce', 'content' => 'store-overview', 'internal' => true]); ?></div><?php endif; ?>
			<?php
			$notes = [];
			if (!empty($data['converted'])) { $notes[] = sprintf(/* translators: %s: excluded order count. */ __('Historical order rates; %s orders excluded because a rate or its original base currency is unavailable. No live rates are used.', 'wp-slimstat'), number_format_i18n($data['unconverted_orders'])); }
			if ($failed) {
				$reason = !empty($state['failed_reason']) ? $state['failed_reason'] : __('Retry the import.', 'wp-slimstat');
				$notes[] = !empty($state['failed_order']) ? sprintf(/* translators: 1: failed order ID, 2: import failure reason. */ __('Order %1$d could not be imported. %2$s', 'wp-slimstat'), $state['failed_order'], $reason) : __('Some orders could not be imported.', 'wp-slimstat') . ' ' . $reason;
			}
			if ($provisional) { $notes[] = !empty($state['recent_complete']) ? __('Recent orders are ready. Older history is still importing.', 'wp-slimstat') : __('Importing the newest 90 days first. Figures are still filling in.', 'wp-slimstat'); }
			if ($data['filtered']) { $notes[] = sprintf(/* translators: 1: excluded orders, 2: orders without a visit. */ __('This traffic filter leaves out %1$s orders, including %2$s with no recorded visit.', 'wp-slimstat'), number_format_i18n($data['excluded_orders']), number_format_i18n($data['unlinked_orders'])); }
			if ('on' !== (wp_slimstat::$settings['set_tracker_cookie'] ?? 'off')) { $notes[] = __('New orders cannot connect to visits while the tracking cookie is off. Historical links and sales totals still work.', 'wp-slimstat'); }
			elseif ($pro ? null === $rate : empty($data['conversion_available'])) { $notes[] = !empty($data['order_filtered']) ? __('Conversion is not available for customer and order filters. Visits do not carry these order details.', 'wp-slimstat') : __('No visits available to calculate conversion. Consent choices, excluded traffic and imported history can leave gaps.', 'wp-slimstat'); }
			if ($data['range'][0] < Integration::retentionStart()) { $notes[] = sprintf(/* translators: %s: first retained date. */ __('Orders before %s are outside the reporting history.', 'wp-slimstat'), Report::date(get_option('date_format'), Integration::retentionStart())); }
			if (empty($data['converted']) && count($data['currencies']) > 1) { $notes[] = __('Amounts use the selected currency. Other currencies are reported separately.', 'wp-slimstat'); }
			?>
			<?php if ($notes) : ?><details id="ss-ec-quality" class="ss-ec-quality<?php echo $failed || $provisional ? ' is-warning' : ''; ?>">
				<summary><span><?php echo esc_html(array_shift($notes)); ?></span><?php if ($notes) : ?><span class="ss-ec-quality-action"><?php echo esc_html(sprintf(/* translators: %s: number of additional notes. */ _n('%s more note', '%s more notes', count($notes), 'wp-slimstat'), number_format_i18n(count($notes)))); ?></span><?php endif; ?></summary>
				<div class="ss-ec-quality-body"><?php foreach ($notes as $note) : ?><p><?php echo esc_html($note); ?></p><?php endforeach; ?>
				<?php if (current_user_can('manage_options')) : ?><a href="<?php echo esc_url(admin_url('admin.php?page=slimconfig&tab=2')); ?>"><?php esc_html_e('Review privacy and tracking settings', 'wp-slimstat'); ?></a><?php endif; ?>
				<?php if ($failed) { $setup(__('Retry import', 'wp-slimstat'), !empty($state['failed_order']) && empty($state['failed_overflow'])); } ?></div>
			</details><?php endif; ?>
			<figure class="ss-ec-chart" id="ss-ec-chart">
				<figcaption><div><strong data-chart-title><?php esc_html_e('Net sales', 'wp-slimstat'); ?></strong><span class="ss-ec-chart-unit"><?php echo esc_html($currency); ?></span></div><label><span class="screen-reader-text"><?php esc_html_e('Chart interval', 'wp-slimstat'); ?></span><select data-interval><?php foreach (['daily' => __('Daily', 'wp-slimstat'), 'weekly' => __('Weekly', 'wp-slimstat'), 'monthly' => __('Monthly', 'wp-slimstat')] as $key => $label) : ?><option value="<?php echo esc_attr($key); ?>" <?php selected($key, $series['interval']); ?> <?php disabled(('daily' === $key && $data['range'][1] - $data['range'][0] > 366 * DAY_IN_SECONDS) || ('weekly' === $key && $data['range'][1] - $data['range'][0] > 2562 * DAY_IN_SECONDS)); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select></label></figcaption>
                <?php $ai('trend', __('Store performance', 'wp-slimstat')); ?>
				<p class="ss-ec-chart-description" data-chart-description><?php echo esc_html($metrics['net'][3]); ?></p>
				<div class="ss-ec-canvas"><canvas aria-label="<?php esc_attr_e('Selected metric over time. Use the exact values table below for all dates and comparisons.', 'wp-slimstat'); ?>" role="img"></canvas><p data-chart-empty hidden><?php esc_html_e('Not enough observations to draw this trend. Try a wider interval or review tracking coverage.', 'wp-slimstat'); ?></p></div>
				<div class="ss-ec-chart-footer"><span class="ss-ec-legend-current"><?php esc_html_e('Selected period', 'wp-slimstat'); ?></span><span class="ss-ec-legend-previous" data-comparison-content><?php esc_html_e('Previous period', 'wp-slimstat'); ?></span><details class="ss-ec-exact"><summary><?php esc_html_e('View exact values', 'wp-slimstat'); ?></summary><div class="ss-ec-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e('Chart values and comparisons', 'wp-slimstat'); ?>"><table><thead><tr><th scope="col"><?php esc_html_e('Interval (site time)', 'wp-slimstat'); ?></th><th scope="col" data-value-heading><?php esc_html_e('Net sales', 'wp-slimstat'); ?></th><th scope="col" data-comparison-content><?php esc_html_e('Previous interval', 'wp-slimstat'); ?></th><th scope="col" data-comparison-content><?php esc_html_e('Previous value', 'wp-slimstat'); ?></th></tr></thead><tbody data-chart-table><?php foreach ($series['current'] as $index => $point) : ?><tr><th scope="row"><?php echo esc_html($point['label']); ?></th><td><?php echo esc_html($point['formatted']['net']); ?></td><td><?php echo esc_html($series['previous'][$index]['label']); ?></td><td><?php echo esc_html($series['previous'][$index]['formatted']['net']); ?></td></tr><?php endforeach; ?></tbody></table></div></details></div>
				<p class="ss-ec-comparison" data-comparison-content title="<?php echo esc_attr(sprintf(/* translators: 1: previous period start, 2: previous period end, both with the time. */ __('%1$s to %2$s (site time)', 'wp-slimstat'), Report::date('M j, Y H:i', $data['previous_range'][0]), Report::date('M j, Y H:i', $data['previous_range'][1]))); ?>"><?php echo esc_html(sprintf(/* translators: 1: previous period start date, 2: previous period end date. */ __('Compared with the same length of time before (%1$s to %2$s). Points align by elapsed time; partial intervals are labeled.', 'wp-slimstat'), Report::date('M j', $data['previous_range'][0]), Report::date('M j', $data['previous_range'][1]))); ?></p>
			</figure>
		</section>
		<div class="ss-ec-section-heading"><h2><?php esc_html_e('Your store at a glance', 'wp-slimstat'); ?></h2></div>
		<?php if (!$hasOrders) : // One line for the section, not one "No results" per card (audit E2). ?>
		<p class="ss-ec-scope"><?php echo esc_html($provisional ? __('Orders are still importing. Revenue drivers fill in when synchronization completes.', 'wp-slimstat') : __('No included orders for this currency, date range and filters. Choose another currency or period to explore sales.', 'wp-slimstat')); ?></p>
		<?php else : ?>
		<div class="ss-ec-grid">
		<?php
		$titles = ['country' => __('Customer country', 'wp-slimstat'), 'returning' => __('Customers', 'wp-slimstat'), 'category' => __('Categories', 'wp-slimstat'), 'channel' => __('Channels', 'wp-slimstat'), 'source' => __('Sources', 'wp-slimstat'), 'product' => __('Products', 'wp-slimstat'), 'campaign' => __('Campaigns', 'wp-slimstat'), 'landing' => __('Landing pages', 'wp-slimstat'), 'device' => __('Devices', 'wp-slimstat'), 'customer' => __('Customer segments', 'wp-slimstat'), 'coupon' => __('Coupons', 'wp-slimstat')];
		$questions = ['channel' => __('Which channels contribute the most net sales?', 'wp-slimstat'), 'source' => __('Which sources contribute orders and revenue?', 'wp-slimstat'), 'product' => __('Which products contribute the most after refunds?', 'wp-slimstat'), 'campaign' => __('Which tagged campaigns contribute sales?', 'wp-slimstat'), 'landing' => __('Which entry pages are associated with sales?', 'wp-slimstat'), 'device' => __('How do sales differ across tracked devices?', 'wp-slimstat'), 'customer' => __('How do account and guest orders compare?', 'wp-slimstat'), 'coupon' => __('Which coupons account for the most discounts?', 'wp-slimstat')];
		$cards = [__('Where sales come from', 'wp-slimstat') => ['channel', 'source'], __('What sells', 'wp-slimstat') => ['product'], __('Where customers are', 'wp-slimstat') => ['country'], __('New and returning customers', 'wp-slimstat') => ['returning'], __('Categories', 'wp-slimstat') => ['category'], __('Campaigns', 'wp-slimstat') => ['campaign'], __('Devices and checkout', 'wp-slimstat') => ['device', 'customer'], __('Landing pages', 'wp-slimstat') => ['landing'], __('Coupons', 'wp-slimstat') => ['coupon']];
		$cardIndex = 0;
		foreach ($cards as $title => $dimensions) :
			if (2 === $cardIndex++) { echo '</div><details id="ss-ec-more" class="ss-ec-more"><summary>' . esc_html__('More reports', 'wp-slimstat') . '</summary><div class="ss-ec-grid">'; }
			$dimensions = array_values(array_intersect($dimensions, array_keys($data['groups'])));
			if (!$dimensions) { continue; }
			?>
			<section class="ss-ec-card" aria-label="<?php echo esc_attr($title); ?>">
				<div class="ss-ec-card-heading"><h3><?php echo esc_html($title); ?></h3></div>
				<div class="ss-ec-tabs" role="tablist" aria-label="<?php echo esc_attr($title); ?>"<?php echo 1 === count($dimensions) ? ' hidden' : ''; ?>><?php foreach ($dimensions as $index => $dimension) : ?><button type="button" role="tab" id="ss-ec-tab-<?php echo esc_attr($dimension); ?>" aria-controls="ss-ec-panel-<?php echo esc_attr($dimension); ?>" aria-selected="<?php echo 0 === $index ? 'true' : 'false'; ?>" tabindex="<?php echo 0 === $index ? '0' : '-1'; ?>"><?php echo esc_html($titles[$dimension]); ?></button><?php endforeach; ?></div>
				<?php foreach ($dimensions as $index => $dimension) :
					$rows = $data['groups'][$dimension]; $isCoupon = 'coupon' === $dimension;
					$productDetails = 'product' === $dimension && wp_slimstat::pro_is_installed() && apply_filters('slimstat_ecommerce_product_details', false);
					$measure = $isCoupon ? 'discount' : 'net'; $shown = 0;
					$ceiling = $rows ? max(array_map(static function ($row) use ($measure) { return abs((float) $row[$measure]); }, $rows)) : 0;
					?>
					<div class="ss-ec-report" data-ec-filter="addon_ecommerce_<?php echo esc_attr($dimension); ?>" data-ec-label="<?php echo esc_attr($filterNames['addon_ecommerce_' . $dimension][0]); ?>" id="ss-ec-panel-<?php echo esc_attr($dimension); ?>" role="tabpanel" aria-labelledby="ss-ec-tab-<?php echo esc_attr($dimension); ?>" tabindex="0" data-dimension="<?php echo esc_attr($dimension); ?>" data-result-limit="<?php echo esc_attr((string) ($data['group_limits'][$dimension] ?? 1000)); ?>" data-page-size="<?php echo esc_attr((string) max(1, (int) wp_slimstat::$settings['rows_to_show'])); ?>" <?php if ($index) { echo 'hidden'; } ?>>
                        <?php $ai($dimension, $titles[$dimension]); ?>
                        <?php do_action('slimstat_ecommerce_group_actions', $dimension, $data);  // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pro_export_link() escapes its URL and strings. ?>
						<div class="ss-ec-rank-heading"><span><?php echo esc_html($isCoupon ? __('Top by discounts', 'wp-slimstat') : __('Top by net sales', 'wp-slimstat')); ?></span><label><span class="screen-reader-text"><?php esc_html_e('Sort these results', 'wp-slimstat'); ?></span><select data-rank-metric><option value="<?php echo esc_attr($measure); ?>"><?php echo esc_html($isCoupon ? __('Discounts', 'wp-slimstat') : __('Net sales', 'wp-slimstat')); ?></option><?php if ($pro) : ?><option value="orders"><?php esc_html_e('Orders', 'wp-slimstat'); ?></option><?php endif; ?></select><button type="button" class="ss-ec-icon-button" data-sort aria-label="<?php esc_attr_e('Reverse sort order', 'wp-slimstat'); ?>" aria-pressed="false"><span class="dashicons dashicons-arrow-down-alt" aria-hidden="true"></span></button></label></div>
						<?php if (!empty($data['group_pending'][$dimension])) : ?><div class="ss-ec-report-empty"><strong data-pending="<?php esc_attr_e('This report could not load. Refresh to retry.', 'wp-slimstat'); ?>"><?php esc_html_e('Loading…', 'wp-slimstat'); ?></strong></div><?php elseif (!$rows) : ?><div class="ss-ec-report-empty"><strong><?php echo esc_html(!empty($data['group_errors'][$dimension]) ? __('This report could not load. Refresh to retry.', 'wp-slimstat') : __('No results for this view', 'wp-slimstat')); ?></strong><?php if ($data['filtered']) : ?><p><?php esc_html_e('Try a different period or remove a filter to explore more activity.', 'wp-slimstat'); ?></p><?php endif; ?></div><?php else : ?>
						<ol class="ss-ec-rankings" tabindex="0" aria-label="<?php echo esc_attr($titles[$dimension]); ?>">
						<?php foreach ($rows as $rowIndex => $row) : $shown += (float) $row[$measure]; ?>
							<li data-rank-index="<?php echo esc_attr($rowIndex); ?>" data-rank-value="<?php echo esc_attr((string) (float) $row[$measure]); ?>" <?php if ($pro) : ?>data-rank-orders="<?php echo esc_attr($row['orders']); ?>"<?php endif; ?> data-rank-money="<?php echo esc_attr(Report::plainMoney($row[$measure], $currency)); ?>" <?php if ($rowIndex >= 5) { echo 'hidden'; } ?>>
								<span class="ss-ec-rank-bar" style="--ss-ec-share:<?php echo esc_attr((string) ($ceiling ? 100 * abs((float) $row[$measure]) / $ceiling : 0)); ?>%" aria-hidden="true"></span><span class="ss-ec-rank-name"><?php echo esc_html(Report::label($dimension, $row)); ?><small class="ss-ec-rank-both"><?php if ($pro) { echo esc_html(sprintf(/* translators: %s: order count. */ __('Orders: %s', 'wp-slimstat'), number_format_i18n((int) $row['orders']))); if ('product' === $dimension) { echo ' · ' . esc_html(sprintf(/* translators: %s: net unit count. */ __('Net units: %s', 'wp-slimstat'), number_format_i18n((float) $row['quantity'], 2))); } if ('category' === $dimension) { echo ' · ' . esc_html__('Visitor conversion:', 'wp-slimstat') . ' ' . esc_html(null === ($row['rate'] ?? null) ? __('Not available', 'wp-slimstat') : number_format_i18n($row['rate'], 2) . '%'); } if ($productDetails) { echo ' · ' . esc_html__('Item refunds:', 'wp-slimstat') . ' ' . wp_kses_post($money($row['refund'])); } } else { esc_html_e('Orders: Pro', 'wp-slimstat'); } ?></small></span><strong class="ss-ec-rank-value"><?php echo esc_html($isCoupon ? __('Discounts', 'wp-slimstat') : __('Net sales', 'wp-slimstat')) . ': '; echo wp_kses_post($money($row[$measure])); ?></strong>
								<?php if (false !== ($row['can_filter'] ?? true)) : ?><a class="slimstat-filter-link ss-ec-row-filter" href="<?php echo esc_url(wp_slimstat_reports::fs_url('addon_ecommerce_' . $dimension . ('' === (string) $row['dimension'] ? ' is_empty' : ' equals ' . rawurlencode($row['dimension'])))); ?>" aria-label="<?php echo esc_attr(sprintf(/* translators: %s: report row label. */ __('Filter orders by %s', 'wp-slimstat'), Report::label($dimension, $row))); ?>"><span class="dashicons dashicons-filter" aria-hidden="true"></span></a><?php endif; ?>
							</li>
						<?php endforeach; ?>
						</ol>
						<?php endif; ?>
                        <?php if (!$pro) : ?><p class="ss-ec-footnote"><?php esc_html_e('Top two results. Pro includes the full report and export.', 'wp-slimstat'); ?></p><?php endif; ?>
						<?php if ('category' === $dimension) : ?><p class="ss-ec-footnote"><?php esc_html_e('Category sales overlap when products belong to several categories. Conversion measures category visitors who later bought any product.', 'wp-slimstat'); ?></p><?php elseif ('returning' === $dimension) : ?><p class="ss-ec-footnote"><?php esc_html_e('Orders by WooCommerce customer type. Unknown means WooCommerce has not classified the order yet.', 'wp-slimstat'); ?></p><?php endif; ?>
						<nav class="ss-ec-pages" hidden aria-label="<?php esc_attr_e('Report pages', 'wp-slimstat'); ?>"><button type="button" class="button" data-page-step="-1" aria-label="<?php esc_attr_e('Previous', 'wp-slimstat'); ?>">←</button><span data-page-label></span><button type="button" class="button" data-page-step="1" aria-label="<?php esc_attr_e('Next', 'wp-slimstat'); ?>">→</button></nav><div class="ss-ec-report-footer"><?php if ($pro) : ?><button type="button" class="ss-ec-quiet" data-expand aria-expanded="false" aria-controls="ss-ec-detail-<?php echo esc_attr($dimension); ?>"><?php esc_html_e('See all', 'wp-slimstat'); ?><span aria-hidden="true"> ↗</span></button><?php endif; ?><details class="ss-ec-report-info"><summary><?php esc_html_e('About', 'wp-slimstat'); ?></summary><p><?php echo esc_html('product' === $dimension ? __('After item discounts and itemized refunds. Fees and amount-only refunds are unallocated adjustments.', 'wp-slimstat') : ($isCoupon ? __('Applied discounts, not incremental revenue. Orders using multiple coupons appear in multiple rows.', 'wp-slimstat') : ('customer' === $dimension ? __('Guest and registered-account orders; these are not new and returning customer counts.', 'wp-slimstat') : (in_array($dimension, ['landing', 'device'], true) ? __('Based on recorded visits where available, otherwise WooCommerce order details. Missing values stay unknown.', 'wp-slimstat') : __('Retained SlimStat visit attribution where available; otherwise recorded WooCommerce acquisition. Missing data stays unattributed.', 'wp-slimstat'))))); ?></p></details></div>
						<div class="ss-ec-report-detail" id="ss-ec-detail-<?php echo esc_attr($dimension); ?>" hidden>
							<p class="ss-ec-footnote"><?php esc_html_e('Current dates, currency and traffic filters apply. Results are limited to 1,000 groups; narrow your filters if this limit is reached.', 'wp-slimstat'); ?></p>

							<?php if ($pro && !$isCoupon && 'category' !== $dimension) : $total = (float) ('product' === $dimension ? $current['product_net'] : $current['net']); if (abs($total - $shown) > 0.000001) : ?><p class="ss-ec-footnote"><?php esc_html_e('Other results:', 'wp-slimstat'); ?> <?php echo wp_kses_post($money($total - $shown)); ?></p><?php endif; endif; ?>
							<?php if ($pro && 'product' === $dimension) : ?><p class="ss-ec-footnote"><?php esc_html_e('Unallocated adjustments:', 'wp-slimstat'); ?> <?php echo wp_kses_post($money((float) $current['net'] - (float) $current['product_net'])); ?></p><?php endif; ?>
						</div>
					</div>
				<?php endforeach; ?>
			</section>
		<?php endforeach; ?>
		</div>
		<?php endif; ?>
		<?php if (!$hasOrders) : ?><details id="ss-ec-more" class="ss-ec-more"><summary><?php esc_html_e('More reports', 'wp-slimstat'); ?></summary><?php endif; ?>
		<?php do_action('slimstat_ecommerce_more_reports', $data); ?>
		<?php if ($pro) : ?>
		<section class="ss-ec-journey" id="ss-ec-journey"><div class="ss-ec-section-heading"><h2><?php esc_html_e('Purchase journey', 'wp-slimstat'); ?></h2><p><?php echo esc_html(sprintf(/* translators: 1: eligible visit count, 2: start date, 3: end date. */ __('Observed in %1$s eligible visits · %2$s to %3$s', 'wp-slimstat'), number_format_i18n($journey['visits']), Report::date('M j, Y', $data['range'][0]), Report::date('M j, Y', $data['range'][1]))); ?></p></div>
            <?php $ai('journey', __('Purchase journey', 'wp-slimstat')); ?>
			<?php if (!$journey['visits'] || !array_sum([$journey['products'], $journey['carts'], $journey['checkouts'], $journey['buyers']])) : ?>
				<div class="ss-ec-journey-empty"><span class="dashicons dashicons-chart-line" aria-hidden="true"></span><div><h3><?php esc_html_e('Journey data is not available yet', 'wp-slimstat'); ?></h3><p><?php esc_html_e('No shopping steps were observed in eligible tracked visits in this period. Order history cannot reconstruct these steps or prove abandonment.', 'wp-slimstat'); ?></p><a href="<?php echo esc_url(admin_url('admin.php?page=slimconfig')); ?>"><?php esc_html_e('Review tracking settings', 'wp-slimstat'); ?></a></div></div>
			<?php else : $prior = null; ?>
				<ol class="ss-ec-steps"><?php foreach (['products' => __('Viewed a product', 'wp-slimstat'), 'carts' => __('Added to cart', 'wp-slimstat'), 'checkouts' => __('Reached checkout', 'wp-slimstat'), 'completed' => __('Placed an order in this report', 'wp-slimstat')] as $key => $label) : ?><li><span><?php echo esc_html($label); ?></span><strong><?php echo esc_html(number_format_i18n($journey[$key])); ?></strong><meter min="0" max="<?php echo esc_attr((string) max(1, $journey['products'])); ?>" value="<?php echo esc_attr((string) $journey[$key]); ?>" aria-label="<?php echo esc_attr($label); ?>"></meter><small><?php echo esc_html(null === $prior ? __('Observed product visits', 'wp-slimstat') : ($prior ? sprintf(/* translators: %s: percentage of visits that reached this step. */ __('%s%% of previous step', 'wp-slimstat'), number_format_i18n(100 * $journey[$key] / $prior, 1)) : __('No previous-step observations', 'wp-slimstat'))); ?></small></li><?php $prior = $journey[$key]; endforeach; ?></ol>
				<p class="ss-ec-footnote"><?php echo esc_html(sprintf(/* translators: %s: buying visit count. */ _n('In %s visit that ended in a purchase, not all steps were recorded. Visitors may have used express checkout or taken another route, or tracking may have missed a step. This does not mean they abandoned their purchase.', 'In %s visits that ended in a purchase, not all steps were recorded. Visitors may have used express checkout or taken another route, or tracking may have missed a step. This does not mean they abandoned their purchase.', max(0, $journey['buyers'] - $journey['completed']), 'wp-slimstat'), number_format_i18n(max(0, $journey['buyers'] - $journey['completed'])))); ?> <button type="button" class="ss-ec-quiet" data-open-report="product"><?php esc_html_e('Explore products', 'wp-slimstat'); ?></button></p>
			<?php endif; ?>
			<details class="ss-ec-journey-context"><summary><?php esc_html_e('Observation window and coverage', 'wp-slimstat'); ?></summary><p><?php esc_html_e('Steps must occur in order within the same tracked visit and selected window. Journey tracking starts after setup; imported orders do not create historical steps. Counts describe only the observed portion of the period.', 'wp-slimstat'); ?></p></details>
		</section>
		<?php endif; ?>
		<?php if (!$pro) : ?><p><?php esc_html_e('Pro adds campaigns, devices, landing pages, coupons, comparisons and exports.', 'wp-slimstat'); ?></p><?php endif; ?></details>
		<details id="ss-ec-definitions" class="ss-ec-definitions"><summary><?php esc_html_e('How these numbers are worked out', 'wp-slimstat'); ?></summary>
            <?php $basis = $data['reconciliation'] ?? $current; ?>
            <p class="ss-ec-reconciliation"><?php echo esc_html(sprintf(/* translators: 1: discounted order totals, 2: refunds, 3: remaining tax, 4: remaining shipping, 5: net sales, all monetary values. */ __('Order totals %1$s − refunds %2$s − tax %3$s − shipping %4$s = net sales %5$s', 'wp-slimstat'), Report::plainMoney($basis['order_total'], $currency), Report::plainMoney($basis['refund'], $currency), Report::plainMoney($basis['tax'], $currency), Report::plainMoney($basis['shipping'], $currency), Report::plainMoney($basis['net'], $currency))); ?></p><dl>
			<dt><?php esc_html_e('Revenue basis', 'wp-slimstat'); ?></dt><dd><?php esc_html_e('Net sales = discounted order total minus tax and shipping, minus recorded refunds excluding their explicitly refunded tax and shipping. Fees remain included. Refunds revise the original order period, even when refunded later. This is not cash flow or profit.', 'wp-slimstat'); ?></dd>
			<dt><?php esc_html_e('Included orders', 'wp-slimstat'); ?></dt><dd><?php esc_html_e('Standard orders with a status WooCommerce considers paid, plus refunded orders, grouped by creation date in the site timezone. Fully refunded and zero-value orders remain in the order count. Other statuses are excluded. A paid status does not guarantee gateway settlement.', 'wp-slimstat'); ?></dd>
			<dt><?php esc_html_e('Average order value', 'wp-slimstat'); ?></dt><dd><?php esc_html_e('Net sales divided by included orders. Discounts are already in the order total and are never subtracted twice.', 'wp-slimstat'); ?></dd>
			<dt><?php esc_html_e('Purchase rate (tracked visits)', 'wp-slimstat'); ?></dt><dd><?php esc_html_e('Distinct eligible visits associated with an included order created in this window, divided by eligible visits active in the same window. Multiple orders in one visit count once. Shared traffic filters apply to both. Visits have no currency: the numerator uses the selected order currency. This rate does not describe untracked shoppers.', 'wp-slimstat'); ?></dd>
			<dt><?php esc_html_e('Attribution and privacy', 'wp-slimstat'); ?></dt><dd><?php esc_html_e('Existing consented session cookies connect checkout to a retained SlimStat visit. No email/IP matching or cross-device inference. The session entry supplies traffic dimensions; existing WooCommerce order attribution is a fallback. Historical order imports cannot recreate visitor associations. Retention and privacy erasure remove those associations.', 'wp-slimstat'); ?></dd>
			<dt><?php esc_html_e('Freshness and comparisons', 'wp-slimstat'); ?></dt><dd><?php esc_html_e('Background jobs update orders and refunds. Reports cache for up to one minute and invalidate when synchronized. Comparisons use the immediately preceding equal-length window in the site calendar. Current periods end at the current time. Late refunds and status changes can revise previous periods.', 'wp-slimstat'); ?></dd>
		</dl><p><?php esc_html_e('Rebuild the reporting copy after a timezone change or an interrupted import. This does not alter orders or fabricate historical traffic.', 'wp-slimstat'); ?></p><?php $setup(__('Rebuild reports', 'wp-slimstat')); ?></details>
	<?php endif; ?>
</div>
