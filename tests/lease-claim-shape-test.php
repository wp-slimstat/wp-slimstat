<?php
/** Pins the lease predicates, assignment order, read-back and holder-guarded release. */

declare(strict_types=1);

require_once __DIR__ . '/lib/source-scan.php';

$source = (string) @file_get_contents(dirname(__DIR__) . '/src/Schema/Meta.php');
$failures = [];

if ('' === $source) {
    $failures[] = 'src/Schema/Meta.php is unreadable — the lease primitive is gone';
} else {
    $claim = slimstat_function_body($source, 'claimLease');

    if (!preg_match('/meta_value\s*=\s*IF\s*\(meta_value = %s OR dt < %d, %s, meta_value\)/', $claim)
        || !preg_match('/dt\s*=\s*IF\s*\(meta_value = %s OR dt < %d, %d, dt\)/', $claim)) {
        $failures[] = 'claimLease(): the steal condition is not `expired (dt < %d) or already mine` in both assignments';
    }

    $dt_at = strpos($claim, 'dt         = IF(');
    $value_at = strpos($claim, 'meta_value = IF(');
    if (false === $dt_at || false === $value_at || $value_at > $dt_at) {
        $failures[] = 'claimLease(): meta_value must be assigned BEFORE dt';
    }

    if (!preg_match('/SELECT meta_value, dt FROM/', $claim)
        || !preg_match('/\(int\)\s*\$row->dt\s*>\s*\$now/', $claim)) {
        $failures[] = 'claimLease(): the verdict no longer comes from a read-back holding my name '
            . 'unexpired — rows-affected answers 0, 1 or 2 and none of those says who holds the '
            . 'row under a concurrent writer';
    }

    $release = slimstat_function_body($source, 'releaseLease');
    if (!preg_match('/meta_key\s*=\s*%s\s+AND\s+meta_value\s*=\s*%s/', $release)) {
        $failures[] = 'releaseLease(): the delete is no longer holder-guarded — a process whose '
            . 'lease was stolen can release the thief\'s lease';
    }
}

echo "\n";
if ([] !== $failures) {
    fwrite(STDERR, 'FAIL: lease claim shape (' . count($failures) . " problem(s))\n");
    foreach ($failures as $f) {
        fwrite(STDERR, "  - {$f}\n");
    }
    exit(1);
}

echo "PASS: the lease claim steals only expired-or-mine, assigns meta_value before dt, "
    . "answers from a read-back, and releases only its own row\n";
exit(0);
