<?php
declare(strict_types=1);

namespace WpSlimstat\Tests\Unit\Migration;

use Brain\Monkey\Functions;
use Mockery;
use SlimStat\Migration\Migrations\AddUserAgentDimension;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

class UserAgentManualRecoveryTest extends WpSlimstatTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Functions\when('__')->returnArg(1);
        \wp_slimstat::$degradations = [];
    }

    protected function tearDown(): void
    {
        \wp_slimstat::$degradations = [];
        parent::tearDown();
    }

    private function migration(array $columns, array $engines, array &$writes, bool $pending = false, bool $probeFailure = false): AddUserAgentDimension
    {
        $db = Mockery::mock(\wpdb::class);
        $db->prefix = '';
        $db->last_error = '';
        $db->dbh = null;
        $db->shouldReceive('suppress_errors')->andReturn(false);
        $db->shouldReceive('esc_like')->andReturnUsing(static fn ($value) => $value);
        $db->shouldReceive('prepare')->andReturnUsing(static fn ($sql, $value) => str_replace('%s', "'" . $value . "'", $sql));
        $db->shouldReceive('get_results')->andReturnUsing(static function ($sql) use ($db, $columns) {
            $db->last_error = '';
            if (strpos($sql, 'SHOW COLUMNS') === 0) {
                $suffix = strpos($sql, 'slim_stats_archive') !== false ? 'slim_stats_archive' : 'slim_stats';
                if (!array_key_exists($suffix, $columns)) { return null; }
                $rows = [['Field' => 'id', 'Type' => 'bigint unsigned']];
                if ($columns[$suffix]) { $rows[] = ['Field' => 'ua_id', 'Type' => 'binary(8)']; }
                return $rows;
            }
            return [];
        });
        $db->shouldReceive('get_row')->andReturnUsing(static function ($sql) use ($engines) {
            $suffix = strpos($sql, 'slim_stats_archive') !== false ? 'slim_stats_archive' : 'slim_stats';
            return isset($engines[$suffix]) ? ['Engine' => $engines[$suffix]] : null;
        });
        $db->shouldReceive('get_var')->andReturnUsing(static function ($sql) use ($db, $pending, $probeFailure) {
            $db->last_error = $probeFailure ? 'Completion probe failed' : '';
            return strpos($sql, 'lock_wait_timeout') !== false ? '60' : ($pending ? '1' : null);
        });
        $db->shouldReceive('query')->andReturnUsing(static function ($sql) use ($db, &$writes) {
            $writes[] = $sql;
            $db->last_error = strpos($sql, 'ALTER TABLE') === 0 ? 'Online algorithm refused' : '';
            return $db->last_error === '' ? 1 : false;
        });
        $core = Mockery::mock(\wpdb::class);
        $core->prefix = 'site_7_';
        return new AddUserAgentDimension($db, $core);
    }

    public function test_myisam_guidance_uses_both_manifest_definitions_and_core_prefix_without_writes(): void
    {
        $writes = [];
        $migration = $this->migration(['slim_stats' => false, 'slim_stats_archive' => false],
            ['slim_stats' => 'MyISAM', 'slim_stats_archive' => 'myisam'], $writes);
        $guidance = $migration->getManualRepairGuidance();
        $this->assertCount(2, $guidance);
        foreach (['slim_stats', 'slim_stats_archive'] as $i => $suffix) {
            $this->assertSame('site_7_' . $suffix, $guidance[$i]['table']);
            $this->assertStringContainsString('MyISAM', $guidance[$i]['reason']);
            $this->assertSame('ALTER TABLE `site_7_' . $suffix . '` ADD COLUMN ua_id BINARY(8) DEFAULT NULL, ALGORITHM=COPY;', $guidance[$i]['sql']);
        }
        $this->assertSame([], $writes);
    }

    public function test_guidance_only_lists_missing_non_innodb_columns(): void
    {
        $writes = [];
        $engines = ['slim_stats' => 'InnoDB', 'slim_stats_archive' => 'MyISAM'];
        $this->assertCount(1, $this->migration(['slim_stats' => false, 'slim_stats_archive' => false], $engines, $writes)->getManualRepairGuidance());
        $this->assertSame([], $this->migration(['slim_stats' => false, 'slim_stats_archive' => true], $engines, $writes)->getManualRepairGuidance());
        $this->assertSame([], $this->migration(['slim_stats' => false, 'slim_stats_archive' => false], ['slim_stats' => 'InnoDB', 'slim_stats_archive' => 'innodb'], $writes)->getManualRepairGuidance());
        $this->assertSame([], $writes);
    }

    public function test_unreadable_columns_or_unknown_engine_offer_inspection_only(): void
    {
        foreach ([[], ['slim_stats' => 'MEMORY'], ['slim_stats' => 'MyISAM']] as $engines) {
            $writes = [];
            $columns = $engines === ['slim_stats' => 'MyISAM'] ? [] : ['slim_stats' => false];
            $guidance = $this->migration($columns, $engines, $writes)->getManualRepairGuidance();
            $this->assertCount(2, $guidance);
            foreach ($guidance as $repair) {
                $this->assertSame('', $repair['sql']);
                $this->assertStringContainsString('SHOW CREATE TABLE', $repair['inspect']);
            }
            $this->assertSame([], $writes);
        }
    }

    public function test_online_refusal_never_runs_copy_and_retains_warning(): void
    {
        $writes = [];
        $migration = $this->migration(['slim_stats' => false, 'slim_stats_archive' => false], [], $writes);
        $this->assertFalse($migration->run());
        $alters = array_values(array_filter($writes, static fn ($sql) => strpos($sql, 'ALTER TABLE') === 0));
        $this->assertCount(2, $alters);
        $this->assertStringContainsString('ALGORITHM=INSTANT', $alters[0]);
        $this->assertStringContainsString('ALGORITHM=INPLACE, LOCK=NONE', $alters[1]);
        $this->assertArrayHasKey('add_user_agent_dimension', \wp_slimstat::$degradations);
    }

    public function test_warning_clears_only_after_verified_completion(): void
    {
        foreach ([[true, false], [false, true], [false, false]] as [$pending, $probeFailure]) {
            \wp_slimstat::$degradations = ['add_user_agent_dimension' => 'previous failure', 'unrelated' => 'keep'];
            $writes = [];
            $migration = $this->migration(['slim_stats' => true, 'slim_stats_archive' => true], [], $writes, $pending, $probeFailure);
            $this->assertTrue($migration->run());
            $this->assertSame($pending || $probeFailure, isset(\wp_slimstat::$degradations['add_user_agent_dimension']));
            $this->assertArrayHasKey('unrelated', \wp_slimstat::$degradations);
            $this->assertSame([], $writes);
        }
    }
}
