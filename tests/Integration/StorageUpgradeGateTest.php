<?php
/** @license GPL-2.0-or-later */
declare(strict_types=1);
namespace WpSlimstat\Tests\Integration;

use RuntimeException;
use SlimStat\Migration\MigrationService;
use SlimStat\StorageOptimization\Journal;
use SlimStat\StorageOptimization\MigrationDriver;
use SlimStat\StorageOptimization\MigrationEngine;
use SlimStat\StorageOptimization\SiteStorage;

/**
 * Right after a plugin update, before SlimStat has run its own update, the stored
 * version is older than the code. Storage Optimization must wait for that update.
 * The Migration screen's waiting steps are covered by storage-optimization-admin-test.php.
 */
final class StorageUpgradeGateTest extends IntegrationTestCase
{
    /** @var object */
    private $journal;

    protected function setUp(): void
    {
        parent::setUp();
        \Closure::bind(static function (): void { self::$manager = null; }, null, MigrationService::class)(); // No Migration screen steps: only the version decides.
        $db = \Mockery::mock(\wpdb::class);
        $db->dbhost = 'db.example.test';
        $db->shouldReceive('__get')->with('dbhost')->andReturn('db.example.test'); // As core wpdb::__get().
        $db->shouldReceive('parse_db_host')->andReturn(['db.example.test', null, null, false]);
        \wp_slimstat::$wpdb = null;
        $GLOBALS['wpdb'] = $db;
    }

    private function storage(): SiteStorage
    {
        $this->journal = new class implements Journal {
            public $writes = 0;
            public function lock(): void {}
            public function unlock(): void {}
            public function read(): array { return []; }
            public function write(array $state): void { ++$this->writes; }
        };
        $driver = new class implements MigrationDriver {
            public function preflight(array $evidence): array { return ['ready' => true, 'reasons' => []]; }
            public function step(string $operation, array $checkpoint, int $rowLimit): array { throw new RuntimeException('no step may run'); }
            public function recover(array $state): array { return $state; }
        };
        return new SiteStorage(new MigrationEngine($driver, $this->journal));
    }

    /** @return iterable<string, array{string}> */
    public static function olderVersions(): iterable
    {
        yield 'from 5.4.9' => ['5.4.9'];
        yield 'from 6.0.0' => ['6.0.0'];
        yield 'never recorded' => [''];
    }

    /** @dataProvider olderVersions */
    public function testUpdateNotYetRunBlocksCheckAndStart(string $stored): void
    {
        \wp_slimstat::$settings['version'] = $stored;
        $check = $this->storage()->check(['backup_confirmed' => true]);
        $this->assertFalse($check['ready']);
        $this->assertContains('updates', $check['reasons']);
        try {
            $this->storage()->start(['backup_confirmed' => true]);
            $this->fail('start() must refuse while SlimStat\'s own update is waiting');
        } catch (RuntimeException $error) {
            $this->assertSame('Database updates must run first.', $error->getMessage());
        }
        $this->assertSame(0, $this->journal->writes, 'a refused start writes nothing');
    }

    public function testCurrentVersionDoesNotBlock(): void
    {
        \wp_slimstat::$settings['version'] = SLIMSTAT_ANALYTICS_VERSION;
        $check = $this->storage()->check(['backup_confirmed' => true]);
        $this->assertTrue($check['ready']);
        $this->assertNotContains('updates', $check['reasons']);
    }
}
