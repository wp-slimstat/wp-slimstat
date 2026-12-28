<?php

class wp_slimstat_reports
{
    public static $reports      = []; // Structures to store all the information about what screens and reports are available
    private static $free_reports = [];
    private static $batch_rendering = false;
    public static $user_reports = [
        'slimview1' => [],
        'slimview2' => [],
        'slimview3' => [],
        'slimview4' => [],
        'slimview5' => [],
        'slimview6' => [],
        'slimview7' => [],
        'dashboard' => [],
        'inactive'  => [],
    ];
    public static $resource_titles = [];
    private static $resource_titles_dirty = false;
    private static $resource_titles_shutdown_registered = false;
    private static $term_url_map = null;
    public static $last_pageview_dt = null; // empty_state()'s per-request cache; 0 = nothing ever tracked

    /**
     * Initalize class properties
     */
    public static function init(bool $_use_request = true, bool $_load_data = true)
    {
        // Has the class already been initialized?
        if (!empty(self::$reports)) {
            return true;
        }

        // Include and initialize the API to interact with the database
        include_once(__DIR__ . '/wp-slimstat-db.php');
        wp_slimstat_db::init('', $_use_request, $_load_data);

        // Include the localization library
        include_once(plugin_dir_path(dirname(__FILE__, 2)) . 'languages/index.php');

        // Define all the reports
        //
        // Parameters
        // - title : report name
        // - callback : function to use to render the report
        // - callback_args : parameters to pass to the function
        // - classes : determine the look and feel of this report ( tall, large, extralarge, full-width )
        // - locations : where should the report appear ( slimview1, .., slimview4, dashboard )
        // - tooltip : contextual help to be displayed on hover

        $chart_tooltip = '<strong>' . __('Chart Controls', 'wp-slimstat') . '</strong><ul><li>' . __('Use your mouse wheel to zoom in and out', 'wp-slimstat') . '</li><li>' . __('While zooming in, drag the chart to move to a different area', 'wp-slimstat') . '</li></ul>';

        $pageviews_chart_tooltip = '<strong>' . __('Pageviews', 'wp-slimstat') . '</strong><br>'
            . __('Shows how many times your site’s pages have been viewed.', 'wp-slimstat')
            . '<ul style="margin-top: 8px; margin-bottom: 8px;">'
            . '<li>' . __('Solid line: current period', 'wp-slimstat') . '</li>'
            . '<li>' . __('Dashed line: previous period', 'wp-slimstat') . '</li>'
            . '<li>' . __('Tap “Pageviews” or “Unique IPs” to toggle each line.', 'wp-slimstat') . '</li>'
            . '<li>' . __('Use the dropdown (Hourly, Daily, Weekly, Monthly, Yearly) to adjust the chart’s interval.', 'wp-slimstat') . '</li>'
            . '</ul>';

        $human_visits_chart_tooltip = '<strong>' . __('Human Visits', 'wp-slimstat') . '</strong><br>'
            . __('Track the number of real human visitors.', 'wp-slimstat')
            . '<ul style="margin-top: 8px; margin-bottom: 8px;">'
            . '<li>' . __('Solid line: current period', 'wp-slimstat') . '</li>'
            . '<li>' . __('Dashed line: previous period', 'wp-slimstat') . '</li>'
            . '<li>' . __('Tap “Visits” or “Unique IPs” to toggle each line.', 'wp-slimstat') . '</li>'
            . '<li>' . __('Use the dropdown (Hourly, Daily, Weekly, Monthly, Yearly) to adjust the chart’s interval.', 'wp-slimstat') . '</li>'
            . '</ul>';

        $pages_with_outbound_links_chart_tooltip = '<strong>' . __('Pages with Outbound Links', 'wp-slimstat') . '</strong><br>'
            . __('Track how often visitors click outbound links on your site.', 'wp-slimstat')
            . '<ul style="margin-top: 8px; margin-bottom: 8px;">'
            . '<li>' . __('Solid line: current period', 'wp-slimstat') . '</li>'
            . '<li>' . __('Dashed line: previous period', 'wp-slimstat') . '</li>'
            . '<li>' . __('Tap “Outbound Links” or “Unique Outbound” to toggle each line.', 'wp-slimstat') . '</li>'
            . '<li>' . __('Use the dropdown (Hourly, Daily, Weekly, Monthly, Yearly) to adjust the chart’s interval.', 'wp-slimstat') . '</li>'
            . '</ul>';

        $search_terms_chart_tooltip = '<strong>' . __('Search Terms', 'wp-slimstat') . '</strong><br>'
            . __('See how many times users find your site via search engines.', 'wp-slimstat')
            . '<ul style="margin-top: 8px; margin-bottom: 8px;">'
            . '<li>' . __('Solid line: current period', 'wp-slimstat') . '</li>'
            . '<li>' . __('Dashed line: previous period', 'wp-slimstat') . '</li>'
            . '<li>' . __('Tap “Search Terms” or “Unique Terms” to toggle each line.', 'wp-slimstat') . '</li>'
            . '<li>' . __('Use the dropdown (Hourly, Daily, Weekly, Monthly, Yearly) to adjust the chart’s interval.', 'wp-slimstat') . '</li>'
            . '</ul>';

        $traffic_sources_chart_tooltip = '<strong>' . __('Traffic Sources', 'wp-slimstat') . '</strong><br>'
            . __('Compare unique referring URLs and IP addresses.', 'wp-slimstat')
            . '<ul style="margin-top: 8px; margin-bottom: 8px;">'
            . '<li>' . __('Solid line: current period', 'wp-slimstat') . '</li>'
            . '<li>' . __('Dashed line: previous period', 'wp-slimstat') . '</li>'
            . '<li>' . __('Tap “Referring URLs” or “Unique IPs” to toggle each line.', 'wp-slimstat') . '</li>'
            . '<li>' . __('Use the dropdown (Hourly, Daily, Weekly, Monthly, Yearly) to adjust the chart’s interval.', 'wp-slimstat') . '</li>'
            . '</ul>';

        $users_chart_tooltip = '<strong>' . __('Users', 'wp-slimstat') . '</strong><br>'
            . __('See how many users come to your site.', 'wp-slimstat')
            . '<ul style="margin-top: 8px; margin-bottom: 8px;">'
            . '<li>' . __('Solid line: current period', 'wp-slimstat') . '</li>'
            . '<li>' . __('Dashed line: previous period', 'wp-slimstat') . '</li>'
            . '<li>' . __('Tap “Users” or “Unique Users” to toggle each line.', 'wp-slimstat') . '</li>'
            . '<li>' . __('Use the dropdown (Hourly, Daily, Weekly, Monthly, Yearly) to adjust the chart’s interval.', 'wp-slimstat') . '</li>'
            . '</ul>';

        self::$reports = [
            'slim_p7_02' => [
                'title'         => __('Access Log', 'wp-slimstat'),
                'callback'      => [self::class, 'show_access_log'],
                'callback_args' => [
                    'type'    => 'recent',
                    'columns' => '*',
                    'raw'     => ['wp_slimstat_db', 'get_recent'],
                ],
                'classes'   => ['full-width', 'tall'],
                'locations' => ['slimview1', 'dashboard'],
                'tooltip'   => __('Color codes', 'wp-slimstat') . '</strong><p><span class="little-color-box is-search-engine"></span> ' . __('From search result page', 'wp-slimstat') . '</p><p><span class="little-color-box is-known-visitor"></span> ' . __('Has left comments', 'wp-slimstat') . '</p><p><span class="little-color-box is-known-user"></span> ' . __('WordPress user', 'wp-slimstat') . '</p><p><span class="little-color-box is-direct"></span> ' . __('Other human', 'wp-slimstat') . '</p><p><span class="little-color-box"></span> ' . __('Bot or crawler', 'wp-slimstat') . '</p>',
            ],

            'slim_p1_01' => [
                'title'         => __('Pageviews', 'wp-slimstat'),
                'callback'      => [self::class, 'show_chart'],
                'callback_args' => [
                    'id'         => 'slim_p1_01',
                    'chart_data' => [
                        'data1' => 'COUNT( id )',
                        'data2' => 'COUNT( DISTINCT ip )',
                    ],
                    'chart_labels' => [
                        __('Pageviews', 'wp-slimstat'),
                        (('on' == (wp_slimstat::$settings['hash_ip'] ?? 'off')) ? __('Unique Visitors', 'wp-slimstat') : __('Unique IPs', 'wp-slimstat')),
                    ],
                ],
                'classes'   => ['extralarge', 'chart'],
                'locations' => ['slimview2', 'dashboard'],
                'tooltip'   => $pageviews_chart_tooltip,
            ],
            'slim_p1_03' => [
                'title'         => __('At a Glance', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'raw' => ['wp_slimstat_db', 'get_overview_summary'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview2', 'dashboard'],
            ],
            'slim_p1_04' => [
                'title'         => __('Visitors online (last 5 min)', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'             => 'top',
                    'columns'          => 'ip',
                    'where'            => '(dt_out > ' . (wp_slimstat::now() - 300) . ') OR (dt > ' . (wp_slimstat::now() - 300) . ')',
                    'order_by'         => 'MAX(dt) DESC',
                    'more_select'      => 'MAX(dt) AS dt',
                    'use_date_filters' => false,
                    'raw'              => ['wp_slimstat_db', 'get_top'],
                    'empty_title'      => __('No visitors in the last 5 minutes.', 'wp-slimstat'),
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview2', 'dashboard'],
            ],
            'slim_p1_06' => [
                'title'         => __('Recent Search Terms', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'         => 'recent',
                    'columns'      => 'searchterms',
                    'where'        => "searchterms <> '_' AND searchterms <> '' AND searchterms IS NOT NULL",
                    'more_columns' => 'referer, resource',
                    'raw'          => ['wp_slimstat_db', 'get_recent'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview2', 'slimview5'],
                'tooltip'   => __('Keywords used by your visitors to find your website on a search engine.', 'wp-slimstat'),
            ],
            'slim_p1_08' => [
                'title'         => __('Top Web Pages', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'resource',
                    'raw'     => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview2', 'dashboard'],
                'tooltip'   => __('Here a "page" is not just a WordPress page type, but any webpage on your site, including posts, products, categories, and any other custom post type. For example, you can set the corresponding filter where Resource Content Type equals cpt:you_cpt_slug_here to get top web pages for a specific custom post type you have.', 'wp-slimstat'),
            ],
            'slim_p1_10' => [
                'title'         => __('Top Referring Domains', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'         => 'top',
                    'columns'      => "REPLACE( SUBSTRING_INDEX( ( SUBSTRING_INDEX( ( SUBSTRING_INDEX( referer, '://', -1 ) ), '/', 1 ) ), '.', -5 ), 'www.', '' )",
                    'as_column'    => 'referer',
                    'filter_op'    => 'contains',
                    'where'        => 'referer NOT LIKE %s',
                    'where_params' => ['%' . str_replace('www.', '', wp_parse_url(home_url(), PHP_URL_HOST)) . '%'],
                    'raw'          => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview2', 'slimview5', 'dashboard'],
            ],
            'slim_p1_11' => [
                'title'         => __('Top Known Visitors', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'username',
                    'where'   => "username IS NOT NULL AND username <> ''",
                    'raw'     => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview2', 'dashboard'],
            ],
            'slim_p1_12' => [
                'title'         => __('Top Search Terms', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'searchterms',
                    'where'   => "searchterms <> '_' AND searchterms <> '' AND searchterms IS NOT NULL",
                    'empty_title' => __('No search terms in this date range.', 'wp-slimstat'),
                    'empty_hint' => __('Only pageviews with a recorded search term appear here. Dashed chart lines show the previous period.', 'wp-slimstat'),
                    'raw'     => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview2', 'slimview4', 'slimview5', 'dashboard'],
            ],
            'slim_p1_13' => [
                'title'         => __('Top Countries', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'country',
                    'raw'     => ['wp_slimstat_db', 'get_top'],
                ],
                'classes' => ['normal'],
                // 'color'         => '#fff7ed',
                'locations' => ['slimview2', 'slimview3', 'slimview5', 'dashboard'],
                'tooltip'   => __('You can configure SlimStat to not track specific Countries by setting the corresponding filter in SlimStat > Settings > Exclusions.', 'wp-slimstat'),
            ],
            'slim_p1_15' => [
                'title'         => __('Rankings', 'wp-slimstat'),
                'callback'      => [self::class, 'show_rankings'],
                'callback_args' => [
                    'id' => 'slim_p1_15',
                ],
                'classes'   => ['normal'],
                'locations' => ['inactive'],
                'tooltip'   => __("SlimStat retrieves live information from Alexa, Facebook and Mozscape, to measures your site's rankings. Values are updated every 12 hours. Please enter your personal access ID in the settings to access your personalized Mozscape data.", 'wp-slimstat'),
            ],
            'slim_p1_17' => [
                'title'         => __('Top Language Families', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'      => 'top',
                    'columns'   => 'SUBSTRING( language, 1, 2 )',
                    'as_column' => 'language',
                    'filter_op' => 'contains',
                    'raw'       => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['inactive'],
            ],
            'slim_p1_18' => [
                'title'         => __('Logged-in users online (last 5 min)', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'username',
                    // Group OR conditions explicitly to help MySQL use indexes effectively
                    // AND filter excludes anonymous/empty usernames from the deduplication
                    'where'            => '((dt_out > ' . (wp_slimstat::now() - 300) . ') OR (dt > ' . (wp_slimstat::now() - 300) . ")) AND username <> '' AND username IS NOT NULL",
                    'use_date_filters' => false,
                    'raw'              => ['wp_slimstat_db', 'get_top'],
                    'empty_title'      => __('No logged-in users in the last 5 minutes.', 'wp-slimstat'),
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview2', 'dashboard'],
                'tooltip'   => __('When visitors leave a comment on your blog, WordPress assigns them a cookie. SlimStat leverages this information to identify returning visitors. Please note that visitors also include registered users.', 'wp-slimstat'),
            ],
            'slim_p1_19_01' => [
                'title'         => __('Search Terms', 'wp-slimstat'),
                'callback'      => [self::class, 'show_chart'],
                'callback_args' => [
                    'id'         => 'slim_p1_19_01',
                    'chart_data' => [
                        'data1' => 'COUNT( searchterms )',
                        'data2' => 'COUNT( DISTINCT searchterms )',
                        'where' => "searchterms <> '_' AND searchterms IS NOT NULL AND searchterms <> ''",
                    ],
                    'chart_labels' => [
                        __('Search Terms', 'wp-slimstat'),
                        __('Unique Terms', 'wp-slimstat'),
                    ],
                ],
                'classes'   => ['extralarge', 'chart'],
                'locations' => ['slimview2'],
                'tooltip'   => $search_terms_chart_tooltip,
            ],

            'slim_p2_01' => [
                'title'         => __('Human Visits', 'wp-slimstat'),
                'callback'      => [self::class, 'show_chart'],
                'callback_args' => [
                    'id'         => 'slim_p2_01',
                    'chart_data' => [
                        'data1' => 'COUNT( DISTINCT visit_id )',
                        'data2' => 'COUNT( DISTINCT ip )',
                        'where' => '(visit_id > 0 AND browser_type <> 1)',
                    ],
                    'chart_labels' => [
                        __('Visits', 'wp-slimstat'),
                        __('Unique IPs', 'wp-slimstat'),
                    ],
                ],
                'classes'   => ['extralarge', 'chart'],
                'locations' => ['slimview3'],
                'tooltip'   => $human_visits_chart_tooltip,
            ],
            'slim_p2_02' => [
                'title'         => __('Audience Overview', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'raw' => ['wp_slimstat_db', 'get_visitors_summary'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview3', 'dashboard'],
                'tooltip'   => __('Where not otherwise specified, the metrics in this report are referred to human visitors.', 'wp-slimstat'),
            ],
            'slim_p2_03' => [
                'title'         => __('Top Languages', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'language',
                    'raw'     => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview3'],
            ],
            'slim_p2_04' => [
                'title'         => __('Top User Agents', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'browser, browser_version',
                    'raw'     => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview3', 'dashboard'],
                'tooltip'   => __('This report includes all types of clients, both bots and humans.', 'wp-slimstat'),
            ],
            'slim_p2_05' => [
                'title'         => __('Top Service Providers', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'ip',
                    'raw'     => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['extralarge'],
                'locations' => ['inactive'],
                'tooltip'   => __('Internet Service Provider: a company which provides other companies or individuals with access to the Internet. Your DSL or cable internet service is provided to you by your ISP.<br><br>You can ignore specific IP addresses by setting the corresponding filter under Settings > SlimStat > Filters.', 'wp-slimstat'),
            ],
            'slim_p2_06' => [
                'title'         => __('Top Operating Systems', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'platform',
                    'raw'     => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['inactive'],
                'tooltip'   => __('Internet Service Provider: a company which provides other companies or individuals with access to the Internet. Your DSL or cable internet service is provided to you by your ISP.<br><br>You can ignore specific IP addresses by setting the corresponding filter under Settings > SlimStat > Filters.', 'wp-slimstat'),
            ],
            'slim_p2_07' => [
                'title'         => __('Top Screen Resolutions', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'screen_width, screen_height',
                    'where'   => 'screen_width <> 0 AND screen_height <> 0',
                    'raw'     => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview3', 'dashboard'],
            ],
            'slim_p2_08' => [
                'title'         => __('Top Viewport Sizes', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'resolution',
                    'raw'     => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['inactive'],
            ],
            'slim_p2_12' => [
                'title'         => __('Visit Duration', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'raw' => ['wp_slimstat_db', 'get_visits_duration'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview3'],
                'tooltip'   => __('Each bucket shows the percentage of human visits in that duration range. The average is estimated from the bucket totals.', 'wp-slimstat'),
            ],
            'slim_p2_13' => [
                'title'         => __('Recent Countries', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'        => 'top',
                    'columns'     => 'country',
                    'order_by'    => 'MAX(dt) DESC',
                    'more_select' => 'MAX(dt) AS dt',
                    'raw'         => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['inactive'],
            ],
            'slim_p2_14' => [
                'title'         => __('Recent Viewport Sizes', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'        => 'top',
                    'columns'     => 'resolution',
                    'order_by'    => 'MAX(dt) DESC',
                    'more_select' => 'MAX(dt) AS dt',
                    'raw'         => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['inactive'],
            ],
            'slim_p2_15' => [
                'title'         => __('Recent Operating Systems', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'        => 'top',
                    'columns'     => 'platform',
                    'order_by'    => 'MAX(dt) DESC',
                    'more_select' => 'MAX(dt) AS dt',
                    'raw'         => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['inactive'],
            ],
            'slim_p2_16' => [
                'title'         => __('Recent Browsers', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'        => 'top',
                    'columns'     => 'browser, browser_version',
                    'order_by'    => 'MAX(dt) DESC',
                    'more_select' => 'MAX(dt) AS dt',
                    'raw'         => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['inactive'],
            ],
            'slim_p2_17' => [
                'title'         => __('Recent Languages', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'        => 'top',
                    'columns'     => 'language',
                    'order_by'    => 'MAX(dt) DESC',
                    'more_select' => 'MAX(dt) AS dt',
                    'raw'         => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['inactive'],
            ],
            'slim_p2_18' => [
                'title'         => __('Top Browser Families', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'browser',
                    'raw'     => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['inactive'],
                'tooltip'   => __('This report shows you what user agent families (no version considered) are popular among your visitors.', 'wp-slimstat'),
            ],
            'slim_p2_19' => [
                'title'         => __('Top OS Families', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'      => 'top',
                    'columns'   => "CONCAT( 'p-', SUBSTRING( platform, 1, 3 ) )",
                    'as_column' => 'platform',
                    'filter_op' => 'contains',
                    'raw'       => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview3'],
                'tooltip'   => __('This report shows you what operating system families (no version considered) are popular among your visitors.', 'wp-slimstat'),
            ],
            'slim_p2_20' => [
                'title'         => __('Recent Users', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'        => 'top',
                    'columns'     => 'username',
                    'where'       => "notes LIKE '%user:%'",
                    'order_by'    => 'MAX(dt) DESC',
                    'more_select' => 'MAX(dt) AS dt',
                    'raw'         => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview3'],
            ],
            'slim_p2_21' => [
                'title'         => __('Top Users', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'username',
                    'where'   => "notes LIKE '%user:%'",
                    'raw'     => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview3', 'dashboard'],
            ],
            'slim_p2_22_01' => [
                'title'         => __('Users', 'wp-slimstat'),
                'callback'      => [self::class, 'show_chart'],
                'callback_args' => [
                    'id'         => 'slim_p2_22_01',
                    'chart_data' => [
                        'data1' => 'COUNT( username )',
                        'data2' => 'COUNT( DISTINCT username )',
                    ],
                    'chart_labels' => [
                        __('Users', 'wp-slimstat'),
                        __('Unique Users', 'wp-slimstat'),
                    ],
                ],
                'classes'   => ['extralarge', 'chart'],
                'locations' => ['slimview3'],
                'tooltip'   => $users_chart_tooltip,
            ],
            'slim_p2_24' => [
                'title'         => __('Top Bots', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'browser, browser_version',
                    'where'   => 'browser_type = 1',
                    'raw'     => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview3'],
            ],
            'slim_p2_25' => [
                'title'         => __('Top Human Browsers', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'browser, browser_version',
                    'where'   => 'browser_type != 1',
                    'raw'     => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview3'],
            ],

            'slim_p3_02' => [
                'title'         => __('Traffic Summary', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'raw' => ['wp_slimstat_db', 'get_traffic_sources_summary'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview5'],
            ],
            'slim_p3_03' => [
                'title' => __('Channels', 'wp-slimstat'),
                'callback' => [\SlimStat\Reports\AcquisitionReport::class, 'render'],
                'callback_args' => ['mode' => 'channels', 'raw' => [\SlimStat\Reports\AcquisitionReport::class, 'rows']],
                'classes' => ['large', 'slimstat-acquisition-box'],
                'locations' => ['slimview5'],
                'tooltip' => __('Pageview sources, classified from campaign tags, referring sites and user agents. AI referrals and automated requests are reported separately.', 'wp-slimstat'),
            ],
            'slim_p3_04' => [
                'title' => __('UTM Campaigns', 'wp-slimstat'),
                'callback' => [\SlimStat\Reports\AcquisitionReport::class, 'render'],
                'callback_args' => ['mode' => 'utm', 'raw' => [\SlimStat\Reports\AcquisitionReport::class, 'rows']],
                'classes' => ['large', 'slimstat-acquisition-box'],
                'locations' => ['slimview5'],
                'tooltip' => __('Compare tagged pageviews by campaign, source and medium. Campaign values are case-sensitive; missing values are shown explicitly.', 'wp-slimstat'),
            ],
            'slim_p3_01' => [
                'title'         => __('Traffic Sources', 'wp-slimstat'),
                'callback'      => [self::class, 'show_chart'],
                'callback_args' => [
                    'id'         => 'slim_p3_01',
                    'chart_data' => [
                        'data1' => 'COUNT( DISTINCT referer )',
                        'data2' => 'COUNT( DISTINCT ip )',
                        'where' => "(referer IS NOT NULL AND referer NOT LIKE '%" . esc_sql($GLOBALS['wpdb']->esc_like(home_url())) . "%')",
                    ],
                    'chart_labels' => [
                        __('Referring URLs', 'wp-slimstat'),
                        __('Unique IPs', 'wp-slimstat'),
                    ],
                ],
                'classes'   => ['extralarge', 'chart'],
                'locations' => ['slimview5'],
                'tooltip'   => $traffic_sources_chart_tooltip,
            ],
            'slim_p4_01' => [
                'title'         => __('Recent Outbound Links', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'        => 'top',
                    'columns'     => 'outbound_resource',
                    'where'       => "outbound_resource IS NOT NULL AND outbound_resource != ''",
                    'order_by'    => 'MAX(dt) DESC',
                    'more_select' => 'MAX(dt) AS dt',
                    'raw'            => ['wp_slimstat_db', 'get_top_outbound'],
                    'sort_outbound'  => 'dt',
                ],
                'classes'   => ['large'],
                'locations' => ['slimview4'],
                'tooltip'   => '',
            ],
            'slim_p4_02' => [
                'title'         => __('Recent Posts', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'        => 'top',
                    'columns'     => "TRIM( TRAILING '/' FROM resource )",
                    'as_column'   => 'resource',
                    'where'       => "content_type = 'post'",
                    'order_by'    => 'MAX(dt) DESC',
                    'more_select' => 'MAX(dt) AS dt',
                    'raw'         => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview4'],
            ],
            'slim_p4_04' => [
                'title'         => __('Recent Feeds', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'         => 'recent',
                    'columns'      => 'resource',
                    'where'        => '(resource LIKE %s OR resource LIKE %s OR resource LIKE %s OR content_type LIKE %s)',
                    'where_params' => ['%/feed%', '%?feed=>%', '%&feed=>%', '%feed%'],
                    'raw'          => ['wp_slimstat_db', 'get_recent'],
                ],
                'classes'   => ['normal'],
                'locations' => ['inactive'],
            ],
            'slim_p4_05' => [
                'title'         => __('Recent Pages Not Found', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'        => 'top',
                    'columns'     => 'resource',
                    'where'       => "(resource LIKE '[404]%' OR content_type LIKE '%404%')",
                    'order_by'    => 'MAX(dt) DESC',
                    'more_select' => 'MAX(dt) AS dt',
                    'raw'         => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview4'],
            ],
            'slim_p4_06' => [
                'title'         => __('Recent Internal Searches', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'         => 'recent',
                    'columns'      => 'searchterms',
                    'where'        => "content_type LIKE %s AND searchterms <> '' AND searchterms IS NOT NULL",
                    'where_params' => ['%search%'],
                    'raw'          => ['wp_slimstat_db', 'get_recent'],
                    'empty_hint'   => __("Shows searches made in your site's search box.", 'wp-slimstat'),
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview4'],
                'tooltip'   => __("Searches performed using WordPress' built-in search functionality.", 'wp-slimstat'),
            ],
            'slim_p4_07' => [
                'title'         => __('Top Categories', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'category',
                    'where'   => "content_type LIKE '%category%'",
                    'raw'     => ['wp_slimstat_db', 'get_top'],
                    'empty_hint' => __('Shows posts that have categories.', 'wp-slimstat'),
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview4', 'dashboard'],
            ],
            'slim_p4_09' => [
                'title'         => __('Top Downloads', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'     => 'top',
                    'columns'  => 'resource',
                    'where'    => "content_type = 'download'",
                    'raw'      => ['wp_slimstat_db', 'get_top'],
                    /* translators: %s: comma-separated file extensions, e.g. "pdf, doc, xls, zip" */
                    'empty_hint' => sprintf(__('Shows clicks on links to %s files. Change the list in Settings › Tracker.', 'wp-slimstat'), str_replace(',', ', ', (string) wp_slimstat::$settings['extensions_to_track'])),
                ],
                'classes'   => ['large'],
                'locations' => ['slimview4'],
                'tooltip'   => __('You can configure SlimStat to track specific file extensions as downloads.', 'wp-slimstat'),
            ],
            'slim_p4_10' => [
                'title'         => __('Recent Custom Events', 'wp-slimstat'),
                'callback'      => [self::class, 'show_events'],
                'callback_args' => [
                    'type'    => 'recent',
                    'columns' => 'notes',
                    'raw'     => ['wp_slimstat_db', 'get_recent_events'],
                ],
                'classes'   => ['normal'],
                'locations' => ['inactive'],
                'tooltip'   => __('This report lists any <em>event</em> occurred on your website. Please refer to the FAQ for more information on how to use this functionality.', 'wp-slimstat'),
            ],
            'slim_p4_11' => [
                'title'         => __('Top Posts', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'      => 'top',
                    'columns'   => "TRIM( TRAILING '/' FROM resource )",
                    'as_column' => 'resource',
                    'where'     => "content_type = 'post'",
                    'raw'       => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview4'],
            ],
            'slim_p4_12' => [
                'title'         => __('Top Custom Events', 'wp-slimstat'),
                'callback'      => [self::class, 'show_events'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'notes',
                    'raw'     => ['wp_slimstat_db', 'get_top_events'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview4'],
                'tooltip'   => __('This report lists any <em>event</em> occurred on your website. Please refer to the FAQ for more information on how to use this functionality.', 'wp-slimstat'),
            ],
            'slim_p4_13' => [
                'title'         => __('Top Internal Searches', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'searchterms',
                    'where'   => "content_type LIKE %s AND searchterms <> '' AND searchterms IS NOT NULL",
                    'where_params' => ['%search%'],
                    'raw'     => ['wp_slimstat_db', 'get_top'],
                    'empty_hint' => __("Shows searches made in your site's search box.", 'wp-slimstat'),
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview4'],
            ],
            'slim_p4_15' => [
                'title'         => __('Recent Categories', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'        => 'top',
                    'columns'     => "TRIM( TRAILING '/' FROM resource )",
                    'as_column'   => 'resource',
                    'where'       => "(content_type = 'category')",
                    'order_by'    => 'MAX(dt) DESC',
                    'more_select' => 'MAX(dt) AS dt',
                    'raw'         => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['inactive'],
            ],
            'slim_p4_152' => [
                'title'         => __('Recent Tags', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'        => 'top',
                    'columns'     => "TRIM( TRAILING '/' FROM resource )",
                    'as_column'   => 'resource',
                    'where'       => "(content_type = 'tag')",
                    'order_by'    => 'MAX(dt) DESC',
                    'more_select' => 'MAX(dt) AS dt',
                    'raw'         => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['inactive'],
            ],
            'slim_p4_16' => [
                'title'         => __('Top Pages Not Found', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'resource',
                    'where'   => "content_type LIKE '%404%'",
                    'raw'     => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview4'],
            ],
            'slim_p4_18' => [
                'title'         => __('Top Authors', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'author',
                    'where'   => "author IS NOT NULL AND author <> ''",
                    'raw'     => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview4', 'dashboard'],
            ],
            'slim_p4_19' => [
                'title'         => __('Top Tags', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'category',
                    'where'   => "(content_type LIKE '%tag%')",
                    'raw'     => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['inactive'],
            ],
            'slim_p4_20' => [
                'title'         => __('Recent Downloads', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'        => 'top',
                    'columns'     => 'resource',
                    'where'       => "content_type = 'download'",
                    'order_by'    => 'MAX(dt) DESC',
                    'more_select' => 'MAX(dt) AS dt',
                    'raw'         => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['large'],
                'locations' => ['inactive'],
            ],
            'slim_p4_21' => [
                'title'         => __('Top Outbound Links', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'     => 'top',
                    'columns'  => 'outbound_resource',
                    'raw'      => ['wp_slimstat_db', 'get_top_outbound'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview4', 'dashboard'],
            ],
            'slim_p4_22' => [
                'title'         => __('Your Website', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'raw' => ['wp_slimstat_db', 'get_your_blog'],
                ],
                'classes'   => ['normal'],
                'locations' => ['inactive'],
                'tooltip'   => __('Your content at a glance: posts, comments, pingbacks, etc. Please note that this report is not affected by the filters set above.', 'wp-slimstat'),
            ],
            'slim_p4_23' => [
                'title'         => __('Top Bounce Pages', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'      => 'top',
                    'columns'   => 'resource',
                    'filter_op' => 'matches',
                    'where'     => "content_type <> '404'",
                    'having'    => 'HAVING COUNT(visit_id) = 1',
                    'raw'       => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview4'],
            ],
            'slim_p4_24' => [
                'title'         => __('Top Exit Pages', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'                => 'top',
                    'columns'             => 'visit_id',
                    'outer_select_column' => 'resource',
                    'aggr_function'       => 'MAX',
                    'raw'                 => ['wp_slimstat_db', 'get_top_aggr'],
                ],
                'classes'   => ['large'],
                'locations' => ['slimview4', 'dashboard'],
            ],
            'slim_p4_25' => [
                'title'         => __('Top Entry Pages', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'                => 'top',
                    'columns'             => 'visit_id',
                    'outer_select_column' => 'resource',
                    'aggr_function'       => 'MIN',
                    'raw'                 => ['wp_slimstat_db', 'get_top_aggr'],
                ],
                // 'color'         => '#EFF6FF',
                'classes'   => ['large'],
                'locations' => ['slimview4'],
            ],
            'slim_p4_26_01' => [
                'title'         => __('Pages with Outbound Links', 'wp-slimstat'),
                'callback'      => [self::class, 'show_chart'],
                'callback_args' => [
                    'id'         => 'slim_p4_26_01',
                    'chart_data' => [
                        'data1' => 'COUNT( outbound_resource )',
                        'data2' => 'COUNT( DISTINCT outbound_resource )',
                    ],
                    'chart_labels' => [
                        __('Outbound Links', 'wp-slimstat'),
                        __('Unique Outbound', 'wp-slimstat'),
                    ],
                ],
                'classes'   => ['extralarge', 'chart'],
                'locations' => ['slimview4'],
                'tooltip'   => $pages_with_outbound_links_chart_tooltip,
            ],
            'slim_p4_27' => [
                'title'         => __('Users by Page', 'wp-slimstat'),
                'callback'      => [self::class, 'show_group_by'],
                'callback_args' => [
                    'column_group' => 'username',
                    'group_by'     => 'resource',
                    'raw'          => ['wp_slimstat_db', 'get_group_by'],
                ],
                'classes'   => ['large'],
                'locations' => ['slimview4'],
            ],
            'slim_p6_01' => [
                'title'         => __('Audience Location', 'wp-slimstat'),
                'callback'      => [self::class, 'show_world_map'],
                'callback_args' => [
                    'id' => 'slim_p6_01',
                ],
                'classes'   => ['extralarge', 'map-wrap'],
                'locations' => ['slimview1'],
                'tooltip'   => __('Each dot is a city, sized by its pageviews in the selected dates and filters. Dots appear when Geolocation precision is set to City in the settings.', 'wp-slimstat'),
            ],

            // Goals & Funnels reports
            'slim_p10_01' => [
                'title' => __('Ecommerce', 'wp-slimstat'),
                'callback' => [\SlimStat\Ecommerce\Report::class, 'render'],
                'callback_args' => ['raw' => [\SlimStat\Ecommerce\Report::class, 'raw']],
                'classes' => ['full-width', 'slimstat-ecommerce-box'],
                'locations' => ['slimview7'],
                'pinned' => true,
                'postbox_config' => ['hide_header' => true, 'no_border' => true, 'no_background' => true],
            ],
            'slim_p9_01' => [
                'title'         => __('Goals', 'wp-slimstat'),
                'callback'      => [self::class, 'show_goals'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'goal_name',
                    'raw'     => ['wp_slimstat_db', 'get_goals_raw'],
                ],
                'classes'   => ['full-width', 'tall'],
                'locations' => ['slimview6'],
                // Always render on the dedicated Goals & Funnels page, regardless
                // of any saved layout that moved a copy elsewhere.
                'pinned'    => true,
                'tooltip'   => __('Track conversions for custom goals you define. Goals are evaluated retroactively against existing data.', 'wp-slimstat'),
            ],
            'slim_p9_02' => [
                'title'         => __('Funnels', 'wp-slimstat'),
                'callback'      => [self::class, 'show_funnels'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'funnel_step',
                    'raw'     => ['wp_slimstat_db', 'get_funnels_raw'],
                ],
                'classes'   => ['full-width', 'extralarge'],
                'locations' => ['slimview6'],
                // Always render on the dedicated Goals & Funnels page (see above).
                'pinned'    => true,
                'tooltip'   => __('Visualize conversion funnels with step-by-step drop-off analysis.', 'wp-slimstat'),
            ],
        ];

        if ('on' != wp_slimstat::$settings['geolocation_country']) {
            self::$reports['slim_p2_23'] = [
                'title'         => __('Top Cities', 'wp-slimstat'),
                'callback'      => [self::class, 'raw_results_to_html'],
                'callback_args' => [
                    'type'    => 'top',
                    'columns' => 'city',

                    'raw' => ['wp_slimstat_db', 'get_top'],
                ],
                'classes'   => ['normal'],
                'locations' => ['slimview3'],
            ];
        }

        // Allow third party tools to manipulate this list here above: please use unique report IDs that don't interfere with built-in ones, if you add your own custom report
        self::$free_reports = self::$reports;
        self::$reports = apply_filters('slimstat_reports_info', self::$reports);
        $merge_reports = array_keys(self::$reports);

        // Do we have any new reports not listed in this user's settings?
        if (class_exists('wp_slimstat_admin') && !empty(wp_slimstat_admin::$meta_user_reports) && is_array(wp_slimstat_admin::$meta_user_reports)) {
            $flat_user_reports = array_filter(explode(',', implode(',', wp_slimstat_admin::$meta_user_reports)));
            $merge_reports     = array_diff(array_filter(array_keys(self::$reports)), $flat_user_reports);

            // Now let's explode all the lists
            foreach (wp_slimstat_admin::$meta_user_reports as $a_location => $a_report_list) {
                if (!array_key_exists($a_location, self::$user_reports)) {
                    continue;
                }
                self::$user_reports[$a_location] = explode(',', $a_report_list);
            }
        }

        // Pinned reports must always appear in their default location(s), even if
        // the user dragged a copy to another screen. The merge above only places
        // reports the user hasn't placed anywhere, so without this a report pinned
        // to a dedicated page (Goals/Funnels on slimview6) would silently vanish
        // from that page the moment it was added to, say, the dashboard — leaving
        // the dedicated page empty. See impeccable report "report-placement quirk".
        $pinned_reports = array_keys(array_filter(self::$reports, static function ($a_report) {
            return !empty($a_report['pinned']);
        }));
        if (!empty($pinned_reports)) {
            // Fold pinned reports back in, but keep registry order so they land in
            // their natural position (e.g. Goals before Funnels) rather than being
            // appended after the reports the user hasn't placed.
            $to_place      = array_merge($merge_reports, $pinned_reports);
            $merge_reports = array_values(array_filter(
                array_keys(self::$reports),
                static function ($a_report_id) use ($to_place) {
                    return in_array($a_report_id, $to_place, true);
                }
            ));
        }

        foreach ($merge_reports as $a_report_id) {
            if (!empty(self::$reports[$a_report_id]['locations']) && is_array(self::$reports[$a_report_id]['locations'])) {
                foreach (self::$reports[$a_report_id]['locations'] as $a_report_location) {
                    if (!in_array($a_report_id, self::$user_reports[$a_report_location])) {
                        self::$user_reports[$a_report_location][] = $a_report_id;
                    }
                }
            }
        }

        // Fire action hook for third-party integrations
        do_action('wp_slimstat_reports_init');

        // We store page titles in a transient for improved performance
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page/date/presentation selection; no privileged mutation is performed by this input.
        if (empty($_REQUEST['page']) || !in_array($_REQUEST['page'], ['slimlayout', 'slimadddons'])) {
            self::$resource_titles = get_transient('slimstat_resource_titles');
            if (false === self::$resource_titles) {
                self::$resource_titles = [];
            }
        }
        return null;
    }

    // end init

    public static function report_header($_report_id = '')
    {
        if (empty(self::$reports[$_report_id])) {
            return false;
        }

        // Get postbox configuration
        $postbox_config = self::$reports[$_report_id]['postbox_config'] ?? [];
        $hide_header = $postbox_config['hide_header'] ?? false;
        $hide_padding = $postbox_config['hide_padding'] ?? false;
        $custom_height = $postbox_config['custom_height'] ?? null;
        $full_width = $postbox_config['full_width'] ?? false;
        $no_border = $postbox_config['no_border'] ?? false;
        $no_background = $postbox_config['no_background'] ?? false;

        $header_classes = empty(self::$reports[$_report_id]['classes']) ? '' : implode(' ', self::$reports[$_report_id]['classes']);
        $fixed_title    = str_replace(['-', '_', '"', "'", ')', '('], '', strtolower(self::$reports[$_report_id]['title']));
        $header_classes .= ' report-' . implode('-', explode(' ', esc_attr($fixed_title)));

        // Add postbox configuration classes
        if ($hide_header) {
            $header_classes .= ' slimstat-hide-header';
        }
        if ($hide_padding) {
            $header_classes .= ' slimstat-hide-padding';
        }
        if ($full_width) {
            $header_classes .= ' slimstat-full-width';
        }
        if ($no_border) {
            $header_classes .= ' slimstat-no-border';
        }
        if ($no_background) {
            $header_classes .= ' slimstat-no-background';
        }
        $header_buttons = '';
        $header_tooltip = '';
        $widget_title   = '';

        // Don't show the header buttons on the frontend
        if (is_admin() && !$hide_header) {
            // Show the refresh button only if the time range is not in the past
            if (wp_slimstat_db::$filters_normalized['utime']['end'] >= wp_slimstat::now() - 300) {
                $header_buttons = '<a class="noslimstat refresh" title="' . esc_attr__('Refresh', 'wp-slimstat') . '" href="' . esc_url(self::fs_url()) . '"><svg width="20" height="20" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg"><path fill-rule="evenodd" clip-rule="evenodd" d="M2.44215 9.33359C2.50187 5.19973 5.89666 1.875 10.0656 1.875C12.8226 1.875 15.239 3.32856 16.5777 5.50601C16.7584 5.80006 16.6666 6.18499 16.3726 6.36576C16.0785 6.54654 15.6936 6.45471 15.5128 6.16066C14.3937 4.34037 12.3735 3.125 10.0656 3.125C6.57859 3.125 3.75293 5.89808 3.69234 9.33181L4.02599 9.00077C4.27102 8.75765 4.66675 8.75921 4.90986 9.00424C5.15298 9.24928 5.15143 9.645 4.90639 9.88812L3.50655 11.277C3.26288 11.5188 2.86982 11.5188 2.62614 11.277L1.2263 9.88812C0.981267 9.645 0.979713 9.24928 1.22283 9.00424C1.46595 8.75921 1.86167 8.75765 2.10671 9.00077L2.44215 9.33359ZM16.4885 8.72215C16.732 8.4815 17.1238 8.4815 17.3672 8.72215L18.7724 10.111C19.0179 10.3537 19.0202 10.7494 18.7776 10.9949C18.5349 11.2404 18.1392 11.2427 17.8937 11.0001L17.5521 10.6624C17.4943 14.8003 14.0846 18.125 9.90191 18.125C7.13633 18.125 4.71134 16.6725 3.3675 14.4949C3.18622 14.2012 3.2774 13.8161 3.57114 13.6348C3.86489 13.4535 4.24997 13.5447 4.43125 13.8384C5.5545 15.6586 7.58316 16.875 9.90191 16.875C13.4071 16.875 16.2433 14.0976 16.302 10.6641L15.962 11.0001C15.7165 11.2427 15.3208 11.2404 15.0782 10.9949C14.8355 10.7494 14.8378 10.3537 15.0833 10.111L16.4885 8.72215Z" fill="#676E74"/></svg></a>';
            }

            $tooltip_base = '<span class="header-tooltip slimstat-tooltip-trigger corner"><svg width="17" height="18" viewBox="0 0 17 18" fill="none" xmlns="http://www.w3.org/2000/svg"> <path d="M8.6665 13.3125C8.97716 13.3125 9.229 13.0607 9.229 12.75V8.25C9.229 7.93934 8.97716 7.6875 8.6665 7.6875C8.35584 7.6875 8.104 7.93934 8.104 8.25V12.75C8.104 13.0607 8.35584 13.3125 8.6665 13.3125Z" fill="#9BA1A6"/> <path d="M8.6665 5.25C9.08072 5.25 9.4165 5.58579 9.4165 6C9.4165 6.41421 9.08072 6.75 8.6665 6.75C8.25229 6.75 7.9165 6.41421 7.9165 6C7.9165 5.58579 8.25229 5.25 8.6665 5.25Z" fill="#9BA1A6"/> <path fill-rule="evenodd" clip-rule="evenodd" d="M0.604004 9C0.604004 4.5472 4.21371 0.9375 8.6665 0.9375C13.1193 0.9375 16.729 4.5472 16.729 9C16.729 13.4528 13.1193 17.0625 8.6665 17.0625C4.21371 17.0625 0.604004 13.4528 0.604004 9ZM8.6665 2.0625C4.83503 2.0625 1.729 5.16852 1.729 9C1.729 12.8315 4.83503 15.9375 8.6665 15.9375C12.498 15.9375 15.604 12.8315 15.604 9C15.604 5.16852 12.498 2.0625 8.6665 2.0625Z" fill="#9BA1A6"/></svg><span class="slimstat-tooltip-content">';
            // $tooltip_base   = '<span class="header-tooltip dashicons dashicons-editor-help slimstat-tooltip-trigger corner"><span class="slimstat-tooltip-content">';
            $header_tooltip = $tooltip_base . (empty(self::$reports[$_report_id]['tooltip']) ? esc_html($_report_id) : wp_kses_post(self::$reports[$_report_id]['tooltip']) . '<br /><br />' . esc_html($_report_id)) . '</span></span>';

            // Allow third-party code to add more buttons
            $header_buttons = apply_filters('slimstat_report_header_buttons', $header_buttons, $_report_id);
            $header_buttons = '<div class="slimstat-header-buttons">' . $header_buttons . '</div>';

            // Title row: the title on one side, Export and Refresh on the other.
            $widget_title = '<div class="slimstat-report-head">' . self::header_title(self::$reports[$_report_id]['title'], $header_tooltip) . $header_buttons . '</div>';

            // Allow third-party code to inject content directly under the title (e.g. a subtitle).
            $widget_title .= apply_filters('slimstat_report_header_after_title', '', $_report_id);

            // Second row: Copy Prompt and AI Analysis, below the title.
            $ai_actions = \SlimStat\Reports\AiPromptButton::html((string) $_report_id, self::$reports[$_report_id], wp_slimstat_db::$filters_normalized['columns'] ?? [], wp_slimstat::pro_is_installed());
            if ('' !== $ai_actions) {
                $widget_title .= '<div class="slimstat-ai-actions">' . $ai_actions . '</div>';
            }
        }

        $bar_color = (empty(self::$reports[$_report_id]['color'])) ? '#EFF6FF' : self::$reports[$_report_id]['color'];

        // Build style attributes
        $style_attrs = "--box-bar-color: " . esc_attr($bar_color);
        if ($custom_height) {
            $style_attrs .= "; height: " . esc_attr($custom_height);
        }

        // Header hooks intentionally accept developer HTML/SVG; built-in attributes and tooltip data are escaped above.
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Preserve slimstat_report_header_buttons/after_title HTML contracts.
        echo "<div class='postbox " . esc_attr($header_classes) . "' style='" . esc_attr($style_attrs) . "' id='" . esc_attr($_report_id) . sprintf("'>%s <div class='inside'>", $widget_title);
        return null;
    }

    public static function report_footer()
    {
        echo '</div></div>';
    }

    private static function get_clamped_start($total_results, $results_per_page)
    {
        $results_per_page = max(1, intval($results_per_page));
        $start = intval(wp_slimstat_db::$filters_normalized['misc']['start_from']);
        if ($total_results > 0 && $start >= $total_results) {
            $start = max(0, $total_results - $results_per_page);
            $start = intval(floor($start / $results_per_page) * $results_per_page);
        }
        return max(0, $start);
    }

    public static function report_pagination($_count_page_results = 0, $_count_all_results = 0, $_show_refresh_countdown = false, $_results_per_page = -1)
    {
        if (!is_admin()) {
            return '';
        }

        $_results_per_page = ($_results_per_page < 0) ? wp_slimstat::$settings['rows_to_show'] : $_results_per_page;

        $effective_start = self::get_clamped_start($_count_all_results, $_results_per_page);

        $endpoint           = min($_count_all_results, $effective_start + $_results_per_page);
        $pagination_buttons = '';
        $direction_prev     = is_rtl() ? 'right' : 'left';
        $direction_next     = is_rtl() ? 'left' : 'right';

        if ($endpoint + $_results_per_page < $_count_all_results && $_count_page_results > 0) {
            $startpoint = $_count_all_results - $_count_all_results % $_results_per_page;
            if ($startpoint == $_count_all_results) {
                $startpoint -= $_results_per_page;
            }
            $pagination_buttons .= '<a aria-label="' . esc_attr__('Last page', 'wp-slimstat') . '" class="refresh slimstat-font-angle-double-' . $direction_next . '" href="' . wp_slimstat_reports::fs_url('start_from equals ' . $startpoint) . '"></a> ';
        }
        if ($endpoint < $_count_all_results && $_count_page_results > 0) {
            $startpoint = $effective_start + $_results_per_page;
            $pagination_buttons .= '<a aria-label="' . esc_attr__('Next page', 'wp-slimstat') . '" class="refresh slimstat-font-angle-' . $direction_next . '" href="' . wp_slimstat_reports::fs_url('start_from equals ' . $startpoint) . '"></a> ';
        }
        if ($effective_start > 0) {
            $startpoint = ($effective_start > $_results_per_page) ? $effective_start - $_results_per_page : 0;
            $pagination_buttons .= '<a aria-label="' . esc_attr__('Previous page', 'wp-slimstat') . '" class="refresh slimstat-font-angle-' . $direction_prev . '" href="' . wp_slimstat_reports::fs_url('start_from equals ' . $startpoint) . '"></a> ';
        }
        if ($effective_start - $_results_per_page > 0) {
            $pagination_buttons .= '<a aria-label="' . esc_attr__('First page', 'wp-slimstat') . '" class="refresh slimstat-font-angle-double-' . $direction_prev . '" href="' . wp_slimstat_reports::fs_url('start_from equals 0') . '"></a> ';
        }

        $pagination = '<p class="pagination"><span class="slimstat-pagination-range" dir="auto">' . sprintf(/* translators: 1: first displayed row, 2: last displayed row, 3: total row count. */
                __('%1$s–%2$s of %3$s', 'wp-slimstat'), number_format_i18n($effective_start + 1), number_format_i18n($endpoint), number_format_i18n($_count_all_results) . (($_count_all_results == wp_slimstat::$settings['limit_results']) ? '+' : '')) . '</span>';

        if ($_show_refresh_countdown && wp_slimstat::$settings['refresh_interval'] > 0 && wp_slimstat_db::$filters_normalized['utime']['end'] >= wp_slimstat::now() - 300) {
            $pagination .= ' <span class="refresh-countdown">' . __('Refresh in', 'wp-slimstat') . ' <i class="refresh-timer"></i></span>';
        }

        return $pagination . ($pagination_buttons . '</p>');
    }

    /**
     * Returns the total result count for pagination display.
     *
     * For type=recent reports, get_recent() uses LIMIT+OFFSET so
     * count($all_results) shrinks on later pages. We use count_records()
     * for the true total, but cap it to limit_results because get_recent()
     * can only access that many rows via SQL. The existing "200+" suffix
     * in report_pagination() signals when more rows exist beyond the cap.
     *
     * For type=top reports, SQL fetches the full set (no OFFSET) and
     * count($all_results) is already stable.
     *
     * Reports may set 'total_callback' to a callable that returns the
     * true total for expanded result sets (e.g. get_recent_outbound
     * explodes ;;;-delimited rows).
     */
    /**
     * Derive the capped total count for SQL-paginated get_recent() results without
     * running a second full-table COUNT(id) scan when the fetched page already
     * determines min(true_total, limit_results).
     */
    public static function recent_total_count(array $all_results, array $_args = []): int
    {
        $settings_limit = intval(wp_slimstat::$settings['limit_results']);
        $raw            = $_args['raw'] ?? null;

        if (['wp_slimstat_db', 'get_recent'] === $raw) {
            $start       = max(0, intval(wp_slimstat_db::$filters_normalized['misc']['start_from'] ?? 0));
            $query_limit = isset($_args['limit']) && intval($_args['limit']) > 0
                ? intval($_args['limit'])
                : max(1, intval(wp_slimstat_db::$filters_normalized['misc']['limit_results'] ?? $settings_limit));
            $fetched     = count($all_results);

            if ($fetched > 0 && $fetched < $query_limit) {
                return min($start + $fetched, $settings_limit);
            }
            if ($fetched >= $query_limit && ($start + $fetched) >= $settings_limit) {
                return $settings_limit;
            }
        }

        $use_date_filters = $_args['use_date_filters'] ?? true;
        $raw_where        = array_key_exists('_raw_where', $_args) ? (string) $_args['_raw_where'] : (!empty($_args['where']) ? (string) $_args['where'] : '');
        $raw_where_params = array_key_exists('_raw_where_params', $_args) ? ($_args['_raw_where_params'] ?? []) : ($_args['where_params'] ?? []);
        $true_total       = wp_slimstat_db::count_records(
            'id',
            $raw_where,
            $use_date_filters,
            $raw_where_params
        );
        return min($true_total, $settings_limit);
    }

    private static function get_report_total_count($_args, $all_results)
    {
        // Report-specific total override (e.g. expanded outbound links)
        if (!empty($_args['total_callback']) && is_callable($_args['total_callback'])) {
            $limit = intval(wp_slimstat::$settings['limit_results']);
            return min(call_user_func($_args['total_callback']), $limit);
        }

        if (!empty($_args['type']) && $_args['type'] === 'recent') {
            return self::recent_total_count($all_results, $_args);
        }
        return count($all_results);
    }

    public static function callback_wrapper()
    {
        self::render_report(func_get_args());
    }

    private static function render_report(array $arguments): bool
    {
        if (!wp_slimstat_admin::can_view_stats()) {
            return false;
        }

        // Dashboard widgets must not delay the page, including upgraded sites with Async mode off.
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!wp_doing_ajax() && $screen && 'dashboard' === $screen->id) {
            return false;
        }

        $_args = self::_check_args($arguments);
        if (!empty($_args) && !empty($_args['callback'])) {
            call_user_func($_args['callback'], $_args['callback_args']);
            return true;
        }
        return false;
    }

    public static function batch_report_ids(): array
    {
        return array_keys(array_filter(self::$free_reports, static function ($report, $id) {
            // An extension may replace a built-in ID as well as register its own.
            return 'slim_p10_01' !== $id && isset(self::$reports[$id]) && self::$reports[$id] === $report;
        }, ARRAY_FILTER_USE_BOTH));
    }

    public static function is_batch_rendering(): bool
    {
        return self::$batch_rendering;
    }

    private static function finish_ajax(): void
    {
        if (!self::$batch_rendering) { die(); }
    }

    public static function load_reports(): void
    {
        check_ajax_referer('meta-box-order', 'security');
        $requested = [];
        $allowed = array_flip(self::batch_report_ids());
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Array shape is checked here; each scalar below is unslashed, sanitized and matched to the owned report registry.
        $input = isset($_POST['report_ids']) && is_array($_POST['report_ids']) ? $_POST['report_ids'] : [];
        foreach ($input as $value) {
            if (!is_string($value)) { continue; }
            $id = sanitize_key(wp_unslash($value));
            if (isset($allowed[$id])) { $requested[$id] = true; }
            if (count($requested) === 25) { break; }
        }
        $responses = [];
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each selected scalar is type-checked, unslashed and sanitized before reaching the report callback.
        $granularities = isset($_POST['granularities']) && is_array($_POST['granularities']) ? $_POST['granularities'] : [];
        foreach (array_keys($requested) as $id) {
            $filters = wp_slimstat_db::$filters_normalized;
            $where = wp_slimstat_db::$sql_where;
            $pageviews = wp_slimstat_db::$pageviews;
            $debug = wp_slimstat_db::$debug_message;
            $settings = wp_slimstat::$settings;
            $post = $_POST;
            $request = $_REQUEST;
            $previousBatch = self::$batch_rendering;
            $db = wp_slimstat::$wpdb ?? $GLOBALS['wpdb'];
            $lastError = $db->last_error;
            $level = ob_get_level();
            ob_start();
            try {
                self::$batch_rendering = true;
                $db->last_error = '';
                unset($_POST['report_id'], $_REQUEST['report_id'], $_POST['granularity'], $_REQUEST['granularity']);
                $granularity = $granularities[$id] ?? null;
                if (is_string($granularity)) {
                    $_POST['granularity'] = $_REQUEST['granularity'] = sanitize_key(wp_unslash($granularity));
                }
                if (self::render_report([['id' => $id]])) {
                    $responses[$id] = ob_get_contents();
                }
            } catch (\Throwable $error) {
                // Omit only this item so the client can retry it through the single route.
            } finally {
                while (ob_get_level() > $level) { ob_end_clean(); }
                self::$batch_rendering = $previousBatch;
                wp_slimstat_db::$filters_normalized = $filters;
                wp_slimstat_db::$sql_where = $where;
                wp_slimstat_db::$pageviews = $pageviews;
                wp_slimstat_db::$debug_message = $debug;
                wp_slimstat::$settings = $settings;
                $db->last_error = $lastError;
                $_POST = $post;
                $_REQUEST = $request;
            }
        }
        self::flush_resource_titles();
        wp_send_json_success($responses);
    }

    /**
     * The one empty state for legacy reports (audit E1–E3, E5, C6). It says which of three
     * things is true: nothing was ever tracked, the filters exclude everything, or this date
     * report has no matching data in the range. $hint is the report's own line (e.g. which
     * setting feeds it); $title replaces the date-range line for a report with no range, such
     * as the Access Log. Keeps p.nodata: E2E specs use it to tell "empty" from "has rows".
     */
    public static function empty_state($hint = '', $title = '')
    {
        // MAX(dt) answers "ever tracked?" and "when last?" in one indexed lookup, once per request.
        if (null === self::$last_pageview_dt) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed query on the core-prefixed table; no values. Cached per request.
            self::$last_pageview_dt = (int) wp_slimstat::$wpdb->get_var("SELECT MAX(dt) FROM {$GLOBALS['wpdb']->prefix}slim_stats");
        }
        $last_dt = self::$last_pageview_dt;

        $url = '';
        if (0 === $last_dt) {
            $title = __('No pageviews recorded yet.', 'wp-slimstat');
            $hint  = __('Open your site in a private window, then refresh this page.', 'wp-slimstat');
        } elseif (!empty(wp_slimstat_db::$filters_normalized['columns'])) {
            $title = __('No pageviews match these filters.', 'wp-slimstat');
        } elseif ('' === $title) {
            $title = __('No matching data in this date range.', 'wp-slimstat');
            if ('' === $hint) {
                /* translators: %s: date of the most recent pageview on record */
                $hint = sprintf(__('The last pageview was on %s.', 'wp-slimstat'), date_i18n(get_option('date_format'), $last_dt));
            }
            if (abs((int) (wp_slimstat_db::$filters_normalized['date']['interval'] ?? 0)) < 90) {
                $url = admin_url('admin.php?page=' . rawurlencode((string) wp_slimstat_admin::$current_screen) . '&type=last_90_days');
            }
        }

        echo '<div class="slimstat-empty"><p class="nodata">' . esc_html($title) . '</p>'
            . ('' !== $hint ? '<span class="slimstat-empty-hint">' . esc_html($hint) . '</span>' : '')
            . ('' !== $url ? '<a class="button" href="' . esc_url($url) . '">' . esc_html__('Last 90 days', 'wp-slimstat') . '</a>' : '')
            . '</div>';
    }

    /**
     * First-run path on Overview (audit E7, C6): admins only, until the site has 50 pageviews
     * or someone dismisses it (site-wide, through the existing notice_* handler).
     */
    public static function get_started()
    {
        if ('slimview2' !== wp_slimstat_admin::$current_screen || 'no' === (wp_slimstat::$settings['notice_getstarted'] ?? 'on') || !current_user_can('manage_options')) {
            return;
        }
        // Counts no further than 50, so a busy site pays for 50 index rows, not the table.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed query on the core-prefixed table; no values. Runs only until the site has 50 pageviews.
        $pageviews = (int) wp_slimstat::$wpdb->get_var("SELECT COUNT(*) FROM (SELECT 1 FROM {$GLOBALS['wpdb']->prefix}slim_stats LIMIT 50) t");
        if ($pageviews >= 50) {
            return;
        }

        $links = [
            ['slimview1', __('Check that tracking works', 'wp-slimstat'), __('Open your site in a private window, then watch Real-time.', 'wp-slimstat')],
            ['slimview6', __('Add a goal', 'wp-slimstat'), __('Count the visits that reach a page or click a button you care about.', 'wp-slimstat')],
            ['slimview5#slimstat-utm-builder', __('Build your first campaign link', 'wp-slimstat'), __('Tag an incoming link to see its recorded pageviews in UTM Campaigns.', 'wp-slimstat')],
        ];
        if (\SlimStat\Ecommerce\Integration::available()) {
            $links[] = ['slimview7', __('Explore your Ecommerce reports', 'wp-slimstat'), __('See which visits lead to WooCommerce orders.', 'wp-slimstat')];
        }

        /* translators: %s: number of pageviews recorded so far (fewer than 50) */
        $html = '<strong>' . esc_html__('Get started', 'wp-slimstat') . '</strong> ' . esc_html(sprintf(_n('SlimStat has recorded %s pageview so far.', 'SlimStat has recorded %s pageviews so far.', $pageviews, 'wp-slimstat'), number_format_i18n($pageviews))) . '<ul>';
        foreach ($links as [$page, $label, $why]) {
            $html .= '<li><a href="' . esc_url(admin_url('admin.php?page=' . $page)) . '">' . esc_html($label) . '</a>: ' . esc_html($why) . '</li>';
        }
        wp_slimstat_admin::show_message($html . '</ul>', 'info', 'getstarted');
    }

    public static function raw_results_to_html($_args = [])
    {
        if ('on' == wp_slimstat::$settings['async_load'] && (!defined('DOING_AJAX') || !DOING_AJAX) && empty($_args['is_widget'])) {
            return '';
        }

        wp_slimstat_db::$debug_message = '';
        // Preserve the uncombined WHERE fragment before ReportData::rawData() expands
        // $_args['where'] in place, so recent_total_count() never duplicates dt/column filters.
        $_args['_raw_where']        = $_args['where'] ?? '';
        $_args['_raw_where_params'] = $_args['where_params'] ?? [];
        $all_results                = \SlimStat\Reports\ReportData::rawData($_args);

        return self::render_raw_data($_args, $all_results);
    }

    /** Render the same rows without issuing a second report query. */
    private static function render_raw_data(array $_args, array $all_results)
    {
        // Fix for Recent Outbound Links: wrap strings as arrays with the correct key
        if (!empty($_args['columns']) && 'outbound_resource' === $_args['columns'] && !empty($all_results)) {
            foreach ($all_results as $k => $v) {
                if (!is_array($v)) {
                    $all_results[$k] = ['outbound_resource' => $v];
                }
            }
        }

        echo wp_kses_post(wp_slimstat_db::$debug_message);

        // Some reports don't need any kind of pre/post-processing, we just display the data contained in the array
        if (empty($_args['columns'])) {
            foreach ($all_results as $a_result) {
                echo '<p>';

                echo sprintf('%s <span>%s</span>', wp_kses_post($a_result['metric']), wp_kses_post(\SlimStat\Reports\ReportData::summaryValue($a_result)));

                if (!empty($a_result['tooltip'])) {
                    self::inline_help($a_result['tooltip']);
                }

                if (!empty($a_result['details'])) {
                    echo sprintf("<b class='slimstat-tooltip-content'>%s</b>", wp_kses_post($a_result['details']));
                }

                echo '</p>';
            }
        } else {
            // SQL-paginated reports (type=recent) already applied OFFSET in
            // the query — slice from 0. PHP-paginated reports (type=top) fetch
            // all rows up to limit_results — slice from start_from.
            $start_from = (!empty($_args['type']) && $_args['type'] === 'recent')
                ? 0
                : self::get_clamped_start(count($all_results), wp_slimstat::$settings['rows_to_show']);
            $results = array_slice(
                $all_results,
                $start_from,
                wp_slimstat::$settings['rows_to_show']
            );

            // Count the results
            $count_page_results = count($results);

            if (0 == $count_page_results) {
                self::empty_state($_args['empty_hint'] ?? '', $_args['empty_title'] ?? '');

                if (defined('DOING_AJAX') && DOING_AJAX) {
                    self::finish_ajax();
                    return;
                } else {
                    return [];
                }
            }

            // Some reports use aliases for column names
            if (!empty($_args['as_column'])) {
                $_args['columns'] = $_args['as_column'];
            } elseif (!empty($_args['outer_select_column'])) {
                $_args['columns'] = $_args['outer_select_column'];
            }

            // Some reports query more than one column
            if (false !== strpos($_args['columns'], ',')) {
                $_args['columns'] = explode(',', $_args['columns']);
                $_args['columns'] = trim($_args['columns'][0]);
            }
            // Ensure columns is a string (for safety)
            if (is_array($_args['columns'])) {
                $_args['columns'] = trim($_args['columns'][0]);
            }

            $permalinks_enabled = get_option('permalink_structure');

            if (in_array($_args['columns'], ['username', 'author'], true) && in_array('prime_users_by_login', get_class_methods(self::class), true)) {
                self::prime_users_by_login(array_column($results, $_args['columns']));
            } elseif ('category' === $_args['columns'] && function_exists('get_terms')) {
                $term_ids = array_values(array_unique(array_filter(array_map('intval', array_column($results, 'category')), static fn($id) => $id > 0)));
                if ([] !== $term_ids) {
                    $tax = (!empty($_args['where']) && false !== strpos($_args['where'], 'tag')) ? 'post_tag' : 'category';
                    get_terms(['taxonomy' => $tax, 'include' => $term_ids, 'hide_empty' => false]);
                }
            }

            for ($i = 0; $i < $count_page_results; $i++) {
                $row_details       = '';
                $percentage        = '';
                // Reset per ROW like their siblings: only the 'top' branch assigns these,
                // so on any other report type the bar block below read an undefined (or a
                // previous row's) value. PHPStan surfaced the _raw half; the _value half
                // had been latent since the bar existed.
                $percentage_value   = '';
                $percentage_raw     = 0;
                $percentage_rounded = 0;
                $element_pre_value  = '';
                $row_attributes     = '';
                // Ensure $results[$i] is an array and the key exists
                if (is_array($results[$i]) && isset($results[$i][$_args['columns']])) {
                    $element_value = $results[$i][$_args['columns']];
                } else {
                    $element_value = '';
                }

                // Some columns require a special pre-treatment
                switch ($_args['columns']) {
                    case 'browser':
                        if (!empty($results[$i]['user_agent']) && 'on' == wp_slimstat::$settings['show_complete_user_agent_tooltip']) {
                            $element_pre_value = self::inline_help($results[$i]['user_agent'], false);
                        }

                        $browser = $results[$i]['browser'] ?? '';
                        if (realpath(SLIMSTAT_ANALYTICS_DIR . ('/admin/assets/images/browsers/' . strtolower($browser) . '.png'))) {
                            $image_url = SLIMSTAT_ANALYTICS_URL . ('/admin/assets/images/browsers/' . strtolower($browser) . '.png');
                        } else {
                            $image_url = SLIMSTAT_ANALYTICS_URL . ('/admin/assets/images/unk.png');
                        }
                        $element_value = '<img class="slimstat-browser-icon" src="' . $image_url . '" width="16" height="16" alt="' . $browser . '" /> ';
                        $element_value .= $browser . ((isset($results[$i]['browser_version']) && 0 != intval($results[$i]['browser_version'])) ? ' ' . $results[$i]['browser_version'] : '');
                        break;

                    case 'category':
                        // Only show tag name for Top Tags, and only category name for Recent Categories
                        $term_id  = $results[$i][$_args['columns']];
                        $show_tag = false;
                        if (!empty($_args['where']) && false !== strpos($_args['where'], 'tag')) {
                            $show_tag = true;
                        }
                        if ($show_tag) {
                            $term_obj = get_term($term_id, 'post_tag');
                            if ($term_obj && !is_wp_error($term_obj)) {
                                $element_value = $term_obj->name;
                                $row_details   = __('Tag', 'wp-slimstat') . ': ' . $term_obj->name;
                            } else {
                                $element_value = esc_html($term_id);
                                $row_details   = __('ID', 'wp-slimstat') . ': ' . esc_html($term_id);
                            }
                        } else {
                            $term_obj = get_term($term_id, 'category');
                            if ($term_obj && !is_wp_error($term_obj)) {
                                $element_value = $term_obj->name;
                                $row_details   = __('Category', 'wp-slimstat') . ': ' . $term_obj->name;
                            } else {
                                $element_value = esc_html($term_id);
                                $row_details   = __('ID', 'wp-slimstat') . ': ' . esc_html($term_id);
                            }
                        }
                        break;

                    case 'country':
                        $country = $results[$i]['country'] ?? '';
                        // Only a well-formed 2-char code becomes a flag lookup; anything
                        // else (legacy/poisoned data) falls back to the unknown flag rather
                        // than building a filesystem path + URL out of stored text. The
                        // src is esc_url()'d as defense-in-depth. (CWE-79 / -22 hardening)
                        $flag_rel  = preg_match('/^[a-z0-9]{2}$/i', (string) $country)
                            ? '/admin/assets/images/flags/' . strtolower($country) . '.svg'
                            : '';
                        $image_url = ('' !== $flag_rel && is_readable(SLIMSTAT_ANALYTICS_DIR . $flag_rel))
                            ? SLIMSTAT_ANALYTICS_URL . $flag_rel
                            : SLIMSTAT_ANALYTICS_URL . '/admin/assets/images/unk.png';
                        $element_value = '<img class="slimstat-flag-icon" src="' . esc_url($image_url) . '" width="16" height="16" alt="' . esc_attr($country) . '" />';
                        $row_details .= __('Code', 'wp-slimstat') . ': ' . esc_html($country);
                        $element_value .= esc_html(wp_slimstat_i18n::get_string('c-' . $country));
                        // Opens the city drilldown; the filter link stays the no-JS and modified-click path.
                        if ('' !== $flag_rel && is_admin()) {
                            $row_attributes = ' data-slimstat-country="' . esc_attr(strtolower($country)) . '"';
                        }
                        break;

                    case 'id':
                    case 'ip':
                        if ('on' == wp_slimstat::$settings['convert_ip_addresses']) {
                            $element_value = wp_slimstat::gethostbyaddr($results[$i]['ip']);
                        } else {
                            $element_value = $results[$i]['ip'];
                        }
                        break;

                    case 'language':
                        // The language is the visitor-supplied Accept-Language value, so
                        // validate the region subtag to 2 alphanumerics before it becomes a
                        // flag path, esc_url() the src, and escape every echoed copy of the
                        // raw value (alt / row code / name) — same hardening as 'country'.
                        $lang_value         = (string) ($results[$i][$_args['columns']] ?? '');
                        $language_parts     = explode('-', $lang_value);
                        $last_language_part = end($language_parts);
                        $flag_rel           = preg_match('/^[a-z0-9]{2}$/i', (string) $last_language_part)
                            ? '/admin/assets/images/flags/' . $last_language_part . '.svg'
                            : '';
                        if ('' !== $flag_rel && is_readable(SLIMSTAT_ANALYTICS_DIR . $flag_rel)) {
                            $image_url     = SLIMSTAT_ANALYTICS_URL . $flag_rel;
                            $element_value = '<img class="slimstat-flag-icon" src="' . esc_url($image_url) . '" width="16" height="16" alt="' . esc_attr($last_language_part) . '" />';
                        } else {
                            $image_url     = SLIMSTAT_ANALYTICS_URL . '/admin/assets/images/unk.png';
                            $element_value = '<img class="slimstat-browser-icon" src="' . esc_url($image_url) . '" width="16" height="16" alt="' . esc_attr($lang_value) . '" />';
                        }

                        $row_details = __('Code', 'wp-slimstat') . ': ' . esc_html($lang_value);
                        $element_value .= esc_html(wp_slimstat_i18n::get_string('l-' . $lang_value));
                        break;

                    case 'platform':
                        $row_details = __('Code', 'wp-slimstat') . (': ' . $results[$i][$_args[ 'columns' ]]);
                        $icons       = [
                            'android'  => 'and',
                            'chromeos' => 'chr',
                            'ios'      => 'ios',
                            'linux'    => 'lin',
                            'ubuntu'   => 'ubu',
                            'windows'  => 'win',
                            'win7'     => 'win',
                            'win8.1'   => 'win',
                            'win10'    => 'win',
                            'win11'    => 'win',
                            'macos'    => 'mac',
                            'macosx'   => 'mac',
                        ];

                        $platform_parts     = explode('-', $results[$i][$_args['columns']] ?? '');
                        $last_platform_part = strtolower((string)end($platform_parts));

                        if (realpath(SLIMSTAT_ANALYTICS_DIR . ('/admin/assets/images/os/' . $last_platform_part . '.webp'))) {
                            $image_url = SLIMSTAT_ANALYTICS_URL . ('/admin/assets/images/os/' . $last_platform_part . '.webp');
                        } elseif (isset($icons[$last_platform_part]) && realpath(SLIMSTAT_ANALYTICS_DIR . ('/admin/assets/images/os/' . $icons[$last_platform_part] . '.webp'))) {
                            $image_url = SLIMSTAT_ANALYTICS_URL . ('/admin/assets/images/os/' . $icons[$last_platform_part] . '.webp');
                        } else {
                            $image_url = SLIMSTAT_ANALYTICS_URL . ('/admin/assets/images/unk.png');
                        }

                        $element_value = '<img class="slimstat-browser-icon" src="' . $image_url . '" width="16" height="16" alt="' . strtolower($last_platform_part) . '" /> ';
                        $element_value .= wp_slimstat_i18n::get_string($results[$i][$_args['columns']]);
                        $results[$i][$_args['columns']] = str_replace('p-', '', $results[$i][$_args['columns']]);
                        break;

                    case 'referer':
                        $element_value = str_replace(['<', '>'], ['&lt;', '&gt;'], urldecode($results[$i][$_args['columns']]));
                        break;

                    case 'outbound_resource':
                        $element_value = esc_html($results[$i][$_args['columns']]);
                        break;

                    case 'resource':
                        $resource_title = self::get_resource_title($results[$i][$_args['columns']]);
                        if ($resource_title != $results[$i][$_args['columns']]) {
                            $row_details = __('URL', 'wp-slimstat') . ': ' . htmlentities($results[$i][$_args['columns']], ENT_QUOTES, 'UTF-8');
                        }
                        if (!empty($_args['where']) && false !== strpos($_args['where'], 'download')) {
                            $clean_extension = pathinfo(strtolower(wp_parse_url($results[$i][$_args['columns']] ?? '', PHP_URL_PATH)), PATHINFO_EXTENSION);
                            if (in_array($clean_extension, ['jpg', 'gif', 'png', 'jpeg', 'bmp'])) {
                                $row_details = '<br><img src="' . esc_url($results[$i][$_args['columns']]) . '" style="width:100px">';
                            }
                        }
                        $element_value = $resource_title;
                        break;

                    case 'screen_width':
                        $element_value = sprintf('%s x %s', $results[ $i ][ $_args[ 'columns' ] ], $results[ $i ][ 'screen_height' ]);
                        break;

                    case 'searchterms':
                        if ('recent' == $_args['type']) {
                            if (isset($results[$i]['referer']) && $results[$i]['referer']) {
                                $domain = wp_parse_url($results[$i]['referer'], PHP_URL_HOST);
                            } else {
                                $domain = __('No referrer', 'wp-slimstat');
                            }

                            $row_details   = __('Referrer', 'wp-slimstat') . (': ' . $domain);
                            $element_value = self::get_search_terms_info($results[$i]['searchterms'], $results[$i]['referer'] ?? '', true);
                        } else {
                            $element_value = htmlentities($results[$i]['searchterms'], ENT_QUOTES, 'UTF-8');
                        }
                        break;

                    case 'username':
                        $element_custom_value = false;
                        if (isset($results[$i]['username']) && '' !== $results[$i]['username']) {
                            $element_custom_value = self::resolve_user_by_login((string) $results[$i]['username']);
                            if ($element_custom_value) {
                                $element_value = "<a href='" . esc_url(get_author_posts_url($element_custom_value->ID)) . "' class=\"slimstat-author-link\" title='" . esc_attr($element_custom_value->user_login) . "'>";
                                $element_value .= get_avatar($element_custom_value->ID, 18);
                                $element_value .= esc_html($results[$i]['username']);
                                $element_value .= '</a>';
                                // #273: add a direct link to the admin user profile (the link
                                // above goes to the public author archive).
                                $element_value .= self::get_edit_profile_link($element_custom_value->ID);
                            } else {
                                $image_url     = SLIMSTAT_ANALYTICS_URL . ('/admin/assets/images/unk.png');
                                $element_value = "<a href=\"#\" class='slimstat-author-link'><img src='" . esc_url($image_url) . sprintf("' class=\"avatar avatar-16 photo\" alt=''>%s (", esc_html($results[$i]['username'])) . __('account deleted', 'wp-slimstat') . ')</a>';
                            }
                        } else {
                            $image_url     = SLIMSTAT_ANALYTICS_URL . ('/admin/assets/images/unk.png');
                            $element_value = "<a href=\"#\" class='slimstat-author-link'><img src='" . esc_url($image_url) . "' class=\"avatar avatar-16 photo\" alt=''>" . __('Guest', 'wp-slimstat') . '</a>';
                        }

                        if ('on' == wp_slimstat::$settings['show_display_name'] && is_object($element_custom_value)) {
                            $element_value = esc_html($element_custom_value->display_name);
                        }
                        break;
                    case 'author': // Backward compatibility
                        $author_username = is_array($results[$i]) && isset($results[$i]['author']) ? $results[$i]['author'] : '';
                        if ('' !== $author_username) {
                            $author = self::resolve_user_by_login((string) $author_username);
                            if ($author) {
                                $author_id     = $author ? $author->ID : 0;
                                $element_value = "<a href='" . esc_url(get_author_posts_url($author_id)) . "' class=\"slimstat-author-link\" title='" . esc_attr($author->user_login) . "'>";
                                $element_value .= get_avatar($author_id, 18);
                                $element_value .= esc_html($author ? (empty($author->display_name) ? $author->user_login : $author->display_name) : $author_username);
                                $element_value .= '</a>';
                                // #273: additive admin-profile link, capability-guarded.
                                $element_value .= self::get_edit_profile_link($author_id);
                            } else {
                                $image_url     = SLIMSTAT_ANALYTICS_URL . ('/admin/assets/images/unk.png');
                                $element_value = "<a href=\"#\" class='slimstat-author-link'><img src='" . esc_url($image_url) . "' class=\"avatar avatar-16 photo\" alt=''>" . esc_html($author_username) . ' (' . __('account deleted', 'wp-slimstat') . ')</a>';
                            }
                        } else {
                            $image_url     = SLIMSTAT_ANALYTICS_URL . ('/admin/assets/images/unk.png');
                            $element_value = "<a href=\"#\" class='slimstat-author-link'><img src='" . esc_url($image_url) . "' class=\"avatar avatar-16 photo\" alt=''>" . __('Guest', 'wp-slimstat') . '</a>';
                        }
                        break;
                    case 'visit_id':
                        $resource_title = self::get_resource_title($results[$i]['resource']);
                        if ($resource_title != $results[$i]['resource']) {
                            $row_details = htmlentities($results[$i]['resource'], ENT_QUOTES, 'UTF-8');
                        }
                        $element_value = $resource_title;
                        break;
                    default:
                        $element_value = esc_html($element_value);
                }

                if (is_admin()) {
                    $column_value         = is_array($results[$i]) && isset($results[$i][$_args['columns']]) ? (string) $results[$i][$_args['columns']] : '';
                    if ('resource' === $_args['columns'] && 'matches' === $_args['filter_op']) {
                        // A selected stored URL must not expand query '+' into a space variant.
                        $column_value = '^' . preg_quote($column_value) . '$';
                    }
                    $encoded_column_value = rawurlencode($column_value);
                    $element_value        = "<a class='slimstat-filter-link' href='" . self::fs_url($_args['columns'] . ' ' . $_args['filter_op'] . ' ' . $encoded_column_value) . sprintf("'><span dir='auto'>%s</span></a>", $element_value);
                }

                // Show last-seen timestamp when dt is available in the result
                // (both type=recent raw rows and type=top with more_select=MAX(dt) AS dt)
                if (is_array($results[$i]) && isset($results[$i]['dt']) && $results[$i]['dt'] > 0) {
                    $row_details = date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $results[$i]['dt'], true) . ('' === $row_details || '0' === $row_details ? '' : '<br>') . $row_details;
                    // A recent list is a log: without a visible time, five searches for one term read as a duplicate row.
                    if (!empty($_args['type']) && 'recent' == $_args['type']) {
                        /* translators: %s: human-readable time difference, e.g. 5 mins */
                        $percentage = ' <span class="slimstat-count-pct slimstat-row-time" dir="auto">' . esc_html(sprintf(__('%s ago', 'wp-slimstat'), human_time_diff((int) $results[$i]['dt'], wp_slimstat::now()))) . '</span>';
                    }
                }

                if (!empty($_args['type']) && 'top' == $_args['type']) {
                    $counthits  = number_format_i18n($results[$i]['counthits']);
                    $percentage = ' <span class="slimstat-count-pct" dir="ltr">' . $counthits;
                    // Live lists use their own time window. The selected period's total
                    // is unrelated, so retain their counts without a percentage or bar.
                    if (!isset($_args['use_date_filters']) || $_args['use_date_filters']) {
                        $percentage_raw = (wp_slimstat_db::$pageviews > 0) ? (100 * $results[$i]['counthits'] / wp_slimstat_db::$pageviews) : 0;
                        // round(), not sprintf('%01.2f'). sprintf is a FORMATTER: `%.Nf` rounds
                        // ties-to-EVEN on every runtime, so 100 * 1 / 32 — exactly 3.125 — printed
                        // 3.12 here while the bar below sized itself from round()'s 3.13 (issue #334).
                        // Round once and share the result between the label and bar.
                        $percentage_rounded = round($percentage_raw, 2);
                        $percentage_value = number_format_i18n($percentage_rounded, 2);
                        $percentage .= '<span class="slimstat-pct">(' . $percentage_value . '%)</span>';
                    }
                    $percentage .= '</span>';
                }

                // Some columns require a special post-treatment
                if ('resource' == $_args['columns'] && !empty($_args['where']) && false === strpos($_args['where'], '404')) {
                    $base_url = '';
                    if (isset($results[$i]['blog_id'])) {
                        $base_url = wp_parse_url(get_site_url($results[$i]['blog_id']));
                        $base_url = $base_url['scheme'] . '://' . $base_url['host'] . (isset($base_url['port']) ? ':' . $base_url['port'] : '');
                    }
                    $element_value = '<a target="_blank" class="slimstat-font-logout" title="' . esc_attr(__('Open this URL in a new window', 'wp-slimstat')) . '" href="' . esc_url(self::get_resource_url($results[$i]['resource'], $results[$i]['blog_id'] ?? null)) . '"></a> ' . esc_html($base_url) . $element_value;
                }

                if ('referer' == $_args['columns'] && !empty($_args['type']) && 'top' == $_args['type']) {
                    $element_url = $results[$i]['referer'];
                    if (false === strpos($element_url, 'http')) {
                        $element_url = 'https://' . $element_url;
                    }
                    $element_value = '<a target="_blank" class="slimstat-font-logout" title="' . esc_attr(__('Open this URL in a new window', 'wp-slimstat')) . '" href="' . esc_url($element_url) . '"></a> ' . $element_value;
                }

                if (is_admin() && !empty($results[$i]['ip']) && 'ip' != $_args['columns'] && 'on' != wp_slimstat::$settings['convert_ip_addresses']) {
                    $row_details .= '<br> ' . esc_html__('IP', 'wp-slimstat') . ': <a class="slimstat-filter-link" href="' . esc_url(self::fs_url('ip equals ' . $results[$i]['ip'])) . '">' . esc_html($results[$i]['ip']) . '</a>' . (empty($results[$i]['other_ip']) ? '' : ' / ' . esc_html($results[$i]['other_ip'])) . '<a title="WHOIS: ' . esc_attr($results[$i]['ip']) . '" class="slimstat-font-location-1 whois" href="' . esc_url(wp_slimstat::$settings['ip_lookup_service'] . $results[$i]['ip']) . '"></a>';
                }
                if ('' !== $row_details && '0' !== $row_details) {
                    $row_details = sprintf("<b class='slimstat-tooltip-content'>%s</b>", $row_details);
                }

                $bar = '';
                if (!empty($percentage_value)) {
                    // The BAR is bounded at 100; the printed number is not. A percentage
                    // above 100 means the ratio's two sides were scoped differently (a
                    // network transition mid-flight, a stale cache) — the number saying so
                    // is the signal PITFALLS 23 exists to keep audible, but the bar
                    // overflowing its wrap is just broken layout. Four documents believed
                    // a >99 clamp lived here; nothing ever did — this is the first guard.
                    // Clamped on the RAW ratio, not un-parsed from the i18n string — which
                    // also ends the comma-decimal locales' invalid CSS widths.
                    // $percentage_rounded, not a second round() of $percentage_raw: the bar and
                    // the printed number are the same figure and must round once, together.
                    $bar = '<span class="slimstat-tooltip-bar-wrap"><span class="slimstat-tooltip-bar" style="width:' . min(100, $percentage_rounded) . '%"></span></span>';
                }
                $row_output = sprintf("<p class='slimstat-tooltip-trigger'%s>%s%s%s%s %s</p>", $row_attributes, $bar, $element_pre_value, $element_value, $percentage, $row_details);

                // Strip all the filter links, if this information is shown on the frontend
                if (!is_admin()) {
                    $row_output = preg_replace('/<a (.*?)>(.*?)<\/a>/', '\\2', $row_output);
                }

                echo wp_kses_post($row_output);

            }
            if (!defined('DOING_AJAX') || !DOING_AJAX) {
                echo '</div>';
            }
            echo wp_kses_post(self::report_pagination($count_page_results, self::get_report_total_count($_args, $all_results)));
            if (!defined('DOING_AJAX') || !DOING_AJAX) {
                echo '<div>';
            }
        }

        $self_methods = get_class_methods(self::class);
        if (in_array('is_batch_rendering', $self_methods, true) && !self::is_batch_rendering() && in_array('flush_resource_titles', $self_methods, true)) {
            self::flush_resource_titles();
        }

        if (defined('DOING_AJAX') && DOING_AJAX) {
            self::finish_ajax();
            return;
        }
        return null;
    }

    public static function show_access_log($_args = [])
    {
        // This function is too long, so it was moved to a separate file
        include(__DIR__ . '/right-now.php');

        if (!self::$batch_rendering) {
            self::flush_resource_titles();
        }

        if (defined('DOING_AJAX') && DOING_AJAX) {
            self::finish_ajax();
            return;
        }
    }

    public static function show_chart($args)
    {
        if ('on' == wp_slimstat::$settings['async_load'] && !wp_doing_ajax() && empty($args['is_widget'])) {
            // Enqueue Chart.js + slimstat_chart_vars on the HTML shell without running
            // the heavy chart aggregation synchronously; admin.js loads charts in the
            // slimstat_load_reports AJAX batch and calls reinitializeSlimStatCharts().
            \SlimStat\Modules\Chart::enqueueAssets([
                'end' => wp_slimstat_db::$filters_normalized['utime']['end'] ?? null,
            ]);
            return;
        }
        $chart = new \SlimStat\Modules\Chart();
        $chart->showChart($args);
        if (defined('DOING_AJAX') && DOING_AJAX) {
            self::finish_ajax();
            return;
        }
    }

    public static function show_events($_args = [])
    {
        if ('on' == wp_slimstat::$settings['async_load'] && !wp_doing_ajax() && empty($_args['is_widget'])) {
            return;
        }
        $all_results = call_user_func($_args['raw'], $_args);

        $start_from = (!empty($_args['type']) && $_args['type'] === 'recent')
            ? 0
            : self::get_clamped_start(count($all_results), wp_slimstat::$settings['rows_to_show']);
        $results = array_slice(
            $all_results,
            $start_from,
            wp_slimstat::$settings['rows_to_show']
        );

        // Count the results
        $count_page_results = count($results);

        if (0 == $count_page_results) {
            self::empty_state($_args['empty_hint'] ?? '', $_args['empty_title'] ?? '');

            if (defined('DOING_AJAX') && DOING_AJAX) {
                self::finish_ajax();
                return;
            } else {
                return [];
            }
        }

        $blog_url = '';
        if (isset($results[0]['blog_id'])) {
            $blog_url = get_site_url($results[0]['blog_id']);
        }

        foreach ($results as $a_result) {
            // Parse JSON notes to show human-readable label: text > value > id > type > raw
            $label = $a_result['notes'];
            $note_data = json_decode($a_result['notes'], true);
            if (is_array($note_data)) {
                if (!empty($note_data['text'])) {
                    $label = trim($note_data['text']);
                } elseif (!empty($note_data['value'])) {
                    $label = $note_data['value'];
                } elseif (!empty($note_data['id'])) {
                    $label = $note_data['id'];
                } elseif (!empty($note_data['type'])) {
                    $label = ucfirst($note_data['type']);
                }
            }

            echo "<p class='slimstat-tooltip-trigger'>" . esc_html($label);

            if (!empty($a_result['counthits'])) {
                echo sprintf('<span>%s</span>', esc_html($a_result['counthits']));
            }

            $has_tooltip = false;
            if (!empty($a_result['dt'])) {
                $date_time = date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $a_result['dt'], true);
                echo '<b class="slimstat-tooltip-content">' . esc_html__('IP', 'wp-slimstat') . ': ' . esc_html($a_result['ip']) . '<br/>' . esc_html__('Page', 'wp-slimstat') . sprintf(": <a href='%s'>%s</a><br>", esc_url($blog_url . $a_result['resource']), esc_html($blog_url . $a_result['resource'])) . esc_html__('Coordinates', 'wp-slimstat') . sprintf(': %s<br>', esc_html($a_result['position'])) . esc_html__('Date', 'wp-slimstat') . (': ' . esc_html($date_time));
                $has_tooltip = true;
            } elseif (is_array($note_data)) {
                // For "top" mode (no dt), show full JSON breakdown in tooltip
                $tooltip_parts = [];
                foreach ($note_data as $key => $val) {
                    if (!empty($val)) {
                        $tooltip_parts[] = esc_html(ucfirst($key)) . ': ' . esc_html($val);
                    }
                }
                if (!empty($tooltip_parts)) {
                    echo '<b class="slimstat-tooltip-content">' . wp_kses_post(implode('<br/>', $tooltip_parts));
                    $has_tooltip = true;
                }
            }

            if ($has_tooltip) {
                echo '</b>';
            }
            echo '</p>';
        }
        if (! defined('DOING_AJAX') || ! DOING_AJAX) {
            echo '</div>';
        }
        echo wp_kses_post(self::report_pagination($count_page_results, self::get_report_total_count($_args, $all_results)));
        if (! defined('DOING_AJAX') || ! DOING_AJAX) {
            echo '<div>';
        }
        if (defined('DOING_AJAX') && DOING_AJAX) {
            self::finish_ajax();
            return;
        }
        return null;
    }

    /**
     * Shared state for the Goals card — consumed by both the goals-card partial
     * and the postbox-header filter callbacks so both surfaces show the same
     * usage counts / CTA state without recomputing.
     *
     * Memoised per request. On Free, this performs a one-shot lazy persist: if
     * more goals are active than the tier allows (e.g. after a Pro→Free
     * downgrade), it pauses the excess and writes slimstat_goals once. Not a pure
     * accessor for that reason; idempotent after the first normalizing render.
     *
     * @return array{goals:array, active_count:int, max_goals:int, is_pro:bool, at_max:bool, show_add_cta:bool, show_upsell:bool}
     */
    public static function get_goals_card_state(): array
    {
        static $cached = null;
        if (null !== $cached) {
            return $cached;
        }

        $goals     = get_option('slimstat_goals', []);
        $max_goals = (int) apply_filters('slimstat_max_goals', 1);
        // Derive Pro from the capability the feature actually depends on — the
        // raised goal limit — rather than pro_is_installed(). This matches the
        // funnels card's ($max_funnels > 0) signal, so both cards stay consistent
        // even if Pro is active but GoalsFunnelAddon didn't boot (older Pro build,
        // a dropped $provides entry, a partial container failure).
        $is_pro    = $max_goals > 1;

        // Free allows only $max_goals active goals. If more are active (e.g. a
        // Pro→Free downgrade left several active), auto-pause all but the newest
        // and persist, so the "one active goal" contract holds in storage. Paused
        // goals stay listed (shown without their numbers) and reactivate on
        // upgrade. Idempotent — writes only when it actually pauses something. (#11)
        if (!$is_pro) {
            $normalized = self::pause_excess_free_goals($goals, $max_goals);
            // Pro that is active but unlicensed only pauses for display, so relicensing restores every goal as it was.
            if ($normalized !== $goals && !wp_slimstat::pro_plugin_active()) {
                update_option('slimstat_goals', $normalized);
            }
            $goals = $normalized;
        }

        // The "N of M used" pill counts ACTIVE goals only, so it stays accurate.
        // Both tiers now show ALL goals: paused ones stay visible with their badge
        // and a "Paused — not being measured" placeholder instead of numbers
        // (goals-card.php). (#11)
        $active_count  = count(array_filter($goals, function ($g) {
            return !empty($g['active']);
        }));
        $at_max        = $active_count >= $max_goals;
        $visible_goals = $goals;

        $cached = [
            'goals'        => $visible_goals,
            'active_count' => $active_count,
            'max_goals'    => $max_goals,
            'is_pro'       => $is_pro,
            'at_max'       => $at_max,
            // Header "+ Add Goal" shows only once at least one goal exists; the
            // empty state owns the single primary CTA ("+ Add your first goal"),
            // so the two never compete (FN-3).
            'show_add_cta' => !$at_max && !empty($goals),
            'show_upsell'  => $at_max && !$is_pro,
        ];
        return $cached;
    }

    /**
     * Enforce the Free-tier active-goal limit by pausing the oldest excess goals.
     *
     * Keeps the newest $max_goals active goals (highest id = most recently
     * created) active and flips the rest to active=false. Pure (no I/O) so the
     * caller decides when to persist; returns the goals unchanged when already
     * within the limit. A goal with no id sorts oldest (legacy records).
     *
     * @param array $goals     The stored goals list.
     * @param int   $max_goals Maximum number of active goals allowed.
     * @return array The goals with any excess active goals paused.
     */
    public static function pause_excess_free_goals(array $goals, int $max_goals): array
    {
        $limit  = max(0, $max_goals);
        $active = [];
        foreach ($goals as $i => $g) {
            if (!empty($g['active'])) {
                $active[$i] = isset($g['id']) ? (int) $g['id'] : 0;
            }
        }
        if (count($active) <= $limit) {
            return $goals;
        }

        arsort($active); // newest (highest id) first
        $keep = array_slice(array_keys($active), 0, $limit);
        foreach (array_keys($active) as $i) {
            if (!in_array($i, $keep, true)) {
                $goals[$i]['active'] = false;
            }
        }
        return $goals;
    }

    /**
     * Shared state for the Funnels card — see get_goals_card_state() for the
     * shared-with-postbox-header rationale.
     *
     * @return array{funnels:array, funnel_count:int, max_funnels:int, is_pro:bool, locked:bool, at_max:bool, show_add_cta:bool}
     */
    public static function get_funnels_card_state(): array
    {
        static $cached = null;
        if (null !== $cached) {
            return $cached;
        }

        $max_funnels  = (int) apply_filters('slimstat_max_funnels', 0);
        $is_pro       = $max_funnels > 0;
        $funnels      = $is_pro ? get_option('slimstat_funnels', []) : [];
        $funnel_count = is_array($funnels) ? count($funnels) : 0;
        $locked       = !$is_pro;
        $at_max       = $funnel_count >= $max_funnels;

        $cached = [
            'funnels'      => $funnels,
            'funnel_count' => $funnel_count,
            'max_funnels'  => $max_funnels,
            'is_pro'       => $is_pro,
            'locked'       => $locked,
            'at_max'       => $at_max,
            // Header "+ Add Funnel" shows only once at least one funnel exists; the
            // empty state's template picker (incl. "Blank funnel") owns the create
            // action, so the header CTA doesn't duplicate it (FN-3).
            'show_add_cta' => !$locked && !$at_max && $funnel_count > 0,
        ];
        return $cached;
    }

    /**
     * Builds the "N of M used" usage pill plus an optional "+ Add" primary
     * button. Shared between the Goals and Funnels postbox-header injections.
     */
    private static function render_pill_and_cta(int $used, int $max, string $cta_action, string $cta_label, bool $show_cta, string $secondary_html = ''): string
    {
        $html  = '<span class="slimstat-gf-pill" dir="auto" data-role="usage"';
        $html .= ' data-active="' . esc_attr((string) $used) . '"';
        $html .= ' data-max="' . esc_attr((string) $max) . '">';
        $html .= esc_html(sprintf(
            /* translators: 1: used count, 2: maximum count */
            __('%1$d of %2$d used', 'wp-slimstat'),
            $used,
            $max
        ));
        $html .= '</span>';

        // Optional secondary action between the usage pill and the primary CTA
        // (Funnels uses it for the "See templates" toggle beside "+ Add funnel").
        $html .= $secondary_html;

        if ($show_cta) {
            $html .= '<button type="button" class="button button-primary slimstat-gf-cta"';
            $html .= ' data-action="' . esc_attr($cta_action) . '" data-mode="create">';
            $html .= esc_html($cta_label);
            $html .= '</button>';
        }
        return $html;
    }

    /**
     * Goals usage pill + "+ Add Goal" CTA for the postbox-header injection.
     */
    public static function render_goals_card_actions(): string
    {
        $state = self::get_goals_card_state();
        return self::render_pill_and_cta(
            $state['active_count'],
            $state['max_goals'],
            'open-goal-drawer',
            __('+ Add goal', 'wp-slimstat'),
            $state['show_add_cta']
        );
    }

    /**
     * Funnels usage pill + "+ Add Funnel" CTA for the postbox-header injection.
     * Empty for the Free / locked branch (no actions on locked).
     */
    public static function render_funnels_card_actions(): string
    {
        $state = self::get_funnels_card_state();
        if ($state['locked']) {
            return '';
        }
        // "See templates" reveals the in-card template picker (#7). Shown under the
        // same condition as the "+ Add funnel" CTA (at least one funnel exists and
        // we're below the limit) and placed right beside it via the secondary slot.
        // The panel it toggles lives in funnels-card.php, wired by aria-controls.
        $see_templates = '';
        if ($state['show_add_cta']) {
            $see_templates = '<button type="button" class="button slimstat-gf-see-templates"'
                . ' data-action="toggle-funnel-templates" aria-expanded="false"'
                . ' aria-controls="slimstat-gf-templates-panel">'
                . esc_html__('See templates', 'wp-slimstat')
                . '</button>';
        }
        return self::render_pill_and_cta(
            $state['funnel_count'],
            $state['max_funnels'],
            'open-funnel-builder',
            __('+ Add funnel', 'wp-slimstat'),
            $state['show_add_cta'],
            $see_templates
        );
    }

    /**
     * Renders the Goals report.
     *
     * - When $_args['is_widget'] is true (shortcode, dashboard widget, email
     *   report, CSV fallback), renders the legacy compact table untouched so
     *   downstream surfaces keep working.
     * - Otherwise renders the modern admin card via the goals-card partial.
     */
    public static function show_goals($_args = [])
    {
        $is_widget = !empty($_args['is_widget']);

        if ($is_widget) {
            $goals = get_option('slimstat_goals', []);
            self::show_goals_compact($goals);
            if (wp_doing_ajax()) {
                self::finish_ajax();
                return;
            }
            return;
        }

        // Pull shared state (also consumed by the postbox-header filter callbacks).
        $state        = self::get_goals_card_state();
        $goals        = $state['goals'];
        $max_goals    = $state['max_goals'];
        $active_count = $state['active_count'];
        $is_pro       = $state['is_pro'];

        $dimensions      = wp_slimstat_admin::get_goal_dimensions();
        $operators       = wp_slimstat_admin::get_goal_operators();
        $operator_labels = wp_slimstat_admin::get_goal_operator_labels();
        $consent_notice  = function_exists('wp_has_consent')
            ? __('Goal data reflects visitors who provided statistics consent.', 'wp-slimstat')
            : '';

        include __DIR__ . '/partials/goals-funnels/goals-card.php';

        if (wp_doing_ajax()) {
            self::finish_ajax();
            return;
        }
    }

    /**
     * How many goals or funnels one render may compute aggregates for.
     *
     * The compact renderers below run on whatever request draws the widget — including
     * an **anonymous frontend pageview**, via `[slimstat f=widget w=slim_p9_01]` — and
     * the `raw` exporters run on the email-report cron. Each entry costs a COUNT plus a
     * distinct-visitor count, or for a funnel a whole temp-table chain. Unbounded, that
     * is however many rows the option happens to hold: measured on the reference
     * install (443k rows, cold cache, 12 active goals and 6 funnels stored against tier
     * maxima of 5 and 3) at **65 queries / 3.7 s** for goals and **51 / 1.2 s** for
     * funnels, before this bound. (D14/D40)
     *
     * The default is the site's own tier maximum, so a correctly configured install
     * sees no change — the bound bites only when the stored list exceeds what the tier
     * allows, which is what a Pro-to-free downgrade or an imported option produces.
     *
     * Note what this does NOT do: within the tier maximum a public shortcode render
     * still computes up to that many aggregates on a cache miss. Bounding *that* means
     * deciding a public request may not compute analytics at all, which changes what
     * the shortcode shows on a cold cache — a product decision, not a cleanup.
     *
     * @param int    $tier_max The tier limit for this entry type.
     * @param string $type     'goals' or 'funnels'.
     * @return int
     */
    private static function widget_max_entries(int $tier_max, string $type): int
    {
        /**
         * Filters how many goals or funnels one render computes numbers for.
         *
         * Entries past the bound are still listed, without their numbers.
         *
         * @param int    $max  Defaults to the site's tier maximum for this type.
         * @param string $type 'goals' or 'funnels' — the two have different tier
         *                     defaults and very different per-entry cost, so a site
         *                     must be able to tune them independently.
         */
        return max(0, (int) apply_filters('slimstat_widget_max_entries', $tier_max, $type));
    }

    /**
     * Legacy compact Goals rendering — used by the shortcode and the dashboard widget.
     *
     * NOT by the email report or the CSV/Excel export: those read the `raw` callbacks
     * (get_goals_raw()/get_funnels_raw()) and never reach here. The previous docblock
     * claimed all four, which made this path look far more constrained than it is.
     */
    private static function show_goals_compact(array $goals): void
    {
        if (empty($goals)) {
            echo '<p class="nodata">' . esc_html__('No goals defined yet.', 'wp-slimstat') . '</p>';
        } else {
            // Deliberately not routed through pause_excess_free_goals(): that marks
            // excess goals inactive, and inactive goals are skipped entirely below, so
            // it would make them vanish from the widget rather than appear without
            // numbers — and it persists, on a path that is frequently an anonymous
            // frontend request. See widget_max_entries(). (D14)
            $remaining = self::widget_max_entries((int) apply_filters('slimstat_max_goals', 1), 'goals');
            echo '<table class="slimstat-goals-table widefat"><thead><tr>';
            echo '<th>' . esc_html__('Goal', 'wp-slimstat') . '</th>';
            echo '<th>' . esc_html__('Uniques', 'wp-slimstat') . '</th>';
            echo '<th>' . esc_html__('Total', 'wp-slimstat') . '</th>';
            echo '<th>' . esc_html__('CR%', 'wp-slimstat') . '</th>';
            echo '</tr></thead><tbody>';

            foreach ($goals as $goal) {
                if (empty($goal['active'])) {
                    continue;
                }

                echo '<tr>';
                echo '<td>' . esc_html($goal['name']) . '</td>';

                // Past the budget the goal is still listed — a widget that quietly
                // showed 1 of 5 goals would be worse than a slow one — but its
                // aggregates are not computed on this request.
                if ($remaining <= 0) {
                    echo '<td colspan="3" class="slimstat-goal-deferred">'
                        . esc_html__('Not shown here. Open the Goals report.', 'wp-slimstat')
                        . '</td></tr>';
                    continue;
                }

                $remaining--;
                $data = wp_slimstat_db::get_goal_results($goal);
                echo '<td>' . esc_html(number_format_i18n($data['uniques'])) . '</td>';
                echo '<td>' . esc_html(number_format_i18n($data['total'])) . '</td>';
                echo '<td>' . esc_html($data['cr']) . '%</td>';
                echo '</tr>';
            }
            echo '</tbody></table>';
        }

        if (function_exists('wp_has_consent')) {
            echo '<p class="slimstat-consent-notice"><em>' . esc_html__('Goal data reflects visitors who provided statistics consent.', 'wp-slimstat') . '</em></p>';
        }
    }

    /**
     * Renders the Funnels report.
     *
     * Same branching contract as show_goals(): widget mode (the shortcode and the
     * dashboard widget) keeps the legacy compact markup; admin mode renders the modern
     * funnels card via the funnels-card partial. The email report and the CSV/Excel
     * export do NOT come through here — they read the `raw` callbacks.
     */
    public static function show_funnels($_args = [])
    {
        $is_widget = !empty($_args['is_widget']);

        if ($is_widget) {
            $max_funnels = (int) apply_filters('slimstat_max_funnels', 0);
            $funnels     = $max_funnels > 0 ? get_option('slimstat_funnels', []) : [];
            self::show_funnels_compact($max_funnels, $funnels);
            if (wp_doing_ajax()) {
                self::finish_ajax();
                return;
            }
            return;
        }

        // Pull shared state (also consumed by the postbox-header filter callbacks).
        $state       = self::get_funnels_card_state();
        $funnels     = $state['funnels'];
        $max_funnels = $state['max_funnels'];
        $is_pro      = $state['is_pro'];

        // Compute the SSR funnel data (first funnel only — others lazy-load via AJAX).
        $active_funnel_steps   = [];
        $active_funnel_summary = ['step_count' => 0, 'total_cr' => null, 'unreachable_count' => 0];
        if (!empty($funnels)) {
            $active_funnel_steps = wp_slimstat_db::get_funnel_results($funnels[0]);
            $step_one_visitors   = (int) ($active_funnel_steps[0]['visitors'] ?? 0);
            $total_cr            = null;
            if ($step_one_visitors > 0) {
                $total_cr = (count($active_funnel_steps) > 1)
                    ? $active_funnel_steps[count($active_funnel_steps) - 1]['pct']
                    : 100;
            }
            $unreachable_count = 0;
            foreach ($active_funnel_steps as $step) {
                if (!empty($step['unreachable'])) {
                    $unreachable_count++;
                }
            }
            $active_funnel_summary = [
                'step_count'        => count($active_funnel_steps),
                'total_cr'          => $total_cr,
                'unreachable_count' => $unreachable_count,
            ];
        }

        // Pin the exact window this SSR render resolved so the AJAX funnel/Test reuse
        // the SAME [start,end] (and cache key) verbatim, instead of re-resolving the
        // preset through DateRangeHelper in the site timezone while this path used the
        // legacy UTC day boundaries. Without this, an active funnel and its AJAX-loaded
        // twin land on different windows/keys and disagree by the tz offset. (#1)
        $gf_range_start = (int) (wp_slimstat_db::$filters_normalized['utime']['start'] ?? 0);
        $gf_range_end   = (int) (wp_slimstat_db::$filters_normalized['utime']['end'] ?? 0);

        include __DIR__ . '/partials/goals-funnels/funnels-card.php';

        if (wp_doing_ajax()) {
            self::finish_ajax();
            return;
        }
    }

    /**
     * Legacy compact Funnels rendering — used by the shortcode and the dashboard widget.
     *
     * NOT by the email report or the CSV/Excel export: those read the `raw` callbacks
     * (get_goals_raw()/get_funnels_raw()) and never reach here. The previous docblock
     * claimed all four, which argued for computing every funnel up front to serve
     * no-JS exporters that were never on this path.
     *
     * @param int   $max_funnels The tier maximum, also the default compute budget.
     * @param array $funnels
     */
    private static function show_funnels_compact(int $max_funnels, array $funnels): void
    {
        if ($max_funnels <= 0) {
            echo '<div class="slimstat-funnel--locked"><div class="slimstat-funnel-promo">';
            echo '<div class="slimstat-funnel-mock"><div class="slimstat-funnel-mock-bars">';
            $mock_heights = [200, 140, 80];
            $mock_labels  = [__('Step 1', 'wp-slimstat'), __('Step 2', 'wp-slimstat'), __('Step 3', 'wp-slimstat')];
            foreach ($mock_heights as $i => $h) {
                echo '<div class="slimstat-funnel-mock-step">';
                echo '<div class="slimstat-funnel-mock-bar" style="height:' . (int) $h . 'px;"></div>';
                echo '<div class="slimstat-funnel-mock-label">' . esc_html($mock_labels[$i]) . '</div>';
                echo '</div>';
            }
            echo '</div></div>';
            echo '<div class="slimstat-funnel-overlay">';
            echo '<h3>' . esc_html__('Visualize every step of the journey', 'wp-slimstat') . '</h3>';
            echo '<p>' . esc_html__('Visualize conversion funnels with step-by-step drop-off analysis.', 'wp-slimstat') . '</p>';
            wp_slimstat_admin::get_template('pro-adds', ['text' => __('Unlock funnel reports with Pro.', 'wp-slimstat'), 'campaign' => 'funnel', 'content' => 'widget']);
            echo '</div></div></div>';
            return;
        }

        if (empty($funnels)) {
            echo '<p class="nodata">' . esc_html__('No funnels configured.', 'wp-slimstat') . '</p>';
            return;
        }

        // List every funnel. With more than one we emit a tab strip; the admin JS
        // (goals-funnels.js) hides the inactive panels and switches on click. The tab
        // class is intentionally distinct from the main page's .slimstat-gf-tab so the
        // two delegated handlers never collide. Panels stay visible server-side, so a
        // reader without JS sees every funnel stacked rather than just the first —
        // past the compute budget a panel carries its name and nothing else.
        $multi = count($funnels) > 1;
        // Unique id base per widget render so the tab/panel ARIA ids don't collide
        // when more than one compact widget renders on a page (e.g. two shortcodes).
        static $widget_seq = 0;
        $uid = ++$widget_seq;

        echo '<div class="slimstat-funnel-widget">';

        if ($multi) {
            echo '<div class="slimstat-funnel-wtabs" role="tablist" aria-label="' . esc_attr__('Configured funnels', 'wp-slimstat') . '">';
            foreach ($funnels as $idx => $f) {
                $active  = (0 === $idx);
                $tabId   = 'slimstat-funnel-wtab-' . $uid . '-' . (int) $idx;
                $panelId = 'slimstat-funnel-wpanel-' . $uid . '-' . (int) $idx;
                echo '<button type="button" id="' . esc_attr($tabId) . '"'
                    . ' class="slimstat-funnel-wtab' . ($active ? ' is-active' : '')
                    . '" role="tab" aria-selected="' . ($active ? 'true' : 'false')
                    . '" aria-controls="' . esc_attr($panelId) . '"'
                    . ' title="' . esc_attr($f['name']) . '"'
                    . ' data-funnel-index="' . (int) $idx . '">'
                    . esc_html($f['name']) . '</button>';
            }
            echo '</div>';
        }

        // Each funnel is a temp-table chain; measured at 51 queries / 1.2 s for six on a
        // cold cache over 443k rows. This renders on whatever request draws the widget,
        // including an anonymous frontend pageview via the shortcode, so the number
        // computed per render is bounded. See widget_max_entries(). (D40)
        $remaining = self::widget_max_entries($max_funnels, 'funnels');

        foreach ($funnels as $idx => $funnel) {
            $deferred = ($remaining <= 0);

            // A multi-funnel widget is a real tab interface; pair each panel with
            // its tab. A lone panel gets no tab roles (there is no tab to pair).
            // Built before the budget check: the tab strip above emits aria-controls
            // for EVERY funnel, so a deferred panel still has to carry the id that
            // points back at, or the tab references nothing.
            $panel_attrs = '';
            if ($multi) {
                $panelId     = 'slimstat-funnel-wpanel-' . $uid . '-' . (int) $idx;
                $tabId       = 'slimstat-funnel-wtab-' . $uid . '-' . (int) $idx;
                $panel_attrs = ' role="tabpanel" id="' . esc_attr($panelId) . '" aria-labelledby="' . esc_attr($tabId) . '"';
            }

            echo '<div class="slimstat-funnel-chart' . ($deferred ? ' slimstat-funnel-deferred' : '')
                . '" data-funnel-index="' . (int) $idx . '"' . $panel_attrs . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- panel_attrs contains only fixed role plus esc_attr IDs built above.
            echo '<h4>' . esc_html($funnel['name']) . '</h4>';

            if ($deferred) {
                // Listed, not dropped: the funnel stays discoverable without paying for
                // its chain on this request.
                echo '<p class="slimstat-funnel-summary">'
                    . esc_html__('Not shown here. Open the Funnels report.', 'wp-slimstat')
                    . '</p></div>';
                continue;
            }

            $remaining--;
            $step_results = wp_slimstat_db::get_funnel_results($funnel);
            $step1        = (int) ($step_results[0]['visitors'] ?? 0);

            if ($step1 === 0) {
                echo '<p class="slimstat-funnel-summary">' . esc_html__('No matching visitors in this date range.', 'wp-slimstat') . '</p>';
            } elseif (!empty($step_results)) {
                $step_count = count($step_results);
                $total_cr   = ($step_count > 1) ? $step_results[$step_count - 1]['pct'] : 100;
                echo '<p class="slimstat-funnel-summary">';
                echo esc_html(sprintf(
                    /* translators: 1: step count, 2: conversion rate */
                    __('%1$d-step funnel · %2$s%% conversion rate', 'wp-slimstat'),
                    $step_count,
                    $total_cr
                ));
                echo '</p>';

                echo '<div class="slimstat-funnel-bars">';
                foreach ($step_results as $step) {
                    // Multiply first, divide once, round once. The two-step form
                    // `($step['visitors'] / $step1) * 100` hands round() a double that has
                    // already lost the exact half — 23/40 arrives as 57.49999999999999289457 —
                    // so PHP 8.4+ renders a bar 1% narrower than the ratio it represents. The
                    // sibling expression further down this file already uses this form — named rather than
                    // cited by line, because a line number rots silently the first time anything is
                    // inserted above it, and adding this comment block moved it. ADR-17; PITFALLS 72.
                    $width = $step1 > 0 ? (int) round((100 * $step['visitors']) / $step1) : 0;
                    // A zero-visitor or unreachable step keeps the muted fill (no
                    // brand color), so an empty bar never reads as a healthy step.
                    $zero = empty($step['visitors']) || !empty($step['unreachable']);
                    echo '<div class="slimstat-funnel-step">';
                    echo '<div class="slimstat-funnel-step-label">';
                    echo '<span class="step-name">' . esc_html($step['name']) . '</span>';
                    echo '<span class="step-count">' . esc_html(number_format_i18n($step['visitors'])) . ' (' . esc_html((string) $step['pct']) . '%)</span>';
                    echo '</div>';
                    echo '<div class="slimstat-funnel-bar-track">';
                    echo '<div class="slimstat-funnel-bar-fill"' . ($zero ? ' data-zero' : '') . ' style="width:' . (int) $width . '%;"></div>';
                    echo '</div></div>';
                }
                echo '</div>';
            }

            echo '</div>';
        }

        echo '</div>';
    }

    public static function show_group_by($_args = [])
    {
        if ('on' == wp_slimstat::$settings['async_load'] && !wp_doing_ajax() && empty($_args['is_widget'])) {
            return;
        }
        $all_results = call_user_func($_args['raw'], $_args);

        $results = [];
        if (is_array($all_results) && count($all_results)) {
            $start_from = (!empty($_args['type']) && $_args['type'] === 'recent')
                ? 0
                : self::get_clamped_start(count($all_results), wp_slimstat::$settings['rows_to_show']);
            $results = array_slice(
                $all_results,
                $start_from,
                wp_slimstat::$settings['rows_to_show']
            );
        }

        // Count the results
        $count_page_results = count($results);

        if (0 == $count_page_results) {
            self::empty_state($_args['empty_hint'] ?? '', $_args['empty_title'] ?? '');

            if (defined('DOING_AJAX') && DOING_AJAX) {
                self::finish_ajax();
                return;
            } else {
                return 0;
            }
        }

        echo wp_kses_post(wp_slimstat_db::$debug_message);

        if ('username' === ($_args['column_group'] ?? '')) {
            $group_logins = [];
            foreach ($results as $a_result) {
                if (!empty($a_result['column_group'])) {
                    foreach (explode(';;;', $a_result['column_group']) as $login) {
                        $group_logins[] = $login;
                    }
                }
            }
            self::prime_users_by_login($group_logins);
        }

        foreach ($results as $a_result) {
            if (empty($a_result['counthits'])) {
                $a_result['counthits'] = 0;
            }

            // Under a network merge the rows are PER BLOG (P3), and blog_id arrives from
            // the rewriter's outer select — the same affordance the get_top renderer has
            // at its resource link: without the origin, two /about/ rows from two subsites
            // render with identical labels and hrefs that resolve against the network
            // admin's own site, which is the wrong site for every subsite row.
            $base_url = '';
            if (isset($a_result['blog_id'])) {
                $parsed   = wp_parse_url(get_site_url($a_result['blog_id']));
                $base_url = $parsed['scheme'] . '://' . $parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
            }

            $a_result['resource'] = "<a class='slimstat-font-logout slimstat-tooltip-trigger' target='_blank' title='" . esc_attr(__('Open this URL in a new window', 'wp-slimstat')) . "' href='" . esc_url(self::get_resource_url($a_result['resource'], $a_result['blog_id'] ?? null)) . "'></a> " . esc_html($base_url) . "<a class='slimstat-filter-link' href='" . wp_slimstat_reports::fs_url('resource equals ' . rawurlencode($a_result['resource'] ?? '')) . "'><span dir='auto'>" . self::get_resource_title($a_result['resource']) . '</span></a>';

            $group_markup = [];
            if (!empty($a_result['column_group'])) {
                $exploded_group = explode(';;;', $a_result['column_group']);
                $group_markup   = [];
                foreach ($exploded_group as $a_item) {
                    $user = self::resolve_user_by_login((string) $a_item);
                    if ($user) {
                        $group_markup[] = '<a class="slimstat-filter-link" title="' . esc_attr(__('Filter by element in a group', 'wp-slimstat')) . '" href="' . self::fs_url($_args['column_group'] . ' equals ' . $a_item) . '">' . get_avatar($user->ID, 16) . esc_html( $user->display_name ) . '</a>';
                    } else {
                        $group_markup[] = '<a class="slimstat-filter-link" title="' . esc_attr(__('Filter by element in a group', 'wp-slimstat')) . '" href="' . self::fs_url($_args['column_group'] . ' equals ' . $a_item) . '">' . esc_html( $a_item ) . '</a>';
                    }
                }
            }

            echo sprintf('<p>%s <span>%s</span><br/>', wp_kses_post( $a_result[ 'resource' ] ), esc_html( $a_result[ 'counthits' ] )) . wp_kses_post( implode(', ', $group_markup) ) . '</p>';
        }

        if (! defined('DOING_AJAX') || ! DOING_AJAX) {
            echo '</div>';
        }
        echo wp_kses_post(self::report_pagination($count_page_results, self::get_report_total_count($_args, $all_results)));
        if (! defined('DOING_AJAX') || ! DOING_AJAX) {
            echo '<div>';
        }

        if (!self::$batch_rendering) {
            self::flush_resource_titles();
        }

        if (defined('DOING_AJAX') && DOING_AJAX) {
            self::finish_ajax();
            return;
        }
        return null;
    }

    public static function show_rankings()
    {
        // Remove Alexa ranking code and references
        $options  = ['timeout' => 30, 'headers' => ['Accept' => 'application/json']];
        $site_url = wp_parse_url(home_url(), PHP_URL_HOST);
        if (!empty(wp_slimstat_db::$filters_normalized['resource']) && 'equals' == wp_slimstat_db::$filters_normalized['resource'][0]) {
            $site_url .= wp_slimstat_db::$filters_normalized['resource'][1];
        }
        $site_url = urlencode($site_url);

        // Check if we have a valid transient
        if (false === ($rankings = get_transient('slimstat_ranking_values'))) {
            $rankings = [
                'seomoz_domain_authority' => [
                    0,
                    __('Moz Domain Authority', 'wp-slimstat'),
                    __('A normalized 100-point score representing the likelihood of a domain to rank well in search engine results.', 'wp-slimstat'),
                ],
                'seomoz_equity_backlinks' => [
                    0,
                    __('Moz Backlinks', 'wp-slimstat'),
                    __('Number of external equity links to your website.', 'wp-slimstat'),
                ],
                'seomoz_links' => [
                    0,
                    __('Moz Links', 'wp-slimstat'),
                    __('The number of links (external, equity or nonequity or not) to your homepage.', 'wp-slimstat'),
                ],
            ];

            if (!empty(wp_slimstat::$settings['mozcom_access_id']) && !empty(wp_slimstat::$settings['mozcom_secret_key'])) {
                $expiration_token = time() + 300;
                $binary_signature = @hash_hmac('sha1', wp_slimstat::$settings['mozcom_access_id'] . "\n" . $expiration_token, wp_slimstat::$settings['mozcom_secret_key'], true);
                $binary_signature = urlencode(base64_encode($binary_signature));

                // SeoMoz Equity Links (Backlinks) and MozRank
                $response = @wp_remote_get('https://lsapi.seomoz.com/linkscape/url-metrics/' . $site_url . '?Cols=68719478816&AccessID=' . wp_slimstat::$settings['mozcom_access_id'] . '&Expires=' . $expiration_token . '&Signature=' . $binary_signature, $options);

                if (!is_wp_error($response) && isset($response['response']['code']) && (200 == $response['response']['code']) && !empty($response['body'])) {
                    $response = @json_decode($response['body']);
                    if (is_object($response)) {
                        if (!empty($response->pda)) {
                            $rankings['seomoz_domain_authority'][0] = number_format_i18n(intval($response->pda));
                        }

                        if (!empty($response->ueid)) {
                            $rankings['seomoz_equity_backlinks'][0] = number_format_i18n(intval($response->ueid));
                        }

                        if (!empty($response->uid)) {
                            $rankings['seomoz_links'][0] = number_format_i18n(floatval($response->uid));
                        }
                    }
                }
            }
        }

        foreach ($rankings as $a_ranking) {
            echo '<p>' . wp_kses_post(self::inline_help($a_ranking[2], false)) . esc_html($a_ranking[1]) . '<span>' . esc_html($a_ranking[0]) . '</span></p>';
        }

        if (defined('DOING_AJAX') && DOING_AJAX) {
            self::finish_ajax();
            return;
        }
    }

    /**
     * jsVectorMap (MIT, vendored: no CDN call) draws the Audience Location map. The report screen,
     * the Dashboard widget and the shortcode all come through here, so the map's stylesheet does too.
     */
    public static function enqueue_world_map_assets(): void
    {
        $plugin = dirname(__FILE__, 2);
        wp_enqueue_style('wp-slimstat-world-map', plugins_url('/admin/assets/css/world-map.css', $plugin), [], SLIMSTAT_ANALYTICS_VERSION);
        wp_enqueue_script('slimstat_jsvectormap', plugins_url('/admin/assets/js/jsvectormap/jsvectormap.min.js', $plugin), [], '1.7.0', true);
        wp_enqueue_script('slimstat_jsvectormap_world', plugins_url('/admin/assets/js/jsvectormap/world.js', $plugin), ['slimstat_jsvectormap'], '1.7.0', true);
    }

    /** "123 pageviews · 4.2%": a count and its share of the pageviews in the selected dates and filters. */
    private static function world_map_label(int $visits): string
    {
        $share = wp_slimstat_db::$pageviews > 0 ? 100 * $visits / wp_slimstat_db::$pageviews : 0;

        return sprintf(
            /* translators: 1: pageview count, e.g. "12 pageviews", 2: share of all pageviews, e.g. "4.2". */
            __('%1$s · %2$s%%', 'wp-slimstat'),
            /* translators: %s: pageview count. */
            sprintf(_n('%s pageview', '%s pageviews', $visits, 'wp-slimstat'), number_format_i18n($visits)),
            number_format_i18n($share, 1)
        );
    }

    /**
     * One dot per city in the selected dates and filters, sized by its pageviews: the busiest
     * Map data points cities, biggest first so the small ones are drawn on top and stay hoverable.
     */
    private static function world_map_dots(int $max): array
    {
        if ($max < 1) {
            return [];
        }

        $rows = wp_slimstat_db::get_top([
            'columns'     => 'country, city',
            'where'       => "location <> '' AND city <> ''",
            'more_select' => 'MAX(location) AS location',
            'limit'       => $max,
        ]) ?: [];

        // A network report keeps one row per blog: fold them into one dot per city.
        // ponytail: the limit applies to per-blog rows first, so a city split across many blogs can
        // be undercounted or dropped; merge in SQL if the Network View ever needs exact dots.
        $cities = [];
        foreach ($rows as $row) {
            $key = $row['country'] . '|' . $row['city'];
            if (isset($cities[$key])) {
                $cities[$key]['visits'] += (int) $row['counthits'];
                continue;
            }
            $coords = array_map('floatval', explode(',', (string) $row['location']));
            if (2 === count($coords) && abs($coords[0]) <= 90 && abs($coords[1]) <= 180) {
                $cities[$key] = ['name' => (string) $row['city'], 'country' => strtoupper((string) $row['country']), 'visits' => (int) $row['counthits'], 'coords' => $coords];
            }
        }
        usort($cities, fn ($a, $b) => $b['visits'] <=> $a['visits']);

        return array_map(
            fn ($city) => $city + ['label' => self::world_map_label($city['visits'])],
            array_slice($cities, 0, $max)
        );
    }

    /** Audience Location (slim_p6_01): country shading plus one dot per city, in the selected dates and filters. */
    public static function show_world_map($_args = [])
    {
        self::enqueue_world_map_assets();
        // Async mode loads the map with the report batch; querying here too would run it twice.
        if ('on' == wp_slimstat::$settings['async_load'] && !wp_doing_ajax() && empty($_args['is_widget'])) {
            return;
        }

        $countries     = wp_slimstat_db::get_top('country') ?: [];
        $country_stats = [];
        $map_countries = [];

        foreach ($countries as $a_country) {
            $code         = strtolower((string)($a_country['country'] ?? ''));
            $visits       = (int) $a_country['counthits'];
            $percent      = (wp_slimstat_db::$pageviews > 0) ? round((100 * $visits / wp_slimstat_db::$pageviews), 2) : 0;
            $country_name = wp_slimstat_i18n::get_string('c-' . ($a_country['country'] ?? ''));

            $country_stats[] = [
                'code'    => $code,
                'name'    => $country_name,
                'visits'  => $visits,
                'percent' => $percent,
            ];
            $map_countries[strtoupper($code)] = [
                'name'   => $country_name,
                'visits' => $visits,
                'label'  => self::world_map_label($visits),
            ];
        }

        usort($country_stats, fn ($a, $b) => $b['visits'] <=> $a['visits']);
        $top_countries = array_slice($country_stats, 0, 5);
        $max_dots      = (int) (wp_slimstat::$settings['max_dots_on_map'] ?? 0);
        $by_country    = 'on' === (wp_slimstat::$settings['geolocation_country'] ?? 'on');
        $dots          = $by_country ? [] : self::world_map_dots($max_dots);
        $provider      = wp_slimstat::resolve_geolocation_provider();
        /* translators: %s: pageview count. */
        $no_pageviews = sprintf(_n('%s pageview', '%s pageviews', 0, 'wp-slimstat'), number_format_i18n(0));
        if (!is_network_admin()) {
            $settings_url = get_admin_url($GLOBALS['blog_id'], 'admin.php?page=slimconfig&amp;tab=');
        } else {
            $settings_url = network_admin_url('admin.php?page=slimconfig&amp;tab=');
        }
        ?>

        <div class="map-container">
            <div class="slimstat-map-area">
                <div id="map_slim_p6_01" role="img" aria-label="<?php esc_attr_e('World map of pageviews by country and city', 'wp-slimstat'); ?>"></div>
                <?php if ([] !== $map_countries): ?>
                    <div class="slimstat-map-legend">
                        <?php if ([] !== $dots): ?>
                            <span class="slimstat-map-legend-item">
                                <span class="slimstat-map-legend-dots" aria-hidden="true"><i></i><i></i><i></i></span>
                                <?php
                                if (count($dots) >= $max_dots) {
                                    /* translators: %s: number of cities drawn on the map. */
                                    echo esc_html(sprintf(_n('Top %s city: bigger dot, more pageviews', 'Top %s cities: bigger dot, more pageviews', $max_dots, 'wp-slimstat'), number_format_i18n($max_dots)));
                                } else {
                                    esc_html_e('Cities: bigger dot, more pageviews', 'wp-slimstat');
                                }
                                ?>
                            </span>
                        <?php endif; ?>
                        <span class="slimstat-map-legend-item">
                            <span class="slimstat-map-legend-scale" aria-hidden="true"></span>
                            <?php esc_html_e('Countries: darker, more pageviews', 'wp-slimstat'); ?>
                        </span>
                    </div>
                    <?php if ([] === $dots && !$by_country && $max_dots > 0): ?>
                        <p class="slimstat-map-hint"><?php esc_html_e('City dots appear as new visits are recorded.', 'wp-slimstat'); ?></p>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($by_country && false !== $provider && current_user_can(wp_slimstat::$settings['capability_can_admin'])): ?>
                    <p class="slimstat-map-hint">
                        <?php
                        /* translators: %s: URL of the Geolocation precision setting. */
                        echo wp_kses_post(sprintf(__('To see which cities your visitors come from, set Geolocation precision to City in <a href="%s" class="noslimstat">Settings</a>.', 'wp-slimstat'), esc_url($settings_url . '2#geolocation_country')));
                        ?>
                    </p>
                <?php endif; ?>
            </div>
            <div class="top-countries-wrap">
                <div class="top-countries">
                    <?php if ([] !== $top_countries): ?>
                        <h4><?php esc_html_e('Top Countries', 'wp-slimstat'); ?></h4>
                    <?php endif; ?>
                    <?php
                    // Provider-aware GeoIP notice (world map): only for DB providers when DB file is missing
                    $uses_db  = in_array($provider, \SlimStat\Services\GeoService::DB_PROVIDERS, true);
                    $db_missing = false;
                    if ($uses_db) {
                        try {
                            $service    = new \SlimStat\Services\Geolocation\GeolocationService($provider, []);
                            $db_missing = !file_exists($service->getProvider()->getDbPath());
                        } catch (\Throwable $e) {
                            $db_missing = true;
                        }
                    }
                    if ($uses_db && $db_missing) {
                        /* translators: %s: URL of the geolocation settings section. */
                        echo wp_kses_post(sprintf(__("Geolocation is unavailable for new visits. Previously collected locations remain in reports. <a href='%s' class='noslimstat'>Check Settings</a>.", 'wp-slimstat'), esc_url($settings_url . '2#wp-slimstat-third-party-libraries')));
                        echo '<br>';
                    }
                    ?>
                    <?php foreach ($top_countries as $country): ?>
                        <?php // Opens the city drilldown (admin/assets/js/country-cities.js). ?>
                        <div class="country-bar" role="button" tabindex="0" aria-haspopup="dialog" data-slimstat-country="<?php echo esc_attr($country['code']); ?>">
                            <div class="country-flag-container">
                                <?php
                    $flag_rel  = '/admin/assets/images/flags/' . strtolower((string)($country['code'] ?? '')) . '.svg';
                    $image_url = realpath(SLIMSTAT_ANALYTICS_DIR . $flag_rel)
                        ? SLIMSTAT_ANALYTICS_URL . $flag_rel
                        : SLIMSTAT_ANALYTICS_URL . '/admin/assets/images/unk.png';
                    echo '<img class="country-flag" src="' . esc_url($image_url) . '" width="32" height="32" alt="' . esc_attr($country['code']) . '" />';
                        ?>
                            </div>
                            <strong><?php echo esc_html($country['name']) ?></strong>
                            <div class="bar-container">
                                <div class="bar-fill" style="width: <?php echo esc_attr((string) $country['percent']) ?>%;"></div>
                            </div>
                            <span><?php echo esc_html((string) $country['percent']); ?>%</span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <script type="text/javascript">
            (function () {
                const countries = <?php echo wp_json_encode((object) $map_countries, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
                const dots = <?php echo wp_json_encode($dots, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
                const none = <?php echo wp_json_encode($no_pageviews, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
                const values = {};
                // Fifth root, like the polynomial scale of the previous map: one big country does not wash out the rest.
                Object.keys(countries).forEach(code => { values[code] = Math.pow(countries[code].visits, 0.2); });
                // Names are stored visitor data: textContent only, never HTML. The class carries the
                // tooltip's styles, so a jsVectorMap from another plugin keeps its own look.
                const tip = (tooltip, title, line) => {
                    const h3 = document.createElement('h3');
                    const p = document.createElement('p');
                    h3.textContent = title;
                    p.textContent = line;
                    const el = tooltip.getElement();
                    el.classList.add('slimstat-map-tooltip');
                    el.replaceChildren(h3, p);
                };
                // Dot area follows pageviews: radius 3px to 14px by square root, so twice the pageviews
                // reads as twice the ink. A lone city gets a middle size rather than the biggest.
                const most = dots.length ? dots[0].visits : 1;
                const markers = dots.map(dot => ({
                    name: dot.name,
                    coords: dot.coords,
                    style: { initial: { r: 1 === dots.length ? 8 : 3 + 11 * Math.sqrt(dot.visits / most) } },
                }));
                // Opens the city drilldown (admin/assets/js/country-cities.js).
                const drill = code => {
                    if (window.SlimStatCountryCities) {
                        window.SlimStatCountryCities.open(code, countries[code] ? countries[code].name : '');
                    }
                };
                const draw = () => new jsVectorMap({
                    selector: '#map_slim_p6_01',
                    map: 'world',
                    zoomOnScroll: false,
                    regionStyle: { initial: { fill: '#E6E8EE', stroke: '#ffffff', strokeWidth: 0.5 } },
                    visualizeData: { scale: ['#C9CEDB', '#7A839E'], values },
                    markers,
                    markerStyle: {
                        initial: { fill: '#E7294B', fillOpacity: 0.7, stroke: '#ffffff', strokeWidth: 1, strokeOpacity: 1 },
                        hover: { fill: '#E7294B', fillOpacity: 1, cursor: 'pointer' },
                    },
                    onRegionTooltipShow: (event, tooltip, code) => {
                        const country = countries[code];
                        tip(tooltip, country ? country.name : tooltip.text(), country ? country.label : none);
                    },
                    onMarkerTooltipShow: (event, tooltip, index) => tip(tooltip, dots[index].name, dots[index].label),
                    onRegionClick: (event, code) => drill(code),
                    onMarkerClick: (event, index) => drill(dots[index].country),
                });
                // jsVectorMap measures its box only when drawn or asked, and cannot recover from a 0x0 box,
                // which is what a refreshed report has while it fades in. Draw once the box has a size, then
                // follow layout changes; a hidden box (fading out) is left alone.
                const start = () => {
                    // A refreshed report replaces the box: stop watching the old one, drop its map and tooltip.
                    const old = window.SlimStatWorldMap;
                    if (old) {
                        old.observer.disconnect();
                        if (old.map) {
                            old.map.destroy();
                        }
                    }
                    const box = document.getElementById('map_slim_p6_01');
                    const state = window.SlimStatWorldMap = { map: null };
                    let width = 0;
                    // Width only: the map sets its own height, so reacting to height changes redraws forever.
                    state.observer = new ResizeObserver(() => {
                        if (!box.offsetWidth || box.offsetWidth === width) {
                            return;
                        }
                        width = box.offsetWidth;
                        if (state.map) {
                            state.map.updateSize();
                        } else {
                            state.map = draw();
                        }
                    });
                    state.observer.observe(box);
                };
                // Footer scripts have run by DOMContentLoaded; an AJAX-loaded report finds them loaded.
                if ('loading' === document.readyState) {
                    document.addEventListener('DOMContentLoaded', start);
                } else {
                    start();
                }
            })();
        </script>

        <?php
        if (defined('DOING_AJAX') && DOING_AJAX) {
            self::finish_ajax();
            return;
        }
    }

    /**
     * Build the additive "edit user profile" link for an Access Log author cell (#273).
     * Returns '' when the current user cannot edit the target — get_edit_user_link()
     * returns '' in that case, so the link is silently skipped.
     */
    public static function get_edit_profile_link($_user_id)
    {
        $edit_link = get_edit_user_link($_user_id);
        if (!$edit_link) {
            return '';
        }
        return " <a href='" . esc_url($edit_link) . "' class='slimstat-author-profile-link slimstat-tooltip-trigger' title='" . esc_attr__('Edit user profile', 'wp-slimstat') . "'><i class='slimstat-font-edit'></i></a>";
    }

    public static function get_search_terms_info($_searchterms = '', $_referer = '', $_serp_only = false)
    {
        $query_details     = '';
        $search_terms_info = '';

        if (!$_referer) {
            $_referer = '';
        }

        parse_str($_referer, $query_parse_str);

        if (isset($query_parse_str['source']) && ([] !== $query_parse_str['source'] && ('' !== $query_parse_str['source'] && '0' !== $query_parse_str['source'])) && !$_serp_only) {
            $query_details = __('src', 'wp-slimstat') . (': ' . esc_html($query_parse_str[ 'source' ]));
        }

        if (isset($query_parse_str['cd']) && ('' !== $query_parse_str['cd'] && '0' !== $query_parse_str['cd'] && [] !== $query_parse_str['cd'])) {
            $query_details = __('serp', 'wp-slimstat') . (': ' . esc_html($query_parse_str[ 'cd' ]));
        }

        if ('' !== $query_details && '0' !== $query_details) {
            $query_details = sprintf('(%s)', $query_details);
        }

        if (!empty($_searchterms) && '_' != $_searchterms) {
            $search_terms_info = htmlentities($_searchterms, ENT_QUOTES, 'UTF-8') . ' ' . $query_details;
        }
        return $search_terms_info;
    }

    /**
     * Generate the HTML that lists all the filters currently used
     */
    public static function get_filters_html($_filters_array = [])
    {
        $filters_html = '';

        if (!empty($_filters_array)) {
            foreach ($_filters_array as $a_filter_label => $a_filter_details) {
                if (!array_key_exists($a_filter_label, wp_slimstat_db::$columns_names) || false !== strpos($a_filter_label, 'no_filter')) {
                    continue;
                }

                $filter_value = 0 === strpos($a_filter_label, 'utm_') || in_array($a_filter_label, ['traffic_source', 'resource'], true)
                    ? $a_filter_details[1] : str_replace('\\', '', $a_filter_details[1]);
                $a_filter_value_no_slashes = in_array($a_filter_details[0], wp_slimstat_db::$valueless_operators, true) ? '' : htmlentities($filter_value, ENT_QUOTES, 'UTF-8');
                $filters_html .= '<li>' . strtolower(wp_slimstat_db::$columns_names[$a_filter_label][0]) . ' ' . esc_html(wp_slimstat_db::$operator_names[$a_filter_details[0]] ?? str_replace('_', ' ', $a_filter_details[0])) . sprintf(" %s <a class='slimstat-filter-link slimstat-font-cancel' title='", $a_filter_value_no_slashes) . htmlentities(__('Remove filter for', 'wp-slimstat'), ENT_QUOTES, 'UTF-8') . ' ' . wp_slimstat_db::$columns_names[$a_filter_label][0] . "' href='" . self::fs_url($a_filter_label . ' equals ') . "'></a></li>";
            }
        }

        if ('' !== $filters_html && '0' !== $filters_html) {
            $filters_html = sprintf("<ul class='slimstat-filter-list'>%s</ul><a href='#' id='slimstat-save-filter' class='slimstat-filter-action-button button-secondary noslimstat' data-filter-array='", $filters_html) . htmlentities(wp_json_encode($_filters_array), ENT_QUOTES, 'UTF-8') . "'>" . __('Save', 'wp-slimstat') . '</a>';
        }

        if ('' !== $filters_html && '0' !== $filters_html) {
            $filters_html .= '<a href="' . self::fs_url() . '" id="slimstat-remove-all-filters" class="button-secondary slimstat-filter-action-button noslimstat">' . __('Reset All', 'wp-slimstat') . '</a>';
        }

        return $filters_html;
    }

    /**
     * A report card's <h3>. The info icon shares a no-wrap span with the title's last word, so a
     * title that wraps never leaves the icon alone on a line of its own (QA D1).
     */
    public static function header_title($title, $tooltip)
    {
        $title = esc_html($title);
        $cut   = strrpos($title, ' ');
        $cut   = false === $cut ? 0 : $cut + 1;

        return '<h3>' . substr($title, 0, $cut) . '<span class="slimstat-nowrap">' . substr($title, $cut) . $tooltip . '</span></h3>';
    }

    public static function fs_url($_filters_string = '')
    {
        // Allow only legitimate requests
        if (!is_admin()) {
            return '';
        }

        // Dashboard widgets have no admin.php page; drill down in Real-time.
        $screen = 'dashboard' === wp_slimstat_admin::$current_screen ? 'slimview1' : wp_slimstat_admin::$current_screen;
        $request_uri = admin_url('admin.php') . '?page=' . $screen;

        // Avoid XSS attacks ( why would the owner try to hack into his/her own website though? )
        if (!empty($_SERVER['HTTP_REFERER']) && is_string($_SERVER['HTTP_REFERER'])) {
            $parsed_referer = wp_parse_url(esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER'])) ?: '');
            if (!$parsed_referer || (isset($parsed_referer['scheme']) && ('' !== $parsed_referer['scheme'] && '0' !== $parsed_referer['scheme']) && !in_array(strtolower($parsed_referer['scheme']), ['http', 'https']))) {
                return '';
            }
        }

        $fn = wp_slimstat_db::parse_filters($_filters_string);

        // Detect filters being removed (passed with operator but no value)
        $filters_to_remove = [];
        if (!empty($_filters_string)) {
            $matches = explode('&&&', $_filters_string);
            foreach ($matches as $a_match) {
                // Keep this regex aligned with wp_slimstat_db::parse_filters() (#305).
                preg_match('/([^\s]+)\s([^\s]+)(?:\s(.+))?/', urldecode($a_match), $a_filter);
                // "operator present, value absent" is a removal signal — EXCEPT for
                // value-less operators (is_empty/is_not_empty), which are real filters. See #305.
                if (!empty($a_filter[1])
                    && (!isset($a_filter[3]) || trim($a_filter[3]) === '')
                    && !in_array($a_filter[2] ?? '', wp_slimstat_db::$valueless_operators, true)) {
                    $filters_to_remove[$a_filter[1]] = $a_filter[2];
                }
            }
        }

        // Columns
        if (!empty($fn['columns'])) {
            foreach ($fn['columns'] as $a_key => $a_filter) {
                $value = 0 === strpos($a_key, 'utm_') || in_array($a_key, ['traffic_source', 'resource'], true)
                    ? $a_filter[1] : str_replace('=', '%3D', $a_filter[1]);
                $request_uri .= sprintf('&amp;fs%%5B%s%%5D=', $a_key) . urlencode($a_filter[0] . ' ' . $value);
            }
        }

        // Include filters being removed with operator only (no value) so JS can detect and remove them
        foreach ($filters_to_remove as $a_key => $operator) {
            $request_uri .= sprintf('&amp;fs%%5B%s%%5D=', $a_key) . urlencode($operator);
        }

        // Date ranges
        if (!empty($fn['date'])) {
            foreach ($fn['date'] as $a_key => $a_filter) {
                if (isset($a_filter)) {
                    $request_uri .= sprintf('&amp;fs%%5B%s%%5D=', $a_key) . urlencode('equals ' . $a_filter);
                }
            }
        }

        // Misc filters
        if (!empty($fn['misc'])) {
            foreach ($fn['misc'] as $a_key => $a_filter) {
                $request_uri .= sprintf('&amp;fs%%5B%s%%5D=', $a_key) . urlencode('equals ' . $a_filter);
            }
        }

        return esc_url($request_uri);
    }

    /** Resolve a stored request path against its originating site. */
    public static function get_resource_url($resource, $blog_id = null)
    {
        // Some PHP builds replace non-ASCII bytes while parsing an unencoded URL.
        $resource = preg_replace_callback('/[\x80-\xff]/', static function ($match) { return rawurlencode($match[0]); }, $resource ?? '');
        // KSES can mistake a colon inside a relative URL's query for its scheme.
        return WP_Http::make_absolute_url($resource, get_site_url($blog_id));
    }

    /** @var array<string,bool> Per-request negative cache for primed logins absent from wp_users. */
    private static $missing_user_logins = [];

    /**
     * Normalize a sanitized WordPress user_login for case-insensitive cache lookup
     * (matching MySQL's user_login collation while preserving non-ASCII characters).
     */
    private static function normalize_user_login_cache_key(string $sanitized): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($sanitized, 'UTF-8') : strtolower($sanitized);
    }

    /**
     * Resolve a WordPress user by login, short-circuiting logins already proven absent
     * by prime_users_by_login() so guest/deleted accounts do not fire N+1 wp_users queries.
     *
     * @return \WP_User|false
     */
    public static function resolve_user_by_login(string $login)
    {
        if ('' === $login) {
            return false;
        }
        // Match WP_User::get_data_by('login', ...) by using non-strict sanitize_user() so
        // non-ASCII WordPress logins are never stripped to empty strings.
        $sanitized = function_exists('sanitize_user') ? sanitize_user($login, false) : $login;
        if ('' === $sanitized) {
            return false;
        }
        $cache_key = self::normalize_user_login_cache_key($sanitized);
        if (isset(self::$missing_user_logins[$cache_key])) {
            return false;
        }
        $user = get_user_by('login', $login);
        if (!$user) {
            self::$missing_user_logins[$cache_key] = true;
            return false;
        }
        return $user;
    }

    /**
     * Batch-prime WordPress's user and usermeta object caches for a list of logins
     * so row renderers calling resolve_user_by_login() avoid N+1 wp_users queries,
     * including repeated misses for non-WP guest commenter names.
     */
    public static function prime_users_by_login(array $logins): void
    {
        if (!function_exists('get_users') || !function_exists('sanitize_user')) {
            return;
        }

        $missing = [];
        foreach ($logins as $login) {
            if (!is_string($login) || '' === $login) {
                continue;
            }
            $sanitized = sanitize_user($login, false);
            if ('' === $sanitized) {
                continue;
            }
            $cache_key = self::normalize_user_login_cache_key($sanitized);
            if (isset($missing[$cache_key]) || isset(self::$missing_user_logins[$cache_key])) {
                continue;
            }
            if (function_exists('wp_cache_get') && false !== wp_cache_get($sanitized, 'userlogins')) {
                continue;
            }
            $missing[$cache_key] = $sanitized;
        }

        if ([] === $missing) {
            return;
        }

        // Batch-fetch missing users and their metadata in two IN(...) queries instead of 2*N.
        // Pass blog_id = 0 so multisite lookups query wp_users network-wide (matching
        // get_user_by('login', ...)) instead of excluding valid network users who are not
        // members of the current subsite, and avoiding an unnecessary capabilities JOIN.
        $found = get_users([
            'blog_id'     => 0,
            'login__in'   => array_values($missing),
            'fields'      => 'all_with_meta',
            'count_total' => false,
        ]);

        $found_logins = [];
        if (is_array($found)) {
            foreach ($found as $user) {
                if (is_object($user) && isset($user->user_login) && is_string($user->user_login)) {
                    $found_key = self::normalize_user_login_cache_key(sanitize_user($user->user_login, false));
                    if ('' !== $found_key) {
                        $found_logins[$found_key] = true;
                    }
                }
            }
        }
        foreach ($missing as $cache_key => $_sanitized_login) {
            if (!isset($found_logins[$cache_key])) {
                self::$missing_user_logins[$cache_key] = true;
            }
        }
    }

    /** Flush newly resolved resource titles once per widget/batch instead of once per row. */
    public static function flush_resource_titles(): void
    {
        if (self::$resource_titles_dirty && is_array(self::$resource_titles)) {
            self::$resource_titles_dirty = false;
            set_transient('slimstat_resource_titles', self::$resource_titles, 1800);
        }
    }

    /** Build a per-request map of relative term URLs to term names once on first non-post miss. */
    private static function get_term_url_map(): array
    {
        if (null !== self::$term_url_map) {
            return self::$term_url_map;
        }

        self::$term_url_map = [];
        $home_url           = get_home_url();
        $relative_home      = wp_parse_url($home_url, PHP_URL_PATH);
        if (!$relative_home) {
            $relative_home = '';
        }

        foreach (['category', 'tag'] as $taxonomy) {
            $all_terms = get_terms(['taxonomy' => $taxonomy]);
            if (is_wp_error($all_terms) || !is_array($all_terms)) {
                continue;
            }
            foreach ($all_terms as $a_term) {
                $term_link = get_term_link($a_term, $taxonomy);
                if (!is_wp_error($term_link)) {
                    $rel = str_replace($home_url, $relative_home, $term_link);
                    self::$term_url_map[$rel][] = $a_term->name;
                }
            }
        }

        return self::$term_url_map;
    }

    /** Attempts to convert a permalink into a post title. */
    public static function get_resource_title($_resource = '')
    {
        // Ensure $_resource is never null to avoid PHP 8.1+ deprecation warnings
        $_resource = $_resource ?? '';

        if ('on' != wp_slimstat::$settings['convert_resource_urls_to_titles']) {
            return htmlentities(rawurldecode($_resource), ENT_QUOTES, 'UTF-8');
        }

        // Do we already have this value in our transient cache?
        $cache_index = md5((string)$_resource);
        if (!isset(self::$resource_titles) || !is_array(self::$resource_titles)) {
            $transient             = get_transient('slimstat_resource_titles');
            self::$resource_titles = is_array($transient) ? $transient : [];
        }
        if (!empty(self::$resource_titles[$cache_index])) {
            return self::$resource_titles[$cache_index];
        }

        self::$resource_titles[$cache_index] = $_resource;

        // Is this a post or a page?
        $post_id = url_to_postid($_resource);

        if ($post_id > 0) {
            self::$resource_titles[$cache_index] = the_title_attribute(['post' => $post_id, 'echo' => false]);

            // Encode URLs to avoid XSS attacks
            if (self::$resource_titles[$cache_index] == $_resource) {
                self::$resource_titles[$cache_index] = esc_html(self::$resource_titles[$cache_index]);
            }
        } // Is this a category or tag permalink?
        else {
            $term_map   = self::get_term_url_map();
            $term_names = $term_map[$_resource] ?? [];

            if ([] !== $term_names) {
                self::$resource_titles[$cache_index] = esc_html(implode(',', $term_names));
            } else {
                self::$resource_titles[$cache_index] = esc_html(self::$resource_titles[$cache_index]);
            }
        }

        // Defer transient write so row loops flush once instead of writing wp_options per row.
        self::$resource_titles_dirty = true;
        if (!self::$resource_titles_shutdown_registered && function_exists('add_action')) {
            self::$resource_titles_shutdown_registered = true;
            add_action('shutdown', [self::class, 'flush_resource_titles']);
        }
        return self::$resource_titles[$cache_index];
    }

    public static function inline_help($_text = '', $_echo = true)
    {
        if (is_admin() && !empty($_text)) {
            // CVE-2026-7634: defang attacker-controlled $_text. wp_kses_post preserves
            // the formatting tags existing tooltips rely on.
            $wrapped_text = sprintf("<span class='dashicons dashicons-editor-help slimstat-tooltip-trigger corner'><span class='slimstat-tooltip-content'>%s</span></span>", wp_kses_post($_text));
        } else {
            $wrapped_text = '';
        }
        if ($_echo) {
            echo wp_kses_post($wrapped_text);
        } else {
            return $wrapped_text;
        }
        return null;
    }

    protected static function _check_args($_args = [])
    {

        // When called from the WP Dashboard, the action passes 2 arguments: post_id (empty) and array of arguments
        $_args = empty($_args[1]) ? $_args[0] : $_args[1];

        if (!is_array($_args)) {
            $_args = [];
        }

        $report_id = 0;

        // Is this an Ajax request?
        if (!empty($_POST['report_id'])) {
            check_ajax_referer('meta-box-order', 'security');
            if (!empty($_POST['slimstat_force_refresh']) && class_exists('\SlimStat\Utils\Query')) {
                \SlimStat\Utils\Query::bypassLiveCache(true);
            }
            // Let's make sure the request is coming from an authorized source
            $report_id = sanitize_key(wp_unslash($_POST['report_id']));
        } elseif (!empty($_args['id'])) {
            $report_id = $_args['id'];
        }

        if (!empty(self::$reports[$report_id]) && is_array(self::$reports[$report_id])) {
            // Default values
            $_args = array_merge([
                'title'         => '',
                'callback'      => '',
                'callback_args' => [],
                'classes'       => [],
                'locations'     => [],
                'tooltip'       => '',
            ], self::$reports[$report_id]);
        }

        // Preserve the compact Dashboard presentation when the widget loads through AJAX.
        if (wp_doing_ajax() && class_exists('wp_slimstat_admin') && 'dashboard' === wp_slimstat_admin::$current_screen
            && in_array($report_id, wp_slimstat_admin::COMPACT_DASHBOARD_REPORTS, true)) {
            $_args['callback_args']['is_widget'] = true;
        }

        // Default callback args
        if (!empty($_args['callback_args'])) {
            $_args['callback_args'] = array_merge([
                'type'                => '',
                'columns'             => '',
                'where'               => '',
                'having'              => '',
                'as_column'           => '',
                'filter_op'           => 'equals',
                'outer_select_column' => '',
                'aggr_function'       => 'MAX',
                'use_date_filters'    => true,
                'results_per_page'    => wp_slimstat::$settings['rows_to_show'],
                'criteria'            => '',
            ], $_args['callback_args']);
        }

        return $_args;
    }
}
