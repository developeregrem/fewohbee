<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Signals that a public booking must wait for a quota slot to expire.
 *
 * Carries the delay in seconds for the HTTP Retry-After header and a translation
 * key that can be shown to guests without revealing which limit was reached.
 */
final class PublicBookingQuotaExceeded extends PublicBookingException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('online_booking.error.try_again_later_submit');
    }
}
