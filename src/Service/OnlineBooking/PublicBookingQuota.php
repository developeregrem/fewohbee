<?php

declare(strict_types=1);

namespace App\Service\OnlineBooking;

use App\Exception\BookingProtectionUnavailable;
use App\Exception\PublicBookingException;
use App\Exception\PublicBookingQuotaExceeded;
use App\Security\AbuseWindow;
use App\Security\ClientNetwork;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;

/**
 * Limits successful public bookings per client IP and booker email address.
 *
 * With extended protection enabled, this service serializes submit-token use
 * and reserves one slot per submission before creating any guest or reservation.
 * A validation failure releases that slot. With the default settings the usual
 * form checks run without additional counters or database locks.
 */
final readonly class PublicBookingQuota
{
    public function __construct(
        private AbuseWindow $window,
        #[Autowire('%env(bool:EXTENDED_ABUSE_PROTECTION)%')]
        private bool $enabled,
        #[Autowire(service: 'monolog.logger.abuse')]
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /** Serialize the existing token check and deletion across replicas. */
    public function validate(Request $request, PublicBookingAbuseProtectionService $guard): void
    {
        if (!$this->enabled) {
            $guard->validateSubmitRequest($request);

            return;
        }

        $token = $request->request->getString('submit_token');
        $this->protect(function () use ($token, $guard, $request): void {
            $this->window->synchronized('token:'.$token, static fn () => $guard->validateSubmitRequest($request));
        });
    }

    /** Catch infrastructure errors only around protection, never around booking creation. */
    private function protect(callable $operation): void
    {
        try {
            $operation();
        } catch (PublicBookingException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logger->warning('abuse_store_unavailable', ['operation' => 'booking', 'error' => $e::class]);
            throw new BookingProtectionUnavailable();
        }
    }

    /** Acquire in the same order on reservation and release to avoid lock cycles. */
    private function withCounters(string $ipKey, string $emailKey, callable $operation): void
    {
        $this->protect(function () use ($ipKey, $emailKey, $operation): void {
            $this->window->synchronized($ipKey, fn () => $this->window->synchronized($emailKey, $operation));
        });
    }

    /**
     * Reserve one slot per submission, including multi-room bookings. Never hold
     * the lock during availability checks, writes or outbound notifications.
     *
     * @template T
     * @param callable(): T $create
     * @return T
     */
    public function submit(string $ip, string $email, callable $create): mixed
    {
        if (!$this->enabled) {
            return $create();
        }

        $ipKey = $this->window->key('booking-ip', ClientNetwork::address($ip));
        $emailKey = $this->window->key('booking-email', $email);
        $id = bin2hex(random_bytes(16));
        $this->withCounters($ipKey, $emailKey, function () use ($ipKey, $emailKey, $id): void {
            $retry = 0;
            foreach ([[$ipKey, 3600, 3], [$ipKey, 86400, 8], [$emailKey, 86400, 3]] as [$key, $seconds, $limit]) {
                $events = $this->window->recent($key, $seconds);
                if (count($events) >= $limit) {
                    $retry = max($retry, min($events) + $seconds - time());
                }
            }
            if ($retry > 0) {
                throw new PublicBookingQuotaExceeded($retry);
            }
            $ipEvents = $this->window->recent($ipKey, 86400);
            $emailEvents = $this->window->recent($emailKey, 86400);
            $entry = [$id => time()];
            $this->window->save($ipKey, $ipEvents + $entry, 86400);
            try {
                $this->window->save($emailKey, $emailEvents + $entry, 86400);
            } catch (\Exception $e) {
                $this->window->save($ipKey, $ipEvents, 86400);
                throw $e;
            }
        });

        try {
            return $create();
        } catch (PublicBookingException $error) {
            $this->withCounters($ipKey, $emailKey, function () use ($ipKey, $emailKey, $id): void {
                foreach ([$ipKey, $emailKey] as $key) {
                    $events = $this->window->recent($key, 86400);
                    unset($events[$id]);
                    $this->window->save($key, $events, 86400);
                }
            });
            throw $error;
        }
    }
}
