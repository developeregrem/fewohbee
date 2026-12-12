<?php

declare(strict_types=1);

/*
 * This file is part of the guesthouse administration package.
 *
 * (c) Alexander Elchlepp <info@fewohbee.app>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Controller;

use App\Entity\Subsidiary;
use App\Service\GuestCheckIn\GuestCheckInConfigService;
use App\Service\GuestCheckIn\GuestCheckInOverviewFilter;
use App\Service\GuestCheckIn\GuestCheckInOverviewService;
use App\Service\GuestCheckIn\GuestCheckInOverviewView;
use App\Service\OperationsFilterService;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Check-ins across all days: the submissions to review, the stays still waiting for a check-in
 * and every stay of a month or of a search. Each row acts through the check-in cell of the
 * frontdesk, so both pages behave the same.
 */
#[IsGranted('ROLE_OPERATIONS')]
#[Route('/operations/checkins')]
final class GuestCheckInOverviewController extends AbstractController
{
    #[Route('', name: 'operations.checkins', methods: ['GET'])]
    public function index(
        Request $request,
        ManagerRegistry $doctrine,
        OperationsFilterService $filterService,
        GuestCheckInOverviewService $overview,
        GuestCheckInConfigService $configService,
        ClockInterface $clock,
    ): Response {
        $session = $request->getSession();
        $em = $doctrine->getManager();
        $subsidiaries = $em->getRepository(Subsidiary::class)->findAll();
        $subsidiaryId = \count($subsidiaries) > 1
            ? $filterService->resolveFilterValue($request, $session, 'checkins.subsidiary', 'subsidiary', 'all')
            : 'all';

        $today = $clock->now()->setTime(0, 0);
        $month = $this->resolveMonth($request->query->getString('month'), $today);
        $enabled = $configService->isEnabled();

        $filter = new GuestCheckInOverviewFilter(
            GuestCheckInOverviewView::ALL,
            $today,
            $month,
            $request->query->getString('search'),
            $filterService->resolveSubsidiary($em, $subsidiaryId),
        );
        // Without the online check-in there is nothing to review or wait for; a search looks
        // through every stay.
        if ($enabled && !$filter->isSearch()) {
            $requested = GuestCheckInOverviewView::tryFrom(
                $filterService->resolveFilterValue($request, $session, 'checkins.view', 'view')
            );
            $filter = $filter->withView($requested ?? $overview->defaultView($filter));
        }

        $result = $overview->build($filter, max(1, $request->query->getInt('page', 1)), $enabled);
        $stays = $result['stays'];

        $viewData = [
            'filter' => $filter,
            'stays' => $stays,
            'page' => $stays->getPageNumber(),
            'pages' => $stays->getPageCount(),
            'checkInStates' => $result['states'],
            'counts' => $result['counts'],
            'invitedAt' => $result['invitedAt'],
            'invitable' => $result['invitable'],
            'missingData' => $result['missing'],
            'views' => GuestCheckInOverviewView::cases(),
            'monthLabel' => $this->monthLabel($month, $request->getLocale()),
            'previousMonth' => $month->modify('-1 month')->format('Y-m'),
            'nextMonth' => $month->modify('+1 month')->format('Y-m'),
            'currentMonth' => $month->format('Y-m'),
            'subsidiaries' => $subsidiaries,
            'selectedSubsidiaryId' => $subsidiaryId,
            'guestCheckInEnabled' => $enabled,
        ];

        // Typing in the search field reloads the list only.
        if ($request->isXmlHttpRequest()) {
            return $this->render('Operations/CheckIns/_content.html.twig', $viewData);
        }

        return $this->render('Operations/CheckIns/index.html.twig', $viewData);
    }

    /** The month asked for as "YYYY-MM", else the current one; always its first day. */
    private function resolveMonth(string $value, \DateTimeImmutable $today): \DateTimeImmutable
    {
        $month = 1 === preg_match('/^\d{4}-\d{2}$/', $value)
            ? \DateTimeImmutable::createFromFormat('!Y-m', $value, $today->getTimezone())
            : false;

        return $month instanceof \DateTimeImmutable ? $month : $today->modify('first day of this month');
    }

    private function monthLabel(\DateTimeImmutable $month, string $locale): string
    {
        $formatter = new \IntlDateFormatter($locale, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $month->getTimezone(), null, 'LLLL yyyy');

        return (string) $formatter->format($month);
    }
}
