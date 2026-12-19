<?php
/** New admin placements, with explicitly illustrative examples. @license GPL-2.0-or-later */
/** @var bool $is_pro */
/** @var bool $buyer */
/** @var string $activation */
if (!defined('ABSPATH')) { exit; }
$slimstat_insights = [
    'post-editor' => [
        __('Page insights while you edit', 'wp-slimstat'),
        __('See how this page’s traffic changes over 28 days, without leaving the editor.', 'wp-slimstat'),
        __('Today’s pageviews, the last 28 days, the main source and a link to the full report.', 'wp-slimstat'),
        __('A daily trend, measured time on page and a link to the page’s heatmap.', 'wp-slimstat'),
        __('Current URL only; earlier URLs and query-string variants are excluded. Time on page needs recorded follow-up activity. Heatmaps depend on capture, consent and available data.', 'wp-slimstat'),
        __('Example: daily pageviews', 'wp-slimstat'),
    ],
    'dashboard-home' => [
        __('Live activity on your Dashboard', 'wp-slimstat'),
        __('Watch the last 30 minutes as a live activity chart beside today’s traffic and top pages.', 'wp-slimstat'),
        __('Today’s visits and pageviews, comparison with yesterday, online count and top pages.', 'wp-slimstat'),
        __('A minute-by-minute activity chart directly on Dashboard Home.', 'wp-slimstat'),
        __('Recorded activity is required. The chart shows activity, not what caused a change in traffic.', 'wp-slimstat'),
        __('Example: live activity', 'wp-slimstat'),
    ],
    'order-journey' => [
        __('Insights beside each WooCommerce order', 'wp-slimstat'),
        __('See recorded time to order and continue into deeper store reports.', 'wp-slimstat'),
        __('Up to the first 200 pageviews of the verified checkout visit.', 'wp-slimstat'),
        __('Recorded time to order, pagination through longer checkout visits and a link to Ecommerce reports.', 'wp-slimstat'),
        __('Requires WooCommerce reporting and a verified checkout visit. Other visits are not linked by browser fingerprint. Pro cannot recover missing, deleted or unrecorded history.', 'wp-slimstat'),
        __('Example checkout visit: Product → Basket → Checkout. Recorded time to order: 4 minutes.', 'wp-slimstat'),
    ],
];
?>
<section id="ss-pro-new-insights" class="ss-pro-new-insights" aria-labelledby="ss-pro-new-insights-title">
    <h2 id="ss-pro-new-insights-title"><?php esc_html_e('New in 6.1.5: insights where you work', 'wp-slimstat'); ?></h2>
    <p><?php esc_html_e('Start with useful stats in Free. Pro adds detail to the same panels. Your reports, settings and history carry over.', 'wp-slimstat'); ?></p>
    <nav aria-label="<?php esc_attr_e('New insight features', 'wp-slimstat'); ?>">
        <?php foreach ($slimstat_insights as $slimstat_placement => $slimstat_insight) : ?>
            <a href="#ss-pro-<?php echo esc_attr($slimstat_placement); ?>"><?php echo esc_html($slimstat_insight[0]); ?></a>
        <?php endforeach; ?>
    </nav>
    <?php foreach ($slimstat_insights as $slimstat_placement => [$slimstat_title, $slimstat_benefit, $slimstat_free, $slimstat_pro, $slimstat_note, $slimstat_example]) : ?>
    <section id="ss-pro-<?php echo esc_attr($slimstat_placement); ?>" class="ss-pro-group" aria-labelledby="ss-pro-<?php echo esc_attr($slimstat_placement); ?>-title">
        <div><h3 id="ss-pro-<?php echo esc_attr($slimstat_placement); ?>-title"><?php echo esc_html($slimstat_title); ?></h3><p><?php echo esc_html($slimstat_benefit); ?></p></div>
        <div>
            <p><strong><?php esc_html_e('Free', 'wp-slimstat'); ?>:</strong> <?php echo esc_html($slimstat_free); ?></p>
            <p><strong><?php esc_html_e('Pro', 'wp-slimstat'); ?>:</strong> <?php echo esc_html($slimstat_pro); ?></p>
            <div class="ss-pro-example slimstat-insight">
                <p><strong><?php esc_html_e('Illustrative example, not your data', 'wp-slimstat'); ?></strong></p>
                <?php if ('order-journey' === $slimstat_placement) : ?>
                    <p><?php echo esc_html($slimstat_example); ?></p>
                <?php else : ?>
                    <?php \SlimStat\Services\Admin\InsightPanel::chart([3, 5, 4, 8, 6, 9], array_fill(0, 6, __('Sample interval', 'wp-slimstat')), $slimstat_example); ?>
                    <p class="ss-pro-note"><?php esc_html_e('Six sample intervals shown to illustrate the chart style.', 'wp-slimstat'); ?></p>
                <?php endif; ?>
            </div>
            <p class="ss-pro-note"><?php echo esc_html($slimstat_note); ?></p>
            <div class="ss-pro-actions">
                <?php if ($buyer) : ?>
                    <a class="button button-primary ss-pro-feature-cta" href="<?php echo esc_url(\SlimStat\Utils\ProLinks::fromRequest(true, $slimstat_placement)); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Get Pro for these insights', 'wp-slimstat'); ?><span class="screen-reader-text"> <?php esc_html_e('(opens in a new tab)', 'wp-slimstat'); ?></span></a>
                    <a href="<?php echo esc_url(\SlimStat\Utils\ProLinks::fromRequest()); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('View plans', 'wp-slimstat'); ?><span class="screen-reader-text"> <?php esc_html_e('(opens in a new tab)', 'wp-slimstat'); ?></span></a>
                <?php elseif (!$is_pro) : ?>
                    <?php $slimstat_action = \SlimStat\Services\ProLicense::action() ?: ($activation ? [__('Activate Pro', 'wp-slimstat'), $activation] : []); ?>
                    <?php if ($slimstat_action) : ?><a class="button" href="<?php echo esc_url($slimstat_action[1]); ?>"><?php echo esc_html($slimstat_action[0]); ?></a><?php endif; ?>
                <?php else : ?>
                    <p class="ss-pro-included"><?php esc_html_e('Included in your Pro plan', 'wp-slimstat'); ?></p>
                    <a href="<?php echo esc_url('dashboard-home' === $slimstat_placement ? admin_url('index.php#slimstat_dashboard_insights') : ('post-editor' === $slimstat_placement ? admin_url('edit.php') : admin_url('admin.php?page=slimview7'))); ?>"><?php echo esc_html('dashboard-home' === $slimstat_placement ? __('Open Dashboard', 'wp-slimstat') : ('post-editor' === $slimstat_placement ? __('Choose a post to inspect', 'wp-slimstat') : __('Open Ecommerce', 'wp-slimstat'))); ?></a>
                <?php endif; ?>
            </div>
            <?php if ($buyer) : ?><p class="ss-pro-note"><?php esc_html_e('One-site annual license. Review pricing, renewal terms and taxes at checkout. Keep Free active when installing Pro.', 'wp-slimstat'); ?></p><?php endif; ?>
        </div>
    </section>
    <?php endforeach; ?>
</section>
