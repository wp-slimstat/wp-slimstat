<?php
/** Test-only wall-clock control. Product files and SQL predicates remain unchanged. */
/** Permit subsecond ticks, but never a different report second. */
function slimstat_bench_assert_capture_clock(?array $clock): void
{
    if (null === $clock) {
        return;
    }
    $epoch = $clock['epoch'];
    $wall = microtime(true);
    if (time() !== $epoch || $wall < $epoch || $wall >= $epoch + 1) {
        throw new RuntimeException('Capture wall clock crossed the requested second');
    }
}

function slimstat_bench_frozen_clock(): ?array
{
    $value = getenv('SLIMSTAT_FROZEN_TIME');
    if (false === $value || '' === $value) {
        return null;
    }
    if (!ctype_digit($value) || (int) $value <= 0 || (int) $value % 60 !== 0) {
        throw new RuntimeException('Frozen capture epoch must be a positive UTC minute');
    }
    $epoch = (int) $value;
    $library = getenv('LD_PRELOAD');
    if (!is_string($library) || !is_readable($library)
        || '1' !== getenv('FAKETIME_DONT_FAKE_MONOTONIC')
        || time() !== $epoch || (int) microtime(true) !== $epoch) {
        throw new RuntimeException('PHP wall clock is not frozen at the requested epoch');
    }
    $wall_start = microtime(true);
    $start = hrtime(true);
    usleep(100000);
    $elapsed = (hrtime(true) - $start) / 1000000;
    $wall_end = microtime(true);
    if ($elapsed < 80 || $wall_end <= $wall_start || time() !== $epoch || (int) $wall_end !== $epoch) {
        throw new RuntimeException('Frozen wall clock / real monotonic clock control failed');
    }
    // Check advancement before calling uniqid: a truly frozen gettimeofday spins inside it.
    if (uniqid() === uniqid()) {
        throw new RuntimeException('Frozen clock did not permit distinct native unique IDs');
    }
    slimstat_bench_assert_capture_clock(['epoch' => $epoch]);
    register_shutdown_function(static function () use ($epoch): void {
        slimstat_bench_assert_capture_clock(['epoch' => $epoch]);
    });
    $connections = [];
    foreach ([$GLOBALS['wpdb'] ?? null, class_exists('wp_slimstat') ? wp_slimstat::$wpdb : null] as $db) {
        if (!is_object($db) || isset($connections[spl_object_id($db)])) {
            continue;
        }
        // MySQL's session timestamp controls NOW(), UTC_TIMESTAMP() and UNIX_TIMESTAMP().
        // This touches only this disposable CLI connection, never the server's clock.
        if (false === $db->query('SET SESSION timestamp = ' . $epoch)) {
            throw new RuntimeException('Cannot freeze report SQL session clock: ' . $db->last_error);
        }
        $sql = $db->get_row('SELECT UNIX_TIMESTAMP() AS epoch, UNIX_TIMESTAMP(NOW()) AS local_epoch, UTC_TIMESTAMP() AS utc', ARRAY_A);
        if (!is_array($sql) || (int) $sql['epoch'] !== $epoch || (int) $sql['local_epoch'] !== $epoch
            || $sql['utc'] !== gmdate('Y-m-d H:i:s', $epoch)) {
            throw new RuntimeException('SQL and PHP capture clocks disagree');
        }
        $connections[spl_object_id($db)] = $sql;
    }
    return [
        'epoch' => $epoch,
        'utc' => gmdate('Y-m-d H:i:s', $epoch),
        'library_sha256' => hash_file('sha256', $library),
        'monotonic_probe_ms' => $elapsed,
        'sql_connections' => array_values($connections),
    ];
}
