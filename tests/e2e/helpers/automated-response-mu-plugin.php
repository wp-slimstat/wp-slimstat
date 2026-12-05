<?php
/** Late response changes exercise the real shutdown observer, on disposable E2E sites only. */
if (!defined('SLIMSTAT_E2E_TESTING') || !SLIMSTAT_E2E_TESTING) { return; }
add_filter('template_include', static function ($template) {
    if ('500' === ($_SERVER['HTTP_X_SLIMSTAT_E2E_STATUS'] ?? '')) {
        usleep(200000); // Overlap concurrent HTTP requests before the observation is recorded.
        status_header(500);
    }
    return $template;
}, PHP_INT_MAX);
