<?php
declare(strict_types=1);

namespace WpSlimstat\Tests\Unit\Migration;

use Brain\Monkey\Functions;
use Mockery;
use SlimStat\Migration\Migrations\AddUserAgentDimension;
use SlimStat\Migration\Migrations\RepairLegacyColumnWidths;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

/**
 * A customer database from the wp.org thread "Still alert of database differing 6.1.4":
 * MyISAM tables, VARCHAR(255) legacy columns, no `ua_id`, and a browser-dimension step that
 * already failed on 6.1.4 and left its warning on every admin screen.
 *
 * On MyISAM the server refuses every online ADD COLUMN, so offering the step only repeats a
 * known failure and re-raises the warning. It must be described, not offered, and its old
 * warning must be able to clear — without hiding the separate width repair.
 */
class LegacyMyisamUpgradeTest extends WpSlimstatTestCase
{
    private const LEGACY = ['city', 'username', 'email', 'fingerprint'];

    /** @var array<string,array{engine:string,columns:array<string,string>}> */
    private $tables;
    /** @var string[] */
    private $writes = [];
    private $pendingRows = true;

    protected function setUp(): void
    {
        parent::setUp();
        Functions\when('__')->returnArg(1);
        \wp_slimstat::$degradations = ['add_user_agent_dimension' => 'could not add ua_id to wp_slim_stats'];
        $legacy = array_fill_keys(self::LEGACY, 'varchar(255)') + ['dt_out' => 'int(10) unsigned', 'tz_offset' => 'smallint'];
        $this->tables = [
            'slim_stats'         => ['engine' => 'MyISAM', 'columns' => ['id' => 'int(10) unsigned'] + $legacy],
            'slim_stats_archive' => ['engine' => 'MyISAM', 'columns' => ['id' => 'int(10) unsigned'] + $legacy],
        ];
        $this->writes      = [];
        $this->pendingRows = true;
    }

    protected function tearDown(): void
    {
        \wp_slimstat::$degradations = [];
        parent::tearDown();
    }

    private function suffix(string $sql): string
    {
        return false !== strpos($sql, 'slim_stats_archive') ? 'slim_stats_archive' : 'slim_stats';
    }

    /** A server that behaves like MyISAM: online ALTERs are refused, metadata is readable. */
    private function db(): \wpdb
    {
        $db = Mockery::mock(\wpdb::class);
        $db->prefix     = 'wp_';
        $db->last_error = '';
        $db->shouldReceive('suppress_errors')->andReturn(false);
        $db->shouldReceive('esc_like')->andReturnUsing(static fn ($value) => $value);
        $db->shouldReceive('prepare')->andReturnUsing(static fn ($sql, ...$args) => vsprintf(str_replace('%s', "'%s'", $sql), $args));
        $db->shouldReceive('get_results')->andReturnUsing(function ($sql) use ($db) {
            $db->last_error = '';
            if (0 !== strpos($sql, 'SHOW')) {
                return [];
            }
            $rows = [];
            foreach ($this->tables[$this->suffix($sql)]['columns'] as $name => $type) {
                $rows[] = ['Field' => $name, 'Type' => $type, 'Collation' => 0 === strpos($type, 'varchar') ? 'utf8mb4_unicode_ci' : null,
                    'Null' => 'YES', 'Default' => null, 'Extra' => '', 'Comment' => ''];
            }
            return $rows;
        });
        $db->shouldReceive('get_row')->andReturnUsing(fn ($sql) => ['Engine' => $this->tables[$this->suffix($sql)]['engine']]);
        $db->shouldReceive('get_var')->andReturnUsing(function ($sql) use ($db) {
            $db->last_error = '';
            if (0 === strpos($sql, 'SELECT ENGINE')) {
                return $this->tables[$this->suffix($sql)]['engine'];
            }
            return false !== strpos($sql, 'ua_id IS NULL') ? ($this->pendingRows ? '1' : null) : '60';
        });
        $db->shouldReceive('query')->andReturnUsing(function ($sql) use ($db) {
            $this->writes[] = $sql;
            $db->last_error = 0 === strpos($sql, 'ALTER TABLE') ? 'ALGORITHM=INPLACE is not supported. Reason: Storage engine. Try ALGORITHM=COPY.' : '';
            return '' === $db->last_error ? 0 : false;
        });
        return $db;
    }

    private function browser(): AddUserAgentDimension
    {
        return new AddUserAgentDimension($this->db());
    }

    private function widths(): RepairLegacyColumnWidths
    {
        return new RepairLegacyColumnWidths($this->db());
    }

    /** @param array<int,array{table:string}> $guidance */
    private function tablesIn(array $guidance): array
    {
        return array_column($guidance, 'table');
    }

    public function test_every_legacy_repair_is_described_up_front_and_no_doomed_step_is_offered(): void
    {
        $this->assertFalse($this->browser()->shouldRun(), 'MyISAM refuses the online ADD COLUMN; offering the step repeats a known failure');
        $this->assertFalse($this->widths()->shouldRun());

        foreach ([$this->browser()->getManualRepairGuidance(), $this->widths()->getManualRepairGuidance()] as $guidance) {
            $this->assertSame(['wp_slim_stats', 'wp_slim_stats_archive'], $this->tablesIn($guidance));
            foreach ($guidance as $repair) {
                $this->assertStringContainsString('ALGORITHM=COPY', $repair['sql']);
            }
        }
        $this->assertSame([], $this->writes);
    }

    public function test_a_stale_click_neither_alters_nor_renews_the_warning(): void
    {
        $before = \wp_slimstat::$degradations;
        $this->assertFalse($this->browser()->run());
        $this->assertSame([], $this->writes, 'no ALTER may be attempted on a table that can only copy');
        $this->assertSame($before, \wp_slimstat::$degradations);
    }

    public function test_the_old_warning_can_clear_because_the_step_is_known_unavailable(): void
    {
        // MigrationAdmin::renderPage() clears this record on exactly these two answers.
        $migration = $this->browser();
        $this->assertFalse($migration->shouldRun());
        $this->assertFalse($migration->probeUnavailable());
    }

    public function test_a_manual_repair_is_recognised_only_where_it_was_made(): void
    {
        $this->tables['slim_stats']['columns']['ua_id'] = 'binary(8)';
        $this->assertFalse($this->browser()->shouldRun(), 'the archive still needs a copy');
        $this->assertSame(['wp_slim_stats_archive'], $this->tablesIn($this->browser()->getManualRepairGuidance()));
        $this->assertSame(['wp_slim_stats', 'wp_slim_stats_archive'], $this->tablesIn($this->widths()->getManualRepairGuidance()));

        $this->tables['slim_stats_archive']['columns']['ua_id'] = 'binary(8)';
        $this->assertTrue($this->browser()->shouldRun(), 'both columns exist, so the backfill is now safe to offer');
        $this->assertSame([], $this->browser()->getManualRepairGuidance());
        $this->pendingRows = false;
        $this->assertFalse($this->browser()->shouldRun());
        // The browser repair says nothing about the widths: those stay listed until widened.
        $this->assertSame(['wp_slim_stats', 'wp_slim_stats_archive'], $this->tablesIn($this->widths()->getManualRepairGuidance()));

        foreach (self::LEGACY as $name) {
            $this->tables['slim_stats']['columns'][$name] = 'varchar(256)';
            $this->tables['slim_stats_archive']['columns'][$name] = 'varchar(256)';
        }
        $this->assertSame([], $this->widths()->getManualRepairGuidance());
        $this->assertSame([], $this->writes);
    }

    public function test_online_capable_tables_are_still_offered(): void
    {
        $this->tables['slim_stats']['engine'] = 'InnoDB';
        $this->assertFalse($this->browser()->shouldRun(), 'a MyISAM archive still blocks the online path');
        $this->tables['slim_stats_archive']['columns']['ua_id'] = 'binary(8)';
        $this->assertTrue($this->browser()->shouldRun(), 'only the InnoDB table is missing the column');
        unset($this->tables['slim_stats_archive']['columns']['ua_id']);
        $this->tables['slim_stats_archive']['engine'] = 'InnoDB';
        $this->assertTrue($this->browser()->shouldRun());
    }

    public function test_an_unreadable_engine_stays_offered(): void
    {
        $this->tables['slim_stats']['engine'] = $this->tables['slim_stats_archive']['engine'] = '';
        $this->assertTrue($this->browser()->shouldRun());
    }
}
