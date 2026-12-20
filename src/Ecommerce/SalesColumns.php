<?php
/** @license GPL-2.0-or-later */
namespace SlimStat\Ecommerce;

/** Sales beside existing traffic results; absent store access adds no data or query. */
final class SalesColumns
{
    public static function attach(array $rows, array $fields, bool $entryOnly = false): array
    {
        if (!$rows || !is_admin() || !Report::canView() || !Integration::available() || !Integration::ready() || \SlimStat\Utils\NetworkMerge::isMerging()) { return $rows; }
        $visible = array_slice($rows, 0, \wp_slimstat::pro_is_installed() ? 100 : 2);
        $key = static function ($row) use ($fields) { return wp_json_encode(array_map(static function ($field) use ($row) { return (string) ($row[$field] ?? ''); }, $fields)); };
        try {
            $report = new Report(); $context = $report->context();
            $sales = [];
            foreach ($report->trafficRows($fields, $visible, $entryOnly) as $row) { $sales[$key($row)] = $row; }
            foreach ($visible as $index => $row) {
                if (count($row['values'] ?? []) > 1) { $rows[$index]['commerce'] = ['unavailable' => true]; continue; }
                $rows[$index]['commerce'] = ($sales[$key($row)] ?? ['net' => '0', 'orders' => 0, 'rate' => null, 'currency' => $context['currency']]) + ['provisional' => $context['provisional']];
                if (!\wp_slimstat::pro_is_installed()) { unset($rows[$index]['commerce']['orders'], $rows[$index]['commerce']['rate']); }
            }
        } catch (\Throwable $error) { foreach ($visible as $index => $row) { $rows[$index]['commerce'] = ['unavailable' => true]; } }
        return $rows;
    }

    public static function text(array $data): string
    {
        if (!empty($data['unavailable'])) { return __('Store data unavailable', 'wp-slimstat'); }
        $text = sprintf(/* translators: %s: net sales with currency. */ __('Net sales: %s', 'wp-slimstat'), Report::plainMoney($data['net'], $data['currency']));
        if (isset($data['orders'])) {
            $text .= ' · ' . sprintf(/* translators: %s: order count. */ _n('%s order', '%s orders', $data['orders'], 'wp-slimstat'), number_format_i18n($data['orders']));
            $text .= ' · ' . (null === $data['rate'] ? __('Conversion unavailable', 'wp-slimstat') : number_format_i18n($data['rate'], 2) . '%');
        }
        if (!empty($data['provisional'])) { $text .= ' · ' . __('Importing', 'wp-slimstat'); }
        return $text;
    }
}
