<?php
/** @license GPL-2.0-or-later */
namespace SlimStat\Reports;

use SlimStat\Shortcodes\Shortcode;
use SlimStat\Utils\ProLinks;

if (!defined('ABSPATH')) { exit; }

/**
 * "Copy Prompt" (gold copy icon) and "AI Analysis" on the row below a report's title. admin.js builds the prompt from what is on
 * screen (rows, date picker, filter list) and the site's name, tagline and address; it reaches
 * an AI tool only when the user pastes it there. Free for free reports, a Pro link for Pro
 * reports while Pro is inactive.
 */
final class AiPromptButton
{
    /** Filters that narrow a report to one visitor: the shortcode's personal columns and more. */
    private const ONE_VISITOR_FILTERS = [...Shortcode::PERSONAL_COLUMNS, 'visit_id', 'location', 'notes'];

    /** The native reader and clipboard use the same personal-report boundary. */
    public static function eligible(string $reportId, array $report, array $filterColumns): bool
    {
        if ('slim_forms_01' === $reportId && !\SlimStat\Forms\Report::canView()) { return false; }
        $privacyId = in_array($reportId, ['slim_p10_01', 'slim_forms_01'], true) ? '' : $reportId;
        return !empty($report) && !array_intersect(self::ONE_VISITOR_FILTERS, array_keys($filterColumns))
            && !Shortcode::isStaff($privacyId, $report['callback_args'] ?? []);
    }

    /**
     * @param array $report        The report's wp_slimstat_reports::$reports entry.
     * @param array $filterColumns wp_slimstat_db::$filters_normalized['columns'].
     */
    public static function html(string $reportId, array $report, array $filterColumns, bool $pro): string
    {
        // Rows about individual visitors, or a view narrowed to one, stay out of AI tools.
        if (!self::eligible($reportId, $report, $filterColumns)) {
            return '';
        }

        // Dashicons "admin-page" (copy) in the gold of the ✨ beside AI Analysis.
        $label = '<svg class="slimstat-ai-prompt-icon" aria-hidden="true" focusable="false" width="1em" height="1em" viewBox="0 0 20 20" fill="#FFAC33" style="vertical-align:-0.125em"><path d="M6 15V2h10v13H6zm-1 1h8v2H3V5h2v11z"/></svg> ' . esc_html__('Copy Prompt', 'wp-slimstat');
        if (!$pro && in_array($reportId, Shortcode::PRO_REPORTS, true)) {
            // No purchase link for someone who cannot buy.
            return current_user_can('manage_options')
                ? '<a class="slimstat-ai-prompt slimstat-ai-prompt-locked noslimstat" href="' . esc_url(ProLinks::url('ai-prompt', $reportId, true)) . '" title="' . esc_attr__('Copy Prompt with Pro', 'wp-slimstat') . '">' . $label . '</a>'
                : '';
        }

        // Tooltip markup runs words together ("Solid line: current periodDashed line…").
        $about = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags(str_replace('<', ' <', (string) ($report['tooltip'] ?? '')))));
        $help = esc_attr__('Click to copy this report as an AI prompt, then paste it into ChatGPT, Claude, Grok, or any AI tool you use.', 'wp-slimstat');
        $standalone = in_array($reportId, ['slim_p10_01', 'slimheatmap'], true) ? ' button' : '';
        $privacy = 'slimheatmap' === $reportId ? ' data-personal-filters="' . esc_attr(implode(',', self::ONE_VISITOR_FILTERS)) . '"' : '';
        $native = (bool) apply_filters('slimstat_native_ai_available', false);
        // Licensed customers already have this action; avoid repeating an upgrade badge.
        $analyze = esc_attr__('Analyze this report with AI', 'wp-slimstat');
        $analysis = $native || current_user_can('manage_options')
            ? '<button type="button" class="slimstat-ai-analyze noslimstat' . $standalone . '" title="' . $analyze . '" aria-description="' . $analyze . '" data-report="' . esc_attr($reportId) . '"><span aria-hidden="true">✨</span> ' . esc_html__('AI Analysis', 'wp-slimstat') . ($pro ? '' : ' <span class="slimstat-ai-pro-badge">' . esc_html__('Pro', 'wp-slimstat') . '</span>') . '</button>'
            : '';
        return '<button type="button" class="slimstat-ai-prompt noslimstat' . $standalone . '" title="' . $help . '" aria-description="' . $help . '" data-report="' . esc_attr($reportId) . '" data-title="' . esc_attr(wp_strip_all_tags($report['title'] ?? '')) . '" data-about="' . esc_attr($about) . '"' . $privacy . '>' . $label . '</button>' . $analysis;
    }
}
