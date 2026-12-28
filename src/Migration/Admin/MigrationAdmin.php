<?php
declare(strict_types=1);

namespace SlimStat\Migration\Admin;

use SlimStat\Migration\MigrationManager;
use SlimStat\Migration\MigrationService;
use SlimStat\Migration\Migrations\AddUserAgentDimension;
use SlimStat\Migration\Migrations\RepairLegacyColumnWidths;
use SlimStat\Schema\Schema;
use SlimStat\Tracker\VisitIdGenerator;
use wp_slimstat_admin;

class MigrationAdmin
{
	/** @var MigrationManager */
	private $manager;

	public function __construct(MigrationManager $manager)
	{
		$this->manager = $manager;
	}

	public function hooks(): void
	{
		// Register after SlimStat menus so we can attach under its parent
		add_action('admin_menu', [$this, 'registerPage'], 20);
		add_action('admin_notices', [$this, 'maybeShowNotice']);
		add_action('wp_ajax_slimstat_run_migrations', [$this, 'ajaxRunMigrations']);
		add_action('wp_ajax_slimstat_migration_reset', [$this, 'ajaxResetDismissal']);
	}

	public function registerPage(): void
	{
		// BEFORE the probes, not after. The page this registers requires `manage_options`
		// (below), and maybeShowNotice() already opens with this exact guard — this path did
		// not, so it asked the database a question whose answer it could never act on.
		//
		// The cost fell on the wrong people. `MigrationService::init()` gates only on
		// is_admin(), so on a membership, WooCommerce or multi-author site EVERY subscriber
		// loading profile.php paid the full probe — which includes an unindexed
		// `WHERE ua_id IS NULL` over the fact table, because `ua_id` is declared in the
		// manifest's columns and in none of its indexes. Those are exactly the sites where
		// that table is largest.
		if (!current_user_can('manage_options')) {
			return;
		}

		// Always registered: with nothing owed or offered the page reports the up-to-date state.
		$parent = empty(wp_slimstat_admin::$main_menu_slug) ? 'slimview1' : wp_slimstat_admin::$main_menu_slug;
		$hook = add_submenu_page(
			$parent,
			__('Migration', 'wp-slimstat'),
			__('Migration', 'wp-slimstat'),
			'manage_options',
			'slimstat_migration',
			[$this, 'renderPage']
		);
		add_action('load-' . $hook, [$this, 'retryUpgrade']);
		add_action('load-' . $hook, [$this, 'enqueueAssets']);
	}

    /** Handle an explicit retry before the admin header sends output. */
    public function retryUpgrade(): void
    {
        if (!isset($_POST['slimstat_retry_upgrade'])) {
            return;
        }
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'wp-slimstat'));
        }
        check_admin_referer('slimstat_retry_upgrade');
        wp_slimstat_admin::update_tables_and_options();
        $this->manager->forgetProbe();
    }

	public function enqueueAssets(): void
	{
		global $parent_file, $submenu_file;
        // Refresh only on the explicit Migration screen; old cached offers can hide a new repair.
        $this->manager->forgetProbe();
        // A host may have repaired the columns outside the migration runner.
        delete_transient(Schema::COLUMN_DRIFT_CHECK_TRANSIENT);
        wp_slimstat_admin::refresh_column_drift_notice();
		if (!empty(wp_slimstat_admin::$main_menu_slug)) {
			$parent_file = wp_slimstat_admin::$main_menu_slug;
			$submenu_file = 'slimstat_migration'; // highlight Migration submenu
		}

		// Hide all admin notices on migration page
		remove_all_actions('admin_notices');
		remove_all_actions('all_admin_notices');

		// Add body class for migration page styling
		add_filter('admin_body_class', [$this, 'addBodyClass']);

		// Base SlimStat admin styles (if present)
		wp_register_style('slimstat-admin-base', plugins_url('/admin/assets/css/admin.css', SLIMSTAT_FILE), [], SLIMSTAT_ANALYTICS_VERSION);
		wp_enqueue_style('slimstat-admin-base');
		// The page renders the SHARED header template, and that template is styled by
		// header-modern.css — which this screen never enqueued. The markup then fell back to
		// admin.css's legacy `.slimstat-header` rule: a #2B2B2B background with no foreground
		// colour, so the brand, "Online Visitors" and "Premium" inherited WordPress's #3C434A.
		// Measured in a browser on 2026-09-04 at a contrast ratio of 1.41:1, against WCAG AA's
		// 4.5:1 — not a preference, unreadable. Pinned by tests/admin-header-assets-test.php.
		wp_register_style('slimstat-header-modern', plugins_url('/admin/assets/css/header-modern.css', SLIMSTAT_FILE), ['slimstat-admin-base'], SLIMSTAT_ANALYTICS_VERSION);
		wp_enqueue_style('slimstat-header-modern');

		wp_slimstat_admin::enqueue_notification_assets();

		// Migration page extras
		wp_register_style('slimstat-migration', plugins_url('/admin/assets/css/migration.css', SLIMSTAT_FILE), ['slimstat-header-modern'], SLIMSTAT_ANALYTICS_VERSION);
		wp_enqueue_style('slimstat-migration');

		wp_enqueue_script('jquery');
		wp_register_script('slimstat-migration', plugins_url('/admin/assets/js/migration.js', SLIMSTAT_FILE), ['jquery'], SLIMSTAT_ANALYTICS_VERSION, true);

        // Owed first, then offered. `optional` is what migration.js keys on: it skips those in
        // "Start Migration" and renders a per-row control instead, so an offered migration is
        // visible and runnable without ever being run FOR the admin.
        $steps = [];
        foreach ($this->manager->getRequiredMigrations() as $migration) {
            $steps[] = [
                'id'       => $migration->getId(),
                'name'     => $migration->getName(),
                'desc'     => $migration->getDescription(),
                'summary'  => method_exists($migration, 'getSummary') ? $migration->getSummary() : '',
                'optional' => false,
                'online'   => false,
            ];
        }
        foreach ($this->manager->getOfferedMigrations() as $migration) {
            $steps[] = [
                'id'       => $migration->getId(),
                'name'     => $migration->getName(),
                'desc'     => $migration->getDescription(),
                'summary'  => method_exists($migration, 'getSummary') ? $migration->getSummary() : '',
                'optional' => true,
                'online'   => method_exists($migration, 'isOnlineSafe') && $migration->isOnlineSafe(),
            ];
        }

		wp_localize_script('slimstat-migration', 'SlimstatMigration', [
			'ajaxUrl' => admin_url('admin-ajax.php'),
			'nonce' => wp_create_nonce('slimstat_run_migrations'),
			'steps' => $steps,
			'diagnostics' => $this->getRequiredDiagnostics(),
			'labels' => [
				'running' => __('Running migrations…', 'wp-slimstat'),
				'inProgress' => __('In progress…', 'wp-slimstat'),
				'done' => __('Done', 'wp-slimstat'),
				'failed' => __('Failed', 'wp-slimstat'),
				'allFinished' => __('Required migrations are complete. Reload this page to verify column repairs.', 'wp-slimstat'),
				// S7 error paths. Hardcoding these in migration.js would have been an i18n
				// regression in a file where every other string is translated.
				'notComplete' => __('The migration did not complete. Nothing further has been run.', 'wp-slimstat'),
				'timedOut' => __('The migration request timed out. It may still be running on the server. Reload this page before starting again.', 'wp-slimstat'),
				'requestFailed' => __('The migration request failed. Nothing further has been run.', 'wp-slimstat'),
				// Read by migration.js since it was written and never supplied here, so every
				// locale has silently fallen back to the English baked into the JS.
				'idle' => __('Idle', 'wp-slimstat'),
				// The per-step control for an OFFERED migration. Supplied here rather than
				// hardcoded in migration.js, because a string baked into the JS is a string no
				// locale ever translates — the defect the two labels above were added to fix.
				'runThisStep' => __('Run this step', 'wp-slimstat'),
				'details' => __('Details', 'wp-slimstat'),
				'runningShort' => __('Running', 'wp-slimstat'),
				'failedHelp' => __('A step failed. Please check the logs and retry.', 'wp-slimstat'),
				'repairHelp' => __('Review the recovery steps above.', 'wp-slimstat'),
				'runOnlineOptimizations' => __('Run Online Optimizations', 'wp-slimstat'),
				'runningOnlineOptimizations' => __('Running online optimizations…', 'wp-slimstat'),
				'onlineOptimizationsDone' => __('All selected online optimizations are complete.', 'wp-slimstat'),
				'onlineOptimizationsFailed' => __('An online optimization could not complete. Review the message below and retry when ready.', 'wp-slimstat'),
			],
		]);
		wp_enqueue_script('slimstat-migration');
	}

	public function addBodyClass($classes): string
	{
		return $classes . ' slimstat_page_migration';
	}

	/**
	 * Check if the current screen is a SlimStat page.
	 */
	private function isSlimStatPage($screen): bool
	{
		// Check if it's a SlimStat page by looking at the page parameter
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page/date/presentation selection; no privileged mutation is performed by this input.
		if (isset($_GET['page'])) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page/date/presentation selection; no privileged mutation is performed by this input.
			$page = sanitize_text_field(wp_unslash($_GET['page']));
			// SlimStat pages start with 'slim' (slimview1, slimview2, slimconfig, etc.)
			if (strpos($page, 'slim') === 0) {
				return true;
			}
		}

		// Fallback: check screen ID patterns
		$slimstat_patterns = [
			'slimview',
			'slimconfig',
			'slimlayout',
			'slimpro',
			'slimstat'
		];

		foreach ($slimstat_patterns as $pattern) {
			if (strpos($screen->id, $pattern) !== false) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get diagnostics only for migrations that need to run.
	 * @return array<int,array{key:string,exists:bool,table:string,columns:string}>
	 */
	private function getRequiredDiagnostics(): array
	{
		$diagnostics = [];
		foreach ($this->manager->getRequiredMigrations() as $migration) {
			$diagnostics = array_merge($diagnostics, $migration->getDiagnostics());
		}

		return $diagnostics;
	}

	public function renderPage(): void
	{
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'wp-slimstat'));
		}

        $counter_initialized = VisitIdGenerator::isInitialized();
        $stored_settings = is_network_admin() ? get_site_option('slimstat_options', []) : get_option('slimstat_options', []);
        $upgrade_pending = ($stored_settings['version'] ?? '') !== SLIMSTAT_ANALYTICS_VERSION;

		// Nothing owed AND nothing offered — only then is there no page to show. Testing the
		// required set alone redirected the admin away from the one screen an optional
		// migration can be started from.
		$required_migrations = $this->manager->getRequiredMigrations();
		// Fetched once and passed down. It was called only inside the redirect test, so the
		// template could not tell "nothing to do" from "two optional steps waiting" and said the
		// database was up to date while two were listed below it.
		//
		// An earlier version of this comment added "and it is the uncached probe, so calling it
		// twice would have been the query cost as well". That is FALSE: getOfferedMigrations()
		// memoises on $offeredMemo and is backed by a 12h transient, so a second call in the same
		// request is free. Corrected rather than deleted, because a plausible-sounding reason is
		// how a wrong one survives review.
		$offered_migrations = $this->manager->getOfferedMigrations();
		$online_migrations  = [];
		$advanced_migrations = [];
		foreach ($offered_migrations as $migration) {
			if (method_exists($migration, 'isOnlineSafe') && $migration->isOnlineSafe()) {
				$online_migrations[] = $migration;
			} else {
				$advanced_migrations[] = $migration;
			}
		}
		$has_required_migrations = !empty($required_migrations);
        $column_drift = wp_slimstat_admin::observe_column_drift();
        $manual_column_repairs = [];
        $manual_browser_repairs = [];
        foreach ($this->manager->getMigrations() as $migration) {
            if ($migration instanceof AddUserAgentDimension) {
                $manual_browser_repairs = $migration->getManualRepairGuidance();
                // A host may finish an empty table manually, leaving no optional step to click.
                if (isset(\wp_slimstat::get_degradations()['add_user_agent_dimension'])
                    && !$migration->shouldRun() && !$migration->probeUnavailable()) {
                    \wp_slimstat::clear_degradation('add_user_agent_dimension');
                }
            }
        }
        $legacy_repair_message = \wp_slimstat::get_degradations()['legacy_column_width_repair']['message'] ?? '';
        if (null === $column_drift || !empty($column_drift)) {
            $repair = new RepairLegacyColumnWidths(MigrationService::analyticsConnection(), $GLOBALS['wpdb']);
            $manual_column_repairs = $repair->getManualRepairGuidance();
        }
        foreach ($this->manager->getMigrations() as $migration) {
            if (!$migration->isOptional() && method_exists($migration, 'probeUnavailable') && $migration->probeUnavailable()) {
                $column_drift = null;
                break;
            }
        }
		// MyISAM has no online index build: each step locks the table for writes while it runs,
		// and zero-downtime online optimizations (ALGORITHM=INPLACE, LOCK=NONE) are refused.
		$analytics_myisam = ($has_required_migrations || !empty($online_migrations))
			&& (bool) array_filter(['slim_stats', 'slim_events', 'slim_heatmap', 'slim_stats_archive', 'slim_events_archive'], static function (string $table): bool {
				return 0 === strcasecmp(Schema::tableEngine(MigrationService::analyticsConnection(), $GLOBALS['wpdb']->prefix . $table), 'MyISAM');
			});

		include plugin_dir_path(__FILE__) . '/../../view/migration-page.php';
	}

	public function maybeShowNotice(): void
	{
		if (!current_user_can('manage_options')) {
			return;
		}

		$screen = get_current_screen();
		// Plugins and Updates too: that is where the update happens, so the admin learns there
		// that reports are waiting on a database step.
		if (!$screen || !in_array($screen->base, ['dashboard', 'plugins', 'update-core'], true) && !$this->isSlimStatPage($screen)) {
			return;
		}

		// Don't show notice on the migration page itself
		if ($screen->id === 'slimstat_page_slimstat_migration') {
			return;
		}

		if (!$this->manager->needsMigration()) {
			return;
		}

        \wp_slimstat_admin::show_dismissible_notice(
            'migration', hash('sha256', $this->manager->migrationSetFingerprint()),
            '<strong>' . esc_html__('SlimStat database migration required', 'wp-slimstat') . '</strong> ' .
            esc_html__('SlimStat requires a database update. Reports that depend on the pending schema remain unavailable until it completes. Back up your database first.', 'wp-slimstat'),
            [[__('Start Migration', 'wp-slimstat'), admin_url('admin.php?page=slimstat_migration'), false]],
            'info'
        );
	}

	public function ajaxRunMigrations(): void
	{
		check_ajax_referer('slimstat_run_migrations');
		if (!current_user_can('manage_options')) {
			wp_send_json_error(__('Permission denied', 'wp-slimstat'));
		}

		// Defence in depth, not a live hole: when the switch is thrown MigrationService::init()
		// returns before hooks() runs, so this action is never registered and the POST dies in
		// core. Kept so the guarantee survives the manager being constructed from somewhere
		// else — WP-CLI, or a service provider. Not translated: no user can reach it.
		if (\SlimStat\Migration\MigrationService::migrationsDisabled()) {
			wp_send_json_error('Migrations are disabled by SLIMSTAT_DISABLE_MIGRATIONS in wp-config.php.');
		}

		// BUDGET. The client allows 15 minutes (migration.js); PHP's default
		// max_execution_time is 30 seconds, so the server was dying nine minutes before the
		// client gave up and the .fail() handler deliberately does not advance — the run
		// halted with an outcome nobody could read. set_time_limit() is a no-op under
		// disabled_functions and under PHP-FPM's request_terminate_timeout, so it is asked for
		// here and NOT relied on: the real bound is the per-pass deadline inside the backfill.
		if (function_exists('set_time_limit')) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Authorized migration batches enforce their own deadline; set_time_limit availability is checked above.
			@set_time_limit(0);
		}

		ignore_user_abort(true);
		wp_raise_memory_limit('admin');

		$only = isset($_POST['migration']) ? sanitize_key(wp_unslash($_POST['migration'])) : '';

		// SUPPRESSED AROUND THE RUN, RESTORED BEFORE THE RESPONSE.
		//
		// wpdb prints an HTML error block when show_errors is on, which it is whenever
		// WP_DEBUG and WP_DEBUG_DISPLAY are — and that echo lands BEFORE wp_send_json_success().
		// The body is then HTML-then-JSON, jQuery's .done() receives undefined, and
		// `!!(resp && resp.success)` is false: a migration that SUCCEEDED reported as failed,
		// on precisely the installs whose owners had turned debugging on to find out why.
		//
		// Suppression does not clear last_error, so probeFailed() still records what went
		// wrong — the evidence survives, only the echo is stopped. Not ob_start(): that would
		// swallow an unrelated fatal's output too.
		// analyticsConnection(), not \wp_slimstat::$wpdb directly: that is the handle the
		// migrations actually run on, and it exists to defend against a slimstat_custom_wpdb
		// filter returning something that is not a wpdb — which this would otherwise call
		// suppress_errors() on, fatally, inside the AJAX handler.
		$analytics  = \SlimStat\Migration\MigrationService::analyticsConnection();
		$suppressed = $analytics->suppress_errors(true);

		try {
			if ($only) {
				// Delegated so this path takes the SAME single-flight claim as runAll(), writes
				// the same OPTION_STATUS constant instead of a hardcoded duplicate, and
				// invalidates the probe — none of which it did while it called run() directly.
				$ok = $this->manager->runOne($only);

				if (null !== $ok) {
					$name      = $only;
					$remaining = false;
					$message = $this->manager->getRunRefusal() ?: __('The migration did not complete. Nothing further has been run.', 'wp-slimstat');

					foreach ($this->manager->getMigrations() as $migration) {
						if ($migration->getId() === $only) {
							$name = $migration->getName();
							// Asked AFTER the run: "is there more to do", which is a different
							// question from "did this pass work". A long backfill answers true
							// here for several passes while every one of them succeeded.
							$remaining = $migration->shouldRun();
							if (method_exists($migration, 'getFailureMessage') && '' !== $migration->getFailureMessage()) {
								$message = $migration->getFailureMessage();
							}
							break;
						}
					}

					$analytics->suppress_errors($suppressed);

					if ($ok) {
						wp_send_json_success([$name => true, 'remaining' => $remaining]);
					}

					wp_send_json_error([$name => false, 'remaining' => $remaining, 'message' => $message]);
				}

				// runOne() answers null when the single-flight claim is held by another
				// request. Falling through to runAll() here ran a DIFFERENT thing than the one
				// asked for, and answered with a payload carrying no 'remaining' — so the
				// client marked the requested step green while it had never run. Retrying is
				// the right answer, and the client can only do that if it is told.
				$analytics->suppress_errors($suppressed);

				wp_send_json_error([
					'busy'    => $this->manager->isRunContended(),
					'message' => $this->manager->getRunRefusal(),
				]);
			}

			// Run all
			$result = $this->manager->runAll();
			if ('' !== $this->manager->getRunRefusal()) {
				$analytics->suppress_errors($suppressed);
				wp_send_json_error([
					'busy'    => $this->manager->isRunContended(),
					'message' => $this->manager->getRunRefusal(),
				]);
			}

			// Check if all migrations are now complete
			$all_complete = !in_array(false, $result, true) && [] === $this->manager->getRequiredMigrations();
		} finally {
			$analytics->suppress_errors($suppressed);
		}

		wp_send_json_success([
			'results' => $result,
			'all_complete' => $all_complete,
			'message' => $all_complete ? __('Required migrations are complete. Reload this page to verify column repairs.', 'wp-slimstat') : __('Migrations completed, but some may still be needed.', 'wp-slimstat')
		]);
	}


	/**
	 * Reset migration dismissal for testing purposes.
	 * This can be called via AJAX or directly for debugging.
	 */
	public function resetDismissal(): void
	{
		if (!current_user_can('manage_options')) {
			return;
		}

		$this->manager->resetDismissal();
	}

	/**
	 * AJAX handler to reset migration dismissal for testing.
	 */
	public function ajaxResetDismissal(): void
	{
		check_ajax_referer('slimstat_migration_reset');
		if (!current_user_can('manage_options')) {
			wp_send_json_error(__('Permission denied', 'wp-slimstat'));
		}

		$this->manager->resetDismissal();
		wp_send_json_success(__('Migration dismissal reset', 'wp-slimstat'));
	}
}
