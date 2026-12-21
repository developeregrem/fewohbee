<?php

declare(strict_types=1);

/*
 * This file is part of the guesthouse administration package.
 *
 * (c) Alexander Elchlepp <info@fewohbee.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Service;

use App\Entity\Appartment;
use App\Entity\Customer;
use App\Entity\CustomerAddresses;
use App\Entity\Price;
use App\Entity\Reservation;
use App\Entity\ReservationOrigin;
use App\Entity\ReservationStatus;
use App\Entity\Template;
use App\Event\ReservationStatusChangedEvent;
use App\Exception\InvalidReservationPeriodException;
use App\Repository\GuestCategoryRepository;
use App\Service\Pricing\PricePromiseService;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class ReservationService
{
    public const SESSION_SELECTED_RESERVATIONS = 'selectedReservationIds';
    public const SESSION_CREATION_PRICES = 'reservatioInCreationPrices';
    /** Times, status, origin and remark of a booking in creation, as its preview last saved them */
    public const SESSION_CREATION_DETAILS = 'reservationInCreationDetails';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RequestStack $requestStack,
        private readonly InvoiceService $is,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly GuestCategoryRepository $guestCategoryRepository,
        private readonly AvailabilityService $availabilityService,
        private readonly ReservationPeriodService $reservationPeriodService,
        private readonly PricePromiseService $pricePromises,
    ) {
    }

    /**
     * Apply a guest-counts map to the reservation and recompute persons
     * as the sum of categories flagged isCountedInOccupancy.
     *
     * @param array<int, int> $counts
     */
    public function applyGuestCounts(Reservation $reservation, array $counts): void
    {
        $reservation->setGuestCounts($counts);
        $reservation->setPersons($this->computePersonsFromCounts($counts));
    }

    /**
     * Sum of counts for categories with isCountedInOccupancy=true.
     *
     * @param array<int, int> $counts
     */
    public function computePersonsFromCounts(array $counts): int
    {
        if ([] === $counts) {
            return 0;
        }
        $categories = $this->guestCategoryRepository->findBy(['id' => array_keys($counts)]);
        $sum = 0;
        foreach ($categories as $category) {
            if ($category->isCountedInOccupancy()) {
                $sum += (int) ($counts[(int) $category->getId()] ?? 0);
            }
        }

        return $sum;
    }

    /**
     * Returns the total number of guests in the reservation that match
     * the given boolean flag accessor on the GuestCategory entity.
     *
     * @param 'isAdult'|'isCountedInOccupancy' $flag
     */
    public function getCountByFlag(Reservation $reservation, string $flag): int
    {
        $counts = $reservation->getGuestCounts();
        if ([] === $counts) {
            return 0;
        }
        $categories = $this->guestCategoryRepository->findBy(['id' => array_keys($counts)]);
        $sum = 0;
        foreach ($categories as $category) {
            $matches = match ($flag) {
                'isAdult' => $category->isAdult(),
                'isCountedInOccupancy' => $category->isCountedInOccupancy(),
                default => false,
            };
            if ($matches) {
                $sum += (int) ($counts[(int) $category->getId()] ?? 0);
            }
        }

        return $sum;
    }

    /**
     * Validates the "at least one adult" rule. Returns true if the booking
     * is allowed (has at least one adult OR adultRuleOverride is set).
     */
    public function isAdultRuleSatisfied(Reservation $reservation): bool
    {
        if ($reservation->isAdultRuleOverride()) {
            return true;
        }

        return $this->getCountByFlag($reservation, 'isAdult') >= 1;
    }

    public function changeStatus(Reservation $reservation, ?ReservationStatus $newStatus, bool $flush = true): void
    {
        $previous = $reservation->getReservationStatus();
        if ($previous === $newStatus) {
            return;
        }
        $reservation->setReservationStatus($newStatus);
        if ($flush) {
            $this->em->flush();
        }
        $this->eventDispatcher->dispatch(new ReservationStatusChangedEvent($reservation, $previous));
    }

    public function resetSelectedReservations(): void
    {
        $this->requestStack->getSession()->set(self::SESSION_SELECTED_RESERVATIONS, []);
    }

    public function addReservationToSelection(int $reservationId): void
    {
        $selectedReservationIds = $this->getSelectedReservationIds();

        if (!in_array($reservationId, $selectedReservationIds, true)) {
            $selectedReservationIds[] = $reservationId;
            $this->requestStack->getSession()->set(self::SESSION_SELECTED_RESERVATIONS, $selectedReservationIds);
        }
    }

    /**
     * Adds the reservation with the given ID and all other reservations of the same booking group to the selection.
     */
    public function addReservationGroupToSelection(int $reservationId): void
    {
        $reservation = $this->em->getRepository(Reservation::class)->find($reservationId);
        if (!$reservation instanceof Reservation) {
            return;
        }

        $this->addReservationToSelection($reservationId);

        $bookingGroupUuid = $reservation->getBookingGroupUuid();
        if (null === $bookingGroupUuid) {
            return;
        }

        $groupReservations = $this->em->getRepository(Reservation::class)->findByBookingGroupUuid($bookingGroupUuid);
        foreach ($groupReservations as $groupReservation) {
            $this->addReservationToSelection((int) $groupReservation->getId());
        }
    }

    /**
     * Takes the reservation with the given ID out of the selection. By ID, not by its place: the
     * list shown skips reservations deleted meanwhile, so places there differ from the stored keys.
     */
    public function removeReservationFromSelection(int $reservationId): void
    {
        $selectedReservationIds = $this->getSelectedReservationIds();
        $kept = array_values(array_filter(
            $selectedReservationIds,
            static fn (int|string $id): bool => (int) $id !== $reservationId,
        ));

        if (count($kept) !== count($selectedReservationIds)) {
            $this->requestStack->getSession()->set(self::SESSION_SELECTED_RESERVATIONS, $kept);
        }
    }

    /**
     * Returns the stored selection without reindexing its keys or converting ID values.
     *
     * @return array<int|string>
     */
    public function getSelectedReservationIds(): array
    {
        return $this->requestStack->getSession()->get(self::SESSION_SELECTED_RESERVATIONS, []);
    }

    public function hasSelectedReservations(): bool
    {
        return count($this->getSelectedReservationIds()) > 0;
    }

    /**
     * Returns the selected Reservation Objects.
     *
     * @return Reservation[]
     */
    public function getSelectedReservations(): array
    {
        $reservations = [];
        foreach ($this->getSelectedReservationIds() as $reservationId) {
            $reservation = $this->em->getRepository(Reservation::class)->find($reservationId);
            if ($reservation instanceof Reservation) {
                $reservations[] = $reservation;
            }
        }

        return $reservations;
    }

    public function isReservationAlreadySelected(int $reservationId): bool
    {
        return in_array($reservationId, $this->getSelectedReservationIds(), true);
    }

    /**
     * @param array<ReservationObject> $reservations
     */
    public function isAppartmentAlreadyBookedInCreationProcess(
        array $reservations,
        Appartment $apartment,
        \DateTimeInterface $start,
        \DateTimeInterface $end,
    ): bool {
        foreach ($reservations as $reservation) {
            if ($apartment->getId() == $reservation->getAppartmentId()) {
                $startReservation = strtotime($reservation->getStart());
                $endReservation = strtotime($reservation->getEnd());
                $persons = $reservation->getPersons();
                $bedsMax = $apartment->getBedsMax();

                $startDateToBeChecked = $start->getTimestamp();
                $endDateToBeChecked = $end->getTimestamp();

                if (
                    (($startDateToBeChecked <= $startReservation) && ($endDateToBeChecked >= $endReservation))
                    || (($startDateToBeChecked <= $startReservation) && ($endDateToBeChecked <= $endReservation) && ($endDateToBeChecked > $startReservation))
                    || (($startDateToBeChecked >= $startReservation) && ($startDateToBeChecked < $endReservation) && ($endDateToBeChecked >= $endReservation))
                    || (
                        ($startDateToBeChecked >= $startReservation) && ($startDateToBeChecked <= $endReservation) && ($endDateToBeChecked > $startReservation) && ($endDateToBeChecked <= $endReservation)
                    )
                ) {
                    // still some space free in room
                    if ($apartment->isMultipleOccupancy() && ($persons < $bedsMax)) {
                        return false;
                    }

                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Returns a list of apartments that can be selected (free) for the period typed into the admin
     * form: $end is the departure day, for an event space its last day.
     *
     * @param bool|null $eventSpace null for every room, true for event spaces only, false for accommodation only
     *
     * @return list<Appartment>
     *
     * @throws InvalidReservationPeriodException when the period is unsafe to process
     */
    public function getAvailableApartments(\DateTimeInterface $start, \DateTimeInterface $end, ?Appartment $apartment = null, string $propertyId = 'all', ?bool $eventSpace = null): array
    {
        $input = $this->reservationPeriodService->validate($start, $end);

        if ($apartment instanceof Appartment) {
            $propertyId = $apartment->getObject()->getId();
        }
        $result = [];
        if ('all' == $propertyId) {
            $appartments = $this->em->getRepository(Appartment::class)->findAll();
        } else {
            $appartments = $this->em->getRepository(Appartment::class)->findBy(['object' => $propertyId, 'active' => true]);
        }
        $newReservationsInformationArray = $this->requestStack->getSession()->get('reservationInCreation', []);
        foreach ($appartments as $ap) {
            if (null !== $eventSpace && $ap->isEventSpace() !== $eventSpace) {
                continue;
            }
            $period = $this->reservationPeriodService->forRoom($input, $ap);
            if (!$this->isApartmentAvailable($period->start, $period->end, $ap, 0)) {
                continue;
            }
            // during creation process remove reservation that is already in session
            if (0 !== count($newReservationsInformationArray)
                && $this->isAppartmentAlreadyBookedInCreationProcess($newReservationsInformationArray, $ap, $period->start, $period->end)) {
                continue;
            }
            $result[] = $ap;
        }

        return $result;
    }

    /**
     * Checks whether the provided apartment can be selected for the given period.
     */
    public function isApartmentSelectable(\DateTimeInterface $start, \DateTimeInterface $end, Appartment $apartment): bool
    {
        $apartments = $this->getAvailableApartments($start, $end, $apartment);
        $result = false;
        foreach ($apartments as $a) {
            if ($a->getId() === $apartment->getId()) {
                return true;
            }
        }

        return $result;
    }

    /**
     * Rebuilds transient reservation entities from the reservation-creation session.
     *
     * @param array<ReservationObject> $newReservationsInformationArray Selection keys can be sparse after removing a room
     *
     * @return list<Reservation>
     *
     * @throws InvalidReservationPeriodException when a stored period is invalid
     */
    public function createReservationsFromReservationInformationArray(
        array $newReservationsInformationArray,
        ?Customer $customer = null,
    ): array {
        $reservations = [];

        foreach ($newReservationsInformationArray as $reservationInformation) {
            $period = $this->reservationPeriodService->parse(
                (string) $reservationInformation->getStart(),
                (string) $reservationInformation->getEnd(),
            );
            $reservation = new Reservation();
            $reservation->setAppartment($this->em->getRepository(Appartment::class)->findById($reservationInformation->getAppartmentId())[0]);
            $reservation->setEndDate(\DateTime::createFromInterface($period->end));
            $reservation->setStartDate(\DateTime::createFromInterface($period->start));
            $reservation->setReservationStatus($this->em->getRepository(ReservationStatus::class)->find($reservationInformation->getReservationStatus()));
            $reservation->setAdultRuleOverride($reservationInformation->isAdultRuleOverride());
            $reservation->setKurtaxeWaived($reservationInformation->isKurtaxeWaived());

            $counts = $reservationInformation->getGuestCounts();
            if ([] !== $counts) {
                $this->applyGuestCounts($reservation, $counts);
            } else {
                // Fallback: legacy persons-only path → bucket into the default adult category
                $persons = (int) $reservationInformation->getPersons();
                $defaultAdult = $this->guestCategoryRepository->findDefaultAdult();
                if ($persons > 0 && null !== $defaultAdult) {
                    $this->applyGuestCounts($reservation, [(int) $defaultAdult->getId() => $persons]);
                } else {
                    $reservation->setPersons($persons);
                }
            }

            if (isset($customer)) {
                $reservation->setBooker($customer);
            }

            $reservations[] = $reservation;
        }

        return $reservations;
    }

    /**
     * Returns the default reservation status ID that should be preselected in the reservation creation process.
     */
    public function getDefaultSelectableReservationStatusId(): int
    {
        $repository = $this->em->getRepository(ReservationStatus::class);
        $status = $repository->findOneBy(['code' => null], ['id' => 'ASC']);

        if (!$status instanceof ReservationStatus) {
            $status = $repository->findOneBy([], ['id' => 'ASC']);
        }

        return $status instanceof ReservationStatus ? (int) $status->getId() : 1;
    }

    /** @param array<ReservationObject> $newReservationsInformationArray */
    public function setCustomerInReservationInformationArray(
        array &$newReservationsInformationArray,
        Customer $customer,
    ): void {
        foreach ($newReservationsInformationArray as $reservationInformation) {
            $reservationInformation->setCustomerId($customer->getId());
        }
    }

    public function deleteReservation(int|string $id): bool
    {
        $reservation = $this->em->getRepository(Reservation::class)->find($id);

        if (0 == count($reservation->getInvoices())) {
            $customers = $reservation->getCustomers();

            foreach ($customers as $customer) {
                $reservation->removeCustomer($customer);
            }
            $this->em->persist($reservation);

            $this->em->remove($reservation);
            $this->em->flush();

            return true;
        }

        return false;
    }

    /**
     * Applies a validated manual edit and persists it when occupancy and availability permit.
     *
     * @throws InvalidReservationPeriodException when the submitted period is invalid
     */
    public function updateReservation(Request $request, Reservation $reservation): bool
    {
        $apartmentId = $request->request->get('aid');
        $status = $request->request->get('status');
        $input = $this->reservationPeriodService->parse(
            $request->request->getString('from'),
            $request->request->getString('end'),
        );

        $guestCountsRaw = $request->request->get('guestCounts', '{}');
        $guestCounts = is_string($guestCountsRaw) ? (json_decode($guestCountsRaw, true) ?: []) : [];
        $adultRuleOverride = (bool) $request->request->get('adultRuleOverride', false);
        $kurtaxeWaived = (bool) $request->request->get('kurtaxeWaived', $reservation->isKurtaxeWaived());

        $apartment = $this->em->getRepository(Appartment::class)->find($apartmentId);
        // The dialog no longer sends a status (it is changed at the details' badge); keep the one set
        $reservationStatus = null !== $status && '' !== $status
            ? $this->em->getRepository(ReservationStatus::class)->find($status)
            : null;
        if (!$reservationStatus instanceof ReservationStatus) {
            $reservationStatus = $reservation->getReservationStatus();
        }

        // Never apply a partial update when a submitted relation cannot be resolved.
        if (!$apartment instanceof Appartment || !$reservationStatus instanceof ReservationStatus) {
            return false;
        }

        // "To" is the last day for an event space; a room of the other kind is refused by moveReservation().
        $period = $this->reservationPeriodService->forRoom($input, $apartment);
        // Keep mutable DateTime instances here for compatibility with the existing
        // update pipeline; moveReservation() normalizes them before persistence.
        $start = \DateTime::createFromInterface($period->start);
        $end = \DateTime::createFromInterface($period->end);

        // Occupancy data is needed for the availability check below. Keep its
        // previous state so a rejected move leaves the managed entity untouched.
        $previousGuestCounts = $reservation->getGuestCounts();
        $previousPersons = $reservation->getPersons();
        $previousAdultRuleOverride = $reservation->isAdultRuleOverride();
        $previousKurtaxeWaived = $reservation->isKurtaxeWaived();
        $restoreOccupancy = static function () use (
            $reservation,
            $previousGuestCounts,
            $previousPersons,
            $previousAdultRuleOverride,
            $previousKurtaxeWaived,
        ): void {
            $reservation->setGuestCounts($previousGuestCounts);
            $reservation->setPersons($previousPersons);
            $reservation->setAdultRuleOverride($previousAdultRuleOverride);
            $reservation->setKurtaxeWaived($previousKurtaxeWaived);
        };

        // Apply guest counts (or fall back to legacy persons-only path)
        $reservation->setAdultRuleOverride($adultRuleOverride);
        $reservation->setKurtaxeWaived($kurtaxeWaived);
        if ([] !== $guestCounts) {
            $this->applyGuestCounts($reservation, $guestCounts);
        } else {
            $persons = (int) $request->request->get('persons', 0);
            $defaultAdult = $this->guestCategoryRepository->findDefaultAdult();
            if ($persons > 0 && null !== $defaultAdult) {
                $this->applyGuestCounts($reservation, [(int) $defaultAdult->getId() => $persons]);
            } else {
                // Keep both occupancy representations consistent. Previously
                // persons=0 left stale guestCounts on the reservation.
                $reservation->setGuestCounts([]);
                $reservation->setPersons($persons);
            }
        }

        // Hard "at least one adult" validation
        if (!$this->isAdultRuleSatisfied($reservation)) {
            $restoreOccupancy();

            return false;
        }

        if (!$this->moveReservation($reservation, $apartment, $start, $end, flush: false)) {
            $restoreOccupancy();

            return false;
        }

        $this->changeStatus($reservation, $reservationStatus, flush: false);

        $this->em->persist($reservation);
        $this->em->flush();

        return true;
    }

    /**
     * Move one reservation to another period and/or room after a central
     * availability check. No reservation data is changed on conflict.
     *
     * @throws InvalidReservationPeriodException when the target period is unsafe to process
     */
    public function moveReservation(
        Reservation $reservation,
        Appartment $apartment,
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        bool $flush = true,
    ): bool {
        $period = $this->reservationPeriodService->validate($start, $end);
        $startDate = \DateTime::createFromInterface($period->start);
        $endDate = \DateTime::createFromInterface($period->end);

        // Days and nights are stored alike, so a move to the other kind of room would silently
        // turn the last day of an event into a departure day or the other way round.
        if (!$this->isSameKindOfRoom($reservation, $apartment)) {
            return false;
        }

        if (!$this->availabilityService->isRoomAvailable(
            $apartment,
            $startDate,
            $endDate,
            $reservation->getPersons(),
            $reservation,
        )) {
            return false;
        }

        $reservation->setStartDate($startDate);
        $reservation->setEndDate($endDate);
        $reservation->setAppartment($apartment);
        // Remaining nights keep their promised price, new ones are priced today. Guest counts
        // changed by updateReservation() are already applied at this point.
        $this->pricePromises->reconcile($reservation);

        if ($flush) {
            $this->em->persist($reservation);
            $this->em->flush();
        }

        return true;
    }

    /**
     * A reservation stays with its kind of room: an event space only moves to another event space,
     * accommodation only to accommodation. A reservation without a room yet may go anywhere.
     */
    public function isSameKindOfRoom(Reservation $reservation, Appartment $apartment): bool
    {
        return !$reservation->getAppartment() instanceof Appartment
            || $reservation->isEventSpace() === $apartment->isEventSpace();
    }

    /**
     * Check if an apartment is available for the given time.
     *
     * @throws InvalidReservationPeriodException when the period is unsafe to process
     */
    public function isApartmentAvailable(\DateTimeInterface $start, \DateTimeInterface $end, Appartment $apartment, int $numberOfPersons, ?Reservation $reservation = null): bool
    {
        $period = $this->reservationPeriodService->validate($start, $end);

        return $this->availabilityService->isRoomAvailable(
            $apartment,
            $period->start,
            $period->end,
            $numberOfPersons,
            $reservation,
        );
    }

    public function updateReservationCustomers(Reservation $reservation, Customer $customer, string $tab): void
    {
        if ('booker' === $tab) {
            $reservation->setBooker($customer);
            $this->em->persist($reservation);
            $this->em->flush();
            $this->addFlash('success', 'reservation.flash.update.success');
        } elseif ('guest' === $tab && count($reservation->getCustomers()) < $reservation->getTotalGuests()) {
            // check if customer is already in list
            $isAlreadyInList = false;
            $customers = $reservation->getCustomers();
            foreach ($customers as $customerItem) {
                if ($customerItem->getId() == $customer->getId()) {
                    $isAlreadyInList = true;
                    break;
                }
            }

            if (!$isAlreadyInList) {
                // if we add a customer and room is not overbooked (more customers in it than allowed)
                $reservation->addCustomer($customer);
                $this->em->persist($reservation);
                $this->em->flush();
                $this->addFlash('success', 'reservation.flash.update.success');
            } else {
                $this->addFlash('warning', 'reservation.flash.update.customeralreadyinlist');
            }
        } else {
            $this->addFlash('warning', 'reservation.flash.update.toomuchcustomers');
        }
    }

    private function addFlash(string $type, string $message): void
    {
        $session = $this->requestStack->getSession();
        if (!$session instanceof FlashBagAwareSessionInterface) {
            throw new \LogicException('Reservation feedback requires a session supporting flash messages.');
        }

        $session->getFlashBag()->add($type, $message);
    }

    public function toggleInCreationPrice(Price $price, RequestStack $requestStack): void
    {
        if (!$price->getActive()) {
            return;
        }

        $session = $requestStack->getSession();
        $ids = $this->getCreationPriceIds($session);
        $id = (int) $price->getId();
        $index = array_search($id, $ids, true);
        if (false === $index) {
            $ids[] = $id;
        } else {
            unset($ids[$index]);
        }

        $session->set(self::SESSION_CREATION_PRICES, array_values($ids));
    }

    /**
     * Keeps the times, status, origin and remark picked in the preview of a new booking, so that
     * the preview shows them again whenever it loads anew (an extra price, a guest changed) and
     * its prices follow the origin. Ids and times only; they are looked up when applied.
     */
    public function rememberDetailsInCreation(Request $request): void
    {
        $id = static fn (string $field): ?int => filter_var($request->request->get($field), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
        $time = static function (string $field) use ($request): ?string {
            $value = trim($request->request->getString($field));

            return false !== \DateTime::createFromFormat('H:i', $value) ? $value : null;
        };

        $this->requestStack->getSession()->set(self::SESSION_CREATION_DETAILS, [
            'arrivalTime' => $time('arrivalTime'),
            'departureTime' => $time('departureTime'),
            'statusId' => $id('reservation-status'),
            'originId' => $id('reservation-origin'),
            'remark' => $request->request->getString('remark'),
        ]);
    }

    /**
     * Gives the reservations in creation what their preview saved (rememberDetailsInCreation);
     * without an origin saved they take `$defaultOrigin`, without a status the one each room was
     * added with.
     *
     * @param Reservation[] $reservations
     */
    public function applyDetailsInCreation(array $reservations, ReservationOrigin $defaultOrigin): void
    {
        $details = $this->requestStack->getSession()->get(self::SESSION_CREATION_DETAILS, []);
        $origin = isset($details['originId']) ? $this->em->find(ReservationOrigin::class, $details['originId']) : null;
        $status = isset($details['statusId']) ? $this->em->find(ReservationStatus::class, $details['statusId']) : null;
        $time = static fn (?string $value): ?\DateTime => null !== $value ? (\DateTime::createFromFormat('H:i', $value) ?: null) : null;

        foreach ($reservations as $reservation) {
            $reservation->setReservationOrigin($origin ?? $defaultOrigin);
            if (null !== $status) {
                $reservation->setReservationStatus($status);
            }
            $reservation->setRemark('' !== ($details['remark'] ?? '') ? $details['remark'] : null);
            $reservation->setArrivalTime($time($details['arrivalTime'] ?? null));
            $reservation->setDepartureTime($time($details['departureTime'] ?? null));
        }
    }

    /** @return list<Price> */
    public function getPricesInCreation(RequestStack $requestStack): array
    {
        $ids = $this->getCreationPriceIds($requestStack->getSession());
        if ([] === $ids) {
            return [];
        }

        $pricesById = [];
        foreach ($this->em->getRepository(Price::class)->findBy(['id' => $ids]) as $price) {
            $pricesById[$price->getId()] = $price;
        }

        $prices = [];
        foreach ($ids as $id) {
            if (isset($pricesById[$id])) {
                $prices[] = $pricesById[$id];
            }
        }

        return $prices;
    }

    /** @return list<int> */
    private function getCreationPriceIds(SessionInterface $session): array
    {
        $selection = $session->get(self::SESSION_CREATION_PRICES, []);
        // Older drafts store Doctrine entities. Keep their selection while detaching it from the entity graph.
        if ($selection instanceof Collection) {
            $selection = $selection->map(static fn (Price $price): int => (int) $price->getId())->getValues();
            $session->set(self::SESSION_CREATION_PRICES, $selection);
        }

        return $selection;
    }

    /**
     * Rebuilds the draft's miscellaneous invoice positions, including any tourist-tax positions.
     * The first preview preselects the active prices marked as default.
     *
     * @param array<Reservation> $reservations
     *
     * @return list<\App\Entity\InvoicePosition>
     */
    public function getMiscPricesInCreation(InvoiceService $is, array $reservations, PriceService $ps, RequestStack $requestStack): array
    {
        $session = $requestStack->getSession();
        $prices = $session->has(self::SESSION_CREATION_PRICES)
            ? array_filter($this->getPricesInCreation($requestStack), static fn (Price $price): bool => (bool) $price->getActive())
            : $ps->getUniquePricesForReservations($reservations, 1)
                ->filter(static fn (Price $price): bool => $price->getActive() && $price->getIsDefaultActiveInReservationCreation())
                ->getValues();

        $session->set(self::SESSION_CREATION_PRICES, array_values(array_map(static fn (Price $price): int => (int) $price->getId(), $prices)));
        foreach ($reservations as $reservation) {
            foreach ($prices as $price) {
                $reservation->addPrice($price);
            }
        }

        $session->set('invoicePositionsMiscellaneous', []);
        $is->prefillMiscPositionsWithReservations($reservations, $requestStack, true);

        return $session->get('invoicePositionsMiscellaneous');
    }

    /**
     * Based on given Reservation IDs the coresponding Invoices will be returned.
     * Shared invoices may appear more than once, once for each selected reservation.
     *
     * @return list<\App\Entity\Invoice>
     */
    public function getInvoicesForReservationsInProgress(): array
    {
        $ids = $this->getSelectedReservationIds();
        $totalInvoices = [];
        foreach ($ids as $reservationId) {
            $reservation = $this->em->find(Reservation::class, $reservationId);
            if (!$reservation instanceof Reservation) {
                continue;
            }
            $invoices = $reservation->getInvoices();
            if (count($invoices) > 0) {
                $totalInvoices = array_merge($totalInvoices, $invoices->toArray());
            }
        }

        return $totalInvoices;
    }

    /**
     * Collects the sum of all prices for the given reservations, e.g. to be used in templates.
     * Raw sums stay integer zero when their position list is empty. The room sum includes the
     * surcharges and discounts on the room price (further persons, guest categories), as the
     * reservation's own price overview does.
     *
     * @param array<Reservation> $reservations
     *
     * @return array{
     *     sumApartmentRaw: int|float,
     *     sumMiscRaw: int|float,
     *     totalPriceRaw: int|float,
     *     sumApartment: string,
     *     sumMisc: string,
     *     totalPrice: string,
     *     apartmentPositions: list<\App\Entity\InvoiceAppartment>,
     *     apartmentModifierPositions: list<\App\Entity\InvoicePosition>,
     *     miscPositions: list<\App\Entity\InvoicePosition>
     * }
     */
    private function getTotalPricesForTemplate(array $reservations): array
    {
        $invoicePositionsMiscellaneousArray = $this->is->buildMiscPositions($reservations, true);

        $invoicePositionsAppartmentsArray = [];
        foreach ($reservations as $reservation) {
            array_push($invoicePositionsAppartmentsArray, ...$this->is->buildAppartmentPositions($reservation));
        }
        $apartmentModifierPositions = array_values($this->is->buildApartmentModifierPositions($reservations));

        // collect sums
        $sumApartment = 0;
        $sumMisc = 0;
        /* @var $position \App\Entity\InvoicePosition */
        foreach ($invoicePositionsMiscellaneousArray as $position) {
            $sumMisc += $position->getTotalPriceRaw();
        }

        /* @var $position \App\Entity\InvoiceAppartment */
        foreach ($invoicePositionsAppartmentsArray as $position) {
            $sumApartment += $position->getTotalPriceRaw();
        }
        foreach ($apartmentModifierPositions as $position) {
            $sumApartment += $position->getTotalPriceRaw();
        }

        return [
            'sumApartmentRaw' => $sumApartment,
            'sumMiscRaw' => $sumMisc,
            'totalPriceRaw' => $sumApartment + $sumMisc,
            'sumApartment' => number_format($sumApartment, 2, ',', '.'),
            'sumMisc' => number_format($sumMisc, 2, ',', '.'),
            'totalPrice' => number_format($sumApartment + $sumMisc, 2, ',', '.'),
            'apartmentPositions' => $invoicePositionsAppartmentsArray,
            'apartmentModifierPositions' => $apartmentModifierPositions,
            'miscPositions' => $invoicePositionsMiscellaneousArray,
        ];
    }

    /**
     * Build all reservation variables required by template rendering.
     *
     * Reservations without a booker receive an empty address object. Imported and
     * partially created reservations may legitimately have no booker, and templates
     * that only use unrelated reservation data must still remain renderable.
     *
     * @param non-empty-list<Reservation> $param
     *
     * @return array<string, mixed>
     */
    public function buildTemplateRenderParams(Template $template, mixed $param): array
    {
        $reservation = $param[0];
        $address = new CustomerAddresses();
        $booker = $reservation->getBooker();
        if ($booker instanceof Customer) {
            $firstAddress = $booker->getCustomerAddresses()->first();
            if ($firstAddress instanceof CustomerAddresses) {
                $address = $firstAddress;
            }
        }

        // params need to be an array containing a list of Reservation Objects
        $params = [
            'reservation1' => $reservation,
            'address' => $address,
            'reservations' => $param,
        ];
        $prices = $this->getTotalPricesForTemplate($param);

        return array_merge($params, $prices);
    }
}
