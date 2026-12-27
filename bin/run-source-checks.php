#!/usr/bin/env php
<?php
/**
 * Parallel runner for WP SlimStat's standalone PHP source/compat/runtime checks.
 *
 * PHP 7.4-safe (no vendor autoloader or Node required), so it runs identically on
 * PHP 7.4 through 8.5 in local hooks, preflight, and CI.
 *
 * Usage:
 *   php bin/run-source-checks.php [--jobs=N] [--filter=substr] [--list]
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$root   = dirname(__DIR__);
$jobs   = 0;
$filter = '';
$list   = false;

foreach (array_slice($argv, 1) as $arg) {
    if ('--list' === $arg) {
        $list = true;
    } elseif (0 === strpos($arg, '--jobs=')) {
        $jobs = max(1, (int) substr($arg, 7));
    } elseif (0 === strpos($arg, '--filter=')) {
        $filter = substr($arg, 9);
    } else {
        fwrite(STDERR, "Unknown option: {$arg}\nUsage: php bin/run-source-checks.php [--jobs=N] [--filter=substr] [--list]\n");
        exit(2);
    }
}

$checks = [
    'tests/access-log-author-edit-link-test.php',
    'tests/acquisition-schema-memo-test.php',
    'tests/activation-hooks-registered-test.php',
    'tests/admin-header-assets-test.php',
    'tests/admin-js-syntax-test.php',
    'tests/admin-request-boundary-test.php',
    'tests/adminbar-query-budget-test.php',
    'tests/anonymous-identity-test.php',
    'tests/asset-version-contract-test.php',
    'tests/avg-duration-format-test.php',
    'tests/batch-reports-test.php',
    'tests/browscap-recovery-test.php',
    'tests/browscap-settings-isolation-test.php',
    'tests/browscap-wp-filesystem-test.php',
    'tests/bundle-matches-source-test.php',
    'tests/chart-query-budget-test.php',
    'tests/chart-request-boundary-test.php',
    'tests/checksum-timing-safety-test.php',
    'tests/class-name-as-variable-scan-test.php',
    'tests/consent-api-optional-test.php',
    'tests/consent-filter-context-test.php',
    'tests/consent-migration-gate-test.php',
    'tests/content-type-attachment-test.php',
    'tests/cron-hook-cleanup-test.php',
    'tests/cross-database-handle-test.php',
    'tests/css-selector-scope-test.php',
    'tests/custom-db-notice-test.php',
    'tests/dashboard-deferred-reports-test.php',
    'tests/data-version-invalidation-test.php',
    'tests/databuckets-week-start-test.php',
    'tests/db-floor-metadata-test.php',
    'tests/dbip-stream-failure-test.php',
    'tests/default-change-safety-test.php',
    'tests/degradation-notice-honesty-test.php',
    'tests/dismissible-notice-test.php',
    'tests/dist-manifest-test.php',
    'tests/dnt-gdpr-independence-test.php',
    'tests/dtr-pton-init-test.php',
    'tests/e2e-helper-gating-test.php',
    'tests/early-translation-test.php',
    'tests/empty-state-test.php',
    'tests/failsoft-visibility-test.php',
    'tests/fresh-activation-settings-test.php',
    'tests/front-end-option-read-budget-test.php',
    'tests/funnel-step-identity-test.php',
    'tests/gdpr-banner-asset-gating-test.php',
    'tests/gdpr-consent-cookie-test.php',
    'tests/gdpr-service-fail-soft-test.php',
    'tests/geoip-background-update-test.php',
    'tests/geolocation-diagnostics-test.php',
    'tests/geolocation-update-diagnostic-test.php',
    'tests/geoservice-provider-resolution-test.php',
    'tests/get-results-convert-contract-test.php',
    'tests/goals-args-scope-test.php',
    'tests/goals-funnels-index-migration-test.php',
    'tests/goals-funnels-widget-cap-test.php',
    'tests/group-by-conformance-test.php',
    'tests/hosting-client-fixture-test.php',
    'tests/jquery4-own-code-shorthand-scan-test.php',
    'tests/js-params-banner-gdpr-consistency-test.php',
    'tests/known-identity-reports-test.php',
    'tests/lease-claim-shape-test.php',
    'tests/license-tag-gating-test.php',
    'tests/limit-results-int-normalization-test.php',
    'tests/live-window-clamp-test.php',
    'tests/loginnote-bracket-parse-test.php',
    'tests/loose-comparison-scan-test.php',
    'tests/migration-counter-status-test.php',
    'tests/migration-duration-honesty-test.php',
    'tests/migration-runner-reachable-test.php',
    'tests/migration-ui-honesty-test.php',
    'tests/network-activation-bounded-test.php',
    'tests/network-scope-handshake-test.php',
    'tests/network-scope-symmetry-test.php',
    'tests/no-unguarded-error-log-test.php',
    'tests/notes-migration-bounded-test.php',
    'tests/pcp-core-assets-test.php',
    'tests/php-floor-test.php',
    'tests/php-implicit-nullable-test.php',
    'tests/php74-no-php80-functions-test.php',
    'tests/php80-syntax-scan-test.php',
    'tests/php82-84-forward-scan-test.php',
    'tests/phpcs-ignore-placement-test.php',
    'tests/privacy-erasure-paging-test.php',
    'tests/privacy-export-archive-test.php',
    'tests/purge-archive-order-test.php',
    'tests/purge-health-test.php',
    'tests/query-cache-symmetry-test.php',
    'tests/query-cache-timezone-test.php',
    'tests/query-failed-query-cache-test.php',
    'tests/query-placeholder-cache-test.php',
    'tests/query-result-contract-test.php',
    'tests/query-split-non-additive-test.php',
    'tests/query-split-scalar-test.php',
    'tests/query-split-topn-test.php',
    'tests/referer-android-app-storage-test.php',
    'tests/report-author-scope-test.php',
    'tests/report-date-filter-scope-test.php',
    'tests/report-get-data-memoization-test.php',
    'tests/report-request-shape-test.php',
    'tests/reset-layout-scope-test.php',
    'tests/rest-api-fail-soft-test.php',
    'tests/rounding-contract-test.php',
    'tests/schema-ddl-gate-test.php',
    'tests/schema-online-safety-test.php',
    'tests/schema-single-source-test.php',
    'tests/scoped-dependencies-parity-test.php',
    'tests/scoped-runtime-test.php',
    'tests/server-canonical-redirect-test.php',
    'tests/settings-maintenance-result-test.php',
    'tests/settings-request-render-test.php',
    'tests/shortcode-w-whitelist-test.php',
    'tests/spam-cleanup-boundary-test.php',
    'tests/split-merge-group-key-test.php',
    'tests/storage-update-sanitization-test.php',
    'tests/subsite-table-hook-test.php',
    'tests/surplus-argument-scan-test.php',
    'tests/textdomain-single-source-test.php',
    'tests/tracker-health-auth-test.php',
    'tests/tracker-option-write-budget-test.php',
    'tests/tracker-rate-limit-cost-test.php',
    'tests/tracker-repair-gate-test.php',
    'tests/tracker-script-origin-test.php',
    'tests/tracker-unavailable-test.php',
    'tests/tracking-rest-controller-test.php',
    'tests/uninstall-data-safety-test.php',
    'tests/upgrade-index-convergence-test.php',
    'tests/utf8mb4-conversion-test.php',
    'tests/v5460-settings-migration-test.php',
    'tests/version-suffix-contract-test.php',
    'tests/view-args-contract-test.php',
    'tests/visit-counter-upgrade-test.php',
    'tests/visit-id-counter-query-budget-test.php',
    'tests/visitors-summary-empty-aggregates-test.php',
    'tests/wp-removed-core-fns-scan-test.php',
    'tests/wp70-tested-up-to-test.php',
    'tests/wp70-wp-version-guard-test.php',
];

if ('' !== $filter) {
    $checks = array_values(array_filter($checks, static function ($file) use ($filter) {
        return false !== strpos($file, $filter);
    }));
}

if ([] === $checks) {
    fwrite(STDERR, "FAIL: 0 checks matched" . ('' !== $filter ? " filter '{$filter}'" : '') . "\n");
    exit(1);
}

if ($list) {
    echo implode("\n", $checks) . "\n";
    exit(0);
}

foreach ($checks as $file) {
    if (!is_file($root . '/' . $file)) {
        fwrite(STDERR, "FAIL: missing declared check file: {$file}\n");
        exit(1);
    }
}

if ($jobs <= 0) {
    $detected = 4;
    if (is_readable('/proc/cpuinfo')) {
        $cores = substr_count((string) file_get_contents('/proc/cpuinfo'), 'processor');
        if ($cores > 0) {
            $detected = $cores;
        }
    }
    $jobs = min(8, max(2, $detected));
}

$phpBin  = defined('PHP_BINARY') && '' !== PHP_BINARY ? PHP_BINARY : 'php';
$queue   = $checks;
$running = [];
$failed  = [];
$passed  = 0;
$started = microtime(true);

while ($queue !== [] || $running !== []) {
    while ($queue !== [] && count($running) < $jobs) {
        $file = array_shift($queue);
        $cmd  = escapeshellarg($phpBin) . ' ' . escapeshellarg($root . '/' . $file);
        $spec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($cmd, $spec, $pipes, $root);
        if (!is_resource($proc)) {
            $failed[$file] = 'Failed to spawn process';
            continue;
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $running[$file] = [
            'proc'   => $proc,
            'stdout' => $pipes[1],
            'stderr' => $pipes[2],
            'out'    => '',
            'err'    => '',
        ];
    }

    foreach ($running as $file => &$slot) {
        $outChunk = stream_get_contents($slot['stdout']);
        if (is_string($outChunk) && '' !== $outChunk) {
            $slot['out'] .= $outChunk;
        }
        $errChunk = stream_get_contents($slot['stderr']);
        if (is_string($errChunk) && '' !== $errChunk) {
            $slot['err'] .= $errChunk;
        }

        $status = proc_get_status($slot['proc']);
        if (!$status['running']) {
            $slot['out'] .= (string) stream_get_contents($slot['stdout']);
            $slot['err'] .= (string) stream_get_contents($slot['stderr']);
            fclose($slot['stdout']);
            fclose($slot['stderr']);
            $exit = proc_close($slot['proc']);
            $code = -1 === $exit ? (int) $status['exitcode'] : $exit;
            if (0 === $code) {
                $passed++;
            } else {
                $failed[$file] = trim($slot['out'] . "\n" . $slot['err']) ?: "exit code {$code}";
            }
            unset($running[$file]);
        }
    }
    unset($slot);

    if ($running !== []) {
        usleep(10000);
    }
}

$elapsed = microtime(true) - $started;

if ($failed !== []) {
    fwrite(STDERR, sprintf("\nFAIL: %d/%d source check(s) failed (%.2fs, %d workers):\n", count($failed), count($checks), $elapsed, $jobs));
    foreach ($failed as $file => $output) {
        fwrite(STDERR, "\n── {$file}\n{$output}\n");
    }
    exit(1);
}

printf("PASS: %d/%d standalone PHP checks passed in %.2fs (%d workers)\n", $passed, count($checks), $elapsed, $jobs);
exit(0);
