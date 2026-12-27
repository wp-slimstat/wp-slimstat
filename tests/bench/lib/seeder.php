<?php
/**
 * Benchmark data seeder, driven by measured distributions.
 *
 * Uniform synthetic data flatters every index: uniform URLs give perfect
 * selectivity, uniform visit_ids give a bounce rate of zero, and a table with
 * no bots is ~28% smaller than reality. This seeder samples from
 * tests/bench/seed-profile.json (and overlays such as seed-profile-i8.json,
 * seed-profile-verify.json, and seed-profile-v6.json), so the shapes that
 * actually decide query plans are preserved:
 *
 *   - URL skew — a handful of paths carry most traffic
 *   - true cardinality — the tail is synthesised up to the measured distinct
 *     count, because selectivity is what indexes live or die on
 *   - 92.9% single-pageview visits — bounce, exit and pages-per-visit reports
 *     are meaningless without it
 *   - ~27.7% bots, ~77.5% NULL referers, ~14.3% NULL fingerprints
 *
 * Legacy profiles (`seed-profile.json`, `i8`, `verify`) keep their exact legacy
 * column set and RFC 5737 (`203.0.113.%`) marker so existing CI/Docker gates
 * remain byte-compatible. The `seed-profile-v6.json` overlay activates the
 * `realistic` block: wide IPv4/IPv6 cardinality, returning visitors, correlated
 * device/UA/geo dimensions, diurnal/weekly time curves + active live visits,
 * v6 Acquisition/UTM/City/UA-dimension/cookieless columns, batched multi-event
 * seeding, and optional heatmap/ecommerce/WP-entity population.
 *
 * @package wp-slimstat-tests
 */

declare(strict_types=1);

if (!class_exists('SlimStat_Bench_Rng')) {
    /**
     * Fast, local xorshift32 PRNG (no global mt_srand side effects, PHP 7.4+ safe).
     *
     * Passing an explicit integer seed makes any seeded dataset reproducible.
     * Passing null seeds from random_int() once, then generates numbers in-process
     * without per-call CSPRNG syscalls.
     */
    final class SlimStat_Bench_Rng
    {
        /** @var int */
        private $state;

        /** @var bool */
        private $is64;

        public function __construct(?int $seed = null)
        {
            $this->is64 = PHP_INT_SIZE >= 8;
            $raw        = $seed !== null ? $seed : random_int(1, 2147483646);
            $mask       = $this->is64 ? 0xffffffff : 0x7fffffff;
            $s          = $raw & $mask;
            $this->state = $s === 0 ? 0x6d2b79f5 : $s;
        }

        private function nextUint(): int
        {
            $x = $this->state;
            if ($this->is64) {
                $x = ($x ^ (($x << 13) & 0xffffffff)) & 0xffffffff;
                $x ^= ($x >> 17);
                $x = ($x ^ (($x << 5) & 0xffffffff)) & 0xffffffff;
                $this->state = $x === 0 ? 1 : $x;
                return $this->state;
            }
            // 32-bit PHP fallback (Park-Miller LCG).
            $x = (int) (($x * 48271) % 2147483647);
            $this->state = $x <= 0 ? 1 : $x;
            return $this->state;
        }

        public function nextInt(int $min, int $max): int
        {
            if ($max <= $min) {
                return $min;
            }
            $span = $max - $min + 1;
            return $min + ($this->nextUint() % $span);
        }

        public function chance(float $p): bool
        {
            if ($p <= 0.0) {
                return false;
            }
            if ($p >= 1.0) {
                return true;
            }
            return $this->nextInt(1, 1000000) <= (int) round($p * 1000000);
        }

        /** @param list<mixed> $items */
        public function pickOne(array $items)
        {
            return $items[$this->nextInt(0, count($items) - 1)];
        }
    }
}

if (!class_exists('SlimStat_Bench_Seeder')) {
    /**
     * Samples a value from a weighted [value, count] list in O(log n).
     */
    final class SlimStat_Bench_Weighted
    {
        /** @var list<string> */
        private $values = [];

        /** @var list<int> cumulative weights */
        private $cumulative = [];

        /** @var int */
        private $total = 0;

        /** @var SlimStat_Bench_Rng */
        private $rng;

        /**
         * @param list<array{0: string, 1: int}> $pairs
         * @param int                            $distinct  synthesise filler up to this cardinality
         * @param callable(int): string|null     $filler    builds the i-th synthetic value
         * @param SlimStat_Bench_Rng|null        $rng
         */
        public function __construct(array $pairs, int $distinct = 0, ?callable $filler = null, ?SlimStat_Bench_Rng $rng = null)
        {
            $this->rng = $rng ?? new SlimStat_Bench_Rng();

            foreach ($pairs as $pair) {
                $this->push((string) $pair[0], max(1, (int) $pair[1]));
            }

            // The weighted list is truncated to a head of N values, but real
            // selectivity comes from the full distinct count. Synthesise the
            // missing tail with low weight so it lengthens the tail without
            // distorting the head.
            $missing = $distinct - count($pairs);
            if ($missing > 0 && $filler !== null) {
                for ($i = 0; $i < $missing; $i++) {
                    $this->push($filler($i), 1);
                }
            }
        }

        private function push(string $value, int $weight): void
        {
            $this->total        += $weight;
            $this->values[]      = $value;
            $this->cumulative[]  = $this->total;
        }

        public function isEmpty(): bool
        {
            return $this->total === 0;
        }

        public function pick(): string
        {
            if ($this->total === 0) {
                return '';
            }
            $target = $this->rng->nextInt(1, $this->total);
            $lo     = 0;
            $hi     = count($this->cumulative) - 1;
            while ($lo < $hi) {
                $mid = intdiv($lo + $hi, 2);
                if ($this->cumulative[$mid] < $target) {
                    $lo = $mid + 1;
                } else {
                    $hi = $mid;
                }
            }
            return $this->values[$lo];
        }
    }

    final class SlimStat_Bench_Seeder
    {
        /**
         * Legacy RFC 5737 documentation range — used by base/i8/verify profiles.
         * Wide v6 profiles also draw from RFC 2544 (198.18.0.0/15) and RFC 3849
         * (2001:db8::/32). Every one of these blocks is non-routable and reserved
         * for documentation/benchmarking, so markerWhere() identifies seeded rows
         * across all profiles without touching real traffic.
         */
        private const MARKER_PREFIX = '203.0.113.';
        private const MARKER_LIKE   = '203.0.113.%';

        /**
         * Marker order_id floor for seeded slim_ecommerce rows so purge() removes
         * only synthetic commerce rows and never touches real WooCommerce orders.
         */
        public const ECOMMERCE_ORDER_ID_BASE = 900000000;

        /**
         * Distinct download resources. Both download reports are LIMIT 20 over GROUP BY
         * resource, so a pool of 20 or fewer would never make the cut line bind.
         */
        private const DOWNLOAD_RESOURCES = 40;

        /** @var wpdb */
        private $db;

        /** @var array<string, mixed> */
        private $profile;

        /** @var array<string, SlimStat_Bench_Weighted> */
        private $pickers = [];

        /** @var list<array{0: int, 1: float}> */
        private $pv_per_visit;

        /** @var int */
        private $batch;

        /** @var SlimStat_Bench_Rng */
        private $rng;

        /** @var array<string, mixed> */
        private $options;

        /** @var list<int> cumulative diurnal hour weights (24 hours) */
        private $hour_cumulative = [];

        /** @var int */
        private $hour_total = 0;

        /**
         * @param wpdb                  $db
         * @param string|null           $profile_path
         * @param int                   $batch
         * @param int|null              $rng_seed  Deterministic PRNG seed (null = random)
         * @param array<string, mixed>  $options   Runtime overrides: heatmaps, ecommerce, wp_entities
         */
        public function __construct(wpdb $db, ?string $profile_path = null, int $batch = 2000, ?int $rng_seed = null, array $options = [])
        {
            $this->db      = $db;
            $this->batch   = max(100, $batch);
            $this->rng     = new SlimStat_Bench_Rng($rng_seed);
            $this->options = $options;

            $path = $profile_path ?? dirname(__DIR__) . '/seed-profile.json';
            $this->profile = self::loadProfileChain($path);

            if (empty($this->profile['weighted'])) {
                throw new RuntimeException("seed profile is not usable: {$path}");
            }

            $fillers = [
                'resource'        => static fn(int $i): string => '/generated/page-' . $i . '/',
                'referer'         => static fn(int $i): string => 'https://referrer-' . $i . '.example/',
                'user_agent'      => static fn(int $i): string => 'Mozilla/5.0 (compatible; SeedAgent/' . $i . ')',
                'resolution'      => static fn(int $i): string => (800 + ($i % 1200)) . 'x' . (600 + ($i % 800)),
                'browser_version' => static fn(int $i): string => (string) (50 + ($i % 80)) . '.0',
                'language'        => static fn(int $i): string => 'x' . str_pad((string) ($i % 99), 2, '0', STR_PAD_LEFT),
            ];

            foreach ($this->profile['weighted'] as $column => $pairs) {
                $this->pickers[$column] = new SlimStat_Bench_Weighted(
                    $pairs,
                    (int) ($this->profile['distinct'][$column] ?? 0),
                    $fillers[$column] ?? null,
                    $this->rng
                );
            }

            $this->pv_per_visit = $this->profile['pageviews_per_visit'] ?? [[1, 1.0]];

            // Diurnal weights (UTC-like global web curve: low 01..05, peak 10..17, evening 18..22).
            $hours = [18, 12, 9, 8, 9, 13, 22, 36, 52, 68, 82, 92, 96, 100, 98, 95, 90, 84, 76, 68, 58, 46, 35, 25];
            foreach ($hours as $w) {
                $this->hour_total        += $w;
                $this->hour_cumulative[]  = $this->hour_total;
            }
        }

        /**
         * Resolve an overlay's `extends` chain all the way to its base profile.
         *
         * Shared by the seeder and verify-seed.php so both always see the exact
         * same merged `distinct`, `null_rates`, `verify`, and `realistic` blocks.
         *
         * @return array<string, mixed>
         */
        public static function loadProfileChain(string $path): array
        {
            $raw = @file_get_contents($path);
            if ($raw === false) {
                throw new RuntimeException("seed profile not readable: {$path}");
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                throw new RuntimeException("seed profile is not valid JSON: {$path}");
            }

            $chain = [];
            while (is_array($decoded) && !empty($decoded['extends'])) {
                $base_path = dirname($path) . '/' . basename((string) $decoded['extends']);
                if (isset($chain[$base_path])) {
                    throw new RuntimeException("seed profile extends cycle at: {$base_path}");
                }
                $chain[$base_path] = true;

                $base_raw = @file_get_contents($base_path);
                if ($base_raw === false) {
                    throw new RuntimeException("overlay extends unreadable base: {$base_path}");
                }
                $base = json_decode($base_raw, true);
                if (!is_array($base)) {
                    throw new RuntimeException("overlay base is not usable: {$base_path}");
                }

                // Merge one level deep: nearer overlay wins over base.
                foreach ($decoded as $key => $value) {
                    if ('extends' === $key) {
                        continue;
                    }
                    if (is_array($value) && isset($base[$key]) && is_array($base[$key])) {
                        $base[$key] = array_merge($base[$key], $value);
                        continue;
                    }
                    $base[$key] = $value;
                }

                $decoded = $base;
            }

            return is_array($decoded) ? $decoded : [];
        }

        /**
         * SQL predicate matching every row written by this seeder (legacy RFC 5737
         * plus v6 RFC 2544 IPv4 and RFC 3849 IPv6), checking both `ip` and `other_ip`.
         */
        public static function markerWhere(string $alias = ''): string
        {
            $p = $alias !== '' ? $alias . '.' : '';
            return "({$p}ip LIKE '" . self::MARKER_LIKE . "' OR {$p}other_ip LIKE '" . self::MARKER_LIKE . "'"
                . " OR {$p}ip LIKE '198.18.%' OR {$p}other_ip LIKE '198.18.%'"
                . " OR {$p}ip LIKE '198.19.%' OR {$p}other_ip LIKE '198.19.%'"
                . " OR {$p}ip LIKE '2001:db8:%' OR {$p}other_ip LIKE '2001:db8:%')";
        }

        private function isRealistic(): bool
        {
            return !empty($this->profile['realistic']) && is_array($this->profile['realistic']);
        }

        /** @param mixed $default */
        private function realistic(string $key, $default = null)
        {
            if (!$this->isRealistic()) {
                return $default;
            }
            if (array_key_exists($key, $this->options)) {
                return $this->options[$key];
            }
            return $this->profile['realistic'][$key] ?? $default;
        }

        private function pick(string $column, string $default = ''): string
        {
            $picker = $this->pickers[$column] ?? null;
            return ($picker === null || $picker->isEmpty()) ? $default : $picker->pick();
        }

        private function nullRate(string $column, float $default = 0.0): float
        {
            return (float) ($this->profile['null_rates'][$column] ?? $default);
        }

        private function share(string $key): float
        {
            return (float) ($this->profile['verify'][$key] ?? 0.0);
        }

        private function chance(float $p): bool
        {
            return $this->rng->chance($p);
        }

        /**
         * Build one SQL literal. Raw SQL expressions (e.g. UNHEX(...)) are wrapped
         * in ['raw' => '...'] to distinguish them from string literals.
         *
         * @param string|int|array{raw:string}|null $value
         */
        private function literal($value): string
        {
            if ($value === null) {
                return 'NULL';
            }
            if (is_array($value) && isset($value['raw'])) {
                return (string) $value['raw'];
            }
            if (is_int($value)) {
                return (string) $value;
            }
            return "'" . $this->db->_real_escape((string) $value) . "'";
        }

        /** @param list<string|int|array{raw:string}|null> $fields */
        private function tuple(array $fields): string
        {
            return '(' . implode(',', array_map([$this, 'literal'], $fields)) . ')';
        }

        /** Pageviews in this visit, sampled from the measured histogram. */
        private function visitLength(): int
        {
            $roll = $this->rng->nextInt(1, 1000000) / 1000000;
            $acc  = 0.0;
            foreach ($this->pv_per_visit as [$pv, $share]) {
                $acc += (float) $share;
                if ($roll <= $acc) {
                    return max(1, (int) $pv);
                }
            }
            return 1;
        }

        /** Generate a single non-routable marker IP (legacy /24 or wide IPv4+IPv6). */
        private function generateIp(): string
        {
            if ($this->realistic('ip_pool', 'legacy') !== 'wide') {
                return self::MARKER_PREFIX . $this->rng->nextInt(1, 254);
            }
            $ipv6_rate = (float) $this->realistic('ipv6_rate', 0.15);
            if ($this->chance($ipv6_rate)) {
                return sprintf(
                    '2001:db8:%x:%x::%x',
                    $this->rng->nextInt(1, 65535),
                    $this->rng->nextInt(0, 65535),
                    $this->rng->nextInt(1, 65534)
                );
            }
            return sprintf(
                '198.%d.%d.%d',
                $this->rng->nextInt(18, 19),
                $this->rng->nextInt(0, 255),
                $this->rng->nextInt(1, 254)
            );
        }

        /**
         * Pick a realistic timestamp over the last $days days:
         *  - mild recent-growth tilt
         *  - weekday/weekend variation (~28% quieter on Sat/Sun)
         *  - 24-hour diurnal curve
         */
        private function sampleVisitStart(int $now, int $days, bool $force_live): int
        {
            if ($force_live) {
                // 35% inside the last 5 minutes (active online), 65% in 5..30 minutes.
                $ago = $this->chance(0.35)
                    ? $this->rng->nextInt(5, 295)
                    : $this->rng->nextInt(300, 1795);
                return max(1, $now - $ago);
            }

            if (!$this->realistic('time_curve', false)) {
                return $now - $this->rng->nextInt(0, max(1, $days) * DAY_IN_SECONDS);
            }

            $days = max(1, $days);
            // Rejection-sample day offset for mild recency growth + weekend dip (max 3 tries).
            $day_ago = 0;
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $candidate = $this->rng->nextInt(0, $days - 1);
                $day_ts    = $now - ($candidate * DAY_IN_SECONDS);
                $dow       = (int) gmdate('N', $day_ts); // 6=Sat, 7=Sun
                $weight    = ($dow >= 6 ? 0.72 : 1.0) * (1.0 - 0.18 * ($candidate / $days));
                if ($this->chance($weight)) {
                    $day_ago = $candidate;
                    break;
                }
                $day_ago = $candidate;
            }

            // Sample hour from the 24h diurnal curve.
            $h_target = $this->rng->nextInt(1, $this->hour_total);
            $hour     = 12;
            foreach ($this->hour_cumulative as $idx => $cum) {
                if ($h_target <= $cum) {
                    $hour = $idx;
                    break;
                }
            }

            $day_midnight = (int) (floor(($now - $day_ago * DAY_IN_SECONDS) / DAY_IN_SECONDS) * DAY_IN_SECONDS);
            $ts           = $day_midnight + ($hour * 3600) + $this->rng->nextInt(0, 3599);
            if ($ts > $now) {
                // Shift future hours on day 0 back by one day so evening traffic doesn't
                // pile up inside the last hour.
                $ts -= DAY_IN_SECONDS;
            }
            return max(1, $ts);
        }

        /**
         * Sample a visit start timestamp within a specific calendar day ($day_ago = 0 is today),
         * following the 24-hour diurnal curve while keeping id and dt co-monotonic across days.
         */
        private function sampleVisitStartOnDay(int $now, int $day_ago, bool $force_live): int
        {
            if ($force_live) {
                return $this->sampleVisitStart($now, 1, true);
            }

            $day_midnight = (int) (floor(($now - $day_ago * DAY_IN_SECONDS) / DAY_IN_SECONDS) * DAY_IN_SECONDS);
            if ($day_ago === 0) {
                $elapsed = max(60, $now - $day_midnight);
                $max_h   = min(23, intdiv($elapsed, 3600));
                $cap     = $this->hour_cumulative[$max_h] ?? $this->hour_total;
                $target  = $this->rng->nextInt(1, max(1, $cap));
                $hour    = 0;
                foreach ($this->hour_cumulative as $idx => $cum) {
                    if ($idx > $max_h) {
                        break;
                    }
                    if ($target <= $cum) {
                        $hour = $idx;
                        break;
                    }
                }
                $ts = $day_midnight + ($hour * 3600) + $this->rng->nextInt(0, 3599);
                return max(1, min($now - 1, $ts));
            }

            $h_target = $this->rng->nextInt(1, $this->hour_total);
            $hour     = 12;
            foreach ($this->hour_cumulative as $idx => $cum) {
                if ($h_target <= $cum) {
                    $hour = $idx;
                    break;
                }
            }
            return max(1, $day_midnight + ($hour * 3600) + $this->rng->nextInt(0, 3599));
        }

        /**
         * Compute per-day row targets from oldest ($days-1) to today (0) using the same
         * weekday/weekend dip and mild recent-growth tilt as sampleVisitStart().
         *
         * @return list<array{0:int,1:int}> list of [day_ago, cumulative_target_rows]
         */
        private function buildDailySchedule(int $need, int $days, int $now): array
        {
            $days    = max(1, $days);
            $weights = [];
            $sum     = 0.0;
            for ($day_ago = $days - 1; $day_ago >= 0; $day_ago--) {
                $day_ts = $now - ($day_ago * DAY_IN_SECONDS);
                $dow    = (int) gmdate('N', $day_ts);
                $w      = ($dow >= 6 ? 0.72 : 1.0) * (1.0 - 0.18 * ($day_ago / $days));
                if ($day_ago === 0) {
                    // Scale today proportionally to elapsed fraction of UTC day (floor 0.15 so live day is well-populated).
                    $day_midnight = (int) (floor($now / DAY_IN_SECONDS) * DAY_IN_SECONDS);
                    $w *= max(0.15, min(1.0, ($now - $day_midnight) / DAY_IN_SECONDS));
                }
                $weights[] = [$day_ago, $w];
                $sum      += $w;
            }

            $schedule = [];
            $cum_w    = 0.0;
            $last_idx = count($weights) - 1;
            foreach ($weights as $idx => [$day_ago, $w]) {
                $cum_w += $w;
                $target = ($idx === $last_idx) ? $need : (int) round($need * ($cum_w / $sum));
                $schedule[] = [$day_ago, $target];
            }
            return $schedule;
        }

        /**
         * Correlated client archetypes (browser, version, platform, UA, resolution,
         * browser_type, bot_channel, bot_source) for a pre-rolled $type (0=human, 1=bot, 2=preview).
         *
         * @return array{browser:string,version:string,platform:string,ua:string,screen:string,type:int,bot_channel:?string,bot_source:?string}
         */
        private function sampleClient(int $type): array
        {
            if (!$this->realistic('correlated_dimensions', false)) {
                return [
                    'browser'     => $this->pick('browser', 'Chrome'),
                    'version'     => $this->pick('browser_version', '120.0'),
                    'platform'    => $this->pick('platform', 'Win32'),
                    'ua'          => $this->pick('user_agent', 'Mozilla/5.0'),
                    'screen'      => $this->pick('resolution', '1920x1080'),
                    'type'        => $type,
                    'bot_channel' => $type === 1 ? 'bot' : null,
                    'bot_source'  => null,
                ];
            }

            // 20% tail sample preserves the full measured distinct cardinality of
            // browser (59), platform (20), and user_agent (852) while 80% follow
            // strictly correlated modern client archetypes.
            if ($this->chance(0.20)) {
                return [
                    'browser'     => $this->pick('browser', 'Chrome'),
                    'version'     => $this->pick('browser_version', '120.0'),
                    'platform'    => $this->pick('platform', 'Win32'),
                    'ua'          => $this->pick('user_agent', 'Mozilla/5.0'),
                    'screen'      => $type === 0 ? $this->pick('resolution', '1920x1080') : '0x0',
                    'type'        => $type,
                    'bot_channel' => $type === 1 ? 'bot' : null,
                    'bot_source'  => $type === 1 ? 'crawler' : null,
                ];
            }

            if ($type === 1) {
                static $bots = [
                    ['Googlebot', '2.1', 'Unknown', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'bot', 'googlebot'],
                    ['Bingbot', '2.0', 'Unknown', 'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)', 'bot', 'bingbot'],
                    ['GPTBot', '1.2', 'Unknown', 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)', 'ai_crawler', 'openai'],
                    ['ClaudeBot', '1.0', 'Unknown', 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)', 'ai_crawler', 'anthropic'],
                    ['PerplexityBot', '1.0', 'Unknown', 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; PerplexityBot/1.0)', 'ai_crawler', 'perplexity'],
                    ['ChatGPT-User', '1.0', 'Unknown', 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ChatGPT-User/1.0; +https://openai.com/bot)', 'ai_fetcher', 'openai'],
                    ['Claude-User', '1.0', 'Unknown', 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Claude-User/1.0)', 'ai_fetcher', 'anthropic'],
                    ['AhrefsBot', '7.0', 'Unknown', 'Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)', 'bot', 'ahrefsbot'],
                    ['SemrushBot', '7.0', 'Unknown', 'Mozilla/5.0 (compatible; SemrushBot/7~bl; +http://www.semrush.com/bot.html)', 'bot', 'semrushbot'],
                    ['Applebot', '0.1', 'Unknown', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_5) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/13.1.1 Safari/605.1.15 (Applebot/0.1)', 'bot', 'applebot'],
                ];
                $b = $this->rng->pickOne($bots);
                return [
                    'browser'     => $b[0],
                    'version'     => $b[1],
                    'platform'    => $b[2],
                    'ua'          => $b[3],
                    'screen'      => '0x0',
                    'type'        => 1,
                    'bot_channel' => $b[4],
                    'bot_source'  => $b[5],
                ];
            }

            if ($type === 2) {
                static $previews = [
                    ['FacebookExternalHit', '1.1', 'Unknown', 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)'],
                    ['Slackbot', '1.0', 'Unknown', 'Slackbot-LinkExpanding 1.0 (+https://api.slack.com/robots)'],
                    ['Twitterbot', '1.0', 'Unknown', 'Twitterbot/1.0'],
                    ['LinkedInBot', '1.0', 'Unknown', 'LinkedInBot/1.0 (compatible; Mozilla/5.0; +http://www.linkedin.com)'],
                    ['WhatsApp', '2.24', 'Unknown', 'WhatsApp/2.24.10 A'],
                ];
                $p = $this->rng->pickOne($previews);
                return [
                    'browser'     => $p[0],
                    'version'     => $p[1],
                    'platform'    => $p[2],
                    'ua'          => $p[3],
                    'screen'      => '0x0',
                    'type'        => 2,
                    'bot_channel' => 'bot',
                    'bot_source'  => strtolower($p[0]),
                ];
            }

            // Human archetypes: desktop (~58%) + mobile/tablet (~42%).
            $pick = $this->rng->nextInt(1, 100);
            if ($pick <= 26) {
                $ver = (string) $this->rng->nextInt(124, 134) . '.0';
                $res = $this->rng->pickOne(['1920x1080', '1536x864', '1366x768', '2560x1440', '1440x900', '1280x720']);
                return ['browser' => 'Chrome', 'version' => $ver, 'platform' => 'Win10', 'ua' => "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/{$ver}.0.0 Safari/537.36", 'screen' => $res, 'type' => 0, 'bot_channel' => null, 'bot_source' => null];
            }
            if ($pick <= 39) {
                $ver = (string) $this->rng->nextInt(124, 134) . '.0';
                $res = $this->rng->pickOne(['1440x900', '1728x1117', '1512x982', '1920x1080', '2560x1440']);
                return ['browser' => 'Chrome', 'version' => $ver, 'platform' => 'MacOSX', 'ua' => "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/{$ver}.0.0 Safari/537.36", 'screen' => $res, 'type' => 0, 'bot_channel' => null, 'bot_source' => null];
            }
            if ($pick <= 47) {
                $ver = $this->rng->pickOne(['17.4', '17.6', '18.0', '18.2']);
                $res = $this->rng->pickOne(['1440x900', '1512x982', '1728x1117', '2560x1440']);
                return ['browser' => 'Safari', 'version' => $ver, 'platform' => 'MacOSX', 'ua' => "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/{$ver} Safari/605.1.15", 'screen' => $res, 'type' => 0, 'bot_channel' => null, 'bot_source' => null];
            }
            if ($pick <= 53) {
                $ver = (string) $this->rng->nextInt(125, 134) . '.0';
                $res = $this->rng->pickOne(['1920x1080', '1536x864', '1366x768', '1440x900']);
                return ['browser' => 'Edge', 'version' => $ver, 'platform' => 'Win10', 'ua' => "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/{$ver}.0.0 Safari/537.36 Edg/{$ver}.0.0", 'screen' => $res, 'type' => 0, 'bot_channel' => null, 'bot_source' => null];
            }
            if ($pick <= 58) {
                $ver = (string) $this->rng->nextInt(124, 134) . '.0';
                $os  = $this->chance(0.75) ? 'Win10' : 'Linux';
                $ua  = $os === 'Win10'
                    ? "Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:{$ver}) Gecko/20100101 Firefox/{$ver}"
                    : "Mozilla/5.0 (X11; Linux x86_64; rv:{$ver}) Gecko/20100101 Firefox/{$ver}";
                $res = $this->rng->pickOne(['1920x1080', '1440x900', '2560x1440', '1366x768']);
                return ['browser' => 'Firefox', 'version' => $ver, 'platform' => $os, 'ua' => $ua, 'screen' => $res, 'type' => 0, 'bot_channel' => null, 'bot_source' => null];
            }
            if ($pick <= 79) {
                $ver = $this->rng->pickOne(['17.4', '17.6', '18.0', '18.2']);
                $res = $this->rng->pickOne(['390x844', '393x852', '430x932', '414x896', '375x812']);
                return ['browser' => 'Safari', 'version' => $ver, 'platform' => 'iOS', 'ua' => "Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/{$ver} Mobile/15E148 Safari/604.1", 'screen' => $res, 'type' => 0, 'bot_channel' => null, 'bot_source' => null];
            }
            if ($pick <= 96) {
                $ver = (string) $this->rng->nextInt(124, 134) . '.0';
                $res = $this->rng->pickOne(['360x800', '412x915', '393x873', '384x854', '360x780']);
                return ['browser' => 'Chrome', 'version' => $ver, 'platform' => 'Android', 'ua' => "Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/{$ver}.0.0 Mobile Safari/537.36", 'screen' => $res, 'type' => 0, 'bot_channel' => null, 'bot_source' => null];
            }
            $ver = $this->rng->pickOne(['17.6', '18.0']);
            $res = $this->rng->pickOne(['768x1024', '820x1180', '834x1194']);
            return ['browser' => 'Safari', 'version' => $ver, 'platform' => 'iPadOS', 'ua' => "Mozilla/5.0 (iPad; CPU OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/{$ver} Mobile/15E148 Safari/604.1", 'screen' => $res, 'type' => 0, 'bot_channel' => null, 'bot_source' => null];
        }

        /**
         * Correlated geo profile: country -> language, tz_offset, city + lat,lon.
         *
         * @return array{country:string,language:string,tz_offset:int,city:?string,location:?string}
         */
        private function sampleGeo(): array
        {
            static $geo_table = [
                'us' => ['en-us', -300, [['New York', '40.7128,-74.0060'], ['Los Angeles', '34.0522,-118.2437'], ['Chicago', '41.8781,-87.6298'], ['Austin', '30.2672,-97.7431'], ['Seattle', '47.6062,-122.3321'], ['San Francisco', '37.7749,-122.4194'], ['Miami', '25.7617,-80.1918'], ['Boston', '42.3601,-71.0589']]],
                'gb' => ['en-gb', 0, [['London', '51.5074,-0.1278'], ['Manchester', '53.4808,-2.2426'], ['Birmingham', '52.4862,-1.8904'], ['Edinburgh', '55.9533,-3.1883']]],
                'de' => ['de-de', 60, [['Berlin', '52.5200,13.4050'], ['Munich', '48.1351,11.5820'], ['Hamburg', '53.5511,9.9937'], ['Frankfurt', '50.1109,8.6821']]],
                'ca' => ['en-ca', -300, [['Toronto', '43.6532,-79.3832'], ['Vancouver', '49.2827,-123.1207'], ['Montreal', '45.5017,-73.5673']]],
                'fr' => ['fr-fr', 60, [['Paris', '48.8566,2.3522'], ['Lyon', '45.7640,4.8357'], ['Marseille', '43.2965,5.3698']]],
                'in' => ['en-in', 330, [['Bengaluru', '12.9716,77.5946'], ['Mumbai', '19.0760,72.8777'], ['Delhi', '28.6139,77.2090'], ['Hyderabad', '17.3850,78.4867']]],
                'au' => ['en-au', 600, [['Sydney', '-33.8688,151.2093'], ['Melbourne', '-37.8136,144.9631'], ['Brisbane', '-27.4698,153.0251']]],
                'nl' => ['nl-nl', 60, [['Amsterdam', '52.3676,4.9041'], ['Rotterdam', '51.9244,4.4777'], ['Utrecht', '52.0907,5.1214']]],
                'br' => ['pt-br', -180, [['Sao Paulo', '-23.5505,-46.6333'], ['Rio de Janeiro', '-22.9068,-43.1729']]],
                'jp' => ['ja-jp', 540, [['Tokyo', '35.6762,139.6503'], ['Osaka', '34.6937,135.5023']]],
                'es' => ['es-es', 60, [['Madrid', '40.4168,-3.7038'], ['Barcelona', '41.3874,2.1686']]],
                'it' => ['it-it', 60, [['Milan', '45.4642,9.1900'], ['Rome', '41.9028,12.4964']]],
                'pl' => ['pl-pl', 60, [['Warsaw', '52.2297,21.0122'], ['Krakow', '50.0647,19.9450']]],
                'se' => ['sv-se', 60, [['Stockholm', '59.3293,18.0686'], ['Gothenburg', '57.7089,11.9746']]],
                'sg' => ['en-sg', 480, [['Singapore', '1.3521,103.8198']]],
                'ch' => ['de-ch', 60, [['Zurich', '47.3769,8.5417'], ['Geneva', '46.2044,6.1432']]],
                'mx' => ['es-mx', -360, [['Mexico City', '19.4326,-99.1332'], ['Monterrey', '25.6866,-100.3161']]],
                'kr' => ['ko-kr', 540, [['Seoul', '37.5665,126.9780'], ['Busan', '35.1796,129.0756']]],
                'tr' => ['tr-tr', 180, [['Istanbul', '41.0082,28.9784'], ['Ankara', '39.9334,32.8597']]],
                'id' => ['id-id', 420, [['Jakarta', '-6.2088,106.8456'], ['Surabaya', '-7.2575,112.7521']]],
            ];

            $country = $this->pick('country', 'us');
            if (!$this->realistic('correlated_dimensions', false)) {
                return [
                    'country'   => $country,
                    'language'  => $this->pick('language', 'en-us'),
                    'tz_offset' => 0,
                    'city'      => null,
                    'location'  => null,
                ];
            }

            $city_rate = (float) $this->realistic('geo_city_rate', 0.80);
            $key       = strtolower($country);
            if (isset($geo_table[$key])) {
                [$lang, $tz, $cities] = $geo_table[$key];
                $has_city = $this->chance($city_rate);
                $c        = $has_city ? $this->rng->pickOne($cities) : [null, null];
                return [
                    'country'   => $country,
                    'language'  => $lang,
                    'tz_offset' => $tz,
                    'city'      => $c[0],
                    'location'  => $c[1],
                ];
            }

            return [
                'country'   => $country,
                'language'  => $this->pick('language', 'en-us'),
                'tz_offset' => $this->rng->nextInt(-11, 12) * 60,
                'city'      => $this->chance($city_rate * 0.5) ? strtoupper($key) . ' Metro' : null,
                'location'  => null,
            ];
        }

        /**
         * Build consistent Acquisition/UTM fields for a pageview.
         *
         * @return array{channel:?string,source:?string,utm_source:?string,utm_medium:?string,utm_campaign:?string,utm_content:?string,utm_term:?string,utm_id:?string,referer:?string}
         */
        private function sampleAcquisition(int $pageview_index, int $browser_type, ?string $bot_channel, ?string $bot_source, ?string $referer): array
        {
            $empty = [
                'channel' => null, 'source' => null,
                'utm_source' => null, 'utm_medium' => null, 'utm_campaign' => null,
                'utm_content' => null, 'utm_term' => null, 'utm_id' => null,
                'referer' => $referer,
            ];

            if ($browser_type === 1) {
                $empty['channel'] = $bot_channel ?? 'bot';
                $empty['source']  = $bot_source ?? 'crawler';
                return $empty;
            }

            if ($pageview_index > 0) {
                $empty['channel'] = 'internal';
                $empty['referer'] = null;
                return $empty;
            }

            // Human entry pageview: check UTM campaign arrival first.
            $utm_rate = (float) $this->realistic('utm_entry_rate', 0.16);
            if ($this->chance($utm_rate)) {
                static $presets = [
                    ['paid_search', 'google', 'google', 'cpc', 'https://www.google.com/'],
                    ['paid_search', 'bing', 'bing', 'cpc', 'https://www.bing.com/'],
                    ['paid_social', 'facebook', 'facebook', 'paid_social', 'https://www.facebook.com/'],
                    ['paid_social', 'linkedin', 'linkedin', 'paid_social', 'https://www.linkedin.com/'],
                    ['email', 'newsletter', 'newsletter', 'email', null],
                    ['display', 'gdn', 'google', 'display', null],
                    ['affiliate', 'partner', 'partner', 'affiliate', null],
                ];
                static $campaigns = [
                    'spring_sale_2026', 'summer_promo_2026', 'black_friday_2026', 'cyber_monday_2026',
                    'product_launch_v6', 'brand_search_us', 'brand_search_eu', 'retargeting_pricing',
                    'retargeting_cart', 'weekly_digest_q1', 'weekly_digest_q2', 'weekly_digest_q3',
                    'weekly_digest_q4', 'partner_review_2026', 'analytics_guide_pdf', 'woocommerce_suite',
                    'gdpr_compliance_wp', 'speed_benchmark_post', 'year_end_renewal', 'pro_upgrade_flow',
                    'agency_bundle', 'blog_syndication', 'youtube_sponsorship', 'podcast_launch',
                    'holiday_flash_01', 'holiday_flash_02', 'onboarding_drip_1', 'onboarding_drip_2',
                    'winback_inactive', 'seo_comparison_lp', 'heatmap_announcement', 'utm_builder_launch',
                    'enterprise_webinar', 'case_study_retail', 'wordpress_7_ready',
                ];
                $p        = $this->rng->pickOne($presets);
                $campaign = $this->rng->pickOne($campaigns);
                $has_opt  = $this->chance(0.45);
                return [
                    'channel'      => $p[0],
                    'source'       => $p[1],
                    'utm_source'   => $p[2],
                    'utm_medium'   => $p[3],
                    'utm_campaign' => $campaign,
                    'utm_content'  => $has_opt ? 'variant-' . $this->rng->nextInt(1, 6) : null,
                    'utm_term'     => ($p[0] === 'paid_search' && $has_opt) ? 'wp analytics ' . $this->rng->nextInt(1, 30) : null,
                    'utm_id'       => $has_opt ? 'cmp_' . $this->rng->nextInt(100, 999) : null,
                    // Preserve original referer NULL probability so verify-seed referer NULL rate stays accurate.
                    'referer'      => $referer,
                ];
            }

            if ($referer === null || $referer === '') {
                $empty['channel'] = 'direct';
                return $empty;
            }

            $host = strtolower((string) parse_url($referer, PHP_URL_HOST));
            if (strpos($host, 'www.') === 0) {
                $host = substr($host, 4);
            }
            if ($host === '') {
                $empty['channel'] = 'direct';
                return $empty;
            }

            static $search_hosts = ['google.com' => 1, 'bing.com' => 1, 'duckduckgo.com' => 1, 'search.yahoo.com' => 1, 'yandex.ru' => 1, 'baidu.com' => 1, 'ecosia.org' => 1, 'search.brave.com' => 1];
            static $ai_hosts     = ['chatgpt.com' => 1, 'chat.openai.com' => 1, 'perplexity.ai' => 1, 'claude.ai' => 1, 'gemini.google.com' => 1, 'copilot.microsoft.com' => 1];
            static $social_hosts = ['facebook.com' => 1, 't.co' => 1, 'x.com' => 1, 'twitter.com' => 1, 'linkedin.com' => 1, 'reddit.com' => 1, 'instagram.com' => 1, 'pinterest.com' => 1];
            static $video_hosts  = ['youtube.com' => 1, 'youtu.be' => 1, 'vimeo.com' => 1, 'tiktok.com' => 1];

            if (isset($search_hosts[$host])) {
                $empty['channel'] = 'organic_search';
            } elseif (isset($ai_hosts[$host])) {
                $empty['channel'] = 'ai_assistant';
            } elseif (isset($social_hosts[$host])) {
                $empty['channel'] = 'organic_social';
            } elseif (isset($video_hosts[$host])) {
                $empty['channel'] = 'organic_video';
            } else {
                $empty['channel'] = 'referral';
            }
            $empty['source'] = $host;
            return $empty;
        }

        /** Compute the 16-hex-char (8-byte) UA surrogate key matching SlimStat\Schema\SurrogateKey. */
        private static function uaHex(string $ua): string
        {
            if (class_exists('\SlimStat\Schema\SurrogateKey')) {
                return \SlimStat\Schema\SurrogateKey::hex($ua);
            }
            return substr(md5(trim($ua)), 0, 16);
        }

        /** @return array<string, true> */
        private function tableColumns(string $table): array
        {
            $cols = $this->db->get_col("SHOW COLUMNS FROM `{$table}`");
            return is_array($cols) ? array_fill_keys($cols, true) : [];
        }

        /**
         * Seed until the table holds at least $target rows.
         *
         * @param int           $target rows the table should end up with
         * @param int           $days   spread activity over this many days back from now
         * @param callable|null $log    receives progress lines
         * @return int rows inserted
         */
        public function seedTo(int $target, int $days = 365, ?callable $log = null): int
        {
            $table   = $this->db->prefix . 'slim_stats';
            $current = (int) $this->db->get_var("SELECT COUNT(*) FROM `{$table}`");
            $need    = $target - $current;
            if ($need <= 0) {
                $this->db->query("ANALYZE TABLE `{$table}`");
                $this->seedEvents($log);
                if ($this->isRealistic()) {
                    $this->seedHeatmaps($log);
                    $this->seedEcommerce($log);
                    $this->seedWpEntities($log);
                }
                return 0;
            }

            $log && $log(sprintf(
                'seeding %s rows into %s (have %s, want %s)',
                number_format($need), $table, number_format($current), number_format($target)
            ));

            $now        = time();
            $max_id_pre = (int) $this->db->get_var("SELECT COALESCE(MAX(id), 0) FROM `{$table}`");
            $visit_id   = (int) $this->db->get_var("SELECT COALESCE(MAX(visit_id), 0) FROM `{$table}`");
            $bot_mix    = $this->profile['browser_type_mix'] ?? [];
            $bot_share  = (float) ($bot_mix['1'] ?? 0.0);
            $prev_share = (float) ($bot_mix['2'] ?? 0.0);

            $ref_null  = $this->nullRate('referer', 0.775);
            $fp_null   = $this->nullRate('fingerprint', 0.143);
            $ct_null   = $this->nullRate('content_type', 0.0);
            $cat_null  = $this->nullRate('category', 0.678);
            $auth_null = $this->nullRate('author', 0.198);

            $ip_null     = $this->nullRate('ip');
            $outbound    = $this->share('outbound');
            $searchterms = $this->share('searchterms');
            $loggedin    = $this->share('loggedin');
            $downloads   = $this->share('downloads');
            $mean_pv     = max(1.0, (float) ($this->profile['mean_pageviews_per_visit'] ?? 1.0));

            $realistic = $this->isRealistic();
            $present   = $realistic ? $this->tableColumns($table) : [];

            $use_geo_cols  = $realistic && isset($present['city'], $present['location'], $present['tz_offset']);
            $use_acq_cols  = $realistic && (bool) $this->realistic('acquisition', false)
                && isset($present['traffic_channel'], $present['traffic_source'], $present['utm_source'], $present['utm_medium'], $present['utm_campaign'], $present['utm_content'], $present['utm_term'], $present['utm_id']);
            $use_perf_cols = $realistic && (bool) $this->realistic('perf_metrics', false)
                && isset($present['server_latency'], $present['page_performance']);
            $use_ua_dim    = $realistic && (bool) $this->realistic('ua_dimension', false)
                && isset($present['ua_id']);
            $use_vid_hash  = $realistic && (float) $this->realistic('cookieless_rate', 0.0) > 0.0
                && isset($present['vid_hash']);

            $columns = [
                'ip', 'other_ip', 'resource', 'referer', 'browser', 'browser_version', 'platform', 'country',
                'browser_type', 'language', 'fingerprint', 'user_agent', 'visit_id', 'dt', 'dt_out',
                'screen_width', 'screen_height', 'resolution', 'content_type', 'category', 'author',
                'content_id', 'outbound_resource', 'searchterms', 'notes', 'username',
            ];
            if ($use_geo_cols) {
                array_push($columns, 'city', 'location', 'tz_offset');
            }
            if ($use_acq_cols) {
                array_push($columns, 'traffic_channel', 'traffic_source', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'utm_id');
            }
            if ($use_perf_cols) {
                array_push($columns, 'server_latency', 'page_performance');
            }
            if ($use_ua_dim) {
                $columns[] = 'ua_id';
            }
            if ($use_vid_hash) {
                $columns[] = 'vid_hash';
            }
            $col_sql = implode(', ', $columns);

            // Returning visitor ring buffer (bounded memory even at 10M rows).
            $returning_rate  = (float) $this->realistic('returning_visitor_rate', 0.0);
            $pool_limit      = max(100, (int) $this->realistic('visitor_pool_size', 25000));
            $cookieless_rate = (float) $this->realistic('cookieless_rate', 0.0);
            $live_remaining  = $realistic ? max(0, (int) $this->realistic('live_window_visits', 80)) : 0;
            $ec_journey_rate = $realistic && (float) $this->realistic('ecommerce_order_rate', 0.0) > 0.0 ? 0.06 : 0.0;
            $chronological   = $realistic && (bool) $this->realistic('chronological', false);
            $day_schedule    = $chronological ? $this->buildDailySchedule($need, $days, $now) : [];
            $day_cursor      = 0;
            $day_count       = count($day_schedule);

            /** @var list<array<string,mixed>> $visitor_pool */
            $visitor_pool = [];
            $pool_cursor  = 0;
            /** @var array<string, array{0:string,1:string,2:int,3:string,4:int}> $ua_dim_pending */
            $ua_dim_pending = [];

            $this->db->query('SET autocommit = 0');
            $inserted = 0;

            while ($inserted < $need) {
                $rows = [];
                while (count($rows) < $this->batch && $inserted + count($rows) < $need) {
                    $visit_id++;
                    $length = $this->visitLength();

                    $so_far = $inserted + count($rows);
                    if ($chronological) {
                        while ($day_cursor < $day_count - 1 && $so_far >= $day_schedule[$day_cursor][1]) {
                            $day_cursor++;
                        }
                        $cur_day_ago = $day_schedule[$day_cursor][0];
                        // Emit active live-window visits at the tail of today (day 0) so
                        // id and dt stay monotonic all the way into the live window.
                        $force_live = $live_remaining > 0 && ($need - $so_far) <= ($live_remaining * 3);
                        if ($force_live) {
                            $live_remaining--;
                            $length = min($length, 5);
                        }
                        $visit_start = $this->sampleVisitStartOnDay($now, $cur_day_ago, $force_live);
                    } else {
                        $force_live = $live_remaining > 0;
                        if ($force_live) {
                            $live_remaining--;
                            // Keep live visits concise so they reflect active browsing sessions.
                            $length = min($length, 5);
                        }
                        $visit_start = $this->sampleVisitStart($now, $days, $force_live);
                    }
                    // Avoid clamping hundreds of hits from a long visit onto the exact
                    // second `$now` when a long session lands near the end of day 0.
                    if (!$force_live && $length > 10 && ($visit_start + $length * 10) > $now) {
                        $visit_start = max(1, $visit_start - max(3600, $length * 10));
                    }

                    // Roll browser_type first so returning-human reuse never skews the
                    // measured bot/preview ratio.
                    $type_roll = $this->rng->nextInt(1, 1000000) / 1000000;
                    $type      = $type_roll <= $bot_share ? 1 : ($type_roll <= $bot_share + $prev_share ? 2 : 0);

                    // Pick or create visitor identity (returning vs new for humans).
                    if ($type === 0 && $returning_rate > 0.0 && $visitor_pool !== [] && $this->chance($returning_rate)) {
                        $v = $visitor_pool[$this->rng->nextInt(0, count($visitor_pool) - 1)];
                    } else {
                        $client = $this->sampleClient($type);
                        $geo    = $this->sampleGeo();
                        $fp_hex = md5('v:' . $visit_id . ':' . $this->rng->nextInt(1, 2000000000));
                        $v      = [
                            'ip'          => $this->generateIp(),
                            'fp'          => $fp_hex,
                            'vid_hash'    => ($use_vid_hash && $client['type'] === 0 && $this->chance($cookieless_rate))
                                ? md5('vh:' . $visit_id . ':' . $this->rng->nextInt(1, 2000000000))
                                : null,
                            'ua'          => $client['ua'],
                            'ua_hex'      => $use_ua_dim ? self::uaHex($client['ua']) : null,
                            'browser'     => $client['browser'],
                            'version'     => $client['version'],
                            'platform'    => $client['platform'],
                            'screen'      => $client['screen'],
                            'type'        => $client['type'],
                            'bot_channel' => $client['bot_channel'],
                            'bot_source'  => $client['bot_source'],
                            'country'     => $geo['country'],
                            'language'    => $geo['language'],
                            'tz_offset'   => $geo['tz_offset'],
                            'city'        => $geo['city'],
                            'location'    => $geo['location'],
                        ];
                        if ($returning_rate > 0.0 && $client['type'] === 0) {
                            if (count($visitor_pool) < $pool_limit) {
                                $visitor_pool[] = $v;
                            } else {
                                $visitor_pool[$pool_cursor] = $v;
                                $pool_cursor = ($pool_cursor + 1) % $pool_limit;
                            }
                        }
                    }

                    if ($use_ua_dim && $v['ua_hex'] !== null && !isset($ua_dim_pending[$v['ua_hex']])) {
                        $ua_dim_pending[$v['ua_hex']] = [$v['browser'], $v['version'], $v['type'], $v['platform'], $visit_start];
                    }

                    $visit_has_referer = $this->chance(min(1.0, (1.0 - $ref_null) * $mean_pv));
                    $referer           = $visit_has_referer ? $this->pick('referer', '') : null;

                    [$w, $h] = array_pad(explode('x', (string) $v['screen'], 2), 2, '0');
                    $ec_visit = $ec_journey_rate > 0.0 && $v['type'] === 0 && $this->chance($ec_journey_rate);

                    $dt = $visit_start;
                    for ($i = 0; $i < $length; $i++) {
                        if ($i > 0) {
                            $step = $v['type'] === 1
                                ? $this->rng->nextInt(1, 4)
                                : ($length > 30 ? $this->rng->nextInt(5, 30) : $this->rng->nextInt(15, 240));
                            $dt = min($now, $dt + $step);
                        } elseif ($dt > $now) {
                            $dt = $now;
                        }
                        // Clamp dt_out to <= $now so live analytics never see future timestamps.
                        $dt_out = 0;
                        if ($i === $length - 1) {
                            $dwell  = $v['type'] === 1 ? $this->rng->nextInt(0, 5) : $this->rng->nextInt(5, 900);
                            $dt_out = min($now, $dt + $dwell);
                        }

                        $terms = ($i === 0 && $this->chance($searchterms))
                            ? 'query ' . $this->rng->nextInt(1, 400)
                            : null;

                        $user        = $this->chance($loggedin) ? 'user-' . $this->rng->nextInt(1, 40) : null;
                        $is_download = $this->chance($downloads);
                        $no_ip       = $this->chance($ip_null);

                        $row_ip = $realistic ? $v['ip'] : self::MARKER_PREFIX . $this->rng->nextInt(1, 254);

                        $notes_parts = [];
                        if ($user !== null) {
                            $notes_parts[] = 'loggedin:' . $user . ';user:' . $user;
                        }
                        if ($ec_visit) {
                            if ($i === 0) {
                                $notes_parts[] = '[ec:eligible][ec:product]';
                            } elseif ($i === 1) {
                                $notes_parts[] = '[ec:eligible][ec:cart]';
                            } else {
                                $notes_parts[] = '[ec:eligible][ec:checkout]';
                            }
                        }
                        $notes = $notes_parts !== [] ? implode(';', $notes_parts) : null;

                        $row_referer = $i === 0 ? $referer : null;
                        $acq         = $use_acq_cols
                            ? $this->sampleAcquisition($i, (int) $v['type'], $v['bot_channel'], $v['bot_source'], $row_referer)
                            : null;

                        $tuple = [
                            $no_ip ? null : $row_ip,
                            $no_ip ? $row_ip : null,
                            $is_download
                                ? '/downloads/asset-' . $this->rng->nextInt(1, self::DOWNLOAD_RESOURCES) . '.zip'
                                : $this->pick('resource', '/'),
                            $acq !== null ? $acq['referer'] : $row_referer,
                            $v['browser'],
                            $v['version'],
                            $v['platform'],
                            $v['country'],
                            (int) $v['type'],
                            $v['language'],
                            $this->chance($fp_null) ? null : $v['fp'],
                            $v['ua'],
                            $visit_id,
                            $dt,
                            $dt_out,
                            (int) $w,
                            (int) $h,
                            $v['screen'],
                            $is_download
                                ? 'download'
                                : ($this->chance($ct_null) ? null : $this->pick('content_type', 'post')),
                            $this->chance($cat_null) ? null : 'category-' . $this->rng->nextInt(1, 40),
                            $this->chance($auth_null) ? null : 'author-' . $this->rng->nextInt(1, 12),
                            $this->rng->nextInt(1, 5000),
                            $this->chance($outbound) ? 'https://outbound-' . $this->rng->nextInt(1, 60) . '.example/' : null,
                            $terms,
                            $notes,
                            $user,
                        ];

                        if ($use_geo_cols) {
                            array_push($tuple, $v['city'], $v['location'], (int) $v['tz_offset']);
                        }
                        if ($use_acq_cols && $acq !== null) {
                            array_push(
                                $tuple,
                                $acq['channel'],
                                $acq['source'],
                                $acq['utm_source'],
                                $acq['utm_medium'],
                                $acq['utm_campaign'],
                                $acq['utm_content'],
                                $acq['utm_term'],
                                $acq['utm_id']
                            );
                        }
                        if ($use_perf_cols) {
                            $srv = $this->chance(0.08)
                                ? $this->rng->nextInt(1200, 4800)
                                : $this->rng->nextInt(75, 650);
                            $pg  = $v['type'] === 0 ? $srv + $this->rng->nextInt(250, 3200) : 0;
                            array_push($tuple, $srv, $pg);
                        }
                        if ($use_ua_dim) {
                            $tuple[] = ['raw' => "UNHEX('" . $v['ua_hex'] . "')"];
                        }
                        if ($use_vid_hash) {
                            $tuple[] = $v['vid_hash'] !== null
                                ? ['raw' => "UNHEX('" . $v['vid_hash'] . "')"]
                                : null;
                        }

                        $rows[] = $this->tuple($tuple);
                    }
                }

                $ok = $this->db->query(
                    "INSERT INTO `{$table}` ({$col_sql}) VALUES " . implode(',', $rows)
                );
                if ($ok === false) {
                    $this->db->query('ROLLBACK');
                    $this->db->query('SET autocommit = 1');
                    throw new RuntimeException('seed INSERT failed: ' . $this->db->last_error);
                }

                $inserted += count($rows);
                $this->db->query('COMMIT');
                $this->db->queries = [];

                if ($log && $inserted % ($this->batch * 10) < $this->batch) {
                    $log(sprintf('  %s / %s rows', number_format($inserted), number_format($need)));
                }
            }

            $this->db->query('SET autocommit = 1');

            // Flush slim_user_agents dimension rows.
            if ($use_ua_dim && $ua_dim_pending !== []) {
                $this->seedUserAgents($ua_dim_pending, $log);
            }

            // Mark Acquisition schema ready when v6 acquisition columns were populated.
            if ($use_acq_cols && class_exists('\SlimStat\Tracker\Acquisition')) {
                update_option(\SlimStat\Tracker\Acquisition::readinessKey(), '1', true);
            }

            // Keep VisitIdGenerator in sync so real hits tracked after seeding never collide.
            $this->syncVisitIdCounter($visit_id);

            $this->db->query("ANALYZE TABLE `{$table}`");
            $log && $log(sprintf('seeded %s rows', number_format($inserted)));

            $max_id_post = (int) $this->db->get_var("SELECT COALESCE(MAX(id), 0) FROM `{$table}`");
            $this->seedEvents($log, $max_id_pre + 1, $max_id_post);

            if ($realistic) {
                $this->seedHeatmaps($log, $max_id_pre + 1, $max_id_post);
                $this->seedEcommerce($log, $max_id_pre + 1, $max_id_post);
                $this->seedWpEntities($log);
            }

            return $inserted;
        }

        /** Keep `slimstat_visit_id_counter` monotonic with seeded visit_ids. */
        private function syncVisitIdCounter(int $max_visit_id): void
        {
            if ($max_visit_id <= 0 || !function_exists('get_option')) {
                return;
            }
            $option = class_exists('\SlimStat\Tracker\VisitIdGenerator')
                ? \SlimStat\Tracker\VisitIdGenerator::OPTION_NAME
                : 'slimstat_visit_id_counter';
            $cur = (int) get_option($option, 0);
            if ($cur < $max_visit_id) {
                update_option($option, $max_visit_id, false);
            }
        }

        /**
         * Populate slim_user_agents dimension rows for ADR-9 Layer 1 joins.
         *
         * @param array<string, array{0:string,1:string,2:int,3:string,4:int}> $pending
         */
        private function seedUserAgents(array $pending, ?callable $log = null): void
        {
            $ua_table = $this->db->prefix . 'slim_user_agents';
            if ((string) $this->db->get_var("SHOW TABLES LIKE '{$ua_table}'") !== $ua_table) {
                return;
            }

            $tuples = [];
            $total  = 0;
            foreach ($pending as $hex => [$browser, $version, $type, $platform, $first_seen]) {
                $tuples[] = $this->tuple([
                    ['raw' => "UNHEX('" . $hex . "')"],
                    substr($browser, 0, 40),
                    substr($version, 0, 15),
                    (int) $type,
                    substr($platform, 0, 15),
                    (int) $first_seen,
                ]);
                if (count($tuples) >= 500) {
                    $ok = $this->db->query(
                        "INSERT IGNORE INTO `{$ua_table}` (ua_id, browser, browser_version, browser_type, platform, first_seen) VALUES "
                        . implode(',', $tuples)
                    );
                    if ($ok !== false) {
                        $total += (int) $ok;
                    }
                    $tuples = [];
                    $this->db->queries = [];
                }
            }
            if ($tuples !== []) {
                $ok = $this->db->query(
                    "INSERT IGNORE INTO `{$ua_table}` (ua_id, browser, browser_version, browser_type, platform, first_seen) VALUES "
                    . implode(',', $tuples)
                );
                if ($ok !== false) {
                    $total += (int) $ok;
                }
                $this->db->queries = [];
            }

            $this->db->query("ANALYZE TABLE `{$ua_table}`");
            $log && $log(sprintf('  user_agents: %s dimension rows ensured', number_format($total)));
        }

        /**
         * Attach events to already-seeded pageviews in bounded PK chunks so 5M-10M row
         * seeds do not build multi-gigabyte InnoDB undo logs in a single transaction.
         */
        private function seedEvents(?callable $log = null, int $min_id = 0, int $max_id = 0): void
        {
            $share = $this->share('events');
            if ($share <= 0) {
                return;
            }

            $stats  = $this->db->prefix . 'slim_stats';
            $events = $this->db->prefix . 'slim_events';

            if ((string) $this->db->get_var("SHOW TABLES LIKE '{$events}'") !== $events) {
                $log && $log('  events: no slim_events table on this install — skipped');
                return;
            }

            if ($min_id <= 0 || $max_id <= 0) {
                $bounds = $this->db->get_row(
                    "SELECT COALESCE(MIN(id), 0) AS lo, COALESCE(MAX(id), 0) AS hi FROM `{$stats}` WHERE " . self::markerWhere(),
                    ARRAY_A
                );
                $min_id = (int) ($bounds['lo'] ?? 0);
                $max_id = (int) ($bounds['hi'] ?? 0);
            }
            if ($min_id <= 0 || $max_id < $min_id) {
                return;
            }

            $pct        = max(1, (int) round($share * 100));
            $max_events = $this->isRealistic() ? max(1, (int) $this->realistic('events_max_per_pageview', 1)) : 1;
            $desc_mod   = $this->isRealistic() ? 30 : 12;
            $chunk_size = 100000;
            $attached   = 0;
            $marker     = self::markerWhere('s');

            for ($lo = $min_id; $lo <= $max_id; $lo += $chunk_size) {
                $hi = min($max_id, $lo + $chunk_size - 1);
                $ok = $this->db->query(
                    "INSERT INTO `{$events}` (type, event_description, notes, position, id, dt)
                     SELECT CASE WHEN (s.id % 2) = 1 THEN 2 ELSE 1 END,
                            CONCAT('event-', ((s.id DIV 2) % {$desc_mod})),
                            CASE WHEN (s.id % 2) = 1
                                 THEN CONCAT('event:action-', ((s.id DIV 2) % {$desc_mod}))
                                 ELSE CONCAT('type:click,event:', ((s.id DIV 2) % {$desc_mod}))
                            END,
                            CONCAT(10 + (s.id % 900), ',', 10 + (s.id % 600)),
                            s.id,
                            s.dt
                       FROM `{$stats}` s
                      WHERE s.id BETWEEN {$lo} AND {$hi}
                        AND {$marker}
                        AND (s.id % 100) < {$pct}
                        AND NOT EXISTS (SELECT 1 FROM `{$events}` e WHERE e.id = s.id)"
                );
                if ($ok === false) {
                    throw new RuntimeException('event seed INSERT failed: ' . $this->db->last_error);
                }
                $attached += (int) $ok;

                // In realistic mode, add realistic follow-up events on a subset of engaged hits.
                if ($max_events > 1) {
                    $extra_pct = max(1, intdiv($pct, 3));
                    for ($seq = 2; $seq <= $max_events; $seq++) {
                        $offset = $seq * 7;
                        $ok2 = $this->db->query(
                            "INSERT INTO `{$events}` (type, event_description, notes, position, id, dt)
                             SELECT 2,
                                    CONCAT('event-', (((s.id + {$offset}) DIV 2) % {$desc_mod})),
                                    CONCAT('event:action-', (((s.id + {$offset}) DIV 2) % {$desc_mod})),
                                    CONCAT(15 + ((s.id + {$offset}) % 900), ',', 20 + ((s.id + {$offset}) % 600)),
                                    s.id,
                                    s.dt + {$seq}
                               FROM `{$stats}` s
                              WHERE s.id BETWEEN {$lo} AND {$hi}
                                AND {$marker}
                                AND s.browser_type = 0
                                AND (s.id % 100) < {$extra_pct}"
                        );
                        if ($ok2 !== false) {
                            $attached += (int) $ok2;
                        }
                    }
                }
                $this->db->queries = [];
            }

            $this->db->query("ANALYZE TABLE `{$events}`");
            $this->db->queries = [];
            $log && $log(sprintf('  events: %s rows attached', number_format($attached)));
        }

        /**
         * Seed 6.1.2 normalized heatmap capture (`slim_heatmap` + `slim_heatmap_elements`).
         */
        private function seedHeatmaps(?callable $log = null, int $min_id = 0, int $max_id = 0): void
        {
            $rate = (float) $this->realistic('heatmap_rate', 0.0);
            if ($rate <= 0.0) {
                return;
            }

            $hm_table = $this->db->prefix . 'slim_heatmap';
            $el_table = $this->db->prefix . 'slim_heatmap_elements';
            $stats    = $this->db->prefix . 'slim_stats';

            // Ensure on-demand heatmap tables exist when Schema is available.
            if (class_exists('\SlimStat\Schema\Schema')) {
                $collation = \SlimStat\Schema\Schema::targetCollation($this->db);
                foreach (['slim_heatmap_elements', 'slim_heatmap'] as $suffix) {
                    $t = $this->db->prefix . $suffix;
                    if ((string) $this->db->get_var("SHOW TABLES LIKE '{$t}'") !== $t) {
                        $this->db->query(\SlimStat\Schema\Schema::createTableSql($suffix, $this->db->prefix, $collation));
                    }
                }
            }

            if ((string) $this->db->get_var("SHOW TABLES LIKE '{$hm_table}'") !== $hm_table
                || (string) $this->db->get_var("SHOW TABLES LIKE '{$el_table}'") !== $el_table) {
                $log && $log('  heatmaps: tables absent — skipped');
                return;
            }

            // Seed realistic element selector dictionary (~20 selectors).
            $selectors = [
                ['header nav a.cta-primary', 'Start Free Trial'],
                ['header nav a.nav-pricing', 'Pricing'],
                ['header nav a.nav-features', 'Features'],
                ['header nav a.nav-blog', 'Blog'],
                ['main .hero button.btn-primary', 'Get Started'],
                ['main .hero a.btn-demo', 'Watch Demo'],
                ['.pricing-grid .card-pro button.buy', 'Choose Pro'],
                ['.pricing-grid .card-agency button.buy', 'Choose Agency'],
                ['.pricing-toggle input.billing-annual', 'Annual Billing'],
                ['article .toc a', 'Table of Contents'],
                ['article a.inline-cta', 'Read More'],
                ['form#newsletter input[type=email]', 'Email Field'],
                ['form#newsletter button[type=submit]', 'Subscribe'],
                ['footer a.docs-link', 'Documentation'],
                ['footer a.support-link', 'Support'],
                ['.faq-accordion button.faq-item', 'FAQ Question'],
                ['.comparison-table a.upgrade', 'Compare Plans'],
                ['.banner-promo a.claim', 'View Offer'],
                ['main .video-preview button.play', 'Play Video'],
                ['.sidebar .popular-posts a', 'Popular Post'],
            ];

            $el_tuples = [];
            $sel_hexes = [];
            foreach ($selectors as [$sel, $label]) {
                $hex         = self::uaHex($sel);
                $sel_hexes[] = $hex;
                $el_tuples[] = $this->tuple([['raw' => "UNHEX('{$hex}')"], $sel, $label]);
            }
            $this->db->query(
                "INSERT IGNORE INTO `{$el_table}` (sel, selector, label) VALUES " . implode(',', $el_tuples)
            );
            $this->db->queries = [];

            if ($min_id <= 0 || $max_id <= 0) {
                $bounds = $this->db->get_row(
                    "SELECT COALESCE(MIN(id), 0) AS lo, COALESCE(MAX(id), 0) AS hi FROM `{$stats}` WHERE " . self::markerWhere(),
                    ARRAY_A
                );
                $min_id = (int) ($bounds['lo'] ?? 0);
                $max_id = (int) ($bounds['hi'] ?? 0);
            }
            if ($min_id <= 0 || $max_id < $min_id) {
                return;
            }

            // Sample up to 35,000 human pageviews across the seeded range to keep heatmap
            // volume realistic (typically ~100k click+scroll rows at 500k–1.5M pageviews).
            $pct       = max(1, min(100, (int) round($rate * 100)));
            $marker    = self::markerWhere('s');
            $step      = 50000;
            $hm_rows   = 0;
            $sampled   = 0;
            $cap_views = 35000;

            // Walk newest IDs first so recent 30d/90d reports always have full heatmap
            // coverage even when chronological seeds exceed $cap_views (e.g. 1.5M–5M rows).
            $this->db->query('SET autocommit = 0');
            for ($hi = $max_id; $hi >= $min_id && $sampled < $cap_views; $hi -= $step) {
                $lo    = max($min_id, $hi - $step + 1);
                $limit = min(5000, $cap_views - $sampled);
                $views = $this->db->get_results(
                    "SELECT s.id, s.resource, s.dt, s.screen_width, s.screen_height
                       FROM `{$stats}` s
                      WHERE s.id BETWEEN {$lo} AND {$hi}
                        AND {$marker}
                        AND s.browser_type = 0
                        AND s.resource IS NOT NULL
                        AND (s.id % 100) < {$pct}
                      LIMIT {$limit}",
                    ARRAY_A
                );
                if (!is_array($views) || $views === []) {
                    continue;
                }

                $batch = [];
                foreach ($views as $v) {
                    $sampled++;
                    $res  = (string) $v['resource'];
                    $page = class_exists('\SlimStat\Heatmap\Query')
                        ? \SlimStat\Heatmap\Query::pageKey($res)
                        : explode('?', explode('#', $res, 2)[0], 2)[0];
                    if ($page === '') {
                        continue;
                    }
                    $page_hex = self::uaHex($page);
                    $vw       = max(360, min(3840, (int) $v['screen_width'] ?: 1440));
                    $vh       = max(600, min(2160, (int) $v['screen_height'] ?: 900));
                    $device   = $vw >= 1024 ? 1 : ($vw >= 768 ? 2 : 3);
                    $dh       = $vh * $this->rng->nextInt(2, 5);
                    $clicks   = $this->rng->nextInt(1, 3);

                    for ($seq = 0; $seq < $clicks; $seq++) {
                        $sel_hex = $this->rng->pickOne($sel_hexes);
                        $flags   = $this->chance(0.75) ? 1 : ($this->chance(0.5) ? 2 : 4);
                        $batch[] = $this->tuple([
                            (int) $v['id'], 0, $seq, ['raw' => "UNHEX('{$page_hex}')"], (int) $v['dt'],
                            $device, $vw, $vh, 0,
                            $this->rng->nextInt(20, $vw - 20),
                            $this->rng->nextInt(40, min(65535, $dh - 40)),
                            ['raw' => "UNHEX('{$sel_hex}')"],
                            $this->rng->nextInt(500, 9500),
                            $this->rng->nextInt(500, 9500),
                            $flags,
                        ]);
                    }
                    // Scroll depth row (kind=1).
                    $scroll_y = $this->rng->nextInt($vh, min(65535, $dh));
                    $batch[]  = $this->tuple([
                        (int) $v['id'], 1, 0, ['raw' => "UNHEX('{$page_hex}')"], (int) $v['dt'],
                        $device, $vw, $vh, $dh, 0, $scroll_y, null, 0, 0, 0,
                    ]);

                    if (count($batch) >= 1500) {
                        $ok = $this->db->query(
                            "INSERT IGNORE INTO `{$hm_table}` (id, kind, seq, page, dt, device, vw, vh, dh, x, y, sel, rx, ry, flags) VALUES "
                            . implode(',', $batch)
                        );
                        if ($ok !== false) {
                            $hm_rows += (int) $ok;
                        }
                        $this->db->query('COMMIT');
                        $batch = [];
                        $this->db->queries = [];
                    }
                }
                if ($batch !== []) {
                    $ok = $this->db->query(
                        "INSERT IGNORE INTO `{$hm_table}` (id, kind, seq, page, dt, device, vw, vh, dh, x, y, sel, rx, ry, flags) VALUES "
                        . implode(',', $batch)
                    );
                    if ($ok !== false) {
                        $hm_rows += (int) $ok;
                    }
                    $this->db->query('COMMIT');
                    $this->db->queries = [];
                }
            }
            $this->db->query('SET autocommit = 1');

            if (class_exists('\SlimStat\Heatmap\Store') && !\SlimStat\Heatmap\Store::ready()) {
                update_option(\SlimStat\Heatmap\Store::STATE, [
                    'schema' => \SlimStat\Heatmap\Store::SCHEMA,
                    'since'  => time() - 365 * DAY_IN_SECONDS,
                    'error'  => '',
                ], false);
            }

            $this->db->query("ANALYZE TABLE `{$hm_table}`");
            $log && $log(sprintf('  heatmaps: %s rows across %s sampled pageviews', number_format($hm_rows), number_format($sampled)));
        }

        /**
         * Seed realistic `slim_ecommerce` projection rows (orders, product lines, coupons)
         * linked ~75% to seeded pageviews and using order_id >= ECOMMERCE_ORDER_ID_BASE.
         */
        private function seedEcommerce(?callable $log = null, int $min_id = 0, int $max_id = 0): void
        {
            $rate = (float) $this->realistic('ecommerce_order_rate', 0.0);
            if ($rate <= 0.0) {
                return;
            }

            $ec_table = $this->db->prefix . 'slim_ecommerce';
            $stats    = $this->db->prefix . 'slim_stats';

            if (class_exists('\SlimStat\Schema\Schema')) {
                if ((string) $this->db->get_var("SHOW TABLES LIKE '{$ec_table}'") !== $ec_table) {
                    $collation = \SlimStat\Schema\Schema::targetCollation($this->db);
                    $this->db->query(\SlimStat\Schema\Schema::createTableSql('slim_ecommerce', $this->db->prefix, $collation));
                }
            }

            if ((string) $this->db->get_var("SHOW TABLES LIKE '{$ec_table}'") !== $ec_table) {
                $log && $log('  ecommerce: slim_ecommerce table absent — skipped');
                return;
            }

            if ($min_id <= 0 || $max_id <= 0) {
                $bounds = $this->db->get_row(
                    "SELECT COALESCE(MIN(id), 0) AS lo, COALESCE(MAX(id), 0) AS hi FROM `{$stats}` WHERE " . self::markerWhere(),
                    ARRAY_A
                );
                $min_id = (int) ($bounds['lo'] ?? 0);
                $max_id = (int) ($bounds['hi'] ?? 0);
            }
            if ($min_id <= 0 || $max_id < $min_id) {
                return;
            }

            $next_order = max(
                self::ECOMMERCE_ORDER_ID_BASE,
                (int) $this->db->get_var("SELECT COALESCE(MAX(order_id), 0) + 1 FROM `{$ec_table}` WHERE order_id >= " . self::ECOMMERCE_ORDER_ID_BASE)
            );

            $has_acq    = isset($this->tableColumns($stats)['traffic_channel']);
            $acq_select = $has_acq ? ', s.traffic_channel, s.traffic_source, s.utm_campaign' : '';
            $marker     = self::markerWhere('s');
            $mod_cut    = max(1, (int) round($rate * 1000));
            $cap_orders = 25000;
            $orders     = 0;
            $rows_total = 0;

            static $coupons = ['WELCOME10', 'SAVE15', 'BF2026', 'PRO20', 'AGENCY25', 'RENEW10', 'VIP30', 'FLASH15', 'PARTNER10', 'SPRING20', 'FREESHIP', 'BUNDLE25'];

            // Walk newest IDs first so recent 30d/90d Ecommerce reports always have full
            // order density even when chronological seeds reach 1.5M–5M rows.
            $this->db->query('SET autocommit = 0');
            for ($hi = $max_id; $hi >= $min_id && $orders < $cap_orders; $hi -= 50000) {
                $lo    = max($min_id, $hi - 49999);
                $limit = min(4000, $cap_orders - $orders);
                $hits  = $this->db->get_results(
                    "SELECT s.id, s.dt, s.username{$acq_select}
                       FROM `{$stats}` s
                      WHERE s.id BETWEEN {$lo} AND {$hi}
                        AND {$marker}
                        AND s.browser_type = 0
                        AND (s.id % 1000) < {$mod_cut}
                      LIMIT {$limit}",
                    ARRAY_A
                );
                if (!is_array($hits) || $hits === []) {
                    continue;
                }

                $batch = [];
                foreach ($hits as $h) {
                    $oid      = $next_order++;
                    $orders++;
                    $dt       = (int) $h['dt'];
                    $currency = $this->chance(0.85) ? 'USD' : 'EUR';
                    $r_status = $this->rng->nextInt(1, 100);
                    $status   = $r_status <= 76 ? 'completed' : ($r_status <= 94 ? 'processing' : 'refunded');
                    $linked   = $this->chance(0.75);
                    $stat_id  = $linked ? (int) $h['id'] : null;
                    $customer = !empty($h['username']) || $this->chance(0.35) ? 1 : 0;
                    $channel  = (string) ($h['traffic_channel'] ?? 'direct');
                    $source   = (string) ($h['traffic_source'] ?? '');
                    $campaign = (string) ($h['utm_campaign'] ?? '');

                    $item_count  = $this->chance(0.65) ? 1 : ($this->chance(0.75) ? 2 : 3);
                    $order_net   = 0.0;
                    $order_disc  = 0.0;
                    $order_ref   = 0.0;
                    $line_tuples = [];
                    $has_coupon  = $this->chance(0.22);

                    for ($item = 1; $item <= $item_count; $item++) {
                        // Power-law-ish product pick: top 10 products carry ~55% of volume.
                        $pid   = $this->chance(0.55) ? $this->rng->nextInt(1, 10) : $this->rng->nextInt(11, 80);
                        $qty   = $this->chance(0.8) ? 1 : $this->rng->nextInt(2, 4);
                        $price = 19.0 + (($pid * 13) % 180);
                        $gross = $price * $qty;
                        $disc  = $has_coupon ? round($gross * 0.15, 2) : 0.0;
                        $net   = $gross - $disc;
                        $ref   = 0.0;
                        if ($status === 'refunded') {
                            $ref = $net;
                            $net = 0.0;
                        } elseif ($this->chance(0.03)) {
                            $ref = round($net * 0.5, 2);
                            $net -= $ref;
                        }
                        $order_net  += $net;
                        $order_disc += $disc;
                        $order_ref  += $ref;

                        $line_tuples[] = $this->tuple([
                            $oid, $item, 1, $dt, $dt, $currency, $status, $stat_id, 0,
                            $pid, 'Product #' . $pid, $customer,
                            substr($channel, 0, 32), substr($source, 0, 191), substr($campaign, 0, 191),
                            number_format($net, 6, '.', ''),
                            number_format($ref, 6, '.', ''),
                            number_format($disc, 6, '.', ''),
                            '0.000000', '0.000000',
                            number_format((float) ($status === 'refunded' ? 0 : $qty), 6, '.', ''),
                        ]);
                    }

                    $tax      = round($order_net * 0.08, 2);
                    $shipping = $order_net >= 100.0 ? 0.0 : 9.99;

                    // Summary row (kind=0, item_id=0).
                    $batch[] = $this->tuple([
                        $oid, 0, 0, $dt, $dt, $currency, $status, $stat_id, 0,
                        0, '', $customer,
                        substr($channel, 0, 32), substr($source, 0, 191), substr($campaign, 0, 191),
                        number_format($order_net, 6, '.', ''),
                        number_format($order_ref, 6, '.', ''),
                        number_format($order_disc, 6, '.', ''),
                        number_format($tax, 6, '.', ''),
                        number_format($shipping, 6, '.', ''),
                        '0.000000',
                    ]);
                    foreach ($line_tuples as $lt) {
                        $batch[] = $lt;
                    }
                    if ($has_coupon) {
                        $batch[] = $this->tuple([
                            $oid, $item_count + 1, 2, $dt, $dt, $currency, $status, $stat_id, 0,
                            0, $this->rng->pickOne($coupons), $customer,
                            substr($channel, 0, 32), substr($source, 0, 191), substr($campaign, 0, 191),
                            '0.000000', '0.000000',
                            number_format($order_disc, 6, '.', ''),
                            '0.000000', '0.000000', '0.000000',
                        ]);
                    }

                    if (count($batch) >= 1500) {
                        $ok = $this->db->query(
                            "INSERT IGNORE INTO `{$ec_table}`
                                (order_id, item_id, kind, dt, created_utc, currency, status, stat_id, erased,
                                 product_id, label, customer, channel, source, campaign, net, refund, discount,
                                 tax, shipping, quantity)
                             VALUES " . implode(',', $batch)
                        );
                        if ($ok !== false) {
                            $rows_total += (int) $ok;
                        }
                        $this->db->query('COMMIT');
                        $batch = [];
                        $this->db->queries = [];
                    }
                }
                if ($batch !== []) {
                    $ok = $this->db->query(
                        "INSERT IGNORE INTO `{$ec_table}`
                            (order_id, item_id, kind, dt, created_utc, currency, status, stat_id, erased,
                             product_id, label, customer, channel, source, campaign, net, refund, discount,
                             tax, shipping, quantity)
                         VALUES " . implode(',', $batch)
                    );
                    if ($ok !== false) {
                        $rows_total += (int) $ok;
                    }
                    $this->db->query('COMMIT');
                    $this->db->queries = [];
                }
            }
            $this->db->query('SET autocommit = 1');

            $this->db->query("ANALYZE TABLE `{$ec_table}`");
            $log && $log(sprintf('  ecommerce: %s orders (%s projection rows)', number_format($orders), number_format($rows_total)));
        }

        /**
         * Create starter WordPress users (`user-1`..`user-40`) and Goals/Funnels
         * definitions (only if empty) so User Overview, Goals, and Funnels run real SQL.
         */
        private function seedWpEntities(?callable $log = null): void
        {
            if (!$this->realistic('wp_entities', false) || !function_exists('username_exists')) {
                return;
            }

            $created_users = 0;
            for ($u = 1; $u <= 40; $u++) {
                $login = 'user-' . $u;
                if (!username_exists($login)) {
                    $res = wp_insert_user([
                        'user_login' => $login,
                        'user_pass'  => 'bench-pass-' . $u,
                        'role'       => 'subscriber',
                        'user_email' => $login . '@benchmark.invalid',
                    ]);
                    if (!is_wp_error($res)) {
                        $created_users++;
                    }
                }
            }

            $goals_set = false;
            if (!get_option('slimstat_goals')) {
                update_option('slimstat_goals', [
                    ['id' => 901, 'name' => 'Pricing page visit', 'active' => true, 'dimension' => 'resource', 'operator' => 'contains', 'value' => '/pricing'],
                    ['id' => 902, 'name' => 'Contact page visit', 'active' => true, 'dimension' => 'resource', 'operator' => 'contains', 'value' => '/contact'],
                    ['id' => 903, 'name' => 'Asset download', 'active' => true, 'dimension' => 'content_type', 'operator' => 'equals', 'value' => 'download'],
                ], false);
                $goals_set = true;
            }

            $funnels_set = false;
            if (!get_option('slimstat_funnels')) {
                update_option('slimstat_funnels', [
                    [
                        'id'    => 910,
                        'name'  => 'Homepage -> Features -> Pricing',
                        'steps' => [
                            ['id' => 911, 'name' => 'Landing', 'active' => true, 'dimension' => 'resource', 'operator' => 'contains', 'value' => '/'],
                            ['id' => 912, 'name' => 'Features', 'active' => true, 'dimension' => 'resource', 'operator' => 'contains', 'value' => '/features'],
                            ['id' => 913, 'name' => 'Pricing', 'active' => true, 'dimension' => 'resource', 'operator' => 'contains', 'value' => '/pricing'],
                        ],
                    ],
                ], false);
                $funnels_set = true;
            }

            $log && $log(sprintf(
                '  wp_entities: +%d users, goals=%s, funnels=%s',
                $created_users,
                $goals_set ? 'seeded' : 'kept',
                $funnels_set ? 'seeded' : 'kept'
            ));
        }

        /**
         * Remove only rows this seeder created; leaves real data untouched.
         *
         * Deletes dependent seeded rows cleanly on both FK and no-FK installs
         * (`slim_ecommerce`, `slim_heatmap`, `slim_events`) before chunk-deleting
         * `slim_stats`.
         */
        public function purge(int $chunk = 50000): int
        {
            $stats   = $this->db->prefix . 'slim_stats';
            $events  = $this->db->prefix . 'slim_events';
            $heatmap = $this->db->prefix . 'slim_heatmap';
            $ecom    = $this->db->prefix . 'slim_ecommerce';
            $marker  = self::markerWhere();

            // 1. Delete seeded ecommerce rows by reserved order_id range (fast PK scan).
            if ((string) $this->db->get_var("SHOW TABLES LIKE '{$ecom}'") === $ecom) {
                do {
                    $n = (int) $this->db->query(
                        "DELETE FROM `{$ecom}` WHERE order_id >= " . self::ECOMMERCE_ORDER_ID_BASE . " LIMIT {$chunk}"
                    );
                    $this->db->queries = [];
                } while ($n > 0);
            }

            // 2. Chunk-delete child rows on no-FK installs alongside slim_stats by ID range
            // so repeated DELETEs do not re-scan the front of a 10M-row table.
            $has_events  = (string) $this->db->get_var("SHOW TABLES LIKE '{$events}'") === $events;
            $has_heatmap = (string) $this->db->get_var("SHOW TABLES LIKE '{$heatmap}'") === $heatmap;

            $bounds = $this->db->get_row(
                "SELECT COALESCE(MIN(id), 0) AS lo, COALESCE(MAX(id), 0) AS hi FROM `{$stats}` WHERE {$marker}",
                ARRAY_A
            );
            $lo = (int) ($bounds['lo'] ?? 0);
            $hi = (int) ($bounds['hi'] ?? 0);
            if ($lo <= 0 || $hi < $lo) {
                return 0;
            }

            $removed = 0;
            $m_s     = self::markerWhere('s');
            for ($cur = $lo; $cur <= $hi; $cur += $chunk) {
                $end = min($hi, $cur + $chunk - 1);
                if ($has_heatmap) {
                    $this->db->query(
                        "DELETE h FROM `{$heatmap}` h
                         INNER JOIN `{$stats}` s ON s.id = h.id
                         WHERE s.id BETWEEN {$cur} AND {$end} AND {$m_s}"
                    );
                }
                if ($has_events) {
                    $this->db->query(
                        "DELETE e FROM `{$events}` e
                         INNER JOIN `{$stats}` s ON s.id = e.id
                         WHERE s.id BETWEEN {$cur} AND {$end} AND {$m_s}"
                    );
                }
                $n = (int) $this->db->query(
                    "DELETE FROM `{$stats}` WHERE id BETWEEN {$cur} AND {$end} AND {$marker}"
                );
                $removed += $n;
                $this->db->queries = [];
            }

            return $removed;
        }
    }
}
