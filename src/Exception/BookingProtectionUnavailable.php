<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Marks a technical failure during booking protection before persistence.
 * The guest can retry later without being told that a quota was exceeded.
 */
final class BookingProtectionUnavailable extends PublicBookingException
{
    public function __construct()
    {
        parent::__construct('online_booking.error.temporarily_unavailable');
    }
}
