<?php
// Disposable benchmark only: synthetic Woo orders must never send mail.
if (defined('SLIMSTAT_E2E_TESTING') && SLIMSTAT_E2E_TESTING) {
    add_filter('pre_wp_mail', '__return_true');
}
