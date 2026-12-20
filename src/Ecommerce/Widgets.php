<?php
/** @license GPL-2.0-or-later */
namespace SlimStat\Ecommerce;

/** Native movable report boxes, using the same commerce reader and permissions. */
final class Widgets
{
    public static function register(array $reports): array
    {
        if (!Integration::available() || !Integration::ready()) { return $reports; }
        $reports['slim_p10_store_net'] = self::definition(__('Store net sales', 'wp-slimstat'), 'summary', 'net', ['slimview2']);
        if (\wp_slimstat::pro_is_installed()) {
            foreach (['summary', 'channel', 'product', 'country', 'category', 'returning', 'journey'] as $dimension) {
                $reports['slim_p10_store_' . $dimension] = self::definition(self::dimensions()[$dimension], $dimension, 'net', ['inactive']);
                if ('summary' === $dimension) { $reports['slim_p10_store_' . $dimension]['callback_args']['all_kpis'] = true; }
            }
        }
        return $reports;
    }

    public static function dimensions(): array
    {
        return ['summary' => __('Store performance', 'wp-slimstat'), 'channel' => __('Sales by channel', 'wp-slimstat'),
            'source' => __('Sales by source', 'wp-slimstat'), 'campaign' => __('Sales by campaign', 'wp-slimstat'),
            'product' => __('Sales by product', 'wp-slimstat'), 'category' => __('Sales by category', 'wp-slimstat'),
            'country' => __('Sales by customer country', 'wp-slimstat'), 'returning' => __('New and returning customers', 'wp-slimstat'),
            'landing' => __('Sales by landing page', 'wp-slimstat'), 'device' => __('Sales by device', 'wp-slimstat'),
            'customer' => __('Guest and registered customers', 'wp-slimstat'), 'coupon' => __('Coupon discounts', 'wp-slimstat'),
            'journey' => __('Purchase journey', 'wp-slimstat')];
    }

    public static function metrics(): array
    {
        return ['net' => __('Net sales', 'wp-slimstat'), 'orders' => __('Orders', 'wp-slimstat'),
            'aov' => __('Average order', 'wp-slimstat'), 'refund' => __('Refunds', 'wp-slimstat'),
            'discount' => __('Discounts', 'wp-slimstat'), 'rate' => __('Conversion rate', 'wp-slimstat'), 'quantity' => __('Net units', 'wp-slimstat')];
    }

    /** Only measures with a defined numerator and denominator for this group. */
    public static function supportedMetrics(string $dimension): array
    {
        if ('journey' === $dimension) { return ['net']; }
        if ('coupon' === $dimension) { return ['discount', 'orders']; }
        $metrics = ['net', 'orders', 'aov', 'refund', 'discount'];
        if (in_array($dimension, ['summary', 'product', 'category'], true)) { $metrics[] = 'quantity'; }
        if (in_array($dimension, ['summary', 'channel', 'source', 'campaign', 'landing', 'category'], true)) { $metrics[] = 'rate'; }
        return $metrics;
    }

    public static function definition(string $title, string $dimension, string $metric, array $locations): array
    {
        return ['title' => $title, 'callback' => [self::class, 'render'],
            'callback_args' => ['raw' => [self::class, 'raw'], 'dimension' => $dimension, 'metric' => $metric, 'commerce' => true],
            'classes' => ['normal'], 'locations' => $locations];
    }

    public static function raw(array $args = []): array
    {
        if (empty($args['email']) && !Report::canView()) { return []; }
        if (!Integration::available() || !Integration::ready()) { return []; }
        $dimension = $args['dimension'] ?? 'summary'; $metric = $args['metric'] ?? 'net';
        if (!isset(self::dimensions()[$dimension], self::metrics()[$metric]) || !in_array($metric, self::supportedMetrics($dimension), true)) { return []; }
        if (!\wp_slimstat::pro_is_installed() && ('net' !== $metric || 'summary' !== $dimension)) { return []; }
        $report = new Report();
        if (!empty($args['store_filters']) && is_array($args['store_filters'])) { $report = $report->withFilters($args['store_filters']); }
        if (!empty($args['segment']) && is_array($args['segment']) && count($args['segment']) === 2) {
            $report = $report->segment((string) $args['segment'][0], (string) $args['segment'][1]);
        }
        $context = $report->context();
        if ('summary' === $dimension || 'journey' === $dimension) {
            $data = $report->overview([], 'journey' === $dimension)->data('auto', false);
            if ('journey' === $dimension) {
                $labels = ['visits' => __('Visits', 'wp-slimstat'), 'products' => __('Product views', 'wp-slimstat'), 'carts' => __('Added to cart', 'wp-slimstat'), 'checkouts' => __('Reached checkout', 'wp-slimstat'), 'completed' => __('Purchased after checkout', 'wp-slimstat')];
                $rows = [];
                foreach ($labels as $key => $label) { $rows[] = ['metric' => $label, 'value' => $data['order_filtered'] ? null : number_format_i18n($data['journey'][$key])]; }
                return $rows;
            }
            $current = $data['current'];
            if (!empty($args['all_kpis']) && \wp_slimstat::pro_is_installed()) {
                $values = ['net' => $current['net'], 'orders' => $current['orders'], 'aov' => empty($current['orders']) ? null : (float) $current['net'] / $current['orders'], 'rate' => $data['order_filtered'] ? null : Report::purchaseRate((int) $data['journey']['buyers'], (int) $data['journey']['visits'])];
                $rows = [];
                foreach ($values as $key => $value) { $rows[] = ['metric' => self::metrics()[$key], 'value' => self::value($value, $key, $context['currency'])]; }
                return $rows;
            }
            $value = 'aov' === $metric ? (empty($current['orders']) ? null : (float) $current['net'] / $current['orders']) : ('rate' === $metric ? ($data['order_filtered'] ? null : Report::purchaseRate((int) ($data['journey']['buyers'] ?? 0), (int) ($data['journey']['visits'] ?? 0))) : ($current[$metric] ?? null));
            return [['metric' => self::metrics()[$metric], 'value' => self::value($value, $metric, $context['currency'])]];
        }
        $rows = [];
        foreach ($report->rows($dimension, 5, $metric) as $row) {
            $value = 'aov' === $metric ? (empty($row['orders']) ? null : (float) $row['net'] / $row['orders']) : ($row[$metric] ?? null);
            $rows[] = ['metric' => Report::label($dimension, $row), 'value' => self::value($value, $metric, $context['currency'])];
        }
        return $rows;
    }

    private static function value($value, string $metric, string $currency): ?string
    {
        if (null === $value) { return null; }
        if ('rate' === $metric) { return number_format_i18n($value, 2) . '%'; }
        return in_array($metric, ['orders', 'quantity'], true) ? number_format_i18n($value, 'quantity' === $metric ? 2 : 0) : Report::plainMoney($value, $currency);
    }

    public static function render(array $args = []): void
    {
        if (!Report::canView()) { echo '<p>' . esc_html__('Store reporting permission is required.', 'wp-slimstat') . '</p>'; return; }
        if ('on' === (\wp_slimstat::$settings['async_load'] ?? '') && !wp_doing_ajax() && empty($args['is_widget'])) { return; }
        try {
            $rows = self::raw($args);
            if (!$rows) { echo '<p>' . esc_html__('No store data for this view.', 'wp-slimstat') . '</p>'; }
            foreach ($rows as $row) { echo '<p>' . esc_html($row['metric']) . '<span>' . esc_html($row['value'] ?? __('Not available', 'wp-slimstat')) . '</span></p>'; }
            $state = get_option(Integration::STATE, []);
            if (Integration::provisional($state) || !empty($state['error'])) { echo '<p class="description">' . esc_html__('Synchronization is incomplete. Review the store overview.', 'wp-slimstat') . '</p>'; }
            echo '<p><a href="' . esc_url(admin_url('admin.php?page=slimview7')) . '">' . esc_html__('Open store overview', 'wp-slimstat') . '</a>';
            do_action('slimstat_ecommerce_widget_actions');
            echo '</p>';
        } catch (\Throwable $error) { echo '<p role="alert">' . esc_html__('Store data could not be loaded. Check reporting setup and try again.', 'wp-slimstat') . '</p>'; }
        if (wp_doing_ajax() && !\wp_slimstat_reports::is_batch_rendering()) { wp_die(); }
    }
}
