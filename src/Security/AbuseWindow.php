<?php

declare(strict_types=1);

namespace App\Security;

use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Stores short-lived login and booking events for one installation.
 *
 * The optional protection services use these timestamps to count events in
 * rolling windows. HMAC keys keep addresses out of cache keys. A named database
 * lock serializes updates across workers sharing the same application cache.
 */
final class AbuseWindow
{
    public function __construct(
        #[Autowire(service: 'cache.app')]
        private readonly CacheItemPoolInterface $cache,
        private readonly Connection $connection,
        #[Autowire('%kernel.secret%')]
        private readonly string $secret,
    ) {
    }

    public function key(string $scope, string $value): string
    {
        return hash_hmac('sha256', $scope."\0".mb_strtolower(trim($value)), $this->secret);
    }

    /** @template T
     * @param callable(): T $operation
     * @return T
     */
    public function synchronized(string $scope, callable $operation): mixed
    {
        // MySQL named locks serialize cache read/modify/write across PHP workers and pods.
        $key = $this->key('mutex', $this->connection->getDatabase().':'.$scope);
        if (1 !== (int) $this->connection->fetchOne('SELECT GET_LOCK(?, 2)', [$key])) {
            throw new \RuntimeException('Security counter busy.');
        }
        try {
            return $operation();
        } finally {
            $this->connection->fetchOne('SELECT RELEASE_LOCK(?)', [$key]);
        }
    }

    /** @return array<string, int> */
    public function recent(string $key, int $seconds): array
    {
        $cutoff = time() - $seconds;

        return array_filter($this->cache->getItem($key)->get() ?? [], static fn (int $at): bool => $at > $cutoff);
    }

    /** @param array<string, int> $events */
    public function save(string $key, array $events, int $ttl): void
    {
        if (!$this->cache->save($this->cache->getItem($key)->set($events)->expiresAfter($ttl))) {
            throw new \RuntimeException('Security counter unavailable.');
        }
    }
}
