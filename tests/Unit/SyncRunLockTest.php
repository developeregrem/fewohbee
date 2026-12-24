<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Calendar\Sync\SyncRunLock;
use PHPUnit\Framework\TestCase;

/** Verify that a scheduled sync skips its run while the previous one still runs. */
final class SyncRunLockTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/sync-run-lock-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testRunsTheTaskAndReturnsItsResult(): void
    {
        self::assertSame(7, (new SyncRunLock($this->directory))->runExclusively('sync', static fn (): int => 7));
    }

    public function testSkipsTheTaskWhileAnotherRunHoldsTheLock(): void
    {
        // flock() treats a second open file as another holder, even in one process.
        $otherRun = fopen($this->directory.'/sync.lock', 'c');
        self::assertNotFalse($otherRun);
        self::assertTrue(flock($otherRun, LOCK_EX | LOCK_NB));

        $ran = false;
        try {
            $result = (new SyncRunLock($this->directory))->runExclusively('sync', static function () use (&$ran): int {
                $ran = true;

                return 0;
            });
        } finally {
            fclose($otherRun);
        }

        self::assertNull($result);
        self::assertFalse($ran);
    }

    public function testReleasesTheLockEvenWhenTheTaskFails(): void
    {
        $lock = new SyncRunLock($this->directory);

        try {
            $lock->runExclusively('sync', static fn (): int => throw new \RuntimeException('Feed broke.'));
        } catch (\RuntimeException) {
        }

        self::assertSame(1, $lock->runExclusively('sync', static fn (): int => 1));
    }

    public function testRunsUnlockedWhenTheLockFileCannotBeCreated(): void
    {
        $lock = new SyncRunLock($this->directory.'/missing');

        self::assertSame(3, $lock->runExclusively('sync', static fn (): int => 3));
    }
}
