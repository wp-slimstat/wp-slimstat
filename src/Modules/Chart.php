<?php

namespace SlimStat\Modules;

// don't load directly.
if (! defined('ABSPATH')) {
    header('Status: 403 Forbidden');
    header('HTTP/1.1 403 Forbidden');
    exit;
}

use SlimStat\Components\View;
use SlimStat\Helpers\DataBuckets;
use SlimStat\Utils\Query;

class Chart
{
    public const DAY = 86400;

    public const YEAR = 365 * self::DAY;

    private const GRANULARITIES = ['yearly', 'monthly', 'weekly', 'daily', 'hourly'];

    private const CHART_TYPES = ['line', 'bar'];

    /**
     * How coarsely the end of a today-inclusive window is quantised, and how long the
     * resulting cache entry lives.
     *
     * Deliberately one number for both jobs: the bucket makes the key stable long
     * enough to be hit, the TTL bounds staleness at one bucket. Two constants could
     * drift into a cache that is written and never read.
     *
     * 60s matches the once-a-minute cadence `adminbar-realtime.js` refreshes at, so a
     * chart is never more out of date than the figures printed beside it.
     *
     * @see \wp_slimstat_db::CACHE_RANGE_BUCKET_SECONDS for the same technique applied
     *      to the goal and funnel transients (D33).
     */
    private const CACHE_LIVE_BUCKET_SECONDS = 60;

    private array $args = [];

    private array $data = [];

    private array $prevData = [];

    private array $chartLabels = [];

    private array $translations = [];

    public function showChart(array $args): void
    {
        $this->init($args);
		self::enqueueAssets($this->args);
        $this->renderChart();
    }

    /** Read the same chart dataset without enqueuing assets or rendering HTML. */
    public function reportData(array $args): array
    {
        $this->init($args);
        return ['data' => $this->data, 'labels' => $this->chartLabels];
    }

    public static function ajaxFetchChartData()
    {
        check_ajax_referer('slimstat_chart_nonce', 'nonce');

        if (!class_exists('\wp_slimstat_admin')) {
            include_once SLIMSTAT_DIR . '/admin/index.php';
        }
        if (!\wp_slimstat_admin::can_view_stats()) {
            wp_send_json_error(['message' => __('Insufficient permissions', 'wp-slimstat')]);
        }

        $args = isset($_POST['args']) && is_string($_POST['args'])
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Decode JSON before validating chart arguments; granularity is checked against the fixed allowlist.
            ? json_decode(wp_unslash($_POST['args']), true) : null;
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Decode JSON before validating chart arguments; granularity is checked against the fixed allowlist.
        $granularity = $_POST['granularity'] ?? 'daily';
        if (!is_string($granularity) || !in_array($granularity, self::GRANULARITIES, true)) {
            wp_send_json_error(['message' => __('Invalid granularity', 'wp-slimstat')]);
        }
        if (!is_array($args)) {
            wp_send_json_error(['message' => __('Invalid chart arguments', 'wp-slimstat')]);
        }
        foreach (['start', 'end'] as $key) {
            $timestamp = filter_var($args[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ((!is_int($args[$key] ?? null) && !is_string($args[$key] ?? null)) || false === $timestamp) {
                wp_send_json_error(['message' => __('Invalid chart arguments', 'wp-slimstat')]);
            }
            $args[$key] = $timestamp;
        }
        if ($args['end'] < $args['start']) {
            wp_send_json_error(['message' => __('Invalid chart arguments', 'wp-slimstat')]);
        }
        foreach (['chart_data', 'filters', 'chart_labels'] as $key) {
            if (isset($args[$key]) && !is_array($args[$key])) {
                wp_send_json_error(['message' => __('Invalid chart arguments', 'wp-slimstat')]);
            }
        }
        foreach (['data1', 'data2', 'where'] as $key) {
            if (isset($args['chart_data'][$key]) && !is_string($args['chart_data'][$key])) {
                wp_send_json_error(['message' => __('Invalid chart arguments', 'wp-slimstat')]);
            }
        }
        foreach ($args['filters'] ?? [] as $filter) {
            if (!is_array($filter) || !isset($filter[0], $filter[1])
                || !is_string($filter[0]) || !is_scalar($filter[1])) {
                wp_send_json_error(['message' => __('Invalid chart arguments', 'wp-slimstat')]);
            }
        }

        if (!class_exists('\wp_slimstat_db')) {
            include_once SLIMSTAT_DIR . '/admin/view/wp-slimstat-db.php';
        }
        if (empty(\wp_slimstat_db::$columns_names) || empty(\wp_slimstat_db::$filters_normalized)) {
            \wp_slimstat_db::init();
        }

        // Restore filters from args if provided; validate column keys against known schema
        if (!empty($args['filters']) && is_array($args['filters'])) {
            $allowed_columns = array_keys(\wp_slimstat_db::$columns_names);
            foreach ($args['filters'] as $col => $val) {
                if (in_array($col, $allowed_columns, true)) {
                    \wp_slimstat_db::$filters_normalized['columns'][$col] = $val;
                }
            }
        }

        // Posted chart state must never replace the server-enforced author scope.
        if ('on' === (\wp_slimstat::$settings['restrict_authors_view'] ?? 'off')
            && !current_user_can('manage_options') && !empty($GLOBALS['current_user']->user_login)) {
            \wp_slimstat_db::$filters_normalized['columns']['author'] = ['equals', $GLOBALS['current_user']->user_login];
        }

        \wp_slimstat_db::$filters_normalized['utime']['start'] = $args['start'];
        \wp_slimstat_db::$filters_normalized['utime']['end']   = $args['end'];
        \wp_slimstat_db::$filters_normalized['utime']['range'] = $args['end'] - $args['start'];

        try {
            $chart               = new self();
            $args['granularity'] = $granularity;
            $chart->init($args);
            wp_send_json_success([
                'args'         => $chart->args,
                'data'         => $chart->data,
                'totals'       => self::summarizeTotals($chart->data['totals'] ?? []),
                'prev_data'    => $chart->prevData,
                'chart_labels' => $chart->chartLabels,
                'translations' => $chart->translations,
            ]);
        } catch (\Exception $exception) {
            wp_send_json_error(['message' => $exception->getMessage()]);
        }
    }

    protected function countDays(int $start, int $end): int
    {
        return max(1, intval(($end - $start) / self::DAY) + 1);
    }

    private function init(array $args): void
    {
        $normalized         = $this->normalizeArgs($args);
        $this->args         = $normalized;
        $this->data         = $this->fetchChartData($normalized);
        $this->prevData     = $this->extractPreviousData($this->data);
        $this->translations = [
            'previous_period'         => __('-- Previous Period', 'wp-slimstat'),
            'previous_period_tooltip' => __('Click Tap “Previous Period” to hide or show the previous period line.', 'wp-slimstat'),
            'today'                   => __('Today', 'wp-slimstat'),
            '30_days_ago'             => __('30 Days ago', 'wp-slimstat'),
            'day_ago'                 => __('Day ago', 'wp-slimstat'),
            'year_ago'                => __('Year ago', 'wp-slimstat'),
            'now'                     => __('Now', 'wp-slimstat'),
        ];
        $this->chartLabels = $this->args['chart_labels'] ?? array_keys($this->data['datasets']);
    }

    private function normalizeArgs(array $args): array
    {
        $defaults = [
            'start'      => \wp_slimstat_db::$filters_normalized['utime']['start'],
            'end'        => \wp_slimstat_db::$filters_normalized['utime']['end'],
            'chart_type' => 'line',
        ];
        $args = array_merge($defaults, $args);

        // Validate chart type
        if (!in_array($args['chart_type'], self::CHART_TYPES, true)) {
            $args['chart_type'] = 'line';
        }

        $args['granularity'] = $this->detectGranularity($args);
        $args['rangeDays']   = $this->countDays($args['start'], $args['end']);

        // Preserve active filters for AJAX requests
        if (!isset($args['filters'])) {
            $args['filters'] = \wp_slimstat_db::$filters_normalized['columns'] ?? [];
        }

        // Ensure chart_data is present with defaults
        if (!isset($args['chart_data'])) {
            $args['chart_data'] = [
                'data1' => 'COUNT( id )',
                'data2' => 'COUNT( DISTINCT ip )',
            ];
        }

        return $args;
    }

    private function detectGranularity(array $args): string
    {
        if (isset($args['granularity']) && in_array($args['granularity'], self::GRANULARITIES, true)) {
            return $args['granularity'];
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page/date/presentation selection; no privileged mutation is performed by this input.
        if (!empty($_REQUEST['granularity']) && in_array($_REQUEST['granularity'], self::GRANULARITIES, true)) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page/date/presentation selection; no privileged mutation is performed by this input.
            return sanitize_text_field(wp_unslash($_REQUEST['granularity']));
        }

        $diff = $args['end'] - $args['start'];

        if ($diff > 1.5 * self::YEAR) {
            return 'yearly';
        }

        if ($diff > 90 * self::DAY) {
            return 'monthly';
        }

        if ($diff > 7 * self::DAY) {
            return 'weekly';
        }

        if ($diff > 2 * self::DAY) {
            return 'daily';
        }

        return 'hourly';
    }

    private function fetchChartData(array $args): array
    {
        // Quantise the live end BEFORE anything else reads $args, so the WHERE and the
        // current-vs-previous CASE describe the same window. The end is otherwise `now`
        // to the second and the cache key derives from the generated SQL, so the key
        // moved every render and the cache could never be hit — the same defect as the
        // goal transients (D33). Enabling caching without this achieves nothing. Cost:
        // the last <60s of today is ignored, well inside the hourly granularity.
        //
        // Not routed through Query::processDateRange(), which already splits a
        // today-inclusive range into a cached historical half and a live half. Four
        // reasons, recorded because "just use the builder" is the obvious cleanup and
        // it would silently break the coarse granularities:
        //   1. getSplitDateRanges() matches ONE contiguous `dt BETWEEN`; this predicate
        //      is current OR previous in a single clause.
        //   2. $end is also inlined into the SELECT list's CASE label, so splitting the
        //      WHERE alone still leaves a key that moves every second.
        //   3. mergeGroupResults() sums 'counthits', not v1/v2, and for WEEK/MONTH/YEAR
        //      the bucket containing today appears in BOTH halves — it would keep one
        //      and discard the other's counts.
        //   4. getAll() takes the split path whenever it matches, regardless of whether
        //      caching is on, so this would apply even with the cache disabled.
        $todayStart = intdiv((int) \wp_slimstat::now(), self::DAY) * self::DAY;
        $isLive     = ($args['end'] >= $todayStart);

        if ($isLive) {
            $args['end'] = (int) (floor($args['end'] / self::CACHE_LIVE_BUCKET_SECONDS) * self::CACHE_LIVE_BUCKET_SECONDS);
        }

        $prevArgs = $this->calculatePreviousArgs($args);
        $sqlInfo  = $this->buildSql($args, $prevArgs);

        // Historical windows are immutable, so each period keeps a reusable 24h query cache.
        // Live windows move every 60s (including prevStart), so they share ONE combined cache
        // entry (in the external object cache when available for zero wp_options writes, or a
        // single 60s transient on shared hosts — never doubling wp_options writes per miss).
        $results      = [];
        $totals       = [];
        $liveCacheKey = '';
        $liveCacheHit = false;

        if ($isLive) {
            $db           = \wp_slimstat::$wpdb ?? $GLOBALS['wpdb'];
            // Prefix with wp_slimstat_query_ so Clear Cache, upgrade sweeps, and E2E helpers
            // flush live chart transients alongside query transients automatically.
            $liveCacheKey = 'wp_slimstat_query_chart_' . substr(Query::cacheHash($db, (string) ($sqlInfo['cache_sig'] ?? '')), 0, 16);
            if (!Query::isLiveCacheBypassed()) {
                $cached = self::getLiveChartCache($liveCacheKey);
                if (null !== $cached) {
                    $results      = $cached['results'];
                    $totals       = $cached['totals'];
                    $liveCacheHit = true;
                }
            }
        }

        if (!$liveCacheHit) {
            // Each period runs its own 1-level GROUP BY <bucket> WITH ROLLUP instead of a
            // combined 2-level GROUP BY period, <bucket> WITH ROLLUP. That avoids computing
            // (and discarding) a 180-day (NULL, NULL) COUNT(DISTINCT) grand total that spills
            // out of tmp_table_size, drops the per-row CASE/period sort, and keeps each half
            // inside Wave 4A's lossless primary-key range pruning window.
            $periodQueries = ['current' => $sqlInfo['current'] ?? null];
            if (self::comparisonEnabled() && isset($sqlInfo['previous']) && $sqlInfo['previous'] instanceof Query) {
                $periodQueries['previous'] = $sqlInfo['previous'];
            }

            $failed = false;
            foreach ($periodQueries as $periodName => $periodQuery) {
                if (!$periodQuery instanceof Query) {
                    continue;
                }
                if (!$isLive) {
                    $periodQuery->allowCaching(true, DAY_IN_SECONDS);
                }
                $rows = $periodQuery->getAll();
                if ($periodQuery->failed()) {
                    // Fail symmetrically like the legacy single query so a transient DB error on
                    // one half never renders real current numbers next to a fake zero previous period.
                    $results = [];
                    $totals  = [];
                    $failed  = true;
                    break;
                }

                // A bucket expression over a valid dt is never NULL, so dt IS NULL identifies
                // this period's ROLLUP total row on every supported MySQL version.
                foreach ($rows as $row) {
                    $dt = self::rowField($row, 'dt');
                    if (is_array($row)) {
                        $row['period'] = $periodName;
                    } elseif (is_object($row)) {
                        $row->period = $periodName;
                    }
                    if (null === $dt) {
                        $totals[] = $row;
                        continue;
                    }
                    $results[] = $row;
                }
            }

            if ($isLive && !$failed && '' !== $liveCacheKey) {
                self::setLiveChartCache($liveCacheKey, $results, $totals);
            }
        }

        $data = $this->processResults(
            $results,
            $totals,
            $sqlInfo['params'],
            $args['start'],
            $args['end'],
            $prevArgs['start'],
            $prevArgs['end']
        );
        if (!self::comparisonEnabled()) {
            $data['datasets_prev'] = [];
            $data['prev_labels'] = [];
            $data['totals'] = array_slice($data['totals'], 0, 1);
        }
        return $data;
    }

    private function calculatePreviousArgs(array $args): array
    {
        // SQL ranges are inclusive: use the same number of seconds without sharing an endpoint.
        $length = $args['end'] - $args['start'] + 1;
        return ['start' => $args['start'] - $length, 'end' => $args['start'] - 1];
    }

    private function buildSql(array $args, array $prevArgs): array
    {
        $range = $args['end'] - $args['start'];

        $common = [
            'start' => $prevArgs['start'],
            'end'   => $prevArgs['end'],
            'range' => $range,
        ];

        switch ($args['granularity']) {
            case 'hourly':
                return $this->sqlFor('HOUR', $args, $common);
            case 'daily':
                return $this->sqlFor('DAY', $args, $common);
            case 'monthly':
                return $this->sqlFor('MONTH', $args, $common);
            case 'weekly':
                return $this->sqlFor('WEEK', $args, $common);
            case 'yearly':
                return $this->sqlFor('YEAR', $args, $common);
            default:
                throw new \WP_Error('invalid_granularity');
        }
    }

    private function sqlFor(string $gran, array $args, array $prevArgs): array
    {
        $data1 = $args['chart_data']['data1'] ?? '';
        $data2 = $args['chart_data']['data2'] ?? '';
        
        // Validate SQL expressions to prevent SQL injection
        $data1 = $this->validateSqlExpression($data1);
        $data2 = $this->validateSqlExpression($data2);
        
        // Ensure timestamps are integers (defense in depth)
        $start = absint($args['start']);
        $end   = absint($args['end']);
        $prevStart = absint($prevArgs['start']);
        $prevEnd = absint($prevArgs['end']);

        // Build WHERE clause from active filters (excluding time filters)
        $filterWhere = $this->buildFilterWhere();

        // Add chart-specific WHERE clause if provided.
        // SECURITY: $args['chart_data']['where'] arrives via $_POST in the AJAX
        // path (ajaxFetchChartData) and is later inlined into raw SQL through
        // Query::whereRaw() with no parameter binding. To prevent SQL injection
        // (Patchstack disclosure, CVSS 8.5), require the supplied clause to
        // match — after whitespace normalization — one of the WHERE strings
        // declared by a report registered in wp_slimstat_reports::$reports.
        if (!empty($args['chart_data']['where'])) {
            // Reject non-string input before normalization. Chart.php does not
            // declare(strict_types=1), so casting an array (E_WARNING) or an
            // object without __toString (fatal Error → 500) would otherwise
            // produce noisy logs or crash the AJAX handler instead of the
            // generic security rejection below.
            if (!is_string($args['chart_data']['where'])) {
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain exception diagnostics, not HTML output; presentation layers escape or JSON-encode caught messages.
                throw new \Exception(__('Invalid chart filter expression.', 'wp-slimstat'));
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }
            $normalized = self::normalizeSqlWhitespace($args['chart_data']['where']);
            $allowed    = self::getAllowedWhereClauses();
            if (!isset($allowed[$normalized])) {
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain exception diagnostics, not HTML output; presentation layers escape or JSON-encode caught messages.
                throw new \Exception(__('Invalid chart filter expression.', 'wp-slimstat'));
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }
            $canonical   = $allowed[$normalized]; // splice trusted text, never the user-derived $normalized
            // Wrap: allowlisted clauses may contain a top-level OR that would
            // otherwise rebind and drop the preceding AND filters.
            $wrapped     = '(' . $canonical . ')';
            $filterWhere = !empty($filterWhere) ? $filterWhere . ' AND ' . $wrapped : $wrapped;
        }

        // One probe per request, shared with DataBuckets, which asks the same question
        // of the same connection. The sign below is INVERTED relative to it, and that
        // is INTENTIONAL: FROM_UNIXTIME(dt) returns server-local time while CONVERT_TZ
        // declares its source as UTC, so the inversion cancels the implicit shift and
        // produces actual UTC. DataBuckets then applies the offset for display.
        $totalOffsetSeconds = DataBuckets::serverTimezoneOffset();
        $sign               = ($totalOffsetSeconds < 0) ? '+' : '-';
        $abs                = abs($totalOffsetSeconds);
        $h                  = floor($abs / 3600);
        $m                  = floor(($abs % 3600) / 60);
        $tzOffset           = sprintf('%s%02d:%02d', $sign, $h, $m);

        $startOfWeek = (int) get_option('start_of_week', 1); // default Monday

        // On UTC database servers (offset = 0), HOUR/DAY/WEEK bucket timestamps are exact
        // integer multiples of 3600 / 86400 / 604800 seconds — avoiding four nested datetime
        // conversions (FROM_UNIXTIME/CONVERT_TZ/DATE_FORMAT/UNIX_TIMESTAMP) per scanned row.
        // Epoch 0 (1970-01-01) was Thursday (dow=4), so shifting by ((4 - startOfWeek + 7) % 7)
        // days aligns every 7-day bucket cleanly to the configured start_of_week.
        // Non-UTC servers keep the CONVERT_TZ path to honor server-local DST rules.
        $isUtcServer = (0 === $totalOffsetSeconds);

        switch ($gran) {
            case 'HOUR':
                $dtExpr = $isUtcServer
                    ? 'FLOOR(dt / 3600) * 3600'
                    : sprintf("UNIX_TIMESTAMP(DATE_FORMAT(CONVERT_TZ(FROM_UNIXTIME(dt), '+00:00', '%s'), '%%Y-%%m-%%d %%H:00:00'))", $tzOffset);
                break;
            case 'DAY':
                $dtExpr = $isUtcServer
                    ? 'FLOOR(dt / 86400) * 86400'
                    : sprintf("UNIX_TIMESTAMP(DATE_FORMAT(CONVERT_TZ(FROM_UNIXTIME(dt), '+00:00', '%s'), '%%Y-%%m-%%d'))", $tzOffset);
                break;
            case 'MONTH':
                $dtExpr = sprintf("UNIX_TIMESTAMP(DATE_FORMAT(CONVERT_TZ(FROM_UNIXTIME(dt), '+00:00', '%s'), '%%Y-%%m-01'))", $tzOffset);
                break;
            case 'WEEK':
                if ($isUtcServer) {
                    $weekShift = ((4 - ($startOfWeek % 7) + 7) % 7) * 86400;
                    $dtExpr    = 0 === $weekShift
                        ? 'FLOOR(dt / 604800) * 604800'
                        : sprintf('FLOOR((dt + %d) / 604800) * 604800 - %d', $weekShift, $weekShift);
                } else {
                    $dtExpr = sprintf("UNIX_TIMESTAMP(DATE_FORMAT(DATE_SUB(CONVERT_TZ(FROM_UNIXTIME(dt), '+00:00', '%s'), INTERVAL ((DAYOFWEEK(CONVERT_TZ(FROM_UNIXTIME(dt), '+00:00', '%s')) - 1 - %d + 7) %% 7) DAY), '%%Y-%%m-%%d'))", $tzOffset, $tzOffset, $startOfWeek);
                }
                break;
            case 'YEAR':
                $dtExpr = sprintf("UNIX_TIMESTAMP(STR_TO_DATE(CONCAT(YEAR(CONVERT_TZ(FROM_UNIXTIME(dt), '+00:00', '%s')), '-01-01'), '%%Y-%%m-%%d'))", $tzOffset);
                break;
            default:
                throw new \WP_Error('invalid_granularity');
        }

        $periods = [
            'HOUR'  => ['label' => 'Y/m/d H:00:00'],
            'DAY'   => ['label' => 'Y/m/d'],
            'MONTH' => ['label' => 'F Y'],
            'WEEK'  => ['label' => 'Y/m/d'],
            'YEAR'  => ['label' => 'Y'],
        ];

        // When both chart series count the exact same nullable column (e.g. outbound_resource
        // or username), excluding NULL rows before GROUP BY WITH ROLLUP is mathematically
        // lossless for COUNT(col) / COUNT(DISTINCT col) and avoids hashing/sorting 90%+ NULL rows.
        $sharedCountCol = self::sparseSharedCountColumn($data1, $data2);
        if (null !== $sharedCountCol && false === stripos($filterWhere, $sharedCountCol . ' IS NOT NULL')) {
            $nonNullClause = $sharedCountCol . ' IS NOT NULL';
            $filterWhere   = !empty($filterWhere) ? $filterWhere . ' AND ' . $nonNullClause : $nonNullClause;
        }

        // Build single-period grouped queries via Query builder (1-level WITH ROLLUP per period).
        // No ORDER BY: MySQL below 8.0.12 rejects ORDER BY with ROLLUP outright, the supported
        // floor is 5.6, and processResults() keys every row into DataBuckets by (dt, period).
        $fields = implode(",\n                ", [
            $dtExpr . ' AS dt',
            'MIN(dt) AS sort_dt',
            $data1 . ' AS v1',
            $data2 . ' AS v2',
        ]);

        $buildPeriodQuery = static function (int $rangeStart, int $rangeEnd) use ($fields, $filterWhere, $dtExpr): Query {
            $query = Query::select($fields)
                ->from($GLOBALS['wpdb']->prefix . 'slim_stats')
                ->whereRaw('(dt BETWEEN %d AND %d)', [$rangeStart, $rangeEnd]);

            if (!empty($filterWhere)) {
                $query->whereRaw($filterWhere);
            }

            $query->groupBy($dtExpr . ' WITH ROLLUP');

            return $query;
        };

        $currentQuery  = $buildPeriodQuery($start, $end);
        $previousQuery = self::comparisonEnabled() ? $buildPeriodQuery($prevStart, $prevEnd) : null;
        $cacheSig      = implode('|', [
            $GLOBALS['wpdb']->prefix . 'slim_stats',
            $fields,
            $filterWhere,
            $dtExpr,
            $start,
            $end,
            self::comparisonEnabled() ? $prevStart . '-' . $prevEnd : 'no-cmp',
        ]);

        return [
            'current'   => $currentQuery,
            'previous'  => $previousQuery,
            'cache_sig' => $cacheSig,
            'params'    => ['label' => $periods[$gran]['label'], 'gran' => $gran],
        ];
    }

    /**
     * Read the single combined 60s live chart entry from external object cache (when active)
     * or a single transient on shared hosts.
     *
     * @return array{results:array,totals:array}|null
     */
    private static function getLiveChartCache(string $cacheKey): ?array
    {
        try {
            if (self::canUseExternalObjectCache()) {
                $raw = wp_cache_get($cacheKey, Query::LIVE_CACHE_GROUP);
                if (is_array($raw) && isset($raw['results'], $raw['totals']) && is_array($raw['results']) && is_array($raw['totals'])) {
                    return $raw;
                }
                return null;
            }

            $raw = get_transient($cacheKey);
            if (!is_string($raw)) {
                return null;
            }
            $decoded = json_decode($raw, true);
            if (JSON_ERROR_NONE === json_last_error() && is_array($decoded) && isset($decoded['results'], $decoded['totals']) && is_array($decoded['results']) && is_array($decoded['totals'])) {
                return $decoded;
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    /**
     * Store the combined live chart result under a single key so split period queries never
     * double wp_options transient writes (and write zero wp_options rows with Redis/Memcached).
     */
    private static function setLiveChartCache(string $cacheKey, array $results, array $totals): void
    {
        try {
            if (self::canUseExternalObjectCache()) {
                wp_cache_set($cacheKey, ['results' => $results, 'totals' => $totals], Query::LIVE_CACHE_GROUP, self::CACHE_LIVE_BUCKET_SECONDS);
                return;
            }

            $payload = ['results' => $results, 'totals' => $totals];
            $encoded = function_exists('wp_json_encode')
                ? wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_string($encoded)) {
                set_transient($cacheKey, $encoded, self::CACHE_LIVE_BUCKET_SECONDS);
            }
        } catch (\Throwable $e) {
            // Cache writes are best-effort; never fail a chart render.
        }
    }

    private static function canUseExternalObjectCache(): bool
    {
        return function_exists('wp_using_ext_object_cache')
            && wp_using_ext_object_cache()
            && function_exists('wp_cache_get')
            && function_exists('wp_cache_set');
    }

    /**
     * Return the column name when both validated chart series are COUNT([DISTINCT] col) over
     * the exact same nullable column, or null otherwise (preserving NULL-IP counts when data1
     * is COUNT(id) and data2 is COUNT(DISTINCT ip)).
     */
    private static function sparseSharedCountColumn(string $data1, string $data2): ?string
    {
        $pattern = '/^COUNT\(\s*(?:DISTINCT\s+)?([a-z_][a-z0-9_]*)\s*\)$/i';
        if (!preg_match($pattern, $data1, $m1) || !preg_match($pattern, $data2, $m2)) {
            return null;
        }

        $col1 = strtolower($m1[1]);
        $col2 = strtolower($m2[1]);
        if ($col1 !== $col2 || in_array($col1, ['id', 'dt', 'visit_id'], true)) {
            return null;
        }

        return $col1;
    }

    /**
     * Build WHERE clause from active filters (excluding time filters)
     *
     * @return string SQL WHERE clause conditions or empty string
     */
    private function buildFilterWhere(): string
    {
        if (!class_exists('\wp_slimstat_db')) {
            return '';
        }

        // Get active filters (excluding time filters)
        if (empty(\wp_slimstat_db::$filters_normalized['columns'])) {
            return '';
        }

        $whereClauses = [];

        foreach (\wp_slimstat_db::$filters_normalized['columns'] as $column => $filterData) {
            // Skip addon filters
            if (false !== strpos($column, 'addon_')) {
                continue;
            }

            $operator = $filterData[0] ?? 'equals';
            $value    = $filterData[1] ?? '';

            $clause = \wp_slimstat_db::get_single_where_clause($column, $operator, $value);

            if (!empty($clause)) {
                $whereClauses[] = $clause;
            }
        }

        if (empty($whereClauses)) {
            return '';
        }

        return implode(' AND ', $whereClauses);
    }

    /**
     * Validates SQL expressions to prevent SQL injection attacks.
     * Uses a predefined metrics system for maximum security.
     *
     * @param string $expression The SQL expression to validate
     * @return string The safe SQL expression
     * @throws \Exception If the expression is invalid or potentially malicious
     */
    private function validateSqlExpression(string $expression): string
    {
        // Remove extra whitespace and normalize
        $expression = preg_replace('/\s+/', ' ', trim($expression));

        // Empty expressions default to COUNT(*)
        if (empty($expression)) {
            return 'COUNT(*)';
        }

        // Define allowed columns from wp_slim_stats table
        $allowedColumns = [
            'id', 'ip', 'other_ip', 'username', 'email',
            'country', 'location', 'city',
            'referer', 'resource', 'searchterms', 'notes', 'visit_id',
            'server_latency', 'page_performance',
            'browser', 'browser_version', 'browser_type', 'platform',
            'language', 'fingerprint', 'user_agent',
            'resolution', 'screen_width', 'screen_height',
            'content_type', 'category', 'author', 'content_id',
            'outbound_resource',
            'tz_offset', 'dt_out', 'dt'
        ];

        // Define allowed aggregate functions
        $allowedFunctions = ['COUNT', 'SUM', 'AVG', 'MAX', 'MIN'];

        // Strict pattern matching with anchors to prevent bypass attempts
        // Pattern 1: COUNT(*) or SUM(*) etc (no spaces allowed in function name)
        if (preg_match('/^(COUNT|SUM|AVG|MAX|MIN)\s*\(\s*\*\s*\)$/i', $expression, $matches)) {
            $function = strtoupper($matches[1]);
            return $function . '(*)';
        }

        // Pattern 2: COUNT(column) or COUNT( column )
        if (preg_match('/^(COUNT|SUM|AVG|MAX|MIN)\s*\(\s*([a-z_][a-z0-9_]*)\s*\)$/i', $expression, $matches)) {
            $function = strtoupper($matches[1]);
            $column = strtolower($matches[2]);

            if (!in_array($function, $allowedFunctions, true)) {
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain exception diagnostics, not HTML output; presentation layers escape or JSON-encode caught messages.
                throw new \Exception(__('Invalid SQL function in chart data expression', 'wp-slimstat'));
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }

            if (!in_array($column, $allowedColumns, true)) {
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain exception diagnostics, not HTML output; presentation layers escape or JSON-encode caught messages.
                throw new \Exception(__('Invalid column name in chart data expression', 'wp-slimstat'));
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }

            // Use esc_sql as additional protection (though column is whitelisted)
            return $function . '( ' . esc_sql($column) . ' )';
        }

        // Pattern 3: COUNT(DISTINCT column) or COUNT( DISTINCT column )
        if (preg_match('/^(COUNT|SUM|AVG|MAX|MIN)\s*\(\s*DISTINCT\s+([a-z_][a-z0-9_]*)\s*\)$/i', $expression, $matches)) {
            $function = strtoupper($matches[1]);
            $column = strtolower($matches[2]);

            if (!in_array($function, $allowedFunctions, true)) {
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain exception diagnostics, not HTML output; presentation layers escape or JSON-encode caught messages.
                throw new \Exception(__('Invalid SQL function in chart data expression', 'wp-slimstat'));
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }

            if (!in_array($column, $allowedColumns, true)) {
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain exception diagnostics, not HTML output; presentation layers escape or JSON-encode caught messages.
                throw new \Exception(__('Invalid column name in chart data expression', 'wp-slimstat'));
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }

            // Use esc_sql as additional protection (though column is whitelisted)
            return $function . '( DISTINCT ' . esc_sql($column) . ' )';
        }

        // If none of the patterns match, reject the expression
        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain exception diagnostics, not HTML output; presentation layers escape or JSON-encode caught messages.
        throw new \Exception(__('Invalid SQL expression in chart data. Only whitelisted aggregate functions on valid columns are allowed.', 'wp-slimstat'));
        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
    }

    /**
     * Allowlist of legitimate chart `where` clauses harvested from every report
     * registered in wp_slimstat_reports::$reports (including those added by
     * third-party Pro addons via the `slimstat_reports_info` filter).
     *
     * Rebuilt per request because dynamic clauses (home_url(), date_i18n(...))
     * are evaluated at init() time.
     *
     * @return array<string,string> normalized-clause => canonical clause text
     */
    private static function getAllowedWhereClauses(): array
    {
        static $cache = null;
        if (null !== $cache) {
            return $cache;
        }

        if (!class_exists('\wp_slimstat_reports')) {
            $reportsFile = SLIMSTAT_DIR . '/admin/view/wp-slimstat-reports.php';
            if (file_exists($reportsFile)) {
                include_once $reportsFile;
            }
        }
        if (!class_exists('\wp_slimstat_reports')) {
            // Don't cache the failure — let a later call retry once the file
            // has had a chance to load (e.g. via a downstream filter).
            return [];
        }

        \wp_slimstat_reports::init();

        $cache = [];
        foreach ((array) \wp_slimstat_reports::$reports as $report) {
            $where = $report['callback_args']['chart_data']['where'] ?? null;
            // Skip non-string values defensively — a third-party report could
            // register an array/object/null; normalizeSqlWhitespace is typed
            // for string and Chart.php does not declare(strict_types=1).
            if (!is_string($where) || '' === $where) {
                continue;
            }
            $normalized = self::normalizeSqlWhitespace($where);
            if ('' !== $normalized) {
                $cache[$normalized] = $where;
            }
        }

        return $cache;
    }

    /**
     * Both sides of the `where` allowlist comparison must run through the
     * same whitespace normalization for the equality check to be sound.
     */
    private static function normalizeSqlWhitespace(string $sql): string
    {
        return trim(preg_replace('/\s+/', ' ', $sql));
    }

    /**
     * One field from a result row that may be a stdClass or ARRAY_A. Six call sites had
     * grown six inline copies of this duality, and the object branches lacked the
     * missing-key guard their array twins had. Null when absent — load-bearing for the
     * ROLLUP split, where `dt IS NULL` identifies a super-row.
     */
    private static function rowField($row, string $key)
    {
        return is_object($row) ? ($row->{$key} ?? null) : ($row[$key] ?? null);
    }

    /** Current/previous totals shared by the initial render and the AJAX refresh; previous only when its row exists. */
    public static function summarizeTotals(array $rows): array
    {
        $totals = ['current' => ['v1' => (int) ($rows[0]->v1 ?? 0), 'v2' => (int) ($rows[0]->v2 ?? 0)]];
        if (isset($rows[1])) {
            $totals['previous'] = ['v1' => (int) ($rows[1]->v1 ?? 0), 'v2' => (int) ($rows[1]->v2 ?? 0)];
        }
        return $totals;
    }

    private static function comparisonEnabled(): bool
    {
        return 'on' === (\wp_slimstat::$settings['comparison_chart'] ?? 'on');
    }

    private function processResults(array $rows, array $totals, array $params, int $start, int $end, int $prevStart, int $prevEnd): array
    {
        // ROLLUP omits an empty period. Keep explicit slots for both consumers.
        $totalsObjects = [
            (object) ['v1' => 0, 'v2' => 0, 'period' => 'current'],
            (object) ['v1' => 0, 'v2' => 0, 'period' => 'previous'],
        ];
        foreach ($totals as $total) {
            $period = self::rowField($total, 'period');
            if (!in_array($period, ['current', 'previous'], true)) { continue; }
            $totalsObjects['current' === $period ? 0 : 1] = (object) [
                'v1' => (int) self::rowField($total, 'v1'),
                'v2' => (int) self::rowField($total, 'v2'),
                'period' => $period,
            ];
        }

        $buckets = new DataBuckets($params['label'], $params['gran'], $start, $end, $prevStart, $prevEnd, $totalsObjects);
        foreach ($rows as $row) {
            $dt     = (int) self::rowField($row, 'dt');
            $v1     = (int) self::rowField($row, 'v1');
            $v2     = (int) self::rowField($row, 'v2');
            $period = (string) self::rowField($row, 'period');
            $buckets->addRow($dt, $v1, $v2, $period);
        }

        return $buckets->toArray();
    }

    private function extractPreviousData(array $data): array
    {
        $prev             = $data;
        $prev['datasets'] = $prev['datasets_prev'] ?? [];
        unset($prev['datasets_prev']);

        return $prev;
    }

	/**
	 * Enqueue chart assets and localize their request context.
	 *
	 * @param array $args Optional chart arguments; omitted arguments leave the end date unset.
	 */
	public static function enqueueAssets(array $args = []): void
	{
		wp_enqueue_script(
			'slimstat_chartjs',
			plugins_url('/admin/assets/js/chartjs/chart.min.js', SLIMSTAT_FILE),
			[],
			'4.2.1',
			true
		);
		wp_enqueue_script(
			'slimstat_chart',
			plugins_url('/admin/assets/js/slimstat-chart.js', SLIMSTAT_FILE),
			['slimstat_chartjs', 'wp-i18n'],
			SLIMSTAT_ANALYTICS_VERSION,
			true
		);
		wp_localize_script('slimstat_chart', 'slimstat_chart_vars', [
			// Use a relative admin-ajax path for the admin chart to avoid cross-origin issues in dev setups
			'ajax_url'        => admin_url('admin-ajax.php', 'relative'),
			'nonce'           => wp_create_nonce('slimstat_chart_nonce'),
			'end_date'        => $args['end'] ?? null,
			'end_date_string' => isset($args['end']) ? gmdate('Y/m/d H:i:s', $args['end']) : null,
			'timezone'        => get_option('timezone_string') ?: 'UTC',
			'start_of_week'   => get_option('start_of_week', 1),
			/* translators: %s: metric name, such as Search Terms. */
			'previous_series' => __('Previous %s', 'wp-slimstat'),
		]);
	}

    private function renderChart(): void
    {
        View::load('modules/chart-view', [
            'args'         => $this->args,
            'data'         => $this->data,
            'prevData'     => $this->prevData,
            'chartLabels'  => $this->chartLabels,
            'translations' => $this->translations,
        ]);
    }

    /**
     * Get supported chart types
     *
     * @return array<string>
     */
    public static function get_supported_chart_types(): array
    {
        return self::CHART_TYPES;
    }
}
