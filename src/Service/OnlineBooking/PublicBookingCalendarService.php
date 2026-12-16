<?php

declare(strict_types=1);

namespace App\Service\OnlineBooking;

use App\Dto\BookingRestriction\DayRestrictions;
use App\Dto\PublicBooking\CalendarAvailability;
use App\Dto\PublicBooking\CalendarRoom;
use App\Entity\Appartment;
use App\Entity\Enum\BookingRestrictionType;
use App\Entity\OnlineBookingConfig;
use App\Entity\RoomCategory;
use App\Repository\AppartmentRepository;
use App\Service\AvailabilityService;
use App\Service\Localization\ContentTranslator;
use Symfony\Component\Uid\Uuid;

/**
 * Availability data for the guest-facing booking calendar.
 *
 * Everything a guest may see about a room's occupancy passes through here, so the
 * class owns the guard rails: only released rooms are addressable inside the
 * calendar window, the window never reaches past the configured booking horizon,
 * and the result carries per-night booleans plus pagination state and nothing else.
 */
class PublicBookingCalendarService
{
    /** Upper bound for installations that did not configure a booking horizon. */
    public const MAX_HORIZON_MONTHS = 24;

    /** Months a single request may load. */
    public const MAX_MONTHS_PER_REQUEST = 3;

    public function __construct(
        private readonly OnlineBookingConfigService $configService,
        private readonly AppartmentRepository $appartmentRepository,
        private readonly AvailabilityService $availabilityService,
        private readonly OnlineBookingRestrictionService $restrictionService,
        private readonly BookingRestrictionService $bookingRestrictions,
        private readonly ?ContentTranslator $contentTranslator = null,
    ) {
    }

    /**
     * Rooms offered in the calendar, in the order they should be presented.
     *
     * Rooms with multiple occupancy are excluded: their nights are shared between
     * several bookings, so a per-room free/taken calendar would misrepresent them.
     * They remain bookable through the search form.
     *
     * @return CalendarRoom[]
     */
    public function getSelectableRooms(?OnlineBookingConfig $config = null): array
    {
        $config ??= $this->configService->getConfig();
        if (!$config->isCalendarActive()) {
            return [];
        }

        $rooms = $this->loadEligibleRooms($config);

        return array_map(
            fn (Appartment $room): CalendarRoom => new CalendarRoom(
                (string) $room->getUuid(),
                $this->buildPublicLabel($room, $rooms),
                (int) $room->getBedsMax(),
            ),
            $rooms
        );
    }

    /**
     * How many released rooms the calendar could show, ignoring whether it is
     * switched on. The settings screen needs this to explain an empty calendar.
     */
    public function countEligibleRooms(?OnlineBookingConfig $config = null): int
    {
        return count($this->loadEligibleRooms($config ?? $this->configService->getConfig()));
    }

    /**
     * Per-night availability of one released room, with the booking rules that decide
     * which of the free days a stay may start and end on.
     *
     * @param string $roomUuid public room identifier
     * @param string $from     first month to load, as Y-m
     * @param int    $months   number of months, clamped to a small range
     *
     * @return CalendarAvailability|null null when the calendar is off, the input is
     *                                   unusable, or the room is not released inside
     *                                   the calendar window. At the horizon, every
     *                                   valid UUID receives the same empty end marker
     *                                   so the response does not confirm room scope
     */
    public function getAvailability(string $roomUuid, string $from, int $months, ?OnlineBookingConfig $config = null): ?CalendarAvailability
    {
        $config ??= $this->configService->getConfig();
        if (!$config->isEnabled() || !$config->isCalendarActive()) {
            return null;
        }

        $window = $this->resolveWindow($from, $months);
        if (null === $window) {
            return null;
        }

        [$start, $endExclusive, $hasMore] = $window;

        // Reaching the horizon is ordinary pagination, not a broken calendar. The
        // same empty result is returned for every syntactically valid UUID so this
        // edge case cannot be used to confirm whether a room exists.
        if ($start >= $endExclusive) {
            return Uuid::isValid($roomUuid)
                ? new CalendarAvailability(
                    $roomUuid,
                    $start->format('Y-m-d'),
                    $endExclusive->format('Y-m-d'),
                    [],
                    false,
                )
                : null;
        }

        $room = $this->findReleasedRoom($roomUuid, $config);
        if (!$room instanceof Appartment) {
            return null;
        }

        $occupied = $this->availabilityService->getOccupiedNightsForRoom($room, $start, $endExclusive);

        $nights = [];
        for ($night = $start; $night < $endExclusive; $night = $night->modify('+1 day')) {
            $key = $night->format('Y-m-d');
            $nights[$key] = !isset($occupied[$key]);
        }

        return new CalendarAvailability(
            (string) $room->getUuid(),
            $start->format('Y-m-d'),
            $endExclusive->format('Y-m-d'),
            $nights,
            $hasMore,
            $this->buildRestrictions($room->getRoomCategory(), $start, $endExclusive),
        );
    }

    /** Exclusive departure boundary derived from the configured booking horizon. */
    public function getHorizonEnd(): \DateTimeImmutable
    {
        $maxDeparture = $this->restrictionService->getMaxDepartureDate();
        $hardLimit = new \DateTimeImmutable('today')->modify(sprintf('+%d months', self::MAX_HORIZON_MONTHS));

        if (null === $maxDeparture) {
            return $hardLimit;
        }

        $configured = \DateTimeImmutable::createFromInterface($maxDeparture);

        return $configured < $hardLimit ? $configured : $hardLimit;
    }

    /**
     * Resolve a room the guest picked in the calendar, enforcing the release scope.
     *
     * The booking flow must never take a room identifier from the request at face
     * value, so this is the only way in.
     */
    public function findBookableRoom(string $roomUuid, ?OnlineBookingConfig $config = null): ?Appartment
    {
        $config ??= $this->configService->getConfig();
        if (!$config->isCalendarActive()) {
            return null;
        }

        return $this->findReleasedRoom($roomUuid, $config);
    }

    /**
     * The resolved booking rules of the window, so the calendar can offer only the arrival
     * and departure days the booking flow will accept. They come from the same resolver the
     * booking is checked against; the calendar merely combines the four values per day.
     * Only values differing from "no restriction" are sent, which keeps the payload of a
     * calendar without rules empty. The day at $endExclusive is included: it is the
     * departure day of the window's last night, and at the booking horizon no later window
     * would ever report it.
     *
     * @return array<string, array<string, int>> Y-m-d => restriction value keyed by BookingRestrictionType
     */
    private function buildRestrictions(?RoomCategory $category, \DateTimeImmutable $start, \DateTimeImmutable $endExclusive): array
    {
        // The booking flow applies rules per category; a room without one has none.
        if (!$category instanceof RoomCategory) {
            return [];
        }

        $restrictions = [];
        foreach ($this->bookingRestrictions->getDailyRestrictions($category, $start, $endExclusive->modify('+1 day')) as $key => $day) {
            $values = $this->differingFromNone($day);
            if ([] !== $values) {
                $restrictions[$key] = $values;
            }
        }

        return $restrictions;
    }

    /** @return array<string, int> */
    private function differingFromNone(DayRestrictions $day): array
    {
        return array_filter([
            BookingRestrictionType::MIN_STAY_ARRIVAL->value => $day->minStayArrival > 1 ? $day->minStayArrival : 0,
            BookingRestrictionType::MIN_STAY_THROUGH->value => $day->minStayThrough > 1 ? $day->minStayThrough : 0,
            BookingRestrictionType::CLOSED_TO_ARRIVAL->value => $day->closedToArrival ? 1 : 0,
            BookingRestrictionType::CLOSED_TO_DEPARTURE->value => $day->closedToDeparture ? 1 : 0,
        ]);
    }

    /** Resolve a released room by its public identifier. */
    private function findReleasedRoom(string $roomUuid, OnlineBookingConfig $config): ?Appartment
    {
        if (!Uuid::isValid($roomUuid)) {
            return null;
        }

        foreach ($this->loadRoomsInScope($config) as $room) {
            if (true === $room->isMultipleOccupancy()) {
                continue;
            }
            if (hash_equals((string) $room->getUuid(), $roomUuid)) {
                return $room;
            }
        }

        return null;
    }

    /**
     * Released rooms the calendar can represent.
     *
     * @return Appartment[]
     */
    private function loadEligibleRooms(OnlineBookingConfig $config): array
    {
        return array_values(array_filter(
            $this->loadRoomsInScope($config),
            static fn (Appartment $room): bool => true !== $room->isMultipleOccupancy()
        ));
    }

    /**
     * Rooms the hotelier released for online booking.
     *
     * @return Appartment[]
     */
    private function loadRoomsInScope(OnlineBookingConfig $config): array
    {
        return $this->appartmentRepository->findForPublicBooking(
            $this->configService->getAllowedRoomIds($config),
            $this->configService->getAllowedSubsidiaryIds($config),
        );
    }

    /**
     * Clamp the requested window to [today's month, booking horizon].
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: bool}|null
     */
    private function resolveWindow(string $from, int $months): ?array
    {
        if (1 !== preg_match('/^\d{4}-\d{2}$/', $from)) {
            return null;
        }

        $requested = \DateTimeImmutable::createFromFormat('!Y-m-d', $from.'-01');
        if (false === $requested) {
            return null;
        }

        $currentMonth = new \DateTimeImmutable('today')->modify('first day of this month');
        $start = $requested < $currentMonth ? $currentMonth : $requested;

        $months = max(1, min(self::MAX_MONTHS_PER_REQUEST, $months));
        $endExclusive = $start->modify(sprintf('+%d months', $months));

        $horizonEnd = $this->getHorizonEnd();
        if ($start >= $horizonEnd) {
            return [$horizonEnd, $horizonEnd, false];
        }

        if ($endExclusive > $horizonEnd) {
            $endExclusive = $horizonEnd;
        }

        return [$start, $endExclusive, $endExclusive < $horizonEnd];
    }

    /**
     * Guest-facing room name: the category, disambiguated by room number only when
     * several released rooms share that category.
     *
     * @param Appartment[] $allRooms
     */
    private function buildPublicLabel(Appartment $room, array $allRooms): string
    {
        $category = $room->getRoomCategory();
        $categoryName = $category?->getName();
        if (null === $categoryName || '' === trim($categoryName)) {
            return (string) $room->getNumber();
        }

        $sameCategory = 0;
        foreach ($allRooms as $candidate) {
            if ($candidate->getRoomCategory()?->getName() === $categoryName) {
                ++$sameCategory;
            }
        }

        // Rooms are told apart by the stored name; guests read it in their language.
        $label = (string) ($this->contentTranslator?->text($category, 'name') ?? $categoryName);

        return $sameCategory > 1
            ? sprintf('%s – %s', $label, $room->getNumber())
            : $label;
    }
}
