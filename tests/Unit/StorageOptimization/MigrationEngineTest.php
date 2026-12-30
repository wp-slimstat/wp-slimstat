<?php
declare(strict_types=1);
namespace WpSlimstat\Tests\Unit\StorageOptimization;

use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SlimStat\StorageOptimization\Journal;
use SlimStat\StorageOptimization\MigrationDriver;
use SlimStat\StorageOptimization\MigrationEngine;

foreach (['ConnectionBound','MigrationState','Journal','MigrationDriver','MigrationEngine'] as $file) {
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
    /** @var \Throwable|null */
    public $error=null;
    public $recovery=[];
    public $calls=[];
    public $limits=[];
    public $seen=[];
    public function preflight(array $evidence): array { return ['ready'=>$this->ready,'reasons'=>['not qualified']]; }
    public function step(string $operation,array $checkpoint,int $rowLimit): array {
        $this->calls[]=$operation; $this->limits[]=$rowLimit; $this->seen[]=$checkpoint;
        if ($this->error) { throw $this->error; }
        if ($this->fail) { throw new RuntimeException('injected interruption'); }
        return ['done'=>true,'checkpoint'=>['finished'=>$operation]];
    }
    public function recover(array $state): array { return $this->recovery ?: ['phase'=>$state['phase'],'checkpoint'=>$state['checkpoint']]; }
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
    /** The driver decides between trying the swap again and comparing everything again. */
    public function testFailedCutoverCanBeTriedAgainOrCancelled(): void {
        [$e,$d,$j]=$this->fixture(); $e->start(['rollback_days'=>7]);
        for ($i=0;$i<3;++$i) { $e->continue(); }
        $d->fail=true;
        try { $e->continue(); self::fail('missing cutover interruption'); } catch (RuntimeException $expected) {}
        $d->recovery=['phase'=>'copying','checkpoint'=>[]];
        try { $e->repair(); self::fail('accepted a phase the swap cannot be in'); } catch (RuntimeException $expected) {}
        $d->recovery=['phase'=>'cutting_over','checkpoint'=>[]];
        self::assertSame('cutting_over',$e->repair()['phase']);
        $d->error=new RuntimeException('capture',MigrationDriver::CHANGED);
        try { $e->continue(); self::fail('missing failure'); } catch (RuntimeException $expected) {}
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
    public function testTheOldCopyCanBeRestoredUntilSomeoneRemovesIt(): void {
        [$e,$d,$j]=$this->active(1);
        $later=new MigrationEngine($d,$j,static function (): int { return 87400; });
        self::assertSame('rolling_back',$later->rollback()['phase'],'the deadline only allows removal, it never takes the way back away');
        self::assertSame('active',$later->cancel()['phase'],'a rollback that has not switched can be stopped');
        self::assertSame('cleaning',$later->cleanup()['phase']);
        try { $later->rollback(); self::fail('rollback during removal'); } catch (RuntimeException $x) {}
        self::assertSame('complete',$later->continue()['phase']);
        self::assertSame('preparing',$later->start(['rollback_days'=>7,'standard'=>true])['phase']);
        self::assertSame(['standard'=>true],$later->status()['checkpoint']);
        self::assertArrayNotHasKey('rollback_until',$later->status());
    }
    public function testAutomaticWorkRecoversButGivesUpAfterFiveFailuresInARow(): void {
        [$e,$d]=$this->fixture(); $e->start(['rollback_days'=>7]); $e->advance();
        $d->fail=true;
        for ($i=1;$i<=5;++$i) {
            try { $e->advance(); self::fail('missing failure'); } catch (RuntimeException $x) {}
            self::assertSame($i,$e->status()['attempts']);
        }
        self::assertSame('interrupted',$e->status()['last_error']);
        self::assertSame([100,125,62,31,15,7],$d->limits,'each retry takes half the rows');
        self::assertSame(5,$e->advance()['attempts']);
        self::assertCount(6,$d->calls,'nothing runs any more until a person decides');
        $d->fail=false;
        self::assertSame(0,$e->repair()['attempts']); self::assertNull($e->status()['last_error']);
        self::assertSame('verifying',$e->advance()['phase']);
    }
    public function testASuccessStartsTheCountAgain(): void {
        [$e,$d]=$this->fixture(); $e->start(['rollback_days'=>7]); $d->fail=true;
        for ($i=0;$i<4;++$i) { try { $e->advance(); } catch (RuntimeException $x) {} }
        $d->fail=false; $e->advance();
        self::assertSame(0,$e->status()['attempts']); self::assertNull($e->status()['last_error']);
    }
    public function testAFullDiskGivesTheSpaceBackAndKeepsTheLiveTables(): void {
        foreach (['preparing'=>0,'copying'=>1,'verifying'=>2] as $phase=>$steps) {
            [$e,$d]=$this->fixture(); $e->start(['rollback_days'=>7]);
            for ($i=0;$i<$steps;++$i) { $e->advance(); }
            self::assertSame($phase,$e->status()['phase']);
            $d->error=self::sql(1114,'The table is full');
            $s=$e->advance();
            self::assertSame(['cancelling','space',null],[$s['phase'],$s['cancelled_for'],$s['intent']]);
            $d->error=null;
            $s=$e->advance();
            self::assertSame(['cancelled','space'],[$s['phase'],$s['cancelled_for']]);
            self::assertSame('cancel',end($d->calls));
            self::assertArrayNotHasKey('cancelled_for',$e->start(['rollback_days'=>7]));
        }
        [$e,$d]=$this->active(); $e->rollback(); $d->error=self::sql(1114,'The table is full');
        try { $e->advance(); self::fail('missing failure'); } catch (PDOException $x) {}
        self::assertSame('rolling_back',$e->status()['phase'],'only a copy that is not in use may be thrown away');
    }
    public function testTheCopyStopsBeforeTheDiskIsFull(): void {
        foreach (['preparing'=>0,'copying'=>1,'verifying'=>2] as $phase=>$steps) {
            $free=MigrationEngine::RESERVE; $d=new TestDriver();
            $e=new MigrationEngine($d,new MemoryJournal(),null,static function () use (&$free): ?int { return $free; });
            $e->start(['rollback_days'=>7]);
            for ($i=0;$i<$steps;++$i) { $e->advance(); }
            self::assertSame($phase,$e->status()['phase']);
            $done=count($d->calls); --$free;
            $s=$e->advance();
            self::assertSame(['cancelling','space',null],[$s['phase'],$s['cancelled_for'],$s['intent']]);
            self::assertCount($done,$d->calls,'nothing more is written');
            self::assertSame('cancelled',$e->advance()['phase']);
        }
        $free=null; $e->start(['rollback_days'=>7]);
        for ($i=0;$i<4;++$i) { $e->advance(); }
        self::assertSame('active',$e->status()['phase'],'a disk that cannot be measured does not stop the work');
        $free=0; $e->rollback();
        self::assertSame('rolled_back',$e->advance()['phase'],'a copy in use is never thrown away');
    }
    public function testARowThatDiffersStopsAtOnceAndNeedsAPerson(): void {
        foreach ([MigrationDriver::CHANGED=>'changed',MigrationDriver::MISMATCH=>'mismatch'] as $code=>$word) {
            [$e,$d]=$this->fixture(); $e->start(['rollback_days'=>7]); $d->error=new RuntimeException('differs',$code);
            try { $e->advance(); self::fail('missing failure'); } catch (RuntimeException $x) {}
            $e->advance(); self::assertCount(1,$d->calls);
            self::assertSame($word,$e->status()['last_error']);
            $e->repair(); self::assertSame('cancelling',$e->cancel()['phase']);
        }
    }
    public function testAnOldCopyThatDiffersIsOnlyRemovedOnRequest(): void {
        [$e,$d,$j]=$this->active(1);
        $e=new MigrationEngine($d,$j,static function (): int { return 87400; });
        try { $e->forceCleanup(); self::fail('forced without a failed comparison'); } catch (RuntimeException $x) {}
        $e->cleanup();
        try { $e->forceCleanup(); self::fail('forced before the comparison ran'); } catch (RuntimeException $x) {}
        $d->error=new RuntimeException('differs',MigrationDriver::MISMATCH);
        try { $e->advance(); } catch (RuntimeException $x) {}
        self::assertArrayNotHasKey('cleanup_verified',$e->status()['checkpoint']);
        $d->error=null;
        self::assertTrue($e->forceCleanup()['checkpoint']['cleanup_verified']);
        self::assertSame('complete',$e->advance()['phase']);
        self::assertTrue(end($d->seen)['cleanup_verified']);
    }
    public function testReasonsNeverCarryTheServerMessage(): void {
        foreach ([
            'space'=>[[1021,'x'],[1114,'x'],[3675,'x'],[3,'Error writing file (OS errno 28 - No space left on device)'],[1030,'Got error 28']],
            'permissions'=>[[1142,'x'],[1419,'x'],[1370,'x']],
            'busy'=>[[1205,'x'],[1213,'x']],
            'connection'=>[[2006,'x'],[2013,'x']],
            'interrupted'=>[[1064,'x'],[1030,'Got error 168'],[1062,"Duplicate entry '192.0.2.1' for key 'x'"]],
        ] as $word=>$errors) {
            foreach ($errors as $error) { self::assertSame($word,MigrationEngine::reason(self::sql(...$error)),(string)$error[0]); }
        }
        self::assertSame('interrupted',MigrationEngine::reason(new RuntimeException('visitor@example.org')));
    }
    private static function sql(int $code,string $message): PDOException {
        $e=new PDOException($message); $e->errorInfo=['HY000',$code,$message]; return $e;
    }
    private function active(int $days=7): array {
        $all=$this->fixture(); $all[0]->start(['rollback_days'=>$days]);
        for ($i=0;$i<4;++$i) { $all[0]->continue(); }
        self::assertSame('active',$all[0]->status()['phase']);
        return $all;
    }
    public function testCorruptStatesRefuseAllActions(): void {
        [$e,$d,$j]=$this->fixture(); $valid=$e->start(['rollback_days'=>7]);
        $mutations=[['phase'=>'invented'],['batch'=>0],['batch'=>'100'],['intent'=>'cleanup'],['phase'=>'active'],['phase'=>'paused','resume_phase'=>'cleaning'],['checkpoint'=>'bad'],['attempts'=>-1],['attempts'=>null],['rollback_until'=>'tomorrow']];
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
    public function testSmallBatchGrowsBackAfterFastSteps(): void {
        // A repair halves the batch; once at 1-3 rounding down kept it there for the rest of the run.
        foreach ([1,2,3] as $batch) {
            self::assertGreaterThan($batch,MigrationEngine::nextBatch($batch,0.01));
        }
        $batch = 1;
        for ($i = 0; $i < 40; $i++) { $batch = MigrationEngine::nextBatch($batch,0.01); }
        self::assertSame(1000,$batch);
    }
}
