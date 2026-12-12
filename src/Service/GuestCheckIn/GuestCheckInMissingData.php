<?php

declare(strict_types=1);

namespace App\Service\GuestCheckIn;

use App\Entity\Customer;

/**
 * What the guest records of one stay still lack; see GuestCheckInMissingDataService. Fields are
 * named like the field groups of the check-in settings (birthday for birthdayMode, ...), so a
 * page can label them as the settings do.
 */
final readonly class GuestCheckInMissingData
{
    public const BIRTHDAY = 'birthday';
    public const NATIONALITY = 'nationality';
    public const ID_DOCUMENT = 'idDocument';
    public const ADDRESS = 'address';
    public const CONTACT = 'contact';

    /**
     * @param bool                     $allGuestsRequired whether the settings ask for every guest,
     *                                                    so that unrecorded ones are a gap
     * @param array<int, list<string>> $fieldsByGuest     keyed by customer id, only guests lacking something
     */
    public function __construct(
        public int $recordedGuests,
        public int $bookedGuests,
        public bool $allGuestsRequired,
        public array $fieldsByGuest,
    ) {
    }

    /** Fewer guests are recorded than were booked. */
    public function lacksGuests(): bool
    {
        return $this->recordedGuests < $this->bookedGuests;
    }

    /** @return list<string> */
    public function fieldsOf(Customer $guest): array
    {
        return $this->fieldsByGuest[(int) $guest->getId()] ?? [];
    }

    public function isEmpty(): bool
    {
        return !$this->lacksGuests() && [] === $this->fieldsByGuest;
    }
}
