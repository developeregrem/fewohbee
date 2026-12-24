<?php

declare(strict_types=1);

namespace App\Service\Calendar\Sync;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Keeps scheduled calendar syncs of one installation from running side by side.
 *
 * Cron starts a sync every few minutes whether or not the previous one has
 * finished, so a slow feed would otherwise stack up processes. The lock is an
 * flock() on a file in var/, which the system releases when the process ends.
 */
final class SyncRunLock
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/var')]
        private readonly string $lockDirectory,
    ) {
    }

    /**
     * Run $task unless another process still holds the lock of the same name.
     *
     * @template T
     *
     * @param callable(): T $task
     *
     * @return T|null null when another run holds the lock
     */
    public function runExclusively(string $name, callable $task): mixed
    {
        // The lock is a safeguard: a var/ the process cannot write to must not stop the sync.
        $handle = @fopen(sprintf('%s/%s.lock', $this->lockDirectory, $name), 'c');
        if (false === $handle) {
            return $task();
        }

        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                return null;
            }

            return $task();
        } finally {
            fclose($handle);
        }
    }
}
