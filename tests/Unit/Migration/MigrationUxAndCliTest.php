<?php
declare(strict_types=1);

namespace WpSlimstat\Tests\Unit\Migration;

use Brain\Monkey\Functions;
use Mockery;
use SlimStat\Migration\AbstractMigration;
use SlimStat\Migration\Cli\MigrateCommand;
use SlimStat\Migration\MigrationManager;
use SlimStat\Migration\Migrations\AddUserAgentDimension;
use SlimStat\Migration\Migrations\ConvertTablesToUtf8mb4;
use SlimStat\Migration\Migrations\CreateCountryDtIndex;
use SlimStat\Migration\Migrations\CreateDtBrowserIndex;
use SlimStat\Migration\Migrations\CreateEventsArchiveIdIndex;
use SlimStat\Migration\Migrations\CreateHeatmapListCoveringIndex;
use SlimStat\Migration\Migrations\CreateHeatmapPageDtIndex;
use SlimStat\Migration\Migrations\OptimizeStatsIndexes;
use SlimStat\Migration\Migrations\RepairLegacyColumnWidths;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

class MigrationUxAndCliTest extends WpSlimstatTestCase
{
    /** @var mixed */
    private $originalWpdb;

    /** @var mixed */
    private $originalSlimstatWpdb;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['slimstat_test_options'] = [];
        $this->originalWpdb               = $GLOBALS['wpdb'] ?? null;
        $this->originalSlimstatWpdb       = \wp_slimstat::$wpdb;

        Functions\stubs([
            '__'               => static fn($t) => $t,
            '_n'               => static fn($s, $p, $n) => 1 === $n ? $s : $p,
            'sanitize_key'     => static fn($s) => strtolower((string) preg_replace('/[^a-zA-Z0-9_\-]/', '', (string) $s)),
            'get_transient'    => static fn() => false,
            'set_transient'    => static fn() => true,
            'delete_transient' => static fn() => true,
            'update_option'    => static function ($k, $v) {
                $GLOBALS['slimstat_test_options'][$k] = $v;
                return true;
            },
            'wp_cache_delete'  => static fn() => true,
            'wp_cache_set'     => static fn() => true,
            'has_filter'       => static fn() => false,
        ]);
    }

    protected function tearDown(): void
    {
        $GLOBALS['slimstat_test_options'] = [];
        \wp_slimstat::$wpdb               = $this->originalSlimstatWpdb;
        if (null === $this->originalWpdb) {
            unset($GLOBALS['wpdb']);
        } else {
            $GLOBALS['wpdb'] = $this->originalWpdb;
        }
        parent::tearDown();
    }

    private function lockableDb(): \wpdb
    {
        $db                    = Mockery::mock(\wpdb::class);
        $db->prefix            = 'wp_';
        $db->dbname            = 'wordpress';
        $db->options           = 'wp_options';
        $db->last_error        = '';
        $db->reconnect_retries = 5;
        $db->shouldReceive('__get')->andReturnUsing(static fn($name) => 'dbname' === $name ? 'wordpress' : 5);
        $db->shouldReceive('__set')->andReturnNull();
        $db->shouldReceive('suppress_errors')->andReturn(false);
        $db->shouldReceive('esc_like')->andReturnUsing(static fn($s) => $s);
        $db->shouldReceive('prepare')->andReturnUsing(static fn($sql) => $sql);
        $db->shouldReceive('query')->andReturn(1);
        $db->shouldReceive('get_results')->andReturn([]);
        $db->shouldReceive('get_col')->andReturn([]);
        $db->shouldReceive('get_var')->andReturnUsing(static function ($sql) {
            return preg_match('/(?:GET_LOCK|IS_USED_LOCK|RELEASE_LOCK)/', (string) $sql) ? '1' : null;
        });
        return $db;
    }

    public function test_online_safe_classification_separates_zero_downtime_indexes_from_table_rebuilds(): void
    {
        $db = $this->lockableDb();

        $onlineSafe = [
            new CreateCountryDtIndex($db),
            new CreateDtBrowserIndex($db),
            new CreateHeatmapPageDtIndex($db),
            new CreateHeatmapListCoveringIndex($db),
            new CreateEventsArchiveIdIndex($db),
            new OptimizeStatsIndexes($db),
        ];
        foreach ($onlineSafe as $m) {
            $this->assertTrue($m->isOptional(), $m->getId() . ' must be optional');
            $this->assertTrue($m->isOnlineSafe(), $m->getId() . ' must be classified online-safe');
            $this->assertNotSame('', trim($m->getSummary()), $m->getId() . ' must provide plain-English summary');
            $this->assertNotSame('', trim($m->getDescription()), $m->getId() . ' must provide clear description');
        }

        $heavyRebuilds = [
            new ConvertTablesToUtf8mb4($db),
            new AddUserAgentDimension($db),
            new RepairLegacyColumnWidths($db),
        ];
        foreach ($heavyRebuilds as $m) {
            $this->assertTrue($m->isOptional(), $m->getId() . ' must be optional');
            $this->assertFalse($m->isOnlineSafe(), $m->getId() . ' rebuilds tables and must stay under Advanced maintenance');
        }
    }

    public function test_online_ddl_failures_capture_actionable_lock_timeout_and_myisam_messages(): void
    {
        $makeDb = static function (string $errorText): \wpdb {
            $db             = Mockery::mock(\wpdb::class);
            $db->prefix     = 'wp_';
            $db->last_error = '';
            $db->shouldReceive('suppress_errors')->andReturn(false);
            $db->shouldReceive('get_var')->andReturn('30');
            $db->shouldReceive('get_row')->andReturn(['metadata_wait' => 30, 'row_wait' => 50]);
            $db->shouldReceive('get_results')->andReturn([]);
            $db->shouldReceive('query')->andReturnUsing(static function ($sql) use ($db, $errorText) {
                if (false !== stripos((string) $sql, 'SET SESSION')) {
                    return 0;
                }
                $db->last_error = $errorText;
                return false;
            });
            return $db;
        };

        $timeoutMig = new CreateCountryDtIndex($makeDb('Lock wait timeout exceeded; try restarting transaction'));
        $this->assertFalse($timeoutMig->run());
        $this->assertStringContainsString('lock timeout', strtolower($timeoutMig->getFailureMessage()));
        $this->assertStringContainsString('retry', strtolower($timeoutMig->getFailureMessage()));

        $myisamMig = new CreateDtBrowserIndex($makeDb('ALGORITHM=INPLACE is not supported for this operation. Try ALGORITHM=COPY.'));
        $this->assertFalse($myisamMig->run());
        $this->assertStringContainsString('InnoDB', $myisamMig->getFailureMessage());
    }

    public function test_index_swap_should_run_short_circuits_on_probe_unavailable(): void
    {
        $db             = Mockery::mock(\wpdb::class);
        $db->prefix     = 'wp_';
        $db->last_error = '';
        $showCalls      = 0;
        $db->shouldReceive('suppress_errors')->andReturn(false);
        $db->shouldReceive('get_results')->andReturnUsing(static function () use ($db, &$showCalls) {
            $showCalls++;
            $db->last_error = 'Lost connection to MySQL server';
            return [];
        });

        $mig = new CreateCountryDtIndex($db);
        $this->assertFalse($mig->shouldRun());
        $this->assertTrue($mig->probeUnavailable());
        $this->assertSame(1, $showCalls, 'must not issue a second SHOW INDEX when first probe already failed');
    }

    public function test_optimize_stats_indexes_description_lists_detected_redundant_indexes(): void
    {
        $db             = Mockery::mock(\wpdb::class);
        $db->prefix     = 'wp_';
        $db->last_error = '';
        $db->shouldReceive('suppress_errors')->andReturn(false);
        $db->shouldReceive('esc_like')->andReturnUsing(static fn($s) => $s);
        $db->shouldReceive('prepare')->andReturnUsing(static fn($sql) => $sql);
        $db->shouldReceive('get_col')->andReturn([]);
        $db->shouldReceive('get_results')->andReturnUsing(static function ($sql) {
            if (false !== strpos((string) $sql, 'slim_events')) {
                return [['Key_name' => 'PRIMARY'], ['Key_name' => 'wp_slim_stat_events_idx'], ['Key_name' => 'idx_events_notes_dt']];
            }
            return [['Key_name' => 'PRIMARY'], ['Key_name' => 'wp_stats_dt_visit_idx'], ['Key_name' => 'wp_slim_stats_dt_idx'], ['Key_name' => 'idx_funnel_queries']];
        });

        $mig = new OptimizeStatsIndexes($db);
        $this->assertStringContainsString('3 redundant', $mig->getSummary());
        $desc = $mig->getDescription();
        $this->assertStringContainsString('wp_slim_stats.wp_slim_stats_dt_idx', $desc);
        $this->assertStringContainsString('wp_slim_stats.idx_funnel_queries', $desc);
        $this->assertStringContainsString('wp_slim_events.idx_events_notes_dt', $desc);
    }

    public function test_cli_migrate_command_selects_scopes_and_executes_multi_pass_steps(): void
    {
        $db                 = $this->lockableDb();
        $GLOBALS['wpdb']    = $db;
        \wp_slimstat::$wpdb = $db;

        $req = new class($db) extends AbstractMigration {
            public $passes = 0;
            public function getId(): string { return 'req-step'; }
            public function getName(): string { return 'Required Step'; }
            public function getDescription(): string { return 'Required desc'; }
            public function shouldRun(): bool { return $this->passes < 2; }
            public function run(): bool { $this->passes++; return true; }
        };
        $online = new class($db) extends AbstractMigration {
            public $ran = false;
            public function getId(): string { return 'online-step'; }
            public function getName(): string { return 'Online Step'; }
            public function getDescription(): string { return 'Online desc'; }
            public function isOptional(): bool { return true; }
            public function isOnlineSafe(): bool { return true; }
            public function shouldRun(): bool { return !$this->ran; }
            public function run(): bool { $this->ran = true; return true; }
        };
        $heavy = new class($db) extends AbstractMigration {
            public $ran = false;
            public function getId(): string { return 'heavy-step'; }
            public function getName(): string { return 'Heavy Step'; }
            public function getDescription(): string { return 'Heavy desc'; }
            public function isOptional(): bool { return true; }
            public function shouldRun(): bool { return !$this->ran; }
            public function run(): bool { $this->ran = true; return true; }
        };

        $manager = new MigrationManager();
        $manager->register($req);
        $manager->register($online);
        $manager->register($heavy);

        // Status rows classify all three groups accurately.
        $rows = MigrateCommand::collectStatusRows($manager);
        $this->assertSame(['required', 'online-optional', 'advanced-optional'], array_column($rows, 'group'));
        $this->assertSame(['req-step', 'online-step', 'heavy-step'], array_column($rows, 'id'));

        // Default target selection = required only; --online = online-safe only; --optional = both optional groups.
        $this->assertSame(['req-step'], array_map(static fn($m) => $m->getId(), MigrateCommand::selectTargets($manager, [])));
        $this->assertSame(['online-step'], array_map(static fn($m) => $m->getId(), MigrateCommand::selectTargets($manager, ['online' => true])));
        $this->assertSame(['online-step', 'heavy-step'], array_map(static fn($m) => $m->getId(), MigrateCommand::selectTargets($manager, ['optional' => true])));
        $this->assertSame(['heavy-step'], array_map(static fn($m) => $m->getId(), MigrateCommand::selectTargets($manager, ['step' => 'heavy-step'])));
        $this->assertSame([], MigrateCommand::selectTargets($manager, ['step' => '!!!']), 'malformed --step must not silently fall through to required migrations');
        $this->assertSame([], MigrateCommand::selectTargets($manager, ['step' => '']), 'empty --step must not silently fall through to required migrations');

        // Execute multi-pass required step + online step cleanly.
        $logs   = [];
        $result = MigrateCommand::executeTargets($manager, [$req, $online], static function (string $m) use (&$logs): void {
            $logs[] = $m;
        });
        $this->assertTrue($result['ok']);
        $this->assertSame(2, $result['completed']);
        $this->assertSame(2, $req->passes, 'CLI runner must loop passes while shouldRun() stays true');
        $this->assertTrue($online->ran);
        $this->assertFalse($heavy->ran);
        $this->assertNotEmpty($logs);
    }

    public function test_cli_online_run_reprobes_optimize_stats_indexes_after_swap_drops_legacy_index(): void
    {
        $indexes = [
            'PRIMARY'            => [['Key_name' => 'PRIMARY', 'Seq_in_index' => 1, 'Column_name' => 'id', 'Non_unique' => 0, 'Sub_part' => null, 'Collation' => 'A', 'Index_type' => 'BTREE']],
            'idx_dt_country'     => [
                ['Key_name' => 'idx_dt_country', 'Seq_in_index' => 1, 'Column_name' => 'dt', 'Non_unique' => 1, 'Sub_part' => null, 'Collation' => 'A', 'Index_type' => 'BTREE'],
                ['Key_name' => 'idx_dt_country', 'Seq_in_index' => 2, 'Column_name' => 'country', 'Non_unique' => 1, 'Sub_part' => null, 'Collation' => 'A', 'Index_type' => 'BTREE'],
            ],
            'idx_country_dt'     => [
                ['Key_name' => 'idx_country_dt', 'Seq_in_index' => 1, 'Column_name' => 'country', 'Non_unique' => 1, 'Sub_part' => null, 'Collation' => 'A', 'Index_type' => 'BTREE'],
                ['Key_name' => 'idx_country_dt', 'Seq_in_index' => 2, 'Column_name' => 'dt', 'Non_unique' => 1, 'Sub_part' => null, 'Collation' => 'A', 'Index_type' => 'BTREE'],
            ],
            'idx_funnel_queries' => [
                ['Key_name' => 'idx_funnel_queries', 'Seq_in_index' => 1, 'Column_name' => 'dt', 'Non_unique' => 1, 'Sub_part' => null, 'Collation' => 'A', 'Index_type' => 'BTREE'],
            ],
        ];
        $dropped = [];

        $db                    = Mockery::mock(\wpdb::class);
        $db->prefix            = 'wp_';
        $db->dbname            = 'wordpress';
        $db->options           = 'wp_options';
        $db->last_error        = '';
        $db->reconnect_retries = 5;
        $db->shouldReceive('__get')->andReturnUsing(static fn($name) => 'dbname' === $name ? 'wordpress' : 5);
        $db->shouldReceive('__set')->andReturnNull();
        $db->shouldReceive('suppress_errors')->andReturn(false);
        $db->shouldReceive('esc_like')->andReturnUsing(static fn($s) => $s);
        $db->shouldReceive('prepare')->andReturnUsing(static fn($sql) => $sql);
        $db->shouldReceive('get_col')->andReturn([]);
        $db->shouldReceive('get_var')->andReturnUsing(static function ($sql) {
            if (preg_match('/(?:GET_LOCK|IS_USED_LOCK|RELEASE_LOCK)/', (string) $sql)) {
                return '1';
            }
            if (false !== stripos((string) $sql, 'lock_wait_timeout')) {
                return '30';
            }
            return null;
        });
        $db->shouldReceive('get_results')->andReturnUsing(static function ($sql) use (&$indexes) {
            if (false !== strpos((string) $sql, 'slim_stats')) {
                $rows = [];
                foreach ($indexes as $group) {
                    foreach ($group as $row) {
                        $rows[] = $row;
                    }
                }
                return $rows;
            }
            return [];
        });
        $db->shouldReceive('query')->andReturnUsing(static function ($sql) use ($db, &$indexes, &$dropped) {
            $sql = (string) $sql;
            if (0 === stripos($sql, 'SET SESSION')) {
                return 0;
            }
            if (preg_match('/DROP INDEX `([^`]+)`/i', $sql, $m)) {
                $key = $m[1];
                if (!isset($indexes[$key])) {
                    $db->last_error = "Can't DROP '{$key}'; check that column/key exists";
                    return false;
                }
                unset($indexes[$key]);
                $dropped[] = $key;
                return 0;
            }
            return 1;
        });

        $GLOBALS['wpdb']    = $db;
        \wp_slimstat::$wpdb = $db;

        $manager = new MigrationManager();
        $manager->register(new CreateCountryDtIndex($db, $db));
        $manager->register(new OptimizeStatsIndexes($db, $db));

        $targets = MigrateCommand::selectTargets($manager, ['online' => true]);
        $this->assertSame(['create-country-dt-index', 'optimize-stats-indexes'], array_map(static fn($m) => $m->getId(), $targets));

        $result = MigrateCommand::executeTargets($manager, $targets);
        $this->assertTrue($result['ok'], $result['error']);
        $this->assertSame(2, $result['completed']);
        $this->assertSame(['idx_country_dt', 'idx_funnel_queries'], $dropped);
        $this->assertArrayNotHasKey('idx_country_dt', $indexes);
        $this->assertArrayNotHasKey('idx_funnel_queries', $indexes);
    }

    public function test_events_archive_index_step_succeeds_cleanly_when_archive_table_is_absent(): void
    {
        $db             = Mockery::mock(\wpdb::class);
        $db->prefix     = 'wp_';
        $db->last_error = '';
        $db->shouldReceive('suppress_errors')->andReturn(false);
        $db->shouldReceive('esc_like')->andReturnUsing(static fn($s) => $s);
        $db->shouldReceive('prepare')->andReturnUsing(static fn($sql) => $sql);
        $db->shouldReceive('get_col')->andReturn([]);
        $db->shouldReceive('get_var')->andReturn(null);

        $mig = new CreateEventsArchiveIdIndex($db, $db);
        $this->assertFalse($mig->shouldRun());
        $this->assertFalse($mig->probeUnavailable());
        $this->assertTrue($mig->run(), 'explicit --step run must succeed cleanly when archive table does not exist');
        $this->assertFalse($mig->probeUnavailable());
    }

    public function test_events_archive_index_step_fails_closed_when_table_probe_errors(): void
    {
        $db             = Mockery::mock(\wpdb::class);
        $db->prefix     = 'wp_';
        $db->last_error = '';
        $db->shouldReceive('suppress_errors')->andReturn(false);
        $db->shouldReceive('prepare')->andReturnUsing(static fn($sql) => $sql);
        $db->shouldReceive('get_col')->andReturnUsing(static function () use ($db) {
            $db->last_error = 'Lost connection to MySQL server during query';
            return [];
        });

        $mig = new CreateEventsArchiveIdIndex($db, $db);
        $this->assertFalse($mig->shouldRun());
        $this->assertTrue($mig->probeUnavailable(), 'failed SHOW TABLES probe must mark probeUnavailable');
        $this->assertFalse($mig->run(), 'failed SHOW TABLES probe must fail closed instead of recording completion');
        $this->assertStringContainsString('Lost connection to MySQL server', $mig->getFailureMessage());
    }
}
