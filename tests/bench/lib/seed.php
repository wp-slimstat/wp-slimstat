<?php
// Entry point for the benchmark seeder.
//
// Legacy positional usage (unchanged for CI/Docker callers):
//   wp eval-file tests/bench/lib/seed.php <rows> [days] [profile.json]
//   wp eval-file tests/bench/lib/seed.php purge
//
// Presets & options (v6 realistic performance benchmarks):
//   wp eval-file tests/bench/lib/seed.php preset:smoke  seed=42
//   wp eval-file tests/bench/lib/seed.php preset:medium seed=42
//   wp eval-file tests/bench/lib/seed.php preset:large  seed=42
//   wp eval-file tests/bench/lib/seed.php preset:stress seed=42
//
// Optional arguments (combinable with presets or positional args; `--` prefix optional):
//   seed=<int>           Deterministic PRNG seed for repeatable datasets
//   profile=<file>       Profile JSON filename inside tests/bench/
//   no-heatmaps          Skip slim_heatmap population
//   no-ecommerce         Skip slim_ecommerce population
//   no-wp-entities       Skip creating starter WP users / goals / funnels
//   scattered            Disable chronological insertion (worst-case random dt vs id)
//
// No declare(strict_types=1): `wp eval-file` eval()s this file, where a
// declare() is not the first statement of the script and fatals.

if (!defined('ABSPATH')) {
    fwrite(STDERR, "must run inside WordPress (wp eval-file)\n");
    exit(2);
}

require_once __DIR__ . '/seeder.php';

$db = (class_exists('wp_slimstat') && wp_slimstat::$wpdb instanceof wpdb)
    ? wp_slimstat::$wpdb
    : $GLOBALS['wpdb'];

$log = static function (string $line): void {
    echo $line . "\n";
};

$presets = [
    'smoke'  => [50000,   90,  'seed-profile-v6.json'],
    'medium' => [500000,  180, 'seed-profile-v6.json'],
    'large'  => [1500000, 365, 'seed-profile-v6.json'],
    'stress' => [5000000, 365, 'seed-profile-v6.json'],
];

try {
    $positional = [];
    $rng_seed   = null;
    $profile_arg = null;
    $options    = [];

    foreach ((array) ($args ?? []) as $arg) {
        $a    = (string) $arg;
        $norm = strpos($a, '--') === 0 ? substr($a, 2) : $a;
        if (strpos($norm, 'seed=') === 0) {
            $rng_seed = (int) substr($norm, 5);
        } elseif (strpos($norm, 'profile=') === 0) {
            $profile_arg = substr($norm, 8);
        } elseif ($norm === 'no-heatmaps') {
            $options['heatmap_rate'] = 0.0;
        } elseif ($norm === 'no-ecommerce') {
            $options['ecommerce_order_rate'] = 0.0;
        } elseif ($norm === 'no-wp-entities') {
            $options['wp_entities'] = false;
        } elseif ($norm === 'scattered') {
            $options['chronological'] = false;
        } elseif ($a !== '') {
            $positional[] = $a;
        }
    }

    $first = $positional[0] ?? '';

    if ($first === 'purge') {
        $t0     = microtime(true);
        $seeder = new SlimStat_Bench_Seeder($db, null, 2000, $rng_seed, $options);
        printf("purged %s seeded rows in %.2fs\n", number_format($seeder->purge()), microtime(true) - $t0);
        return;
    }

    if (strpos($first, 'preset:') === 0) {
        $name = substr($first, 7);
        if (!isset($presets[$name])) {
            fwrite(STDERR, "unknown preset '{$name}' — available: " . implode(', ', array_keys($presets)) . "\n");
            exit(2);
        }
        [$rows, $days, $preset_profile] = $presets[$name];
        if (isset($positional[1]) && is_numeric($positional[1])) {
            $days = (int) $positional[1];
        }
        $profile_name = $profile_arg !== null && $profile_arg !== '' ? $profile_arg : $preset_profile;
    } else {
        $rows         = (int) ($positional[0] ?? 150000);
        $days         = (int) ($positional[1] ?? 365);
        $profile_name = $profile_arg !== null && $profile_arg !== ''
            ? $profile_arg
            : (isset($positional[2]) && $positional[2] !== '' ? (string) $positional[2] : null);
    }

    $profile = $profile_name !== null
        ? dirname(__DIR__) . '/' . basename($profile_name)
        : null;

    $t0     = microtime(true);
    $seeder = new SlimStat_Bench_Seeder($db, $profile, 2000, $rng_seed, $options);
    $seeder->seedTo($rows, $days, $log);
    $elapsed = microtime(true) - $t0;

    $table = $db->prefix . 'slim_stats';
    $now   = time();

    $summary = $db->get_row(
        "SELECT COUNT(*) AS total,
                COUNT(DISTINCT visit_id) AS visits,
                COUNT(DISTINCT ip) AS ips,
                COUNT(DISTINCT resource) AS resources,
                COUNT(DISTINCT referer) AS referers,
                SUM(dt >= " . ($now - 1800) . ") AS last_30m,
                SUM(dt >= " . ($now - 30 * 86400) . ") AS last_30d,
                SUM(dt >= " . ($now - 90 * 86400) . ") AS last_90d
           FROM `{$table}`",
        ARRAY_A
    );

    printf(
        "\n%s now holds %s rows across %s visits (%.2fs%s)\n"
            . "distinct ips: %s   resources: %s   referers: %s\n"
            . "rows last 30m: %s   last 30d: %s   last 90d: %s   all: %s\n",
        $table,
        number_format((int) ($summary['total'] ?? 0)),
        number_format((int) ($summary['visits'] ?? 0)),
        $elapsed,
        $rng_seed !== null ? ', seed=' . $rng_seed : '',
        number_format((int) ($summary['ips'] ?? 0)),
        number_format((int) ($summary['resources'] ?? 0)),
        number_format((int) ($summary['referers'] ?? 0)),
        number_format((int) ($summary['last_30m'] ?? 0)),
        number_format((int) ($summary['last_30d'] ?? 0)),
        number_format((int) ($summary['last_90d'] ?? 0)),
        number_format((int) ($summary['total'] ?? 0))
    );

    foreach (['slim_user_agents', 'slim_events', 'slim_heatmap', 'slim_ecommerce'] as $extra) {
        $t = $db->prefix . $extra;
        if ((string) $db->get_var("SHOW TABLES LIKE '{$t}'") === $t) {
            printf("  %-22s %s rows\n", $extra . ':', number_format((int) $db->get_var("SELECT COUNT(*) FROM `{$t}`")));
        }
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'seed failed: ' . $e->getMessage() . "\n");
    exit(1);
}
