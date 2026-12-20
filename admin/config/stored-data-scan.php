<?php
if (!defined('ABSPATH')) { exit; }
if (!current_user_can('manage_options')) { return; }
$slimstat_scan = \SlimStat\Services\Privacy\StoredDataScan::state();
$slimstat_scanned = array_sum(array_column($slimstat_scan['tables'] ?? [], 'scanned'));
$slimstat_truncated = array_sum(array_column($slimstat_scan['tables'] ?? [], 'truncated'));
$slimstat_scan_progress = (string) ($slimstat_scan['updated'] ?? 0);
?>
<details id="slimstat-stored-data-scan" class="slimstat-settings-guidance" data-progress="<?php echo esc_attr($slimstat_scan_progress); ?>" data-error="<?php echo empty($slimstat_scan_error) ? '0' : '1'; ?>" <?php echo $slimstat_scan || !empty($slimstat_scan_error) ? 'open' : ''; ?>>
    <summary><?php esc_html_e('Check stored pageviews', 'wp-slimstat'); ?></summary>
    <p><?php esc_html_e('Check live and archived pageviews for identifying fields and possible personal data. This does not change settings or delete records.', 'wp-slimstat'); ?></p>
    <p role="status" aria-live="polite" class="slimstat-scan-status"><?php
        if (!empty($slimstat_scan_error)) {
            echo esc_html($slimstat_scan_error);
        } elseif ($slimstat_scan) {
            /* translators: %s: number of checked pageview records. */
            echo esc_html(sprintf($slimstat_scan['done'] ? __('Scan complete: %s pageviews checked.', 'wp-slimstat') : __('Scan paused: %s pageviews checked. Continue when ready.', 'wp-slimstat'), number_format_i18n($slimstat_scanned)));
        } else {
            esc_html_e('No scan results yet. Progress is saved temporarily for your account.', 'wp-slimstat');
        }
    ?></p>
    <?php if ($slimstat_scan) : ?>
        <p><?php /* translators: %s: local date and time the scan started. */ echo esc_html(sprintf(__('Started: %s', 'wp-slimstat'), wp_date(get_option('date_format') . ' ' . get_option('time_format'), $slimstat_scan['started']))); ?></p>
        <table class="widefat striped">
            <caption class="screen-reader-text"><?php esc_html_e('Pageviews containing each type of data; a pageview may appear in several counts.', 'wp-slimstat'); ?></caption>
            <thead><tr><th scope="col"><?php esc_html_e('Data found', 'wp-slimstat'); ?></th><th scope="col"><?php esc_html_e('Live', 'wp-slimstat'); ?></th><th scope="col"><?php esc_html_e('Archive', 'wp-slimstat'); ?></th></tr></thead>
            <tbody>
                <?php foreach ([
                    'ip' => __('IP addresses, including masked IPs', 'wp-slimstat'),
                    'account' => __('Email or username fields', 'wp-slimstat'),
                    'identifiers' => __('Fingerprints, hashed IPs or visit hashes', 'wp-slimstat'),
                    'url' => __('Sensitive URL fields or credentials', 'wp-slimstat'),
                    'email_text' => __('Possible emails in URLs or text', 'wp-slimstat'),
                ] as $slimstat_kind => $slimstat_label) : ?>
                    <tr><th scope="row"><?php echo esc_html($slimstat_label); ?></th>
                    <?php foreach (['slim_stats', 'slim_stats_archive'] as $slimstat_source) : ?>
                        <td><?php echo esc_html(number_format_i18n($slimstat_scan['tables'][$slimstat_source]['counts'][$slimstat_kind] ?? 0)); ?></td>
                    <?php endforeach; ?></tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($slimstat_truncated) : ?>
            <p><?php /* translators: %s: number of records with long fields. */ echo esc_html(sprintf(__('%s pageviews had long fields; only their first 4,096 characters were checked.', 'wp-slimstat'), number_format_i18n($slimstat_truncated))); ?></p>
        <?php endif; ?>
    <?php endif; ?>
    <form method="post" action="<?php echo esc_url(wp_slimstat_admin::$config_url . '9&action=scan-stored-data#slimstat-stored-data-scan'); ?>">
        <?php wp_nonce_field('slimstat_update_settings', 'slimstat_update_settings', false); ?>
        <p>
            <?php if ($slimstat_scan && !$slimstat_scan['done']) : ?>
                <button type="submit" class="button button-primary" name="slimstat_scan" value="continue"><?php esc_html_e('Continue scan', 'wp-slimstat'); ?></button>
            <?php endif; ?>
            <button type="submit" class="button" name="slimstat_scan" value="restart"><?php echo esc_html($slimstat_scan ? __('Start a new scan', 'wp-slimstat') : __('Start scan', 'wp-slimstat')); ?></button>
            <button type="button" class="button slimstat-scan-pause" hidden><?php esc_html_e('Pause scan', 'wp-slimstat'); ?></button>
        </p>
        <noscript><p><?php esc_html_e('Without JavaScript, each click checks up to 250 pageviews. Use Continue scan for the next batch.', 'wp-slimstat'); ?></p></noscript>
    </form>
    <details><summary><?php esc_html_e('Scope and next steps', 'wp-slimstat'); ?></summary>
        <p><?php esc_html_e('Counts describe records checked, not people. This checks selected pageview fields only, including archived pageviews. It does not check events, heatmap labels, Ecommerce data, Pro analyses, emails, backups or server logs. Unknown personal content can be missed; zero findings do not certify compliance.', 'wp-slimstat'); ?></p>
        <p><?php esc_html_e('Each request reads up to 250 records and the first 4,096 characters of each checked field. New visits after the scan starts are excluded. Records may change during a scan; run it again after cleanup. Progress can expire, and closing this page pauses the scan.', 'wp-slimstat'); ?></p>
        <p><?php esc_html_e('Use the personal-data request tools below for verified requests. Review retention before deleting old data; report masking only changes what viewers see.', 'wp-slimstat'); ?></p>
    </details>
</details>
