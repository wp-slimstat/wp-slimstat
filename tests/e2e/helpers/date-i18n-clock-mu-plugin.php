<?php
/** Issue #450: simulate a calendar plugin's timestamp filter. GPL-2.0-or-later. */
if (!defined('SLIMSTAT_E2E_TESTING') || !SLIMSTAT_E2E_TESTING) {
    return;
}
add_filter('date_i18n', static function ($date, $format) {
    if ('U' !== $format) { return $date; }
    switch (get_option('slimstat_test_date_clock', '')) {
        case 'utc': return time();
        case 'ahead': return $date + DAY_IN_SECONDS;
        case 'behind': return $date - WEEK_IN_SECONDS;
        default: return $date;
    }
}, 19, 2);
