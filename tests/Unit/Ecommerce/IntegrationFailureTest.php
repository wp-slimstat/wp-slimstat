<?php
/**
 * B1 (release review 2026-10-13): a failed Ecommerce setup looped the admin back to the same
 * "Set up Ecommerce" button with no reason. These pin the three parts of the fix: the reason is
 * kept, a refused online index build gets one bare retry (Schema::alterOnline(), which setup
 * now builds through), and a MyISAM analytics table is named before the foreign key is attempted.
 *
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace WpSlimstat\Tests\Unit\Ecommerce;

use Brain\Monkey\Functions;
use SlimStat\Ecommerce\Integration;
use SlimStat\Schema\Schema;
use SlimStat\StorageOptimization\SiteStorage;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

class IntegrationFailureTest extends WpSlimstatTestCase
{
    /** @var array<string,mixed> */
    private $saved = [];

    protected function setUp(): void
    {
        parent::setUp();
        Functions\stubTranslationFunctions();
        $this->stubCommonWpFunctions();
        $saved = &$this->saved;
        // get_option() is a real stub (tests/Unit/Tracker/stubs.php), seeded through this store.
        $GLOBALS['slimstat_test_options'][Integration::STATE] = ['version' => 1, 'error' => false];
        Functions\when('update_option')->alias(static function ($name, $value) use (&$saved) {
            $saved[$name] = $value;
            return true;
        });
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['slimstat_test_options'][Integration::STATE], $GLOBALS['slimstat_test_options'][SiteStorage::OPTION]);
        \wp_slimstat::$wpdb = null;
        parent::tearDown();
    }

    private static function call(string $method, ...$args)
    {
        $ref = new \ReflectionMethod(Integration::class, $method);
        $ref->setAccessible(true);
        return $ref->invoke(null, ...$args);
    }

    public function test_setup_failure_keeps_the_reason(): void
    {
        self::call('failure', new \RuntimeException('The Ecommerce reporting table could not be created.'));

        self::assertTrue($this->saved[Integration::STATE]['error']);
        self::assertSame('The Ecommerce reporting table could not be created.', $this->saved[Integration::STATE]['error_message']);
    }

    public function test_an_unexpected_error_is_not_shown_verbatim(): void
    {
        self::call('failure', new \TypeError('/var/www/secret/path.php:12'));

        self::assertStringNotContainsString('/var/www', $this->saved[Integration::STATE]['error_message']);
        self::assertStringContainsString('stopped unexpectedly', $this->saved[Integration::STATE]['error_message']);
    }

    public function test_background_failures_leave_the_setup_reason_alone(): void
    {
        self::call('failure');

        self::assertTrue($this->saved[Integration::STATE]['error']);
        self::assertArrayNotHasKey('error_message', $this->saved[Integration::STATE]);
    }

    public function test_a_refused_online_build_is_retried_once_without_the_hint(): void
    {
        $db = \Mockery::mock(\wpdb::class);
        $db->last_error = '';
        $db->shouldReceive('get_var')->with('SELECT @@SESSION.lock_wait_timeout')->andReturn('600');
        $db->shouldReceive('query')->with('SET SESSION lock_wait_timeout = 5')->once()->andReturn(0);
        $db->shouldReceive('query')->with('SET SESSION lock_wait_timeout = 600')->once()->andReturn(0);
        $db->shouldReceive('query')->once()->with('ALTER TABLE t ADD INDEX x (a), ALGORITHM=INPLACE, LOCK=NONE')->andReturn(false);
        $db->shouldReceive('query')->once()->with('ALTER TABLE t ADD INDEX x (a)')->andReturn(0);

        self::assertNotFalse(Schema::alterOnline($db, 'ALTER TABLE t ADD INDEX x (a)'));
    }

    public function test_an_accepted_online_build_is_not_repeated(): void
    {
        $db = \Mockery::mock(\wpdb::class);
        $db->last_error = '';
        $db->shouldReceive('get_var')->with('SELECT @@SESSION.lock_wait_timeout')->andReturn('600');
        $db->shouldReceive('query')->with('SET SESSION lock_wait_timeout = 5')->once()->andReturn(0);
        $db->shouldReceive('query')->with('SET SESSION lock_wait_timeout = 600')->once()->andReturn(0);
        $db->shouldReceive('query')->once()->with('ALTER TABLE t ADD INDEX x (a), ALGORITHM=INPLACE, LOCK=NONE')->andReturn(0);

        self::assertNotFalse(Schema::alterOnline($db, 'ALTER TABLE t ADD INDEX x (a)'));
    }

    public function test_both_attempts_failing_reports_failure(): void
    {
        $db = \Mockery::mock(\wpdb::class);
        $db->last_error = '';
        $db->shouldReceive('get_var')->with('SELECT @@SESSION.lock_wait_timeout')->andReturn('600');
        $db->shouldReceive('query')->with('SET SESSION lock_wait_timeout = 5')->once()->andReturn(0);
        $db->shouldReceive('query')->with('SET SESSION lock_wait_timeout = 600')->once()->andReturn(0);
        $db->shouldReceive('query')->with(\Mockery::pattern('/^ALTER TABLE /'))->twice()->andReturn(false);

        self::assertFalse(Schema::alterOnline($db, 'ALTER TABLE t ADD INDEX x (a)'));
    }

    /** @return \Mockery\MockInterface */
    private function engineDb(?array $status)
    {
        $db = \Mockery::mock(\wpdb::class);
        $db->shouldReceive('esc_like')->andReturnUsing(static fn($v) => addcslashes($v, '_%\\'));
        $db->shouldReceive('prepare')->with('SHOW TABLE STATUS LIKE %s', 'wp\_slim\_stats')->andReturn('probe');
        // The probe runs before setupAction() redirects, so a printed DB error would block the redirect.
        $db->shouldReceive('suppress_errors')->once()->with(true)->ordered()->andReturn(false);
        $db->shouldReceive('get_row')->once()->with('probe', ARRAY_A)->ordered()->andReturn($status);
        $db->shouldReceive('suppress_errors')->once()->with(false)->ordered();
        $db->shouldNotReceive('query');
        return $db;
    }

    public function test_a_myisam_analytics_table_is_named_before_any_ddl(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('MyISAM');

        self::call('requireInnoDb', $this->engineDb(['Name' => 'wp_slim_stats', 'Engine' => 'MyISAM']), 'wp_slim_stats');
    }

    public function test_innodb_or_an_unreadable_status_does_not_block_setup(): void
    {
        self::call('requireInnoDb', $this->engineDb(['Name' => 'wp_slim_stats', 'Engine' => 'InnoDB']), 'wp_slim_stats');
        self::call('requireInnoDb', $this->engineDb(null), 'wp_slim_stats');
        $this->addToAssertionCount(1);
    }

    /**
     * A new order table or column would stop an open storage change. A rebuild of a complete table
     * adds neither, so it stays possible for the 90 days that a change can be open.
     *
     * @dataProvider orderTables
     */
    public function test_an_open_storage_change_stops_only_a_changed_layout(array $columns, bool $refused): void
    {
        $db = \Mockery::mock(\wpdb::class);
        $db->prefix = 'wp_';
        $db->users = 'wp_users';
        $db->last_error = '';
        $db->shouldReceive('suppress_errors')->andReturn(false);
        $db->shouldReceive('esc_like', 'prepare')->andReturnArg(0);
        $db->shouldReceive('get_row')->andReturn(['Engine' => 'InnoDB']);
        $db->shouldReceive('get_var')->andReturn('utf8mb4_unicode_ci');
        $db->shouldReceive('get_col')->andReturn([]);
        $db->shouldReceive('get_results')->andReturn(array_map(static fn($name) => ['Field' => $name, 'Type' => 'x'], $columns));
        // The first statement a permitted setup runs; refusing it ends the test there.
        $db->shouldReceive('query')->times($refused ? 0 : 1)->andReturn(false);
        $GLOBALS['wpdb'] = $db;
        \wp_slimstat::$wpdb = $db;
        $GLOBALS['slimstat_test_options'][SiteStorage::OPTION] = ['phase' => 'active'];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($refused ? 'Storage Optimization' : 'could not be created');
        $token = '1';
        $build = new \ReflectionMethod(Integration::class, 'build');
        $build->setAccessible(true);
        $build->invokeArgs(null, [&$token]);
    }

    public static function orderTables(): array
    {
        $all = array_keys(Schema::columns('slim_ecommerce'));
        return [
            'first setup'      => [[], true],
            'column to add'    => [array_slice($all, 0, -1), true],
            'nothing to change' => [$all, false],
        ];
    }
}
