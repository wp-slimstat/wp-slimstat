<?php
// Verifies that seeded data actually reproduces the measured profile (including overlays).
//
//   wp eval-file tests/bench/lib/verify-seed.php [tolerance] [profile.json]
//
// Resolves the full `extends` chain via SlimStat_Bench_Seeder::loadProfileChain()
// so overlay overrides (`distinct`, `null_rates`, `verify`, `realistic`) are checked
// accurately instead of comparing against the un-overlaid base profile.
//
// Uses SlimStat_Bench_Seeder::markerWhere() so rows whose `ip` was intentionally
// nulled (marker carried in `other_ip`) and rows in the wide v6 IPv4/IPv6 ranges
// are all included in verification.
//
// No declare(strict_types=1): `wp eval-file` eval()s this file.

if (!defined('ABSPATH')) {
    fwrite(STDERR, "must run inside WordPress (wp eval-file)\n");
    exit(2);
}

require_once __DIR__ . '/seeder.php';

$tolerance    = isset($args[0]) ? (float) $args[0] : 0.02;
$profile_name = isset($args[1]) && $args[1] !== '' ? basename((string) $args[1]) : 'seed-profile.json';
$profile_path = dirname(__DIR__) . '/' . $profile_name;

$db     = (class_exists('wp_slimstat') && wp_slimstat::$wpdb instanceof wpdb) ? wp_slimstat::$wpdb : $GLOBALS['wpdb'];
$table  = $db->prefix . 'slim_stats';
$marker = SlimStat_Bench_Seeder::markerWhere();

try {
    $profile = SlimStat_Bench_Seeder::loadProfileChain($profile_path);
} catch (\Throwable $e) {
    echo 'ERROR: ' . $e->getMessage() . "\n";
    echo "VERDICT: ERROR\n";
    return;
}

if (empty($profile['weighted'])) {
    echo "ERROR: seed profile unusable — {$profile_name}\n";
    echo "VERDICT: ERROR\n";
    return;
}

$shares    = is_array($profile['verify'] ?? null) ? $profile['verify'] : [];
$realistic = is_array($profile['realistic'] ?? null) ? $profile['realistic'] : [];

$cols      = array_fill_keys((array) $db->get_col("SHOW COLUMNS FROM `{$table}`"), true);
$has_acq   = isset($cols['traffic_channel'], $cols['utm_campaign']);
$has_city  = isset($cols['city']);
$has_ua_id = isset($cols['ua_id']);
$has_vh    = isset($cols['vid_hash']);

$extra_select = '';
if ($has_acq) {
    $extra_select .= ', SUM(traffic_channel IS NOT NULL) has_channel, COUNT(DISTINCT traffic_channel) d_channel, SUM(utm_campaign IS NOT NULL) has_utm, COUNT(DISTINCT utm_campaign) d_utm';
}
if ($has_city) {
    $extra_select .= ', SUM(city IS NOT NULL) has_city, COUNT(DISTINCT city) d_city';
}
if ($has_ua_id) {
    $extra_select .= ', SUM(ua_id IS NOT NULL) has_ua_id';
}
if ($has_vh) {
    $extra_select .= ', SUM(vid_hash IS NOT NULL) has_vid_hash';
}

// Single pass over the seeded rows.
$agg = $db->get_row(
    "SELECT COUNT(*) rows_, COUNT(DISTINCT visit_id) visits,
            COUNT(DISTINCT ip) d_ip, COUNT(DISTINCT fingerprint) d_fp,
            SUM(ip IS NULL) ip_null,
            SUM(browser_type = 1) bt1, SUM(browser_type = 2) bt2,
            SUM(referer IS NULL) referer_null, SUM(fingerprint IS NULL) fingerprint_null,
            SUM(content_type IS NULL) content_type_null, SUM(category IS NULL) category_null,
            SUM(author IS NULL) author_null,
            SUM(dt_out > UNIX_TIMESTAMP() + 5) future_dt_out,
            COUNT(DISTINCT resource) d_resource, COUNT(DISTINCT user_agent) d_user_agent,
            COUNT(DISTINCT referer) d_referer,
            COUNT(DISTINCT country) d_country, COUNT(DISTINCT browser) d_browser,
            COUNT(DISTINCT platform) d_platform
            {$extra_select}
     FROM `{$table}` WHERE {$marker}",
    ARRAY_A
);

$rows = (int) ($agg['rows_'] ?? 0);
if ($rows === 0) {
    echo "ERROR: no seeded rows found — run tests/bench/lib/seed.php first\n";
    echo "VERDICT: ERROR\n";
    return;
}

$failures = [];
printf("%-34s %10s (%s)\n\n", 'seeded rows', number_format($rows), $profile_name);
printf("%-34s %10s %10s %8s\n", 'metric', 'seeded', 'profile', 'delta');
echo str_repeat('-', 66) . "\n";

$check_rate = static function (string $label, float $got, float $want, ?float $tol = null) use (&$failures, $tolerance) {
    $tol   = $tol ?? $tolerance;
    $delta = abs($got - $want);
    printf("%-34s %10.4f %10.4f %8.4f%s\n", $label, $got, $want, $delta, $delta > $tol ? '  FAIL' : '');
    if ($delta > $tol) {
        $failures[] = sprintf('%s: seeded %.4f, profile %.4f (tolerance %.4f)', $label, $got, $want, $tol);
    }
};

$visits  = (int) $agg['visits'];
$pv      = $visits > 0 ? $rows / $visits : 0.0;
$want_pv = (float) ($profile['mean_pageviews_per_visit'] ?? 1.0);
$pv_slack = $rows >= 500000 ? 0.15 : 0.35;
$pv_bad   = abs($pv - $want_pv) > $want_pv * $pv_slack;
printf("%-34s %10.3f %10.3f %8.3f%s\n", 'pageviews per visit', $pv, $want_pv, abs($pv - $want_pv),
    $pv_bad ? '  FAIL' : '');
if ($pv_bad) {
    $failures[] = sprintf('pageviews per visit: seeded %.3f, profile %.3f (>%d%% off at %s rows)',
        $pv, $want_pv, (int) ($pv_slack * 100), number_format($rows));
}

foreach (['1' => 'bot share (browser_type=1)', '2' => 'preview share (browser_type=2)'] as $type => $label) {
    if (!isset($profile['browser_type_mix'][$type])) {
        continue;
    }
    $got = (int) $agg['bt' . $type] / $rows;
    $check_rate($label, $got, (float) $profile['browser_type_mix'][$type], 0.03);
}

$null_cols = ['referer', 'fingerprint', 'content_type', 'category', 'author'];
if (isset($profile['null_rates']['ip'])) {
    $null_cols[] = 'ip';
}
foreach ($null_cols as $column) {
    $key = $column . '_null';
    if (!array_key_exists($key, $agg)) {
        $failures[] = "{$column}: seeded but not measured by this check";
        continue;
    }
    $want = isset($profile['null_rates'][$column]) ? (float) $profile['null_rates'][$column] : 0.0;
    $check_rate("{$column} NULL rate", (int) $agg[$key] / $rows, $want);
}

$future_dt_out = (int) ($agg['future_dt_out'] ?? 0);
if ($future_dt_out > 0) {
    $failures[] = sprintf('dt_out in future: %d row(s) have dt_out > now', $future_dt_out);
}

echo str_repeat('-', 66) . "\n";
printf("%-34s %10s %10s\n", 'cardinality (floor check)', 'seeded', 'profile');
foreach (['resource', 'referer', 'user_agent', 'country', 'browser', 'platform'] as $column) {
    if (!isset($profile['distinct'][$column])) {
        continue;
    }
    $got  = (int) ($agg['d_' . $column] ?? 0);
    $want = (int) $profile['distinct'][$column];
    // Below 200k rows (or on a ~22.5% non-null referer column), the synthetic tail
    // has fewer samples; adjust the floor proportionally so real shortfalls fail without
    // false positives on small smoke seeds.
    $effective_rows = $column === 'referer' ? (int) ($rows * 0.23) : $rows;
    $ratio          = $effective_rows >= 200000 ? 0.75 : ($effective_rows >= 40000 ? 0.40 : 0.15);
    $floor          = (int) ($want * $ratio);
    printf("%-34s %10d %10d%s\n", "  {$column}", $got, $want, $got < $floor ? '  FAIL' : '');
    if ($got < $floor) {
        $failures[] = sprintf('%s cardinality %d is below the %d floor for %s rows', $column, $got, $floor, number_format($rows));
    }
}

// ── Realistic v6 checks ─────────────────────────────────────────────────────
if ($realistic !== []) {
    echo str_repeat('-', 66) . "\n";
    printf("%-34s %10s %10s\n", 'v6 realistic checks', 'observed', 'target');

    $d_ip = (int) ($agg['d_ip'] ?? 0);
    if (($realistic['ip_pool'] ?? '') === 'wide') {
        $ip_floor = min(50000, max(1000, intdiv($visits, 4)));
        printf("%-34s %10d %10s%s\n", '  distinct IPs (wide pool)', $d_ip, '>=' . $ip_floor, $d_ip < $ip_floor ? '  FAIL' : '');
        if ($d_ip < $ip_floor) {
            $failures[] = sprintf('wide IP pool cardinality %d is below %d', $d_ip, $ip_floor);
        }
    }

    if ((float) ($realistic['returning_visitor_rate'] ?? 0.0) > 0.0) {
        $d_fp    = (int) ($agg['d_fp'] ?? 0);
        $ret_ok  = $d_fp > 0 && $d_fp < $visits;
        $ratio_v = $d_fp > 0 ? $visits / $d_fp : 0.0;
        printf("%-34s %10.2f %10s%s\n", '  visits per fingerprint', $ratio_v, '>1.05', !$ret_ok ? '  FAIL' : '');
        if (!$ret_ok) {
            $failures[] = 'returning visitors enabled but every visit got a distinct fingerprint';
        }
    }

    if (!empty($realistic['acquisition']) && $has_acq) {
        $has_ch = (int) ($agg['has_channel'] ?? 0);
        $d_utm  = (int) ($agg['d_utm'] ?? 0);
        printf("%-34s %10d %10s%s\n", '  rows with traffic_channel', $has_ch, '>0', $has_ch === 0 ? '  FAIL' : '');
        printf("%-34s %10d %10s%s\n", '  distinct utm_campaign', $d_utm, '>=20', $d_utm < 20 ? '  FAIL' : '');
        if ($has_ch === 0) {
            $failures[] = 'acquisition enabled but traffic_channel is 100% NULL';
        }
        if ($d_utm < 20) {
            $failures[] = sprintf('utm_campaign distinct %d is below 20', $d_utm);
        }
    }

    if ((float) ($realistic['geo_city_rate'] ?? 0.0) > 0.0 && $has_city) {
        $d_city = (int) ($agg['d_city'] ?? 0);
        printf("%-34s %10d %10s%s\n", '  distinct cities', $d_city, '>=20', $d_city < 20 ? '  FAIL' : '');
        if ($d_city < 20) {
            $failures[] = sprintf('city distinct %d is below 20', $d_city);
        }
    }

    if (!empty($realistic['ua_dimension']) && $has_ua_id) {
        $ua_cnt = (int) ($agg['has_ua_id'] ?? 0);
        $dim_t  = $db->prefix . 'slim_user_agents';
        $dim_n  = (string) $db->get_var("SHOW TABLES LIKE '{$dim_t}'") === $dim_t
            ? (int) $db->get_var("SELECT COUNT(*) FROM `{$dim_t}`")
            : 0;
        printf("%-34s %10d %10s%s\n", '  rows with ua_id', $ua_cnt, '=' . $rows, $ua_cnt < $rows ? '  FAIL' : '');
        printf("%-34s %10d %10s%s\n", '  slim_user_agents rows', $dim_n, '>=50', $dim_n < 50 ? '  FAIL' : '');
        if ($ua_cnt < $rows || $dim_n < 50) {
            $failures[] = sprintf('UA dimension incomplete: ua_id=%d/%d, dim_rows=%d', $ua_cnt, $rows, $dim_n);
        }
    }

    if ((float) ($realistic['cookieless_rate'] ?? 0.0) > 0.0 && $has_vh) {
        $vh_n = (int) ($agg['has_vid_hash'] ?? 0);
        printf("%-34s %10d %10s%s\n", '  rows with vid_hash', $vh_n, '>0', $vh_n === 0 ? '  FAIL' : '');
        if ($vh_n === 0) {
            $failures[] = 'cookieless_rate enabled but vid_hash is 100% NULL';
        }
    }
}

// ── Discriminators the `verify` overlay asks for ───────────────────────────
$discriminators = [
    'downloads' => [
        'label' => 'download rows (content_type="download")',
        'sql'   => "SELECT COUNT(*) n, COUNT(DISTINCT resource) d FROM `{$table}`
                    WHERE {$marker} AND content_type = 'download'",
        'floor' => 30,
    ],
    'loggedin' => [
        'label' => 'pinned-user rows (notes LIKE "%user:%")',
        'sql'   => "SELECT COUNT(*) n, COUNT(DISTINCT username) d FROM `{$table}`
                    WHERE {$marker} AND notes LIKE '%user:%'",
        'floor' => 1,
    ],
];

$printed_header = false;
foreach ($discriminators as $key => $spec) {
    if ((float) ($shares[$key] ?? 0.0) <= 0.0) {
        continue;
    }
    if (!$printed_header) {
        echo str_repeat('-', 66) . "\n";
        printf("%-44s %10s %10s\n", "discriminators ({$profile_name})", 'rows', 'distinct');
        $printed_header = true;
    }
    $got = $db->get_row($spec['sql'], ARRAY_A);
    $n   = (int) ($got['n'] ?? 0);
    $d   = (int) ($got['d'] ?? 0);
    $bad = $n === 0 || $d < $spec['floor'];
    printf("%-44s %10d %10d%s\n", '  ' . $spec['label'], $n, $d, $bad ? '  FAIL' : '');
    if ($n === 0) {
        $failures[] = sprintf('%s: share %.4f requested but corpus holds NONE', $spec['label'], (float) $shares[$key]);
    } elseif ($d < $spec['floor']) {
        $failures[] = sprintf('%s: only %d distinct value(s), below %d floor', $spec['label'], $d, $spec['floor']);
    }
}

echo "\n";
if ($failures !== []) {
    foreach ($failures as $f) {
        echo "  - {$f}\n";
    }
    printf("VERDICT: FAIL — %d metric(s) do not match the measured profile\n", count($failures));
    return;
}

echo "VERDICT: PASS — seeded data matches the measured profile\n";
