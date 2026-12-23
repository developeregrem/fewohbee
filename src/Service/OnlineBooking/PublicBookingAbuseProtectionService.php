<?php

declare(strict_types=1);

namespace App\Service\OnlineBooking;

use App\Exception\BookingProtectionUnavailable;
use App\Exception\PublicBookingException;
use App\Security\ClientFingerprint;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Protects public availability queries, calendar requests and booking forms.
 *
 * Applies the standard request limits and bot checks, issues and consumes
 * single-use submit tokens, and tracks repeated failures for the guest help
 * message. These safeguards also run when extended quotas are disabled.
 */
class PublicBookingAbuseProtectionService
{
    private const SUBMIT_TOKEN_CACHE_PREFIX = 'public_booking_submit_token_';
    private const SUBMIT_TOKEN_TTL_SECONDS = 7200;
    private const MINIMUM_ELAPSED_SECONDS = 1;

    private const SUBMIT_FAILURE_CACHE_PREFIX = 'public_booking_submit_failures_';
    private const SUBMIT_FAILURE_TTL_SECONDS = 3600;
    /** Show the "contact the property directly" fallback once a client has failed the submit step this often. */
    private const SUBMIT_FALLBACK_THRESHOLD = 2;

    public function __construct(
        #[Autowire(service: 'limiter.public_booking_availability')]
        private readonly RateLimiterFactoryInterface $availabilityLimiter,
        #[Autowire(service: 'limiter.public_booking_submit')]
        private readonly RateLimiterFactoryInterface $submitLimiter,
        #[Autowire(service: 'limiter.public_booking_calendar')]
        private readonly RateLimiterFactoryInterface $calendarLimiter,
        // Server-side, cookie-independent token store. Using the shared cache
        // pool (not the session) is essential for the embedded booking form:
        // when the iframe lives on a third-party domain, the session cookie is
        // not sent on the cross-site submit POST (SameSite=Lax), so a session
        // bound token would always be lost between the preview and submit step.
        #[Autowire(service: 'cache.app')]
        private readonly CacheItemPoolInterface $submitTokenStore,
        #[Autowire('%env(bool:EXTENDED_ABUSE_PROTECTION)%')]
        private readonly bool $extended = false,
        #[Autowire(service: 'monolog.logger.abuse')]
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Validate the public availability and preview steps with lightweight anti-abuse checks.
     */
    public function validateAvailabilityRequest(Request $request): void
    {
        $this->assertHoneypotIsEmpty($request);
        $this->assertMinimumElapsedTime($request);
        $this->consumeToken($this->availabilityLimiter, $this->buildLimiterKey($request, 'availability'), 'online_booking.error.try_again_later');
    }

    /**
     * Rate-limit the public availability calendar.
     *
     * Only the limiter applies here: the calendar is a GET fetch made by the page
     * itself, so it carries neither the honeypot field nor the form timestamp that
     * guard the form steps. The limiter is what keeps the endpoint from being used
     * to walk a property's occupancy month by month.
     */
    public function validateCalendarRequest(Request $request): void
    {
        $this->consumeToken($this->calendarLimiter, $this->buildLimiterKey($request, 'calendar'), 'online_booking.error.try_again_later');
    }

    /**
     * Validate the final public submit step and consume the one-time submit token.
     */
    public function validateSubmitRequest(Request $request): void
    {
        $this->assertHoneypotIsEmpty($request);
        $this->assertMinimumElapsedTime($request);
        $this->consumeToken($this->submitLimiter, $this->buildLimiterKey($request, 'submit'), 'online_booking.error.try_again_later_submit');
        $this->consumeSubmitToken($request);
    }

    /**
     * Record a failed submit attempt for this client and report whether the
     * "contact the property directly" fallback notice should now be shown.
     *
     * The booking submit can fail repeatedly for reasons the guest cannot fix
     * themselves (e.g. third-party-cookie issues in an embedded iframe). After
     * a couple of failures we stop sending them in circles and point them to a
     * human channel instead.
     */
    public function registerSubmitFailure(Request $request): bool
    {
        try {
            $key = $this->submitFailureCacheKey($request);
            $item = $this->submitTokenStore->getItem($key);
            $count = ($item->isHit() ? (int) $item->get() : 0) + 1;

            $item->set($count);
            $item->expiresAfter(self::SUBMIT_FAILURE_TTL_SECONDS);
            $this->submitTokenStore->save($item);

            return $count >= self::SUBMIT_FALLBACK_THRESHOLD;
        } catch (\Exception $e) {
            $this->logger->warning('abuse_store_unavailable', ['operation' => 'submit_feedback', 'error' => $e::class]);

            return true;
        }
    }

    /** Reset the submit failure counter after a successful booking. */
    public function clearSubmitFailures(Request $request): void
    {
        // The reservation is already persisted. A cleanup failure must not invite a second submission.
        try {
            $this->submitTokenStore->deleteItem($this->submitFailureCacheKey($request));
        } catch (\Exception $e) {
            $this->logger->warning('abuse_store_unavailable', ['operation' => 'submit_cleanup', 'error' => $e::class]);
        }
    }

    /**
     * Create the hidden form state used by public forms for timing and one-time submit protection.
     *
     * @return array{formStartedAt: int, submitToken: ?string}
     */
    public function createFormState(bool $includeSubmitToken): array
    {
        return [
            'formStartedAt' => time(),
            'submitToken' => $includeSubmitToken ? $this->issueSubmitToken() : null,
        ];
    }

    /** Store and return a fresh single-use submit token for the current public booking flow. */
    public function issueSubmitToken(): string
    {
        $token = Uuid::v4()->toRfc4122();

        try {
            $item = $this->submitTokenStore->getItem($this->submitTokenCacheKey($token));
            $item->set(true);
            $item->expiresAfter(self::SUBMIT_TOKEN_TTL_SECONDS);
            if (!$this->submitTokenStore->save($item)) {
                throw new \RuntimeException('Submit token unavailable.');
            }
        } catch (\Exception $e) {
            $this->logger->warning('abuse_store_unavailable', ['operation' => 'submit_token', 'error' => $e::class]);
            throw new BookingProtectionUnavailable();
        }

        return $token;
    }

    /** Reject requests triggered suspiciously fast after the form was rendered. */
    private function assertMinimumElapsedTime(Request $request): void
    {
        $startedAt = (int) $request->request->get('form_started_at', 0);
        if ($startedAt < 1) {
            throw new PublicBookingException('online_booking.error.invalid_request');
        }

        if ((time() - $startedAt) < self::MINIMUM_ELAPSED_SECONDS) {
            throw new PublicBookingException('online_booking.error.request_too_fast');
        }
    }

    /** Reject bots that fill the hidden honeypot field. */
    private function assertHoneypotIsEmpty(Request $request): void
    {
        if ('' !== trim((string) $request->request->get('website', ''))) {
            throw new PublicBookingException('online_booking.error.invalid_request');
        }
    }

    /** Consume one token from the configured limiter and fail fast when the limit is exceeded. */
    private function consumeToken(RateLimiterFactoryInterface $factory, string $key, string $errorKey): void
    {
        $limit = $factory->create($key)->consume();
        if (!$limit->isAccepted()) {
            throw new PublicBookingException($errorKey);
        }
    }

    /** Ensure the preview-issued submit token exists and cannot be reused (single-use). */
    private function consumeSubmitToken(Request $request): void
    {
        $submittedToken = trim((string) $request->request->get('submit_token', ''));
        if ('' === $submittedToken) {
            throw new PublicBookingException('online_booking.error.invalid_submit_token');
        }

        $cacheKey = $this->submitTokenCacheKey($submittedToken);
        if (!$this->submitTokenStore->getItem($cacheKey)->isHit()) {
            throw new PublicBookingException('online_booking.error.invalid_submit_token');
        }

        // Delete on first use so the token cannot be replayed or double-submitted.
        if (!$this->submitTokenStore->deleteItem($cacheKey)) {
            $this->logger->warning('abuse_store_unavailable', ['operation' => 'consume_token']);
            throw new BookingProtectionUnavailable();
        }
    }

    /** Build a PSR-6 safe cache key for a submit token (hashed to neutralize arbitrary input). */
    private function submitTokenCacheKey(string $token): string
    {
        return self::SUBMIT_TOKEN_CACHE_PREFIX.hash('sha256', $token);
    }

    /** Build a PSR-6 safe, per-client cache key for the submit failure counter. */
    private function submitFailureCacheKey(Request $request): string
    {
        return self::SUBMIT_FAILURE_CACHE_PREFIX.hash('sha256', $this->buildLimiterKey($request, 'submit_failures'));
    }

    /** Build a stable limiter key based on client IP and the current public-booking flow step. */
    private function buildLimiterKey(Request $request, string $scope): string
    {
        return ClientFingerprint::limiterKey($request, $scope, $this->extended);
    }
}
