<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included by a report/admin rendering method; these are local template variables, not plugin globals.
if (!defined('ABSPATH')) {
	exit;
}

// All three are set by MigrationAdmin::renderPage(), this file's only includer — but a template that
// READS variables it does not declare is one PHPStan cannot reason about, and
// `$has_required_migrations might not be defined` had been parked in phpstan-baseline.neon for
// exactly that reason.
//
// Adding $offered_migrations did not add a baseline entry. It added TWO UNBAISELINED errors and
// turned the PHPStan lane red — measured at the previous commit: three variable.undefined errors
// in this file, one of them baselined and two not. So this is a build fix, not a tidy-up, and
// the baseline's own header is why it is not fixed by baselining: never baseline a newly
// introduced error.
//
// Declaring the contract removes all three, so the pre-existing entry is retired and the ceiling
// descends with it — which is the ratchet's stated purpose rather than a side effect.
//
// is_array() rather than ?? : it narrows the type to array, so this survives a level bump; ??
// alone leaves it `mixed`, which passes level 5 only because checkExplicitMixed is off.
$has_required_migrations = isset($has_required_migrations) ? $has_required_migrations : false;
$offered_migrations      = (isset($offered_migrations) && is_array($offered_migrations)) ? $offered_migrations : [];
$analytics_myisam        = !empty($analytics_myisam);
$column_drift = isset($column_drift) && is_array($column_drift) ? $column_drift : null;
$manual_column_repairs = isset($manual_column_repairs) && is_array($manual_column_repairs) ? $manual_column_repairs : [];
$manual_browser_repairs = isset($manual_browser_repairs) && is_array($manual_browser_repairs) ? $manual_browser_repairs : [];
$manual_required_repairs = isset($manual_required_repairs) && is_array($manual_required_repairs) ? $manual_required_repairs : [];
$legacy_repair_message = isset($legacy_repair_message) ? $legacy_repair_message : '';
$offered_ids = array_map(static function ($migration): string { return $migration->getId(); }, $offered_migrations);
$legacy_repair_offered = in_array('repair-legacy-column-widths', $offered_ids, true);
$charset_repair_offered = $legacy_repair_offered && in_array('convert-tables-to-utf8mb4', $offered_ids, true)
    && in_array(true, array_column($manual_column_repairs, 'needs_utf8mb4'), true);
$counter_initialized = !empty($counter_initialized);
$upgrade_pending = !empty($upgrade_pending);
$upgrade_wait = (int) ceil(($upgrade_wait_seconds ?? 0) / 60); // minutes

?>

<div class="backdrop-container">
    <div class="wrap-slimstat slimstat-migration">
        <?php wp_slimstat_admin::get_template('header', ['is_pro' => wp_slimstat::pro_is_installed(), 'title' => __('Database Migration', 'wp-slimstat')]); ?>

        <div class="meta-box-sortables">
            <div id="poststuff" style="width: 100%;">
                <div class="postbox full-width" id="slimstat_migration_status">
                    <h3><?php echo esc_html__('Migration Status', 'wp-slimstat'); ?></h3>
                    <div class="inside">
                    <?php
                    $offered_only = !$has_required_migrations;
                    // Offered-only: the status note below is the one sentence. The status line,
                    // intro, counters and progress bar describe a run that cannot start here
                    // (optional steps report into their own row), so they are not drawn (audit B3).
                    if (!$offered_only) :
                    ?>
                    <div class="slimstat-status-header" aria-live="polite">
                        <span class="slimstat-status-text" data-label-idle="<?php echo esc_attr__('Ready to start', 'wp-slimstat'); ?>" data-label-running="<?php echo esc_attr__('Migrating database…', 'wp-slimstat'); ?>" data-label-done="<?php echo esc_attr__('Required migrations are complete. Reload this page to verify column repairs.', 'wp-slimstat'); ?>" data-label-failed="<?php echo esc_attr__('Migration failed', 'wp-slimstat'); ?>"><?php echo esc_html__('Ready to start', 'wp-slimstat'); ?></span>
                        <span class="slimstat-status-badge slimstat-badge-idle"><?php echo esc_html__('Idle', 'wp-slimstat'); ?></span>
                    </div>

                    <?php // Present continuous under an "Idle" badge, on a page where nothing had started. ?>
                    <p class="slimstat-status-intro"><?php echo esc_html__('SlimStat requires a database update. Back up your database first, then select Start Migration. Keep this page open until it finishes. A time estimate is unavailable: duration depends on affected rows and database performance.', 'wp-slimstat'); ?><?php if ($analytics_myisam) { echo ' ' . esc_html__('A SlimStat analytics table uses MyISAM. SlimStat does not start a change that can lock it for writes and pause tracking, so some steps stay pending until you follow the recovery guidance below.', 'wp-slimstat'); } ?></p>

                    <ul class="slimstat-status-metrics">
                        <li><span class="label"><?php echo esc_html__('Total steps', 'wp-slimstat'); ?></span><span class="value" id="slimstat-metrics-total">0</span></li>
                        <li><span class="label"><?php echo esc_html__('Completed', 'wp-slimstat'); ?></span><span class="value" id="slimstat-metrics-completed">0</span></li>
                        <li><span class="label"><?php echo esc_html__('Remaining', 'wp-slimstat'); ?></span><span class="value" id="slimstat-metrics-remaining">0</span></li>
                        <li><span class="label"><?php echo esc_html__('Elapsed', 'wp-slimstat'); ?></span><span class="value" id="slimstat-metrics-elapsed">00:00</span></li>
                    </ul>

                    <div class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                        <div class="bar"></div>
                        <div class="progress-label"><span id="slimstat-progress-percent">0%</span></div>
                    </div>
                    <?php endif; ?>

                    <?php
                    // `slimstat-migration-notice` is NOT decoration. migration.css hides every
                    // .notice on this screen to keep other plugins' clutter off it, exempting
                    // only that class — and this element never carried it, so the page hid its
                    // own status note. Worse, migration.js writes FAILURE text into this same
                    // element, so a failed step reported into something with display:none.
                    // Pinned by tests/migration-notice-visibility-test.php.
                    ?>
                    <div id="slimstat-status-note" class="status-note notice inline slimstat-migration-notice <?php echo $has_required_migrations ? 'notice-info' : ([] === $column_drift && $counter_initialized && !$upgrade_pending ? 'notice-success' : 'notice-warning'); ?>">
                        <?php if ($has_required_migrations): ?>
                            <?php echo esc_html__('Click "Start Migration" to begin. Progress and details will appear here.', 'wp-slimstat'); ?>
                        <?php elseif (null === $column_drift): ?>
                            <?php echo esc_html__('SlimStat could not verify the database structure. Check the database connection and permissions, then reload this page. Existing warnings are retained.', 'wp-slimstat'); ?>
                        <?php elseif ([] !== $column_drift): ?>
                            <?php if ($manual_column_repairs): ?>
                                <?php echo esc_html__('Database columns still differ from this version. Follow the recovery steps below. If the optional repair cannot finish, share the SQL and table details below with your database host.', 'wp-slimstat'); ?>
                            <?php else: ?>
                                <?php echo esc_html__('Database columns still differ from this version. Review the details and the optional repairs below. If no matching repair is offered, ask your database administrator or SlimStat support to review the definitions before changing them.', 'wp-slimstat'); ?>
                            <?php endif; ?>
                        <?php elseif (!$counter_initialized || $upgrade_pending): ?>
                            <?php echo esc_html__('Database upgrade is incomplete. Review the recovery guidance below.', 'wp-slimstat'); ?>
                        <?php else: ?>
                            <?php echo esc_html__('✓ Database is up to date', 'wp-slimstat'); ?>
                        <?php endif; ?>
                    </div>

                    <?php if (!$counter_initialized || $upgrade_pending): ?>
                        <div class="notice notice-warning inline slimstat-migration-notice">
                            <?php if (!$counter_initialized): ?>
                                <p><?php echo esc_html__('Visit counter initialization has not been verified for this database and version. New visits may not be recorded until initialization succeeds.', 'wp-slimstat'); ?></p>
                            <?php endif; ?>
                            <p><?php echo esc_html__('Back up your database, then retry the database upgrade. Existing visit IDs are preserved and the counter is never lowered. If the retry fails, ask your database administrator or SlimStat support to check access to the analytics table and writes to the WordPress options table.', 'wp-slimstat'); ?></p>
                            <?php if ($upgrade_wait > 0): ?>
                                <p id="slimstat-upgrade-wait"><?php echo esc_html(sprintf(
                                    /* translators: %d: number of minutes. */
                                    _n('Another database upgrade is still running, or the last one was interrupted. To protect your data, SlimStat waits %d more minute before it starts again. Then reload this page: SlimStat continues with the steps that are left.', 'Another database upgrade is still running, or the last one was interrupted. To protect your data, SlimStat waits %d more minutes before it starts again. Then reload this page: SlimStat continues with the steps that are left.', $upgrade_wait, 'wp-slimstat'),
                                    $upgrade_wait
                                )); ?></p>
                            <?php endif; ?>
                            <form class="slimstat-retry-upgrade" method="post" action="<?php echo esc_url(admin_url('admin.php?page=slimstat_migration')); ?>">
                                <?php wp_nonce_field('slimstat_retry_upgrade'); ?>
                                <button type="submit" name="slimstat_retry_upgrade" value="1" class="button button-secondary"<?php echo $upgrade_wait > 0 ? ' disabled aria-describedby="slimstat-upgrade-wait"' : ''; ?>><?php echo esc_html__('Retry database upgrade', 'wp-slimstat'); ?></button>
                            </form>
                        </div>
                    <?php endif; ?>

                    <?php if (is_array($column_drift) && [] !== $column_drift): ?>
                        <ul class="slimstat-column-drift"><?php foreach ($column_drift as $column): ?><li><?php echo esc_html($column); ?></li><?php endforeach; ?></ul>
                    <?php endif; ?>
                    <?php if ($manual_column_repairs): ?>
                        <details id="slimstat-manual-column-repair" class="slimstat-details" open>
                            <summary><?php esc_html_e('If the legacy column repair fails or is unavailable', 'wp-slimstat'); ?></summary>
                            <?php if ($legacy_repair_message): ?>
                                <p class="slimstat-legacy-repair-message"><?php echo esc_html($legacy_repair_message); ?></p>
                            <?php endif; ?>
                            <?php if ($charset_repair_offered): ?>
                                <div id="slimstat-charset-repair-guidance">
                                    <h4><?php esc_html_e('Try these steps without SQL first', 'wp-slimstat'); ?></h4>
                                    <p><?php esc_html_e('Some legacy columns use an older character set. Back up your analytics database, then use Advanced (optional) below. Conversion rebuilds tables and pauses tracking writes while it runs; large tables can take longer.', 'wp-slimstat'); ?></p>
                                    <ol>
                                        <li><?php esc_html_e('Run Convert analytics tables to utf8mb4, wait for Done, then reload this page.', 'wp-slimstat'); ?></li>
                                        <li><?php esc_html_e('Run Repair legacy analytics and archive columns, then reload this page to verify the repair and clear the warning.', 'wp-slimstat'); ?></li>
                                    </ol>
                                    <p><?php esc_html_e('If either step fails, use the database host guidance below.', 'wp-slimstat'); ?></p>
                                </div>
                            <?php elseif (!$legacy_repair_offered): ?>
                                <p><?php esc_html_e('The online repair is unavailable because at least one analytics or archive table needs review. No tables are changed by this repair until all have supported definitions and use InnoDB. Review the reasons for each table below with your database host.', 'wp-slimstat'); ?></p>
                            <?php endif; ?>
                            <p><?php esc_html_e('Share the details below with your database host. Back up the analytics database first. A table rebuild can pause tracking writes for its entire duration and may need additional disk space; large tables can take a long time. SlimStat never runs this SQL automatically.', 'wp-slimstat'); ?></p>
                            <p><?php esc_html_e('Use the database that contains these analytics tables, which may be separate from WordPress. Reload this page after the repair to verify the columns. Newly added archive fields cannot recover previously unrecorded data.', 'wp-slimstat'); ?></p>
                            <?php foreach ($manual_column_repairs as $repair_index => $repair): ?>
                                <h4><?php echo esc_html($repair['table']); ?></h4>
                                <ul><?php foreach ($repair['reasons'] as $reason): ?><li><?php echo esc_html($reason); ?></li><?php endforeach; ?></ul>
                                <p><label for="slimstat-column-sql-<?php echo esc_attr($repair_index); ?>"><?php echo $repair['sql'] ? esc_html__('Repair SQL for your database host to review', 'wp-slimstat') : esc_html__('Inspection SQL for your database host', 'wp-slimstat'); ?></label></p>
                                <textarea id="slimstat-column-sql-<?php echo esc_attr($repair_index); ?>" class="large-text code" rows="4" readonly spellcheck="false"><?php echo esc_textarea($repair['sql'] ?: $repair['inspect']); ?></textarea>
                            <?php endforeach; ?>
                        </details>
                    <?php endif; ?>
                    <?php if ($manual_required_repairs): ?>
                        <details id="slimstat-manual-required-repair" class="slimstat-details" open>
                            <summary><?php esc_html_e('If a required step cannot run online', 'wp-slimstat'); ?></summary>
                            <p><?php esc_html_e('Tracking and existing reports keep working, and no data is lost if you wait. Only the reports that need the new fields and indexes stay unavailable.', 'wp-slimstat'); ?></p>
                            <p><?php esc_html_e('Back up the analytics database first and use a maintenance window. The SQL below rebuilds each table once, which can pause tracking writes and require extra disk space. SlimStat never runs it automatically. Use the database containing these tables, which may be separate from WordPress.', 'wp-slimstat'); ?></p>
                            <?php foreach ($manual_required_repairs as $repair_index => $repair): ?>
                                <h4><?php echo esc_html($repair['table']); ?></h4>
                                <p><?php
                                    /* translators: %s: database storage engine, for example MyISAM. */
                                    echo esc_html(sprintf(__('This table uses %s, which cannot add the required fields or indexes online. Your database host can run the SQL below, or convert the table to InnoDB before you retry.', 'wp-slimstat'), $repair['engine']));
                                ?></p>
                                <p><label for="slimstat-required-sql-<?php echo esc_attr($repair_index); ?>"><?php esc_html_e('Repair SQL for your database host to review', 'wp-slimstat'); ?></label></p>
                                <textarea id="slimstat-required-sql-<?php echo esc_attr($repair_index); ?>" class="large-text code" rows="5" readonly spellcheck="false"><?php echo esc_textarea($repair['sql']); ?></textarea>
                            <?php endforeach; ?>
                            <p><?php esc_html_e('After your host completes the changes, reload this page and select Start Migration once to verify and finish.', 'wp-slimstat'); ?></p>
                        </details>
                    <?php endif; ?>
                    <?php if ($manual_browser_repairs): ?>
                        <details id="slimstat-manual-browser-repair" class="slimstat-details" open>
                            <summary><?php esc_html_e('If the optional browser dimension cannot be built', 'wp-slimstat'); ?></summary>
                            <p><?php esc_html_e('This step is optional. Tracking and reports keep working without it. Share these details with your database host if you want to complete it.', 'wp-slimstat'); ?></p>
                            <p><?php esc_html_e('Back up the analytics database first and use a maintenance window. The SQL below permits a table rebuild, which can pause tracking writes and require extra disk space. SlimStat never runs it automatically. Use the database containing these tables, which may be separate from WordPress.', 'wp-slimstat'); ?></p>
                            <?php foreach ($manual_browser_repairs as $repair_index => $repair): ?>
                                <h4><?php echo esc_html($repair['table']); ?></h4>
                                <p><?php echo esc_html($repair['reason']); ?></p>
                                <p><label for="slimstat-browser-sql-<?php echo esc_attr($repair_index); ?>"><?php echo $repair['sql'] ? esc_html__('Repair SQL for your database host to review', 'wp-slimstat') : esc_html__('Inspection SQL for your database host', 'wp-slimstat'); ?></label></p>
                                <textarea id="slimstat-browser-sql-<?php echo esc_attr($repair_index); ?>" class="large-text code" rows="3" readonly spellcheck="false"><?php echo esc_textarea($repair['sql'] ?: $repair['inspect']); ?></textarea>
                            <?php endforeach; ?>
                            <p><?php esc_html_e('After your host completes the changes, reload this page. If Build the browser dimension is still offered under Advanced (optional), run it to finish. The warning clears when both columns and the browser backfill are verified.', 'wp-slimstat'); ?></p>
                        </details>
                    <?php endif; ?>
                    <?php // Open when the steps inside it are the only way to act on this page. ?>
                    <details class="slimstat-details" style="margin:10px 0;">
                        <summary style="cursor:pointer;"><?php echo esc_html__('Technical details', 'wp-slimstat'); ?></summary>
                        <ul id="slimstat-migration-list"></ul>
                    </details>

                    <?php if ($offered_migrations) : ?><details class="slimstat-details"<?php if (!empty($column_drift)) { echo ' open'; } ?>><summary><?php esc_html_e('Advanced (optional)', 'wp-slimstat'); ?></summary><p><?php esc_html_e('These steps are optional. SlimStat keeps working normally without them. Review each benefit and any tracking interruption before running it.', 'wp-slimstat'); ?></p><ul id="slimstat-optional-migration-list"></ul></details><?php endif; ?>

                    <div class="slimstat-actions" style="margin-top:12px;">
                        <?php if ($has_required_migrations): ?>
                            <button id="slimstat-start-migration" class="button button-primary">
                                <span class="label"><?php echo esc_html__('Start Migration', 'wp-slimstat'); ?></span>
                                <span class="spinner"></span>
                            </button>
                        <?php else: ?>
                            <a href="<?php echo esc_url(admin_url('index.php')); ?>" class="button button-primary">
                                <?php echo esc_html__('Back to Dashboard', 'wp-slimstat'); ?>
                            </a>
                        <?php endif; ?>
                        <a href="<?php echo esc_url(admin_url('index.php')); ?>" id="slimstat-back-dashboard" class="button" style="display:none;">
                            <?php echo esc_html__('Back to Dashboard', 'wp-slimstat'); ?>
                        </a>
                    </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
