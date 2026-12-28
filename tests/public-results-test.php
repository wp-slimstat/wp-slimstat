<?php
/**
 * Public files hold technical facts only.
 *
 * This repository, its CI logs and its CI reports are public. No tracked text file may hold a
 * contact address, an internal ID or a business status, and every JSON file under tests/compat
 * may use only the field names listed here. Add a new technical field to the list on purpose.
 *
 * With paths, it checks files a CI job made instead, before the job uploads them:
 *   php tests/public-results-test.php tests/perf/results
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
    // ponytail: common wordings only, a word list cannot know every business note. Add the wording when one slips through.
    'business note'   => '/(?:\$|€|£) ?\d[\d.,]*.{0,60}\b(?:year|month|listing|placement|sponsor)|\b(?:fee|quoted?|budget|offer(?:ed)?)\b.{0,30}(?:\$|€|£) ?\d'
        . '|\b\d{1,2} ?(?:%|percent) (?:of|on) (?:the|each|every) (?:first|sale|payment|order|revenue|price)|\brevenue share'
        . '|\bsaid (?:yes|no) to\b|\bwaiting (?:for|on) (?:their|his|her|your) |\bthank(?:s| you) for your (?:reply|answer|message|e-?mail|interest)\b'
        . '|\b(?:ask|remind) them (?:in|for|to|about|again|next)\b/i',
    // Not reserved test domains, image names (logo@2x.png), or addresses in third-party code and user agents.
    'contact address' => '/(?<![\w.+-])(?!\+?(?:info@veronalabs|spider-feedback@bytedance|claudebot@anthropic|pass@wp-slimstat)\.com)'
        . '[\w.+-]{1,64}@(?!(?:[\w-]+\.)*(?:example\.[a-z]+|test|invalid|local|localhost)\b)(?!\dx\.)[\w-]+\.[a-z]{2,}/i',
];
// Ordinary uses of the same words: the rule itself, a product description, a crawler name and code comments.
$ordinary = [
    'AGENTS.md'                                  => '/^Commercial partnership data|^terms, prices, internal assessments, helpdesk/',
    'README.md'                                  => '/which partnerships pull their weight/',
    'tests/bench/seed-profile.json'              => '/outreach-engine/',
    'tests/docker/verify-export-fingerprint.php' => '/route that/',
    'tests/rehearsal-vintage-corpus-test.php'    => '/route that/',
    'tests/public-results-test.php'              => '/./',
];
$source = '/\.(?:json|jsonl|csv|tsv|md|txt|html|ya?ml|sh|py|cjs|mjs|js|ts|php|css|scss|xml|po|pot|svg|log)$/';

$problems = static function (string $name, string $text) use ($allowed, $private, $ordinary): array {
    $found = preg_match('~^(?!/)(?:.*/)?private/|\.private\.~', $name) ? ["{$name} is a private working file"] : [];
    foreach (explode("\n", $text) as $i => $line) {
        foreach ($private as $kind => $pattern) {
            // A pattern error (false) counts as a hit.
            if (0 !== preg_match($pattern, $line) && !(isset($ordinary[$name]) && preg_match($ordinary[$name], $line))) {
                // Place and kind only: CI logs are public too.
                $found[] = "{$name}:" . ($i + 1) . " {$kind}";
            }
        }
    }
    if (0 !== strpos($name, 'tests/compat/') || '.json' !== substr($name, -5)) {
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
    ['tests/compat/a.json', '{"targets":[{"slug":"x","owner":"y"}]}', 1],
    ['tests/compat/a.json', '{"detail":"PP-99"}', 1],
    ['tests/compat/a.json', '{"detail":"sent 1 Jan"}', 1],
    ['tests/compat/a.json', '{"detail":"form to do"}', 1],
    ['a.md', 'See partnerships-2000.', 1],
    ['a.md', 'Write to someone@company.com.', 1],
    ['a.csv', 'plugin,status,outreach', 1],
    ['report/results.json', '{"metadata":{"diff":"-  \"partner\": \"P-123\""}}', 2],
    ['docs/private/notes.md', 'Nothing special.', 1],
    ['a.private.json', '{}', 1],
    ['README.md', 'Our partnerships are listed here.', 1],
    ['a.md', 'It costs $1 a year.', 1],
    ['a.md', 'They quoted us €1.', 1],
    ['a.md', 'Terms: 1 percent of the first sale.', 1],
    ['a.md', 'The maker said yes to a test.', 1],
    ['a.md', 'Still waiting for their team.', 1],
    ['a.md', 'Hello, thank you for your message.', 1],
    ['a.md', 'Ask them again in spring.', 1],
    ['a.md', 'Orders: $5. Affiliates, 10% of the rows, waiting for a step, ask the database.', 0],
    ['a.txt', 'qa@example.test, admin@example.com, logo@2x.png, info@veronalabs.com', 0],
    ['tests/compat/a.json', '{', 1],
    ['tests/compat/a.json', '{"targets":[{"slug":"x","status":"pass","detail":"Medipartner, REST route, WP-01"}]}', 0],
];
$failures = [];
foreach ($samples as [$name, $text, $expected]) {
    if (count($problems($name, $text)) !== $expected) {
        $failures[] = "self-check: expected {$expected} problem(s) in {$text}";
    }
}

$root  = dirname(__DIR__) . '/';
$files = [];
if (1 < $argc) {
    // Explicit paths are required publication inputs; unknown formats cannot pass a text scan.
    foreach (array_slice($argv, 1) as $path) {
        if (!file_exists($path) || is_link($path)) {
            $failures[] = 'required input is missing or is a symbolic link';
            continue;
        }
        $inPath = 0;
        foreach (is_file($path) ? [new SplFileInfo($path)] : new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isLink() || !preg_match($source, $file->getPathname())) {
                $failures[] = 'publication input contains an uninspected format or symbolic link';
                continue;
            }
            ++$inPath;
            $files[$file->getPathname()] = $file->getPathname();
        }
        if (0 === $inPath) {
            $failures[] = 'required input contains no inspectable files';
        }
    }
} else {
    // Third-party code and translation headers name their own authors.
    exec('git -C ' . escapeshellarg($root) . " ls-files -- . ':!languages' ':!vendor-prefixed' ':!packages' ':!package-lock.json'", $tracked);
    foreach ($tracked as $name) {
        $files[$name] = $root . $name;
    }
}
$count = 0;
foreach ($files as $name => $path) {
    if (preg_match($source, $name) && is_file($path)) {
        if (!is_readable($path)) {
            $failures[] = 'required text input cannot be read';
            continue;
        }
        ++$count;
        $failures = array_merge($failures, $problems($name, (string) file_get_contents($path)));
    }
}
if (0 === $count) {
    $failures[] = 'no readable text files found, so nothing was checked';
}

if ($failures) {
    fwrite(STDERR, 'FAIL: ' . count($failures) . " problem(s) in public files\n  " . implode("\n  ", array_slice($failures, 0, 40)) . "\n");
    exit(1);
}
echo "OK: {$count} public files hold technical facts only\n";
