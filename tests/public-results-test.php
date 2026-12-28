<?php
/**
 * Public test results hold technical facts only.
 *
 * This repository is public. Every JSON file under tests/compat may use only the field names
 * listed here, and no file there may hold a contact address, an internal ID or a business
 * status. A new technical field has to be added to the list on purpose.
 */

declare(strict_types=1);

$allowed = array_flip(preg_split('/\s+/', trim('
    acceptTracks acceptedHeatmap after allBytesMatch allowed analyticsOnly anonymize_ip anonymousHtmlHeaders
    anonymousHtmlWrites anonymous_tracking artifactFlow artifacts auto_purge baseline baselineCommit before
    beforeDenied browserErrors browser_signals cache cacheRenderTokenMatches candidate candidateCommit case cases
    changedExamples changedFromTestSource checks code column comparedFiles conditional-pass consent_integration
    consentedInserts cookies counts Created_tmp_disk_tables database date decision detail disposition do_not_track
    docs environment ERROR errors evidence external-setup-unverified failedAttempts file files findings flags
    freeRuntimeCommit free_head freshRejectStops gdpr_enabled geoip_writes Handler_read_first Handler_read_key
    Handler_read_last Handler_read_next Handler_read_prev Handler_read_rnd Handler_read_rnd_next handler_reads
    hashes heatmap heatmapAcceptCaptured heatmapWithdrawStops heatmap_rows heatmapsAfterAccept
    heatmapsAfterWithdraw hosting inserts integration-gap inventory javascript_mode jetpack licensedProCapture
    limits line message missingFromTestSource mode name noDatabaseErrors noDbError not-a-consent-banner
    notice-only-unqualified option_writes outside-free-local-scope package_sha256 pageCache pageviews paired
    paired_assertions paired_stages pass php pii_allowed plugin pluginCheck pluginHeaders preserved pro proCommit
    pro_head pro_license providedSources queries realCacheHit real_cache_hit reason report results
    returningAcceptTracks returningDenyStops rows Rows_examined scenario server_signals set_tracker_cookie sha256
    sha256Tree signal slug sourceHashes stage status stderr strict_default targets trackingCookie trackingInserts
    tracking_cookie transport type upgrade use_slimstat_banner version WARNING withdrawStops withdrawnHeatmap
    wordpress wp-slimstat wp-slimstat-pro wp-slimstat.js wp-slimstat.min.js wpConsentApi wp_consent_api
    wp_super_cache writes zip zipSources
')));

$private = [
    'internal ID'     => '/\bPP?-\d{2,}\b/',
    'business status' => '/\bsent \d{1,2} (?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)|\b(?:form|page) to do\b'
        . '|\broute (?:not found|that)\b|\bcheck (?:route|maker)\b|\bwaits? for (?:the )?owner\b|\bheld:/i',
    'business word'   => '/\b(?:partner(?:s|ships?)?|outreach|helpdesk|freescout)\b/i',
    'contact address' => '/[\w.+-]+@[\w-]+\.[a-z]{2,}/i',
];

$problems = static function (string $name, string $text) use ($allowed, $private): array {
    $found = [];
    foreach (explode("\n", $text) as $i => $line) {
        foreach ($private as $kind => $pattern) {
            if (preg_match($pattern, $line)) {
                // Place and kind only: CI logs are public too.
                $found[] = "{$name}:" . ($i + 1) . " {$kind}";
            }
        }
    }
    if ('.json' !== substr($name, -5)) {
        return $found;
    }
    $data = json_decode($text, true);
    if (!is_array($data)) {
        return array_merge($found, ["{$name} is not valid JSON"]);
    }
    $walk = static function (array $node) use (&$walk, &$found, $allowed, $name): void {
        foreach ($node as $key => $value) {
            if (is_string($key) && !isset($allowed[$key])) {
                $found[] = "{$name} field not on the list: {$key}";
            }
            if (is_array($value)) {
                $walk($value);
            }
        }
    };
    $walk($data);
    return $found;
};

// The check has to be able to fail, and has to leave ordinary results alone.
$samples = [
    ['a.json', '{"targets":[{"slug":"x","owner":"y"}]}', 1],
    ['a.json', '{"detail":"PP-99"}', 1],
    ['a.json', '{"detail":"sent 1 Jan"}', 1],
    ['a.json', '{"detail":"form to do"}', 1],
    ['a.md', 'See partnerships-2000.', 1],
    ['a.md', 'Write to someone@example.com.', 1],
    ['a.json', '{', 1],
    ['a.json', '{"targets":[{"slug":"x","status":"pass","detail":"Medipartner, REST route, WP-01"}]}', 0],
];
$failures = [];
foreach ($samples as [$name, $text, $expected]) {
    if (count($problems($name, $text)) !== $expected) {
        $failures[] = "self-check: expected {$expected} problem(s) in {$text}";
    }
}

$root  = dirname(__DIR__) . '/';
$count = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . 'tests/compat', FilesystemIterator::SKIP_DOTS)) as $file) {
    ++$count;
    $failures = array_merge($failures, $problems(substr($file->getPathname(), strlen($root)), (string) file_get_contents($file->getPathname())));
}
if (0 === $count) {
    $failures[] = 'no files found under tests/compat, so nothing was checked';
}

if ($failures) {
    fwrite(STDERR, 'FAIL: ' . count($failures) . " problem(s) in public test results\n  " . implode("\n  ", array_slice($failures, 0, 12)) . "\n");
    exit(1);
}
echo "OK: {$count} public test result files hold technical fields only\n";
