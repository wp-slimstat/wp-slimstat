<?php
declare(strict_types=1);
namespace WpSlimstat\Tests\Unit\StorageOptimization;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use SlimStat\StorageOptimization\Journal;
use SlimStat\StorageOptimization\MigrationDriver;
use SlimStat\StorageOptimization\MigrationEngine;
use SlimStat\StorageOptimization\MySqlPrimitives;

foreach (['ConnectionBound','MigrationState','Journal','MigrationDriver','MigrationEngine','MySqlPrimitives'] as $file) {
    require_once dirname(__DIR__,3) . '/src/StorageOptimization/' . $file . '.php';
}
final class MemoryJournal implements Journal
{
    public $state=[];
    public $held=false;
    public function lock(): void { if ($this->held) { throw new RuntimeException('busy'); } $this->held=true; }
    public function unlock(): void { $this->held=false; }
    public function read(): array { return $this->state; }
    public function write(array $state): void { if (!$this->held) { throw new RuntimeException('unlocked'); } $this->state=$state; }
}
final class TestDriver implements MigrationDriver
{
    public $ready=true;
    public $fail=false;
    public $recovery=[];
    public $calls=[];
    public function preflight(array $evidence): array { return ['ready'=>$this->ready,'reasons'=>['not qualified']]; }
    public function step(string $operation,array $checkpoint,int $rowLimit): array {
        $this->calls[]=$operation;
        if ($this->fail) { throw new RuntimeException('injected interruption'); }
        return ['done'=>true,'checkpoint'=>['finished'=>$operation]];
    }
    public function recover(array $state): array { return $this->recovery; }
}
final class MigrationEngineTest extends TestCase
{
    private function fixture(): array {
        $d=new TestDriver(); $j=new MemoryJournal();
        return [new MigrationEngine($d,$j,static function (): int { return 1000; }),$d,$j];
    }
    public function testExplicitStartAndRefusalHaveNoDriverMutation(): void {
        [$e,$d,$j]=$this->fixture();
        self::assertSame([],$e->status()); self::assertSame([],$e->continue());
        $d->ready=false;
        try { $e->start(['rollback_days'=>7]); self::fail('accepted'); } catch (RuntimeException $x) { self::assertStringContainsString('Preflight refused',$x->getMessage()); }
        self::assertSame([],$j->state); self::assertSame([],$d->calls); self::assertFalse($j->held);
    }
    public function testPauseCancelAndManualContinuation(): void {
        [$e,$d]=$this->fixture(); $e->start(['rollback_days'=>7]);
        self::assertSame('copying',$e->continue()['phase']);
        self::assertSame('paused',$e->pause()['phase']);
        $e->continue(); self::assertSame(['prepare'],$d->calls);
        self::assertSame('copying',$e->resume()['phase']);
        self::assertSame('cancelling',$e->cancel()['phase']);
        self::assertSame('cancelled',$e->continue()['phase']);
        self::assertSame(['prepare','cancel'],$d->calls);
        self::assertSame('preparing',$e->start(['rollback_days'=>7])['phase']);
    }
    public function testInterruptedDdlNeedsPhysicalRecovery(): void {
        [$e,$d,$j]=$this->fixture(); $e->start(['rollback_days'=>7]); $d->fail=true;
        try { $e->continue(); self::fail('missing failure'); } catch (RuntimeException $x) {}
        self::assertSame('prepare',$j->state['intent']); self::assertFalse($j->held);
        try { $e->cancel(); self::fail('cancelled ambiguous DDL'); } catch (RuntimeException $x) {}
        $d->recovery=['phase'=>'copying','checkpoint'=>['physical'=>'verified']];
        self::assertNull($e->repair()['intent']);
        $d->fail=false; self::assertSame('verifying',$e->continue()['phase']);
    }
    public function testFailedCutoverMustReverifyOriginalGroup(): void {
        [$e,$d,$j]=$this->fixture(); $e->start(['rollback_days'=>7]);
        for ($i=0;$i<3;++$i) { $e->continue(); }
        $d->fail=true;
        try { $e->continue(); self::fail('missing cutover interruption'); } catch (RuntimeException $expected) {}
        $d->recovery=['phase'=>'verifying','checkpoint'=>[]];
        self::assertSame('verifying',$e->repair()['phase']);
        self::assertNull($e->status()['intent']);
        self::assertArrayNotHasKey('rollback_until',$e->status());
        self::assertSame('cancelling',$e->cancel()['phase']);
    }
    public function testAmbiguousRepairPreservesIntent(): void {
        [$e,$d,$j]=$this->fixture(); $e->start(['rollback_days'=>7]); $d->fail=true;
        try { $e->continue(); } catch (RuntimeException $x) {}
        $d->recovery=['phase'=>'active','checkpoint'=>[]];
        try { $e->repair(); self::fail('skipped physical verification'); } catch (RuntimeException $x) {}
        self::assertSame('prepare',$j->state['intent']);
    }
    public function testRollbackIncludesDriverVerificationAndPeriod(): void {
        [$e,$d,$j]=$this->fixture(); $e->start(['rollback_days'=>7]);
        for ($i=0;$i<4;++$i) { $e->continue(); }
        self::assertSame('active',$e->status()['phase']); self::assertSame(605800,$e->status()['rollback_until']);
        try { $e->cleanup(); self::fail('premature cleanup'); } catch (RuntimeException $x) {}
        self::assertSame('rolling_back',$e->rollback()['phase']);
        self::assertSame('rolled_back',$e->continue()['phase']);
        self::assertSame(['prepare','copy','verify','cutover','rollback'],$d->calls);
        self::assertSame('cleaning',$e->cleanup()['phase']);
        self::assertSame('complete',$e->continue()['phase']);
    }
    public function testCleanupOnlyAfterDeadlineAndExpiredRollbackRefuses(): void {
        [$e,$d,$j]=$this->fixture(); $e->start(['rollback_days'=>1]);
        for ($i=0;$i<4;++$i) { $e->continue(); }
        $later=new MigrationEngine($d,$j,static function (): int { return 87400; });
        try { $later->rollback(); self::fail('expired rollback'); } catch (RuntimeException $x) {}
        self::assertSame('cleaning',$later->cleanup()['phase']);
        self::assertSame('complete',$later->continue()['phase']);
    }
    public function testCorruptStatesRefuseAllActions(): void {
        [$e,$d,$j]=$this->fixture(); $valid=$e->start(['rollback_days'=>7]);
        $mutations=[['phase'=>'invented'],['batch'=>0],['batch'=>'100'],['intent'=>'cleanup'],['phase'=>'active'],['phase'=>'paused','resume_phase'=>'cleaning'],['checkpoint'=>'bad'],['rollback_until'=>'tomorrow']];
        foreach ($mutations as $mutation) {
            $j->state=array_replace($valid,$mutation);
            foreach (['status','continue','cancel','cleanup','repair'] as $method) {
                try { $e->$method(); self::fail('Corrupt state accepted by '.$method); }
                catch (RuntimeException $expected) { self::assertNotEmpty($expected->getMessage()); }
            }
        }
        self::assertSame([],$d->calls);
    }
    public function testAdaptiveBatchIsBounded(): void {
        self::assertSame(50,MigrationEngine::nextBatch(100,0.5));
        self::assertSame(125,MigrationEngine::nextBatch(100,0.01));
        self::assertSame(1,MigrationEngine::nextBatch(1,10));
        self::assertSame(1000,MigrationEngine::nextBatch(1000,0));
    }
    public function testCapacityAndBackupEvidenceFailClosed(): void {
        self::assertNotEmpty(MySqlPrimitives::validateEvidence([],'db',1024,1000,'server-1'));
        $e=['capacity'=>['database'=>'db','server_id'=>'server-1','checked_at'=>900,'available_bytes'=>2048], 'backup'=>['database'=>'db','server_id'=>'server-1','checked_at'=>900,'restore_verified'=>true,'reference'=>'test-restore']];
        self::assertSame([],MySqlPrimitives::validateEvidence($e,'db',1024,1000,'server-1'));
        self::assertNotEmpty(MySqlPrimitives::validateEvidence($e,'other',1024,1000,'server-1'));
        self::assertNotEmpty(MySqlPrimitives::validateEvidence($e,'db',4096,1000,'server-1'));
        self::assertNotEmpty(MySqlPrimitives::validateEvidence($e,'db',1024,2000,'server-1'));
    }
}
