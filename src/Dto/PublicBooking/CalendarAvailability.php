<?php

declare(strict_types=1);

namespace App\Dto\PublicBooking;

/**
 * Per-night availability of one room, as served to anonymous visitors.
 *
 * Deliberately reduced to night booleans, the booking rules of the room's category
 * and a pagination flag: the public surface must not reveal how many rooms exist,
 * why a night is taken, or anything about the guests occupying it. The rules are
 * the same neutral values the channel export hands to booking portals, so they
 * disclose nothing a guest could not learn there.
 */
final readonly class CalendarAvailability
{
    /**
     * @param array<string, bool>               $nights       Y-m-d => true when the night is bookable
     * @param bool                              $hasMore      true while later nights remain inside the booking horizon
     * @param array<string, array<string, int>> $restrictions Y-m-d => the restrictions of that day differing from "none",
     *                                                        keyed by BookingRestrictionType values. Covers every night
     *                                                        of the window plus the departure day at $toExclusive; a day
     *                                                        missing there has no restriction
     */
    public function __construct(
        public string $roomUuid,
        public string $from,
        public string $toExclusive,
        public array $nights,
        public bool $hasMore,
        public array $restrictions = [],
    ) {
    }

    /**
     * Wire format for the calendar endpoint. Values are 1/0 to keep the payload small.
     *
     * @return array{room: string, from: string, toExclusive: string, nights: array<string, int>, hasMore: bool, restrictions: array<string, array<string, int>>}
     */
    public function toArray(): array
    {
        return [
            'room' => $this->roomUuid,
            'from' => $this->from,
            'toExclusive' => $this->toExclusive,
            'nights' => array_map(static fn (bool $free): int => $free ? 1 : 0, $this->nights),
            'hasMore' => $this->hasMore,
            'restrictions' => $this->restrictions,
        ];
    }
}
