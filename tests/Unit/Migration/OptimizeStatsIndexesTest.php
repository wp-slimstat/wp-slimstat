<?php
declare(strict_types=1);

namespace WpSlimstat\Tests\Unit\Migration;

use SlimStat\Migration\Migrations\CreateFunnelQueriesIndex;
use SlimStat\Migration\Migrations\CreateGoalQueriesIndex;
use SlimStat\Migration\Migrations\OptimizeStatsIndexes;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

class OptimizeStatsIndexesTest extends WpSlimstatTestCase
{
    /** @var string[] */
    private array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->queries = [];
        $GLOBALS['slimstat_test_options'] = [];
        \wp_slimstat::$settings['heatmap_capture'] = 'off';
        \wp_slimstat::$degradations = [];
        \Brain\Monkey\Functions\stubs([
            '__'         => static fn($text) => $text,
            'has_filter' => static fn() => false,
        ]);
    }

    protected function tearDown(): void
    {
        $GLOBALS['slimstat_test_options'] = [];
        \wp_slimstat::$settings['heatmap_capture'] = 'off';
        \wp_slimstat::$degradations = [];
        parent::tearDown();
    }

    /**
     * @param string[]      $statsIndexes
     * @param string[]|null $archiveIndexes null means archive table does not exist
     * @param mixed         $alterResult    false to simulate online DDL refusal
     */
    private function db(array $statsIndexes, ?array $archiveIndexes = null, $alterResult = 0, string $statsError = ''): \wpdb
    {
        $queries = &$this->queries;
        $db      = \Mockery::mock(\wpdb::class);
        $db->prefix     = 'wp_';
        $db->last_error = '';

        $db->shouldReceive('suppress_errors')->andReturn(false);
        $db->shouldReceive('esc_like')->andReturnUsing(static fn($s) => $s);
        $db->shouldReceive('prepare')->andReturnUsing(static function ($sql, ...$args) {
            foreach ($args as $arg) {
                $sql = preg_replace('/%s/', "'" . $arg . "'", $sql, 1);
            }
            return $sql;
        });

        $db->shouldReceive('get_col')->andReturnUsing(static function ($sql) use ($archiveIndexes) {
            if (false !== strpos($sql, 'wp_slim_stats_archive')) {
                return null === $archiveIndexes ? [] : ['wp_slim_stats_archive'];
            }
            return [];
        });

        $db->shouldReceive('get_results')->andReturnUsing(static function ($sql) use ($db, $statsIndexes, $archiveIndexes, $statsError) {
            if (false !== strpos($sql, '`wp_slim_stats`')) {
                if ('' !== $statsError) {
                    $db->last_error = $statsError;
                    return [];
                }
                $db->last_error = '';
                return array_map(static fn($name) => ['Key_name' => $name], $statsIndexes);
            }
            if (false !== strpos($sql, '`wp_slim_stats_archive`')) {
                $db->last_error = '';
                return array_map(static fn($name) => ['Key_name' => $name], $archiveIndexes ?? []);
            }
            return [];
        });

        $db->shouldReceive('get_var')->with('SELECT @@SESSION.lock_wait_timeout')->andReturn('600');
        $db->shouldReceive('query')->andReturnUsing(static function ($sql) use ($db, &$queries, $alterResult) {
            if (0 === strpos($sql, 'SET SESSION lock_wait_timeout')) {
                $db->last_error = '';
                return 0;
            }
            $queries[] = $sql;
            if (false === $alterResult) {
                $db->last_error = 'ALGORITHM=INPLACE is not supported for this operation';
                return false;
            }
            $db->last_error = '';
            return $alterResult;
        });

        return $db;
    }

    public function test_fresh_lean_install_has_nothing_to_optimize(): void
    {
        $leanStats = [
            'PRIMARY', 'wp_slim_stats_dt_idx', 'wp_stats_fingerprint_idx', 'wp_stats_dt_visit_idx',
            'idx_country_dt', 'idx_dt_screen_width_screen_height', 'idx_dt_browser_browser_version',
            'idx_dt_platform', 'idx_dt_out', 'idx_vid_hash_dt',
        ];
        $leanArchive = ['PRIMARY', 'wp_slim_stats_archive_dt_idx'];
        $migration   = new OptimizeStatsIndexes($this->db($leanStats, $leanArchive));

        $this->assertTrue($migration->isOptional());
        $this->assertFalse($migration->shouldRun());
        $this->assertTrue($migration->run());
        $this->assertSame([], $this->queries);
    }

    public function test_upgraded_install_without_goals_funnels_or_heatmaps_drops_all_retired_online_on_both_tables(): void
    {
        $legacy = [
            'PRIMARY', 'wp_slim_stats_dt_idx', 'wp_stats_fingerprint_idx',
            'wp_stats_searchterms_idx', 'wp_stats_browser_idx', 'wp_stats_resource_idx',
            'idx_goal_queries', 'idx_funnel_queries',
        ];
        $migration = new OptimizeStatsIndexes($this->db($legacy, $legacy));

        $this->assertTrue($migration->shouldRun());
        $this->assertCount(11, $migration->getDiagnostics());
        $this->assertTrue($migration->run());

        $expected = [
            'ALTER TABLE `wp_slim_stats` DROP INDEX `wp_stats_searchterms_idx`, ALGORITHM=INPLACE, LOCK=NONE',
            'ALTER TABLE `wp_slim_stats` DROP INDEX `wp_stats_browser_idx`, ALGORITHM=INPLACE, LOCK=NONE',
            'ALTER TABLE `wp_slim_stats` DROP INDEX `wp_stats_resource_idx`, ALGORITHM=INPLACE, LOCK=NONE',
            'ALTER TABLE `wp_slim_stats` DROP INDEX `idx_funnel_queries`, ALGORITHM=INPLACE, LOCK=NONE',
            'ALTER TABLE `wp_slim_stats` DROP INDEX `idx_goal_queries`, ALGORITHM=INPLACE, LOCK=NONE',
            'ALTER TABLE `wp_slim_stats_archive` DROP INDEX `wp_stats_searchterms_idx`, ALGORITHM=INPLACE, LOCK=NONE',
            'ALTER TABLE `wp_slim_stats_archive` DROP INDEX `wp_stats_browser_idx`, ALGORITHM=INPLACE, LOCK=NONE',
            'ALTER TABLE `wp_slim_stats_archive` DROP INDEX `wp_stats_resource_idx`, ALGORITHM=INPLACE, LOCK=NONE',
            'ALTER TABLE `wp_slim_stats_archive` DROP INDEX `wp_stats_fingerprint_idx`, ALGORITHM=INPLACE, LOCK=NONE',
            'ALTER TABLE `wp_slim_stats_archive` DROP INDEX `idx_goal_queries`, ALGORITHM=INPLACE, LOCK=NONE',
            'ALTER TABLE `wp_slim_stats_archive` DROP INDEX `idx_funnel_queries`, ALGORITHM=INPLACE, LOCK=NONE',
        ];
        $this->assertSame($expected, $this->queries);
    }

    public function test_goals_or_heatmaps_active_preserves_goal_index_on_live_table(): void
    {
        $GLOBALS['slimstat_test_options']['slimstat_goals'] = [['id' => 1, 'name' => 'Signup', 'active' => true]];
        $this->assertTrue(CreateGoalQueriesIndex::isFeatureInUse());
        $this->assertFalse(CreateFunnelQueriesIndex::isFeatureInUse());

        $legacy = [
            'PRIMARY', 'wp_stats_searchterms_idx', 'wp_stats_browser_idx',
            'wp_stats_resource_idx', 'idx_goal_queries', 'idx_funnel_queries',
        ];
        $migration = new OptimizeStatsIndexes($this->db($legacy, ['idx_goal_queries']));

        $this->assertTrue($migration->run());
        $this->assertNotContains('ALTER TABLE `wp_slim_stats` DROP INDEX `idx_goal_queries`, ALGORITHM=INPLACE, LOCK=NONE', $this->queries);
        $this->assertContains('ALTER TABLE `wp_slim_stats` DROP INDEX `idx_funnel_queries`, ALGORITHM=INPLACE, LOCK=NONE', $this->queries);
        $this->assertContains('ALTER TABLE `wp_slim_stats_archive` DROP INDEX `idx_goal_queries`, ALGORITHM=INPLACE, LOCK=NONE', $this->queries);
    }

    public function test_heatmap_ready_preserves_goal_index_on_live_table(): void
    {
        $GLOBALS['slimstat_test_options']['slimstat_heatmap_state'] = ['schema' => 1, 'error' => ''];
        $this->assertTrue(CreateGoalQueriesIndex::isFeatureInUse());

        $migration = new OptimizeStatsIndexes($this->db(['PRIMARY', 'idx_goal_queries']));
        $this->assertFalse($migration->shouldRun());
    }

    public function test_pro_heatmap_viewer_with_capture_off_preserves_goal_index_for_legacy_heatmaps(): void
    {
        \Brain\Monkey\Functions\when('has_filter')->alias(
            static fn($hook) => 'slimstat_heatmap_row_url' === $hook
        );

        $this->assertTrue(CreateGoalQueriesIndex::isFeatureInUse());

        // OptimizeStatsIndexes must preserve idx_goal_queries on live slim_stats while dropping retired indexes.
        $opt = new OptimizeStatsIndexes($this->db(['PRIMARY', 'wp_stats_searchterms_idx', 'idx_goal_queries']));
        $this->assertTrue($opt->run());
        $this->assertSame([
            'ALTER TABLE `wp_slim_stats` DROP INDEX `wp_stats_searchterms_idx`, ALGORITHM=INPLACE, LOCK=NONE',
        ], $this->queries);

        // And CreateGoalQueriesIndex must still rebuild idx_goal_queries if missing.
        $create = new CreateGoalQueriesIndex($this->db(['PRIMARY']));
        $this->assertTrue($create->shouldRun());
    }

    public function test_funnels_active_preserves_goal_index_and_drops_retired_funnel_index(): void
    {
        $GLOBALS['slimstat_test_options']['slimstat_funnels'] = [['id' => 1, 'name' => 'Checkout', 'steps' => []]];
        $this->assertTrue(CreateGoalQueriesIndex::isFeatureInUse());
        $this->assertFalse(CreateFunnelQueriesIndex::isFeatureInUse());

        $migration = new OptimizeStatsIndexes($this->db(['PRIMARY', 'wp_stats_searchterms_idx', 'idx_goal_queries', 'idx_funnel_queries']));
        $this->assertTrue($migration->run());
        $this->assertSame([
            'ALTER TABLE `wp_slim_stats` DROP INDEX `wp_stats_searchterms_idx`, ALGORITHM=INPLACE, LOCK=NONE',
            'ALTER TABLE `wp_slim_stats` DROP INDEX `idx_funnel_queries`, ALGORITHM=INPLACE, LOCK=NONE',
        ], $this->queries);
    }

    public function test_unreadable_stats_table_fails_closed_without_ddl(): void
    {
        $migration = new OptimizeStatsIndexes($this->db([], null, 0, 'Access denied'));

        $this->assertFalse($migration->shouldRun());
        $this->assertTrue($migration->probeUnavailable());
        $this->assertFalse($migration->run());
        $this->assertSame([], $this->queries);
    }

    public function test_refused_online_drop_stops_without_copy_fallback_and_records_degradation(): void
    {
        $migration = new OptimizeStatsIndexes($this->db(['PRIMARY', 'wp_stats_searchterms_idx', 'wp_stats_browser_idx'], null, false));

        $this->assertFalse($migration->run());
        $this->assertSame([
            'ALTER TABLE `wp_slim_stats` DROP INDEX `wp_stats_searchterms_idx`, ALGORITHM=INPLACE, LOCK=NONE',
        ], $this->queries, 'must never fall back to bare blocking ALTER or proceed after refusal');
        $this->assertArrayHasKey('optimize-stats-indexes', \wp_slimstat::$degradations);

        // A later successful retry clears the operational degradation cleanly.
        $retry = new OptimizeStatsIndexes($this->db(['PRIMARY', 'wp_stats_searchterms_idx'], null, 0));
        $this->assertTrue($retry->run());
        $this->assertArrayNotHasKey('optimize-stats-indexes', \wp_slimstat::$degradations);
    }

    public function test_unused_goal_and_retired_funnel_index_migrations_report_diagnostics_without_type_error(): void
    {
        $db   = $this->db(['PRIMARY']);
        $goal = new CreateGoalQueriesIndex($db);
        $this->assertFalse($goal->shouldRun());
        $diag = $goal->getDiagnostics();
        $this->assertCount(1, $diag);
        $this->assertFalse($diag[0]['exists']);

        $funnel = new CreateFunnelQueriesIndex($db);
        $this->assertFalse($funnel->shouldRun());
        $this->assertSame([], $funnel->getDiagnostics());
    }
}
