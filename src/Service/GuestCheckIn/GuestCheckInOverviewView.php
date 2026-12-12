<?php

declare(strict_types=1);

namespace App\Service\GuestCheckIn;

/** The filter chips of the check-in overview. */
enum GuestCheckInOverviewView: string
{
    /** Online submissions waiting for staff review, whatever the arrival date. */
    case REVIEW = 'review';

    /** Stays arriving soon or in the house whose guests have not checked in. */
    case PENDING = 'pending';

    /** Every stay of a month, or every stay that matches the search. */
    case ALL = 'all';

    public function labelKey(): string
    {
        return 'guest_checkin.overview.view.'.$this->value;
    }
}
