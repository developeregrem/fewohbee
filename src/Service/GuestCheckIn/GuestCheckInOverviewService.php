<?php

declare(strict_types=1);

namespace App\Service\GuestCheckIn;

use App\Entity\Enum\GuestCheckInStatus;
use App\Entity\Reservation;
use App\Repository\GuestCheckInRepository;
use App\Repository\ReservationRepository;
use Doctrine\ORM\Tools\Pagination\WindowPage;

/**
 * Builds the check-in overview: one page of stays with the check-in state of each, and how many
 * stays the work-list chips hold. Reads reservations, guests and check-ins as they are; nothing
 * is copied.
 *
 * Stays that have not ended also say when the invitation went out, while the check-in is open,
 * and what their guest records lack, unless a submission waiting for review will fill it in.
 */
final class GuestCheckInOverviewService
{
    public const PER_PAGE = 20;

    public function __construct(
        private readonly ReservationRepository $reservations,
        private readonly GuestCheckInRepository $checkIns,
        private readonly GuestCheckInInvitationService $invitations,
        private readonly GuestCheckInMissingDataService $missingData,
    ) {
    }

    /**
     * The view to open with when none was asked for: the submissions to review if there are any,
     * the stays still waiting for a check-in otherwise.
     */
    public function defaultView(GuestCheckInOverviewFilter $filter): GuestCheckInOverviewView
    {
        return $this->reservations->countForCheckInOverview($filter->withView(GuestCheckInOverviewView::REVIEW)) > 0
            ? GuestCheckInOverviewView::REVIEW
            : GuestCheckInOverviewView::PENDING;
    }

    /**
     * @return array{
     *     stays: WindowPage<Reservation>,
     *     states: array<int, array{status: GuestCheckInStatus, atDesk: bool}>,
     *     counts: array<string, int>,
     *     invitedAt: array<int, \DateTimeImmutable>,
     *     invitable: array<int, true>,
     *     missing: array<int, GuestCheckInMissingData>,
     * } counts are keyed by view value and only filled for the work-list chips when asked for;
     *   invitedAt, invitable and missing are keyed by reservation id
     */
    public function build(GuestCheckInOverviewFilter $filter, int $page, bool $withCounts): array
    {
        $stays = $this->reservations->findForCheckInOverview($filter, $page, self::PER_PAGE);
        $ids = array_values(array_map(static fn (Reservation $reservation): int => (int) $reservation->getId(), $stays->getItems()));

        $counts = [];
        if ($withCounts) {
            foreach ([GuestCheckInOverviewView::REVIEW, GuestCheckInOverviewView::PENDING] as $view) {
                $counts[$view->value] = $view === $filter->view
                    ? $stays->getTotalCount()
                    : $this->reservations->countForCheckInOverview($filter->withView($view));
            }
        }

        $states = $this->checkIns->findStatesForReservations($ids);
        $current = [];
        $open = [];
        foreach ($stays->getItems() as $reservation) {
            $id = (int) $reservation->getId();
            $status = $states[$id]['status'] ?? GuestCheckInStatus::OPEN;
            // Once departed there is nothing left to ask; an event space has no overnight guests.
            if ($reservation->getEndDate() < $filter->today || $reservation->isEventSpace()) {
                continue;
            }
            if (GuestCheckInStatus::SUBMITTED !== $status) {
                $current[] = $reservation;
            }
            if (GuestCheckInStatus::OPEN === $status) {
                $open[] = $id;
            }
        }

        return [
            'stays' => $stays,
            'states' => $states,
            'counts' => $counts,
            'invitedAt' => $this->invitations->lastSentAtForReservations($open),
            'invitable' => $this->invitations->invitableReservations($stays->getItems(), $states),
            'missing' => $this->missingData->find($current),
        ];
    }
}
