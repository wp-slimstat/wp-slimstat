<?php
declare(strict_types=1);

namespace WpSlimstat\Tests\Unit\Migration;

use Brain\Monkey\Functions;
use Mockery;
use SlimStat\Migration\Admin\MigrationAdmin;
use SlimStat\Migration\Migrations\AddAcquisitionColumns;
use SlimStat\Migration\MigrationManager;
use SlimStat\Schema\Schema;
use SlimStat\Tracker\Acquisition;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

/**
 * A 4.8.8.1 site whose tables were created on a MyISAM server (upgrade row H12).
 *
 * Two failures, both on the way to the current schema: the first admin request after the update
 * copied wp_slim_stats once per missing index under a write lock, and the REQUIRED Migration
 * steps were refused on every click with nothing on the page saying how to finish. SlimStat never
 * copies or converts a table on its own, so the way out is SQL the host can review.
 */
class RequiredMyisamRecoveryTest extends WpSlimstatTestCase
{
    /** @var array<string,array{engine:string,columns:string[],indexes:string[]}> */
    private $tables;
    /** @var string[] */
    private $writes = [];

    protected function setUp(): void
    {
        parent::setUp();
        Functions\when('__')->returnArg(1);
        $new          = array_merge(Acquisition::COLUMNS, ['vid_hash', 'ua_id']);
        $this->writes = [];
        $this->tables = [];
        foreach (['slim_stats', 'slim_stats_archive', 'slim_events', 'slim_events_archive'] as $suffix) {
            $this->tables[$suffix] = [
                'engine'  => 'MyISAM',
                'columns' => array_values(array_diff(array_keys(Schema::columns($suffix)), $new)),
                'indexes' => [],
            ];
        }
    }

    private function db(): \wpdb
    {
        $db = Mockery::mock(\wpdb::class);
        $db->prefix     = 'wp_';
        $db->last_error = '';
        $suffix = static function (string $sql): string {
            preg_match('/wp_(slim_[a-z_]+)/', $sql, $m);
            return $m[1] ?? '';
        };
        $db->shouldReceive('suppress_errors')->andReturn(false);
        $db->shouldReceive('esc_like')->andReturnUsing(static fn ($value) => $value);
        $db->shouldReceive('prepare')->andReturnUsing(static fn ($sql, ...$args) => vsprintf(str_replace('%s', "'%s'", $sql), $args));
        $db->shouldReceive('get_col')->andReturnUsing(fn ($sql) => false !== strpos($sql, '%')
            ? array_merge(array_map(static fn ($s) => 'wp_' . $s, array_keys($this->tables)), ['wp_slim_user_agents', 'wp_slim_meta'])
            : [$suffix($sql) ? 'wp_' . $suffix($sql) : '']);
        $db->shouldReceive('get_var')->andReturnUsing(static fn ($sql) => $suffix($sql) ? 'wp_' . $suffix($sql) : null);
        $db->shouldReceive('get_row')->andReturnUsing(function ($sql) use ($suffix) {
            $engine = $this->tables[$suffix($sql)]['engine'] ?? 'InnoDB';
            return '' === $engine ? null : ['Engine' => $engine];
        });
        $db->shouldReceive('get_results')->andReturnUsing(function ($sql) use ($suffix) {
            $name    = $suffix($sql);
            $columns = $this->tables[$name]['columns'] ?? array_keys(Schema::columns($name));
            if (0 === strpos($sql, 'SHOW COLUMNS')) {
                return array_map(static fn ($c) => ['Field' => $c, 'Type' => strtolower(explode(' ', Schema::columns($name)[$c])[0])], $columns);
            }
            $rows = [];
            foreach ($this->tables[$name]['indexes'] ?? array_keys(Schema::indexes($name)) as $index) {
                foreach (explode(',', Schema::indexes($name)[$index]) as $i => $part) {
                    preg_match('/^([a-z0-9_]+)(?:\(([0-9]+)\))?$/i', trim($part), $m);
                    $rows[] = ['Key_name' => Schema::resolve($index, 'wp_'), 'Seq_in_index' => $i + 1, 'Column_name' => $m[1],
                        'Sub_part' => $m[2] ?? null, 'Non_unique' => 1, 'Index_type' => 'BTREE', 'Collation' => 'A'];
                }
            }
            return $rows;
        });
        $db->shouldReceive('query')->andReturnUsing(function ($sql) {
            $this->writes[] = $sql;
            return 0;
        });
        return $db;
    }

    private function guidance(): array
    {
        return array_column((new MigrationManager([]))->getRequiredRepairGuidance($this->db(), 'wp_'), 'sql', 'table');
    }

    /** What the host's SQL does: every named column and index now exists. */
    private function applyAsHost(array $guidance): void
    {
        foreach ($guidance as $table => $sql) {
            $suffix = substr($table, 3);
            preg_match_all('/ADD COLUMN `?([a-z_0-9]+)`?/', $sql, $columns);
            preg_match_all('/ADD INDEX `?([a-z_0-9]+)`?/', $sql, $indexes);
            $this->tables[$suffix]['columns'] = array_merge($this->tables[$suffix]['columns'], $columns[1]);
            foreach (array_keys(Schema::indexes($suffix)) as $index) {
                if (in_array(Schema::resolve($index, 'wp_'), $indexes[1], true)) {
                    $this->tables[$suffix]['indexes'][] = $index;
                }
            }
        }
    }

    public function test_the_update_builds_no_index_on_a_table_that_can_only_copy(): void
    {
        $report = Schema::ensure($this->db(), 'wp_', static fn () => 'utf8mb4_unicode_ci');
        $this->assertSame([], $this->writes, 'CREATE INDEX on MyISAM copies the table under a write lock');
        $this->assertSame([], $report['failed'], 'a deferred index must not keep the update from finishing');
        $this->assertContains('idx_country_dt', $report['indexes_deferred_to_migration']);
    }

    public function test_innodb_and_unreadable_engines_still_get_their_indexes(): void
    {
        foreach (['InnoDB', ''] as $engine) {
            $this->writes = [];
            foreach (array_keys($this->tables) as $suffix) {
                $this->tables[$suffix]['engine'] = $engine;
            }
            Schema::ensure($this->db(), 'wp_', static fn () => 'utf8mb4_unicode_ci');
            $this->assertNotEmpty(preg_grep('/^CREATE INDEX idx_country_dt ON wp_slim_stats /', $this->writes), "engine '{$engine}'");
            $this->assertSame([], $this->guidance(), "engine '{$engine}' needs no manual SQL");
        }
    }

    public function test_the_page_offers_one_statement_per_table_that_completes_the_required_schema(): void
    {
        $guidance = $this->guidance();
        $this->assertSame(['wp_slim_stats', 'wp_slim_stats_archive', 'wp_slim_events', 'wp_slim_events_archive'], array_keys($guidance));
        foreach (array_merge(Acquisition::COLUMNS, ['vid_hash']) as $column) {
            $this->assertMatchesRegularExpression("/ADD COLUMN `?{$column}`? /", $guidance['wp_slim_stats']);
            $this->assertMatchesRegularExpression("/ADD COLUMN `?{$column}`? /", $guidance['wp_slim_stats_archive']);
        }
        foreach (['idx_goal_queries', 'idx_funnel_queries', 'idx_vid_hash_dt', 'idx_country_dt'] as $index) {
            $this->assertStringContainsString("ADD INDEX {$index} (", $guidance['wp_slim_stats']);
        }
        $this->assertStringContainsString('ADD INDEX idx_events_notes_dt (', $guidance['wp_slim_events']);
        foreach ($guidance as $sql) {
            $this->assertSame(1, substr_count($sql, 'ALTER TABLE'), 'one rebuild per table');
            $this->assertStringEndsWith(', ALGORITHM=COPY;', $sql);
            $this->assertStringNotContainsString('ENGINE', $sql);
            $this->assertStringNotContainsString('ua_id', $sql, 'the optional browser step has its own guidance');
        }
        $this->assertSame([], $this->writes, 'guidance is text, never executed');

        $this->applyAsHost($guidance);
        $this->assertSame([], $this->guidance(), 'the section disappears once the SQL has run');
    }

    public function test_a_refused_required_step_points_at_the_recovery_section(): void
    {
        foreach (['MyISAM' => 'cannot run online', 'InnoDB' => 'did not complete'] as $engine => $expected) {
            foreach (array_keys($this->tables) as $suffix) {
                $this->tables[$suffix]['engine'] = $engine;
            }
            \wp_slimstat::$wpdb = $db = $this->db();
            $GLOBALS['wpdb']    = $db;
            $step = Mockery::mock(AddAcquisitionColumns::class);
            $step->shouldReceive('getId')->andReturn('add-acquisition-columns');
            $step->shouldReceive('getName')->andReturn('step');
            $step->shouldReceive('shouldRun')->andReturn(true);
            $step->shouldReceive('isOptional')->andReturn(false);
            $manager = Mockery::mock(MigrationManager::class)->makePartial();
            $manager->shouldReceive('runOne')->andReturn(false);
            $manager->shouldReceive('getRunRefusal')->andReturn('');
            $manager->shouldReceive('getMigrations')->andReturn([$step]);
            Functions\when('check_ajax_referer')->justReturn(true);
            Functions\when('current_user_can')->justReturn(true);
            Functions\when('wp_raise_memory_limit')->justReturn(true);
            Functions\when('sanitize_key')->returnArg(1);
            Functions\when('wp_unslash')->returnArg(1);
            Functions\when('apply_filters')->returnArg(2);
            Functions\when('wp_send_json_error')->alias(static function ($data): void {
                throw new \RuntimeException((string) $data['message']);
            });
            $_POST['migration'] = 'add-acquisition-columns';
            $message = '';
            try {
                (new MigrationAdmin($manager))->ajaxRunMigrations();
            } catch (\RuntimeException $e) {
                $message = $e->getMessage();
            }
            unset($_POST['migration']);
            $this->assertStringContainsString($expected, $message, $engine);
        }

        $root = dirname(__DIR__, 3);
        $this->assertStringContainsString('$this->manager->getRequiredRepairGuidance(', (string) file_get_contents($root . '/src/Migration/Admin/MigrationAdmin.php'));
        $this->assertStringContainsString('foreach ($manual_required_repairs as', (string) file_get_contents($root . '/src/view/migration-page.php'));
    }
}
