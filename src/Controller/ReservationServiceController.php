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

namespace App\Controller;

use App\Dto\CalendarEntryViolation;
use App\Dto\Pricing\PricePromise;
use App\Entity\Appartment;
use App\Entity\CalendarEntry;
use App\Entity\Correspondence;
use App\Entity\Customer;
use App\Entity\Enum\IDCardType;
use App\Entity\GuestCategory;
use App\Entity\Invoice;
use App\Entity\Price;
use App\Entity\Reservation;
use App\Entity\ReservationOrigin;
use App\Entity\ReservationStatus;
use App\Entity\RoomBlock;
use App\Entity\Subsidiary;
use App\Entity\Template;
use App\Entity\User;
use App\Event\ReservationCreatedEvent;
use App\Form\CalendarEntryType;
use App\Form\ReservationMetaType;
use App\Repository\CalendarEntryRepository;
use App\Repository\CalendarRepository;
use App\Service\AppSettingsService;
use App\Service\AvailabilityService;
use App\Service\Calendar\Entry\CalendarEntryService;
use App\Service\Calendar\PublicHolidayService;
use App\Service\Calendar\Sync\ImportedReservationSynchronizer;
use App\Service\CSRFProtectionService;
use App\Service\CustomerService;
use App\Service\EInvoice\EInvoiceReadinessService;
use App\Service\GuestCheckIn\GuestCheckInReviewService;
use App\Service\Invoice\InvoiceMailService;
use App\Service\InvoiceService;
use App\Service\PriceService;
use App\Service\Pricing\PricePromiseService;
use App\Service\ReservationObject;
use App\Service\ReservationPeriodService;
use App\Service\Reservation\ReservationConfirmationService;
use App\Service\Reservation\ReservationMailRecipientResolver;
use App\Service\ReservationService;
use App\Service\ReservationTableDecorationService;
use App\Service\ReservationTableService;
use App\Service\Setup\SetupChecklistService;
use App\Service\TemplatesService;
use App\Service\TouristTaxService;
use App\Workflow\WorkflowSkippedException;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('ROLE_RESERVATIONS_RO')] // ROLE_RESERVATIONS is included
#[Route('/reservation')]
class ReservationServiceController extends AbstractController
{
    private const EMAIL_DRAFT_SESSION_KEY = 'reservationEmailDraft';

    /** @var int */
    private $perPage = 15;

    public function __construct(
        private readonly AppSettingsService $appSettings,
    ) {
    }

    /**
     * Index Action start page.
     *
     * @return Response
     */
    #[Route('/', name: 'start', methods: ['GET'])]
    public function indexAction(ManagerRegistry $doctrine, RequestStack $requestStack, PublicHolidayService $cs, SetupChecklistService $setup)
    {
        $em = $doctrine->getManager();
        $objects = $em->getRepository(Subsidiary::class)->findAll();

        $todayDate = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        $daysSinceMonday = ((int) $todayDate->format('N')) - 1;
        $today = $todayDate->modify('-'.$daysSinceMonday.' days')->getTimestamp();
        $start = $requestStack->getSession()->get('reservation-overview-start', $today);
        $interval = $requestStack->getSession()->get('reservation-overview-interval', 30);

        $year = $requestStack->getSession()->get('reservation-overview-year', date('Y'));

        $objectId = $requestStack->getSession()->get('reservation-overview-objectid', 'all');

        $apartments = $em->getRepository(Appartment::class)->findAllByProperty($objectId);
        $firstApartmentId = isset($apartments[0]) ? $apartments[0]->getId() : 0;
        $selectedApartmentId = $requestStack->getSession()->get('reservation-overview-apartment', $firstApartmentId);

        $show = $requestStack->getSession()->get('reservation-overview', 'table');
        $hasExplicitYearlyApartmentRequested = (bool) $requestStack->getSession()->get('reservation-overview-explicit-yearly-apartment-requested', false);
        $requestStack->getSession()->remove('reservation-overview-explicit-yearly-apartment-requested');
        $showCanceled = (bool) $requestStack->getSession()->get('reservation-overview-show-canceled', false);
        $showCalendarEntries = (bool) $requestStack->getSession()->get('reservation-overview-show-calendar-entries', true);
        $conflictCount = $em->getRepository(Reservation::class)->countActiveConflicts();
        $reviewCount = $em->getRepository(Reservation::class)->countImportedWithoutBooker();
        $alertCount = $conflictCount + $reviewCount;

        return $this->render('Reservations/index.html.twig', [
            'objects' => $objects,
            'today' => $start,
            'interval' => $interval,
            'year' => $year,
            'selectedApartmentId' => $selectedApartmentId,
            'apartments' => $apartments,
            'objectId' => $objectId,
            'holidayCountries' => $cs->getHolidayCountries($requestStack->getCurrentRequest()->getLocale()),
            'selectedCountry' => 'DE',
            'selectedSubdivision' => 'all',
            'show' => $show,
            'hasExplicitYearlyApartmentRequested' => $hasExplicitYearlyApartmentRequested,
            'showCanceled' => $showCanceled,
            'showCalendarEntries' => $showCalendarEntries,
            'setupChecklist' => $this->isGranted('ROLE_ADMIN') ? $setup->getChecklist() : null,
            'conflictCount' => $alertCount,
            'hasConflicts' => $conflictCount > 0,
        ]);
    }

    /**
     * Triggered by the buttons to switch reservation view table/yearly.
     */
    #[Route('/view/{show}/{apartmentId}', name: 'start.toggle.view', defaults: ['apartmentId' => null], requirements: ['show' => 'table|yearly', 'apartmentId' => '\\d+'], methods: ['GET'])]
    public function indexActionToggle(RequestStack $requestStack, Request $request, string $show, ?int $apartmentId = null): Response
    {
        if ('yearly' === $show) {
            $hasExplicitYearlyApartmentRequested = null !== $apartmentId;
            if (null !== $apartmentId) {
                $requestStack->getSession()->set('reservation-overview-apartment', $apartmentId);
            }

            $requestStack->getSession()->set('reservation-overview-explicit-yearly-apartment-requested', $hasExplicitYearlyApartmentRequested);
            $requestStack->getSession()->set('reservation-overview', 'yearly');
        } else {
            $requestStack->getSession()->remove('reservation-overview-explicit-yearly-apartment-requested');
            $requestStack->getSession()->set('reservation-overview', 'table');
        }

        return $this->forward('App\Controller\ReservationServiceController::indexAction');
    }

    /**
     * Gets the reservation overview.
     */
    #[Route('/table', name: 'reservations.get.table', methods: ['GET'])]
    public function getTableAction(ManagerRegistry $doctrine, RequestStack $requestStack, Request $request, ReservationTableService $tableService, ReservationTableDecorationService $decorationService): Response
    {
        $year = $request->query->get('year', null);
        if (null === $year) {
            return $this->_handleTableRequest($doctrine, $requestStack, $request, $tableService, $decorationService);
        }

        return $this->_handleTableYearlyRequest($doctrine, $requestStack, $request);
    }

    /**
     * Displays the regular table overview based on a start date and a period.
     */
    private function _handleTableRequest(ManagerRegistry $doctrine, RequestStack $requestStack, Request $request, ReservationTableService $tableService, ReservationTableDecorationService $decorationService): Response
    {
        $em = $doctrine->getManager();
        $date = $request->query->get('start');
        $interval = $request->query->get('interval');
        $objectId = $request->query->get('object');
        $holidayCountry = $request->query->get('holidayCountry', 'DE');
        $selectedSubdivision = $request->query->get('holidaySubdivision', 'all');
        $showCanceledParam = $request->query->get('showCanceled');
        $showCalendarEntriesParam = $request->query->get('showCalendarEntries');

        if (null == $date) {
            $dateRef = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
            $daysSinceMonday = ((int) $dateRef->format('N')) - 1;
            $date = $dateRef->modify('-'.$daysSinceMonday.' days')->getTimestamp();
        } else {
            $date = strtotime($date.' UTC');   // set timezone to UTC to ignore daylight saving changes
        }

        if (null == $interval) {
            $interval = 30;
        } elseif ($interval < 6) {
            // 6 is one week, the week view: buildDays() is inclusive, so Monday to Sunday
            $interval = 6;
        } elseif ($interval > 180) {
            $interval = 180;
        } else {
            $interval = (int) $interval;
        }

        $appartments = $em->getRepository(Appartment::class)->findAllByProperty($objectId ?? 'all');

        $requestStack->getSession()->set('reservation-overview-start', $date);
        $requestStack->getSession()->set('reservation-overview-interval', $interval);
        $requestStack->getSession()->set('reservation-overview-objectid', $objectId);
        $requestStack->getSession()->set('reservation-overview', 'table');
        if (null !== $showCanceledParam) {
            $requestStack->getSession()->set('reservation-overview-show-canceled', '1' === $showCanceledParam || 'true' === $showCanceledParam);
        }
        if (null !== $showCalendarEntriesParam) {
            $requestStack->getSession()->set('reservation-overview-show-calendar-entries', '1' === $showCalendarEntriesParam || 'true' === $showCalendarEntriesParam);
        }

        // Build the grid using the new service (single bulk query instead of N+1)
        $startDate = new \DateTimeImmutable(date('Y-m-d', $date), new \DateTimeZone('UTC'));
        $endDate = $startDate->modify('+'.$interval.' days');
        $showCanceled = (bool) $requestStack->getSession()->get('reservation-overview-show-canceled', false);
        $showCalendarEntries = (bool) $requestStack->getSession()->get('reservation-overview-show-calendar-entries', true);
        $statusMode = $showCanceled ? 'non_blocking' : 'blocking';

        $allReservations = $em->getRepository(Reservation::class)
            ->loadReservationsForApartments($startDate, $endDate, $appartments, $statusMode);

        // blocks are independent of the reservation status mode -> always load them
        $allBlocks = $em->getRepository(RoomBlock::class)
            ->findForApartments($startDate, $endDate, $appartments);

        // A selected subdivision narrows the holiday set; "all" keeps the
        // whole country's (mirrors what the template used to decide).
        $holidayRegion = 'all' === $selectedSubdivision ? $holidayCountry : $selectedSubdivision;

        $grid = $tableService->buildGrid(
            $appartments,
            $startDate,
            $interval,
            $allReservations,
            'all' === $objectId || null === $objectId,
            $allBlocks,
            $decorationService->buildForDays(
                $tableService->buildDays($startDate, $interval),
                $holidayRegion,
                $request->getLocale(),
                $showCalendarEntries,
                $this->isGranted('ROLE_RESERVATIONS'),
            ),
        );

        return $this->render('Reservations/reservation_table.html.twig', [
            'grid' => $grid,
            'appartments' => $appartments,
            'today' => $date,
            'interval' => $interval,
            'holidayCountry' => $holidayCountry,
            'selectedSubdivision' => $selectedSubdivision,
            'objectId' => $objectId,
            'showCalendarEntries' => $showCalendarEntries,
        ]);
    }

    /**
     * Loads the actual table based on a given year and apartment.
     *
     * @throws NotFoundHttpException
     */
    private function _handleTableYearlyRequest(ManagerRegistry $doctrine, RequestStack $requestStack, Request $request): Response
    {
        $em = $doctrine->getManager();
        $objectId = $request->query->get('object');
        $year = $request->query->get('year', date('Y'));
        $apartmentId = $request->query->get('apartment');
        $showCanceledParam = $request->query->get('showCanceled');
        if (null == $apartmentId) {
            $apartments = $em->getRepository(Appartment::class)->findAllByProperty($objectId);
            $apartmentId = isset($apartments[0]) ? $apartments[0]->getId() : 0;
        }
        $apartment = $em->getRepository(Appartment::class)->find($apartmentId);

        if (!$apartment instanceof Appartment || !$apartment->isActive()) {
            throw new NotFoundHttpException();
        }

        if (!preg_match('/[0-9]{4}/', $year)) {
            throw new NotFoundHttpException();
        }

        $requestStack->getSession()->set('reservation-overview-objectid', $objectId);
        $requestStack->getSession()->set('reservation-overview-year', $year);
        $requestStack->getSession()->set('reservation-overview-apartment', $apartment->getId());
        $requestStack->getSession()->set('reservation-overview', 'yearly');
        if (null !== $showCanceledParam) {
            $requestStack->getSession()->set('reservation-overview-show-canceled', '1' === $showCanceledParam || 'true' === $showCanceledParam);
        }

        return $this->render('Reservations/reservation_table_year.html.twig', [
            'year' => $year,
            'apartment' => $apartment,
            // "holidayCountry" => $holidayCountry,
            // 'selectedSubdivision' => $selectedSubdivision
        ]);
    }

    /**
     * @return Response
     */
    #[Route('/table/settings', name: 'reservations.table.settings', methods: ['POST'])]
    public function tableSettingsAction(ManagerRegistry $doctrine, RequestStack $requestStack, PublicHolidayService $cs)
    {
        $em = $doctrine->getManager();
        $request = $requestStack->getCurrentRequest();
        $objects = $em->getRepository(Subsidiary::class)->findAll();
        $selectedCountry = $request->request->get('holidayCountry', 'DE');
        $selectedSubdivision = $request->request->get('holidaySubdivision', 'all');
        $showCanceledParam = $request->request->get('showCanceled');
        $showCalendarEntriesParam = $request->request->get('showCalendarEntries');
        $requestStack->getSession()->set('reservation-overview', 'table');
        if (null !== $showCanceledParam) {
            $requestStack->getSession()->set('reservation-overview-show-canceled', '1' === $showCanceledParam || 'true' === $showCanceledParam);
        }
        if (null !== $showCalendarEntriesParam) {
            $requestStack->getSession()->set('reservation-overview-show-calendar-entries', '1' === $showCalendarEntriesParam || 'true' === $showCalendarEntriesParam);
        }

        $objectId = $requestStack->getSession()->get('reservation-overview-objectid', 'all');
        $showCanceled = (bool) $requestStack->getSession()->get('reservation-overview-show-canceled', false);
        $showCalendarEntries = (bool) $requestStack->getSession()->get('reservation-overview-show-calendar-entries', true);

        return $this->render('Reservations/reservation_table_settings_input_fields.html.twig', [
            'objects' => $objects,
            'objectId' => $objectId,
            'holidayCountries' => $cs->getHolidayCountries($requestStack->getCurrentRequest()->getLocale()),
            'selectedCountry' => $selectedCountry,
            'selectedSubdivision' => $selectedSubdivision,
            'showCanceled' => $showCanceled,
            'showCalendarEntries' => $showCalendarEntries,
        ]);
    }

    /**
     * Shows the first form in the create reservation process, where you select a period and an appartment.
     *
     * @return Response
     */
    #[Route('/select/appartment', name: 'reservations.select.appartment', methods: ['GET'])]
    public function showSelectAppartmentsFormAction(ManagerRegistry $doctrine, RequestStack $requestStack, ReservationService $rs, Request $request)
    {
        $em = $doctrine->getManager();
        if (0 === $em->getRepository(ReservationOrigin::class)->count([])) {
            return $this->render('Reservations/reservation_form_missing_origin.html.twig');
        }

        $objects = $em->getRepository(Subsidiary::class)->findAll();
        $reservationStatus = $em->getRepository(ReservationStatus::class)->findAll();

        if ('true' == $request->query->get('createNewReservation')) {
            $newReservationsInformationArray = [];
            $requestStack->getSession()->set('reservationInCreation', $newReservationsInformationArray);
            $requestStack->getSession()->set('customersInReservation', []);
            $requestStack->getSession()->remove('customersInReservation');    // unset
            $requestStack->getSession()->remove(ReservationService::SESSION_CREATION_PRICES);
            $requestStack->getSession()->remove(ReservationService::SESSION_CREATION_DETAILS);
        } else {
            $newReservationsInformationArray = $requestStack->getSession()->get('reservationInCreation', []);
        }

        if (0 != count($newReservationsInformationArray)) {
            $objectHasAppartments = true;
        } else {
            $objectHasAppartments = false;
        }

        $reservations = $rs->createReservationsFromReservationInformationArray($newReservationsInformationArray);
        $guestCategories = $em->getRepository(GuestCategory::class)->findActiveOrdered();
        $guestCategoriesById = [];
        foreach ($guestCategories as $guestCategory) {
            $guestCategoriesById[$guestCategory->getId()] = $guestCategory;
        }

        return $this->render('Reservations/reservation_form_select_period_and_appartment.html.twig', [
            'objects' => $objects,
            'objectSelected' => $request->query->get('object'),
            'objectHasAppartments' => $objectHasAppartments,
            'reservations' => $reservations,
            'reservationStatus' => $reservationStatus,
            'guestCategories' => $guestCategories,
            'guestCategoriesById' => $guestCategoriesById,
        ]);
    }

    /**
     * Gets the available appartments in the reservation process for the given period.
     */
    #[Route('/appartments/available/get', name: 'reservations.get.available.appartments', methods: ['POST'])]
    public function getAvailableAppartmentsAction(
        ManagerRegistry $doctrine,
        ReservationService $rs,
        ReservationPeriodService $periodService,
        Request $request,
    ): Response {
        $em = $doctrine->getManager();
        $period = $periodService->parse(
            $request->request->getString('from'),
            $request->request->getString('end'),
        );

        $apartments = $rs->getAvailableApartments(
            $period->start,
            $period->end,
            null,
            $request->request->getString('object', 'all'),
        );
        $reservationStatus = $em->getRepository(ReservationStatus::class)->findAll();
        $guestCategories = $em->getRepository(GuestCategory::class)->findActiveOrdered();

        return $this->render('Reservations/reservation_form_show_available_appartments.html.twig', [
            'appartments' => $apartments,
            'period' => $period,
            'reservationStatus' => $reservationStatus,
            'guestCategories' => $guestCategories,
        ]);
    }

    /**
     * Gets the available appartments in the edit process of a reservation for the given period.
     */
    #[Route('/edit/available/get', name: 'reservations.get.edit.available.appartments', methods: ['POST'])]
    public function getEditAvailableAppartmentsAction(
        ManagerRegistry $doctrine,
        Request $request,
        ReservationService $rs,
        ReservationPeriodService $periodService,
    ): Response {
        $em = $doctrine->getManager();
        $period = $periodService->parse(
            $request->request->getString('from'),
            $request->request->getString('end'),
        );
        // A booking keeps its kind of room, so only rooms of the same kind are offered.
        $edited = $em->getRepository(Reservation::class)->find($request->request->getInt('reservation-id'));

        $apartments = $rs->getAvailableApartments(
            $period->start,
            $period->end,
            null,
            $request->request->getString('object', 'all'),
            $edited instanceof Reservation ? $edited->isEventSpace() : null,
        );
        $reservationStatus = $em->getRepository(ReservationStatus::class)->findAll();
        $guestCategories = $em->getRepository(GuestCategory::class)->findActiveOrdered();
        $guestCountsRaw = $request->request->get('guestCounts', '{}');
        $guestCounts = is_string($guestCountsRaw) ? (json_decode($guestCountsRaw, true) ?: []) : [];
        $reservation = [
            'guestCounts' => $guestCounts,
            'persons' => (int) $request->request->get('persons', 0),
            'adultRuleOverride' => (bool) $request->request->get('adultRuleOverride', false),
            'reservationStatus' => ['id' => (int) $request->request->get('status', 0)],
        ];

        return $this->render('Reservations/reservation_form_edit_show_available_appartments.html.twig', [
            'appartments' => $apartments,
            'period' => $period,
            'reservationStatus' => $reservationStatus,
            'guestCategories' => $guestCategories,
            'reservation' => $reservation,
        ]);
    }

    /**
     * Adds an Appartment to the selected ones in the reservation process.
     */
    #[Route('/appartments/add/to/reservation', name: 'reservations.add.appartment.to.reservation', methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function addAppartmentToReservationAction(
        ManagerRegistry $doctrine,
        HttpKernelInterface $kernel,
        RequestStack $requestStack,
        ReservationPeriodService $periodService,
        ReservationService $rs,
        Request $request,
    ): Response {
        $newReservationsInformationArray = $requestStack->getSession()->get('reservationInCreation');

        if (null != $request->request->get('appartmentid')) {
            $period = $periodService->forRoom(
                $periodService->parse(
                    $request->request->getString('from'),
                    $request->request->getString('end'),
                ),
                $doctrine->getManager()->getRepository(Appartment::class)->find($request->request->getInt('appartmentid')),
            );
            $reservationObject = new ReservationObject(
                $request->request->get('appartmentid'),
                $period->start->format('Y-m-d'),
                $period->end->format('Y-m-d'),
                // The status of the whole booking is chosen in the preview
                $request->request->get('status', $rs->getDefaultSelectableReservationStatusId()),
                (int) $request->request->get('persons', 0)
            );
            $guestCountsRaw = $request->request->get('guestCounts', '{}');
            $guestCounts = is_string($guestCountsRaw) ? (json_decode($guestCountsRaw, true) ?: []) : [];
            $reservationObject->setGuestCounts($guestCounts);
            $reservationObject->setAdultRuleOverride((bool) $request->request->get('adultRuleOverride', false));
            $reservationObject->setKurtaxeWaived((bool) $request->request->get('kurtaxeWaived', false));
            $newReservationsInformationArray[] = $reservationObject;
            $requestStack->getSession()->set('reservationInCreation', $newReservationsInformationArray);
        }

        $request2 = $request->duplicate([], []);
        $request2->attributes->set('_controller', 'App\Controller\ReservationServiceController::showSelectAppartmentsFormAction');

        return $kernel->handle($request2, HttpKernelInterface::SUB_REQUEST);
    }

    /**
     * Adds one or more Appartments to create a reservation if user selects period in reservation table (mouse).
     * Supports single apartment (appartmentid, from, end) or multiple apartments (apartments[]).
     */
    #[Route('/appartments/selectable/add/to/reservation', name: 'reservations.add.appartment.to.reservation.selectable', methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function addAppartmentToReservationSelectableAction(
        ManagerRegistry $doctrine,
        HttpKernelInterface $kernel,
        RequestStack $requestStack,
        Request $request,
        ReservationService $rs,
        ReservationPeriodService $periodService,
    ): Response {
        if ('true' == $request->request->get('createNewReservation')) {
            $newReservationsInformationArray = [];
            $requestStack->getSession()->set('reservationInCreation', $newReservationsInformationArray);
            $requestStack->getSession()->remove('customersInReservation');
            $requestStack->getSession()->remove(ReservationService::SESSION_CREATION_PRICES);
            $requestStack->getSession()->remove(ReservationService::SESSION_CREATION_DETAILS);
        } else {
            $newReservationsInformationArray = $requestStack->getSession()->get('reservationInCreation', []);
        }

        $em = $doctrine->getManager();
        $defaultStatusId = $rs->getDefaultSelectableReservationStatusId();

        // Build list of apartments to add: supports both single and multi-apartment requests
        $apartmentsToAdd = [];
        $multiApartments = $request->request->all('apartments');
        if (!empty($multiApartments)) {
            foreach ($multiApartments as $apt) {
                if (!is_array($apt)) {
                    $apartmentsToAdd[] = ['id' => null, 'from' => '', 'end' => ''];
                    continue;
                }

                $apartmentId = $apt['id'] ?? null;
                $apartmentsToAdd[] = [
                    'id' => is_int($apartmentId) || is_string($apartmentId) ? $apartmentId : null,
                    'from' => is_string($apt['from'] ?? null) ? $apt['from'] : '',
                    'end' => is_string($apt['end'] ?? null) ? $apt['end'] : '',
                ];
            }
        } elseif (null != $request->request->get('appartmentid')) {
            $apartmentsToAdd[] = [
                'id' => $request->request->get('appartmentid'),
                'from' => $request->request->get('from'),
                'end' => $request->request->get('end'),
            ];
        }

        $hasConflict = false;
        foreach ($apartmentsToAdd as $aptData) {
            $input = $periodService->parse(
                is_string($aptData['from'] ?? null) ? $aptData['from'] : '',
                is_string($aptData['end'] ?? null) ? $aptData['end'] : '',
            );

            $room = $em->getRepository(Appartment::class)->find($aptData['id'] ?? null);
            if (!$room instanceof Appartment || !$room->isActive()) {
                $hasConflict = true;
                continue;
            }
            // The last selected cell is the departure day, for an event space the last day.
            $period = $periodService->forRoom($input, $room);
            $isselactable = $rs->isApartmentAvailable($period->start, $period->end, $room, 0);
            if ($isselactable) {
                $newReservationsInformationArray[] = new ReservationObject(
                    $aptData['id'],
                    $period->start->format('Y-m-d'),
                    $period->end->format('Y-m-d'),
                    $request->request->get('status', $defaultStatusId),
                    $room->getBedsMax()
                );
            } else {
                $hasConflict = true;
            }
        }

        if ($hasConflict) {
            $this->addFlash('warning', 'reservation.flash.update.conflict');
        }

        if (!empty($newReservationsInformationArray)) {
            $requestStack->getSession()->set('reservationInCreation', $newReservationsInformationArray);
        }

        $request2 = $request->duplicate([], []);
        $request2->attributes->set('_controller', 'App\Controller\ReservationServiceController::showSelectAppartmentsFormAction');

        return $kernel->handle($request2, HttpKernelInterface::SUB_REQUEST);
    }

    /**
     * Deletes an Appartment from the selection.
     *
     * @return Response
     */
    #[Route('/appartments/remove/from/reservation', name: 'reservations.remove.appartment.from.reservation', methods: ['POST'])]
    public function removeAppartmentFromReservationAction(HttpKernelInterface $kernel, RequestStack $requestStack, Request $request)
    {
        $newReservationsInformationArray = $requestStack->getSession()->get('reservationInCreation', []);
        unset($newReservationsInformationArray[$request->request->get('appartmentid')]);
        // The step shows the rooms numbered from 0 and sends that number back; keep the keys alike
        $requestStack->getSession()->set('reservationInCreation', array_values($newReservationsInformationArray));

        $request2 = $request->duplicate([], []);
        $request2->attributes->set('_controller', 'App\Controller\ReservationServiceController::showSelectAppartmentsFormAction');

        return $kernel->handle($request2, HttpKernelInterface::SUB_REQUEST);
    }

    /**
     * Modifys the Appartment options of a selected a Appartment.
     *
     * @return Response
     */
    #[Route('/appartments/modify/options', name: 'reservations.modify.appartment.options', methods: ['POST'])]
    public function modifyAppartmentOptionsAction(HttpKernelInterface $kernel, RequestStack $requestStack, Request $request, ReservationService $rs)
    {
        $newReservationsInformationArray = $requestStack->getSession()->get('reservationInCreation', []);
        $selectionIndex = $request->request->get('appartmentid');
        $newReservationInformation = is_array($newReservationsInformationArray)
            ? ($newReservationsInformationArray[$selectionIndex] ?? null)
            : null;

        if ($newReservationInformation instanceof ReservationObject) {
            $guestCountsRaw = $request->request->get('guestCounts', '{}');
            $guestCounts = is_string($guestCountsRaw) ? (json_decode($guestCountsRaw, true) ?: []) : [];
            $newReservationInformation->setGuestCounts($guestCounts);
            $newReservationInformation->setPersons([] !== $guestCounts
                ? $rs->computePersonsFromCounts($guestCounts)
                : (int) $request->request->get('persons', 0));
            $newReservationInformation->setAdultRuleOverride((bool) $request->request->get('adultRuleOverride', false));
            $newReservationInformation->setKurtaxeWaived((bool) $request->request->get('kurtaxeWaived', false));

            $requestStack->getSession()->set('reservationInCreation', $newReservationsInformationArray);
        } else {
            $this->addFlash('warning', 'reservation.no.selected.appartments');
        }

        $request2 = $request->duplicate([], []);
        $request2->attributes->set('_controller', 'App\Controller\ReservationServiceController::showSelectAppartmentsFormAction');

        return $kernel->handle($request2, HttpKernelInterface::SUB_REQUEST);
    }

    /**
     * Shows the form for selecting a booker for the reservation.
     *
     * @return Response
     */
    #[Route('/select/customer', name: 'reservations.select.customer', methods: ['POST'])]
    public function selectCustomerAction(ManagerRegistry $doctrine, RequestStack $requestStack, Request $request)
    {
        $em = $doctrine->getManager();
        $newReservationsInformationArray = $requestStack->getSession()->get('reservationInCreation');
        $customerId = array_values($newReservationsInformationArray)[0]->getCustomerId();

        if (null != $customerId) {
            $customer = $em->getRepository(Customer::class)->findById($customerId)[0];
        } else {
            $customer = null;
        }

        return $this->render('Reservations/reservation_form_select_customer.html.twig', [
            'customer' => $customer,
        ]);
    }

    /**
     * Gets all Customers which fit the given criteria.
     *
     * @return Response
     */
    #[Route('/customers/get', name: 'reservations.get.customers', methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function getCustomersAction(ManagerRegistry $doctrine, Request $request)
    {
        $search = $request->request->get('lastname', '');
        $page = $request->request->get('page', 1);

        $em = $doctrine->getManager();
        $customers = $em->getRepository(Customer::class)->getCustomersLike('%'.$search.'%', $page, $this->perPage);
        $page = $customers->getPageNumber();

        // calculate the number of pages for pagination
        $pages = ceil($customers->getTotalCount() / $this->perPage);

        return $this->render('Reservations/reservation_form_show_customers.html.twig', [
            'customers' => $customers,
            'page' => $page,
            'pages' => $pages,
            'search' => $search,
        ]);
    }

    /**
     * Shows the form for creating a new customer.
     *
     * @return Response
     */
    #[Route('/customers/new', name: 'reservations.get.customer.new.form', methods: ['POST'])]
    public function getNewCustomerFormAction(ManagerRegistry $doctrine, CSRFProtectionService $csrf, Request $request)
    {
        $em = $doctrine->getManager();
        // Get the country names for a locale
        $countries = Countries::getNames($request->getLocale());

        $customer = new Customer();
        $customer->setId('new');

        $customersForTemplate = $em->getRepository(Customer::class)->getLastCustomers(5);

        return $this->render('Customers/customer_form_create_input_fields.html.twig', [
            'token' => $csrf->getCSRFTokenForForm(),
            'countries' => $countries,
            'customer' => $customer,
            'customersForTemplate' => $customersForTemplate,
            'addresstypes' => CustomerServiceController::$addessTypes,
            'cardTypes' => IDCardType::cases(),
            'withController' => true,
        ]);
    }

    /**
     * Creates a new customer and continues to the new reservation preview.
     *
     * @return Response
     */
    #[Route('/customers/create', name: 'reservations.get.customer.create', methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function createNewCustomerAction(ManagerRegistry $doctrine, HttpKernelInterface $kernel, CSRFProtectionService $csrf, CustomerService $cs, Request $request)
    {
        $em = $doctrine->getManager();

        $customer = $cs->getCustomerFromForm($request);

        $em->persist($customer);
        $em->flush();

        // $request->request->set("customerid", $customer->getId());
        // $subRequest = Request::create('/reservations/reservation/new/preview', 'POST', $request->request->all());
        $request2 = $request->duplicate([], []);
        $request2->attributes->set('_controller', 'App\Controller\ReservationServiceController::previewNewReservationAction');
        $request2->request->add(['customerid' => $customer->getId()]);

        return $kernel->handle($request2, HttpKernelInterface::SUB_REQUEST);
    }

    /**
     * Creates a preview of the new reservation, where the user can add additional guests to the reservation.
     *
     * @return Response
     */
    #[Route('/reservation/new/preview', name: 'reservations.create.preview', methods: ['POST'])]
    public function previewNewReservationAction(ManagerRegistry $doctrine, CSRFProtectionService $csrf, RequestStack $requestStack, InvoiceService $is, ReservationService $rs, PriceService $ps, TouristTaxService $touristTaxService, Request $request)
    {
        $em = $doctrine->getManager();
        $origins = $em->getRepository(ReservationOrigin::class)->findAll();
        if ([] === $origins) {
            return $this->render('Reservations/reservation_form_missing_origin.html.twig');
        }

        $tab = $request->request->get('tab', 'booker');

        if (null != $request->request->get('customerid')) {
            $bookerId = $request->request->get('customerid');
            $requestStack->getSession()->set('booker', $bookerId);
        } else {
            $bookerId = $requestStack->getSession()->get('booker');
        }
        $booker = $em->getRepository(Customer::class)->find($bookerId);

        $newReservationsInformationArray = $requestStack->getSession()->get('reservationInCreation');
        $rs->setCustomerInReservationInformationArray($newReservationsInformationArray, $booker);
        $requestStack->getSession()->set('reservationInCreation', $newReservationsInformationArray);

        $reservations = $rs->createReservationsFromReservationInformationArray($newReservationsInformationArray);

        $customers = [];
        $customersInSession = $requestStack->getSession()->get('customersInReservation');

        if (is_array($customersInSession)) {
            foreach ($customersInSession as $customer) {
                $customers[] = ['c' => $em->getRepository(Customer::class)->find($customer['id']),
                    'appartmentId' => $customer['appartmentId'], ];
            }
        } else {
            // initial set booker as customer (guest in room)
            $customersInReservation = [];
            foreach ($reservations as $reservation) {
                $customersInReservation[] = ['id' => $booker->getId(), 'appartmentId' => $reservation->getAppartment()->getId()];
                $customers[] = ['c' => $booker, 'appartmentId' => $reservation->getAppartment()->getId()];
            }
            $requestStack->getSession()->set('customersInReservation', $customersInReservation);
        }

        // Times, status, origin and remark as the preview saved them; before the prices, which
        // depend on the origin
        $rs->applyDetailsInCreation($reservations, $origins[0]);

        $rs->getMiscPricesInCreation($is, $reservations, $ps, $requestStack);
        $guestCategoriesById = [];
        $gCategories = $em->getRepository(GuestCategory::class)->findBy([], ['sortOrder' => 'ASC', 'id' => 'ASC']);
        foreach ($gCategories as $gc) {
            $guestCategoriesById[$gc->getId()] = $gc;
        }

        $requestStack->getSession()->set('invoicePositionsAppartments', []);
        foreach ($reservations as $reservation) {
            $is->prefillAppartmentPositions($reservation, $requestStack);

        }
        $apartmentPricePositions = $requestStack->getSession()->get('invoicePositionsAppartments');
        // Re-read after prefillAppartmentPositions so the snapshot includes
        // apartment-modifier positions that the apartment-pricing pipeline
        // has just appended to the misc session collection.
        $miscPricePositions = $requestStack->getSession()->get('invoicePositionsMiscellaneous');

        $vatSums = [];
        $brutto = 0;
        $netto = 0;
        $apartmentTotal = 0;
        $miscTotal = 0;
        $is->calculateSums(
            new ArrayCollection($apartmentPricePositions),
            new ArrayCollection($miscPricePositions),
            $vatSums,
            $brutto,
            $netto,
            $apartmentTotal,
            $miscTotal
        );

        return $this->render('Reservations/reservation_form_show_preview.html.twig', [
            'booker' => $booker,
            'customers' => $customers,
            'reservations' => $reservations,
            'token' => $csrf->getCSRFTokenForForm(),
            'tab' => $tab,
            'error' => true,
            'origins' => $origins,
            'correspondences' => [],
            'miscPrices' => $ps->getActiveMiscellaneousPrices(),
            'positionsMiscellaneous' => $miscPricePositions,
            'positionsApartment' => $apartmentPricePositions,
            'vats' => $vatSums,
            'brutto' => $brutto,
            'netto' => $netto,
            'apartmentTotal' => $apartmentTotal,
            'miscTotal' => $miscTotal,
            'hasActiveTouristTax' => count($reservations) > 0
                ? $touristTaxService->hasActiveTaxForSubsidiary($reservations[0]->getAppartment()?->getObject())
                : false,
            'guestCategoriesById' => $guestCategoriesById,
            'nightRates' => array_merge(...array_map(static fn (Reservation $reservation): array => $ps->getNightRates($reservation), $reservations)),
            'reservationStatuses' => $em->getRepository(ReservationStatus::class)->findAll(),
        ]);
    }

    /**
     * Times, status, origin and remark of a new booking, saved in the session before its preview
     * loads anew or is left (assets/js/reservations/new_details.js): the preview shows them again,
     * and its prices follow the origin.
     */
    #[Route('/reservation/new/details', name: 'reservations.create.details', methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function saveNewReservationDetailsAction(ReservationService $rs, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('reservation-new-details', $request->request->getString('_token'))) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }
        $rs->rememberDetailsInCreation($request);

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    /**
     * Creates a new reservation with the information which have been entered in the process before.
     *
     * @return Response
     */
    #[Route('/reservation/create', name: 'reservations.create.reservations', methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function createNewReservationAction(ManagerRegistry $doctrine, CSRFProtectionService $csrf, RequestStack $requestStack, ReservationService $rs, EventDispatcherInterface $eventDispatcher, PricePromiseService $pricePromises, Request $request)
    {
        $em = $doctrine->getManager();
        $error = false;
        $arrivalTimeInput = $request->request->get('arrivalTime');
        $departureTimeInput = $request->request->get('departureTime');
        $arrivalTime = $this->createTimeFromRequestValue($arrivalTimeInput);
        $departureTime = $this->createTimeFromRequestValue($departureTimeInput);

        if ($csrf->validateCSRFToken($request)) {
            $originId = filter_var($request->request->get('reservation-origin'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $origin = false === $originId ? null : $em->getRepository(ReservationOrigin::class)->find($originId);
            if (null === $origin) {
                $this->addFlash('warning', 'reservation.flash.origin.required');

                return $this->render('feedback.html.twig', ['error' => true]);
            }

            // Picked in the preview for the whole booking; without one each room keeps the default
            // status it was added with
            $statusId = $request->request->getInt('reservation-status');
            $status = $statusId > 0 ? $em->getRepository(ReservationStatus::class)->find($statusId) : null;

            $newReservationsInformationArray = $requestStack->getSession()->get('reservationInCreation');

            $booker = $em->getRepository(Customer::class)->find($requestStack->getSession()->get('booker'));

            $reservations = $rs->createReservationsFromReservationInformationArray($newReservationsInformationArray, $booker);

            $customersInReservation = $requestStack->getSession()->get('customersInReservation');

            $pricesInCreation = $rs->getPricesInCreation($requestStack);
            $groupUuid = count($reservations) > 1 ? Uuid::v4() : null;

            foreach ($reservations as $reservation) {
                $reservation->setRemark($request->request->get('remark'));
                $reservation->setArrivalTime($arrivalTime ? clone $arrivalTime : null);
                $reservation->setDepartureTime($departureTime ? clone $departureTime : null);
                $reservation->setReservationOrigin($origin);
                if ($status instanceof ReservationStatus) {
                    $reservation->setReservationStatus($status);
                }
                $reservation->setUuid(Uuid::v4());
                $reservation->setBookingGroupUuid($groupUuid);

                foreach ($customersInReservation as $guest) {
                    // add guest only if he is in the appartment
                    if ($guest['appartmentId'] == $reservation->getAppartment()->getId()) {
                        $guest = $em->getRepository(Customer::class)->find($guest['id']);
                        $reservation->addCustomer($guest);
                    }
                }

                // add selected misc prices to reservation
                foreach ($pricesInCreation as $price) {
                    $reservation->addPrice($price);
                }
                if (!$rs->isApartmentAvailable($reservation->getStartDate(), $reservation->getEndDate(), $reservation->getAppartment(), $reservation->getPersons())) {
                    $this->addFlash('warning', 'reservation.flash.update.conflict.persons');
                }
                $pricePromises->reconcile($reservation);
                $em->persist($reservation);
            }
            $em->flush();

            $eventDispatcher->dispatch(new ReservationCreatedEvent($reservations));

            $this->addFlash('success', 'reservation.flash.create.success');
        }

        return $this->render('feedback.html.twig', [
            'error' => $error,
        ]);
    }

    /**
     * Gets an already existing reservation and shows it.
     */
    #[Route('/get/{id}', name: 'reservations.get.reservation', methods: ['GET'])]
    public function getReservationAction(ManagerRegistry $doctrine, CSRFProtectionService $csrf, RequestStack $requestStack, InvoiceService $is, PriceService $ps, TouristTaxService $touristTaxService, GuestCheckInReviewService $guestCheckInReview, PricePromiseService $pricePromises, ReservationConfirmationService $confirmations, InvoiceMailService $invoiceMails, Request $request, Reservation $reservation): Response
    {
        $tab = $request->query->get('tab', 'booker');
        $em = $doctrine->getManager();

        $correspondences = $reservation->getCorrespondences();

        $origins = $em->getRepository(ReservationOrigin::class)->findAll();
        $guestCategoriesById = [];
        $gCategories = $em->getRepository(GuestCategory::class)->findBy([], ['sortOrder' => 'ASC', 'id' => 'ASC']);
        foreach ($gCategories as $gc) {
            $guestCategoriesById[$gc->getId()] = $gc;
        }

        $requestStack->getSession()->set('invoicePositionsMiscellaneous', new ArrayCollection());
        $is->prefillMiscPositionsWithReservations([$reservation], $requestStack, true);
        $miscPricePositions = $requestStack->getSession()->get('invoicePositionsMiscellaneous');

        $requestStack->getSession()->set('invoicePositionsAppartments', new ArrayCollection());
        $is->prefillAppartmentPositions($reservation, $requestStack);
        $apartmentPricePositions = $requestStack->getSession()->get('invoicePositionsAppartments');

        $vatSums = [];
        $brutto = 0;
        $netto = 0;
        $apartmentTotal = 0;
        $miscTotal = 0;
        $is->calculateSums(
            $apartmentPricePositions,
            $miscPricePositions,
            $vatSums,
            $brutto,
            $netto,
            $apartmentTotal,
            $miscTotal
        );

        return $this->render('Reservations/reservation_form_show.html.twig', [
            'booker' => $reservation->getBooker(),
            'customers' => $reservation->getCustomers(),
            'reservations' => [$reservation],
            'token' => $csrf->getCSRFTokenForForm(),
            'error' => true,
            'tab' => $tab,
            'origins' => $origins,
            'correspondences' => $correspondences,
            'miscPrices' => $ps->getActiveMiscellaneousPrices(),
            'positionsMiscellaneous' => $miscPricePositions,
            'positionsApartment' => $apartmentPricePositions,
            'vats' => $vatSums,
            'brutto' => $brutto,
            'netto' => $netto,
            'apartmentTotal' => $apartmentTotal,
            'miscTotal' => $miscTotal,
            'hasActiveTouristTax' => $touristTaxService->hasActiveTaxForSubsidiary($reservation->getAppartment()?->getObject()),
            'guestCategoriesById' => $guestCategoriesById,
            'reservationStatuses' => $em->getRepository(ReservationStatus::class)->findAll(),
            'guestCheckIn' => $guestCheckInReview->buildTab($reservation, $this->isGranted('ROLE_CUSTOMERS')),
            'priceListChange' => $this->priceListChange($pricePromises, $reservation),
            'nightRates' => $ps->getNightRates($reservation),
            'confirmationEnabled' => null !== $confirmations->emailTemplate(),
            'confirmationSendsImmediately' => $confirmations->sendsImmediately(),
            'invoiceMailEnabled' => $invoiceMails->canSend($reservation),
        ]);
    }

    /**
     * What the price tab has to tell when the price list changed since the booking: the date and
     * total the booking keeps, and the total at today's prices. Null when there is nothing to
     * decide - no promise, an invoice that is not canceled exists, or both totals agree. Extras added later
     * are promised at today's price, so they never cause a difference.
     *
     * @return array{promisedOn: string, promised: float, current: float}|null
     */
    private function priceListChange(PricePromiseService $pricePromises, Reservation $reservation): ?array
    {
        $promise = PricePromise::fromArray($reservation->getPricePromise());
        if (null === $promise || ([] === $promise->nights && [] === $promise->extras) || $reservation->hasActiveInvoice()) {
            return null;
        }
        $totals = $pricePromises->compareWithCurrentPrices($reservation);
        if (abs($totals['current'] - $totals['promised']) < 0.005) {
            return null;
        }

        return ['promisedOn' => $promise->promisedOn] + $totals;
    }

    /**
     * Gives up the promised price of a booking and prices it entirely from today's price list.
     * Bookings with an invoice are left alone: the invoice already states their price. A canceled
     * invoice does not count, the booking is billed anew.
     */
    #[Route('/{id}/price/reprice', name: 'reservations.price.reprice', requirements: ['id' => '\\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function repriceAction(ManagerRegistry $doctrine, PricePromiseService $pricePromises, TranslatorInterface $translator, Request $request, Reservation $reservation): Response
    {
        if (!$this->isCsrfTokenValid('reservation-reprice-'.$reservation->getId(), $request->request->getString('_token'))) {
            $this->addFlash('warning', 'flash.invalidtoken');
        } elseif ($reservation->hasActiveInvoice()) {
            $this->addFlash('warning', 'reservation.price.reprice.invoiced');
        } else {
            $pricePromises->reconcile($reservation, repriceAll: true);
            $doctrine->getManager()->flush();
            $this->addFlash('success', $translator->trans('reservation.price.reprice.done', [
                '%total%' => $this->formatAmount($pricePromises->total($reservation)),
            ]));
        }

        return $this->forward('App\Controller\ReservationServiceController::getReservationAction', [
            'id' => $reservation->getId(),
        ], ['tab' => 'prices']);
    }

    /**
     * Opens the booking confirmation in the mail editor, as choosing the template under
     * conversations would, with the rooms of the booking selected, the attachments from the
     * settings added and the address picked from the button. The user edits and sends it there.
     * When the settings say to send right away, it goes out at once instead and the details
     * dialog comes back on the conversations tab.
     */
    #[Route('/{id}/confirmation', name: 'reservations.confirmation.open', requirements: ['id' => '\\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function openConfirmationAction(ReservationConfirmationService $confirmations, ReservationService $rs, RequestStack $requestStack, TranslatorInterface $translator, LoggerInterface $logger, Request $request, Reservation $reservation): Response
    {
        if (!$this->isCsrfTokenValid('reservation-confirmation-'.$reservation->getId(), $request->request->getString('_token'))) {
            $this->addFlash('warning', 'flash.invalidtoken');

            return $this->render('feedback.html.twig');
        }
        if (null === $confirmations->emailTemplate()) {
            throw $this->createNotFoundException();
        }
        // The button is disabled without a booker; a dialog opened before the booker was removed
        // must not render the mail template, which expects one.
        if (null === $reservation->getBooker()) {
            $this->addFlash('warning', 'reservation.confirmation.no_booker');

            return $this->render('feedback.html.twig');
        }
        if ($confirmations->sendsImmediately()) {
            return $this->sendConfirmation($confirmations, $translator, $logger, $reservation, $request->request->getString('email'));
        }

        try {
            $confirmation = $confirmations->prepare($reservation);
        } catch (WorkflowSkippedException $e) {
            $this->addFlash('warning', $e->getMessage());

            return $this->render('feedback.html.twig');
        }
        if (null === $confirmation) {
            throw $this->createNotFoundException();
        }

        $rs->resetSelectedReservations();
        foreach ($confirmation->reservations as $groupReservation) {
            $rs->addReservationToSelection((int) $groupReservation->getId());
        }
        $session = $requestStack->getSession();
        $session->set('selectedTemplateId', $confirmation->emailTemplate->getId());
        $session->set('templateAttachmentIds', $confirmation->attachmentIds);
        $session->set(self::EMAIL_DRAFT_SESSION_KEY, ['to' => $this->bookerEmail($reservation, $request->request->getString('email')), 'subject' => '', 'msg' => '']);

        // As at the start of the template selection: the mail, not an attachment, is being edited
        $request->request->set('inProcess', 'false');

        return $this->forward('App\Controller\ReservationServiceController::previewTemplateAction', [
            'id' => $confirmation->emailTemplate->getId(),
            'warnings' => $confirmation->warnings,
        ]);
    }

    /** Sends the confirmation without the editor and shows the details dialog with the outcome. */
    private function sendConfirmation(ReservationConfirmationService $confirmations, TranslatorInterface $translator, LoggerInterface $logger, Reservation $reservation, string $email): Response
    {
        $tab = 'booker';
        if ([] === ($reservation->getBooker()?->getEmails() ?? [])) {
            $this->addFlash('warning', 'reservation.confirmation.no_recipient');
        } else {
            try {
                $confirmations->send($reservation, $this->bookerEmail($reservation, $email));
                $this->addFlash('success', 'reservation.confirmation.sent');
                $tab = 'correspondence';
            } catch (TransportExceptionInterface $e) {
                // The transport message may name the recipient, so it stays out of the log.
                $logger->error('Booking confirmation could not be sent', ['reservation_id' => $reservation->getId(), 'exception' => $e::class]);
                $this->addFlash('danger', 'reservation.confirmation.failed');
            } catch (\RuntimeException $e) {
                // WorkflowSkippedException and template errors from TemplatesService both carry a
                // message meant for the user.
                $this->addFlash('warning', $translator->trans('reservation.confirmation.not_sent', ['%reason%' => $e->getMessage()]));
            }
        }

        return $this->forward('App\Controller\ReservationServiceController::getReservationAction', [
            'id' => $reservation->getId(),
        ], ['tab' => $tab]);
    }

    /** The booker's address picked on the button; an address that is not the booker's falls back to the first. */
    private function bookerEmail(Reservation $reservation, string $chosen): string
    {
        $emails = $reservation->getBooker()?->getEmails() ?? [];
        foreach ($emails as $email) {
            if (0 === strcasecmp($email, $chosen)) {
                return $email;
            }
        }

        return $emails[0] ?? '';
    }

    /**
     * Opens an invoice mail in the mail editor from the conversations of a reservation, as the
     * booking confirmation opens: the default invoice mail template written about the newest
     * invoice, every invoice of the reservation that is not cancelled attached, addressed to the
     * invoice's email. The user edits and sends it there.
     */
    #[Route('/{id}/invoice-mail', name: 'reservations.invoice_mail.open', requirements: ['id' => '\\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function openInvoiceMailAction(InvoiceMailService $invoiceMails, ReservationService $rs, RequestStack $requestStack, Request $request, Reservation $reservation): Response
    {
        return $this->openInvoiceMail($invoiceMails, $rs, $requestStack, $request, $reservation, 'reservation-invoice-mail-'.$reservation->getId());
    }

    /**
     * The same from an invoice's dialog: just that invoice is attached, and once the mail went
     * out the dialog shows the invoice again.
     */
    #[Route('/invoice/{id}/mail', name: 'reservations.invoice_mail.open_from_invoice', requirements: ['id' => '\\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function openInvoiceMailFromInvoiceAction(InvoiceMailService $invoiceMails, ReservationService $rs, RequestStack $requestStack, Request $request, Invoice $invoice): Response
    {
        return $this->openInvoiceMail($invoiceMails, $rs, $requestStack, $request, $invoice, 'invoice-mail-'.$invoice->getId());
    }

    private function openInvoiceMail(InvoiceMailService $invoiceMails, ReservationService $rs, RequestStack $requestStack, Request $request, Reservation|Invoice $subject, string $tokenId): Response
    {
        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            $this->addFlash('warning', 'flash.invalidtoken');

            return $this->render('feedback.html.twig');
        }

        try {
            $mail = $invoiceMails->prepare($subject);
        } catch (WorkflowSkippedException $e) {
            $this->addFlash('warning', $e->getMessage());

            return $this->render('feedback.html.twig');
        }
        // No default template, or nothing to send any more (cancelled meanwhile)
        if (null === $mail) {
            throw $this->createNotFoundException();
        }

        $rs->resetSelectedReservations();
        foreach ($mail->reservations as $reservation) {
            $rs->addReservationToSelection((int) $reservation->getId());
        }
        $session = $requestStack->getSession();
        $session->set('selectedTemplateId', $mail->emailTemplate->getId());
        $session->set('templateAttachmentIds', $mail->attachmentIds);
        // Without an address on the invoice the editor falls back to the booker's
        $session->set(self::EMAIL_DRAFT_SESSION_KEY, ['to' => trim((string) $mail->invoice->getEmail()), 'subject' => '', 'msg' => '']);
        $invoiceMails->open($mail, $subject instanceof Invoice);

        // As at the start of the template selection: the mail, not an attachment, is being edited
        $request->request->set('inProcess', 'false');

        return $this->forward('App\Controller\ReservationServiceController::previewTemplateAction', [
            'id' => $mail->emailTemplate->getId(),
            'warnings' => $mail->warnings,
        ]);
    }

    /**
     * Edits an existing reservation.
     *
     * @param bool $error
     *
     * @param int|string $id Route ID, including numeric strings
     *
     * @return Response
     */
    #[Route('/edit/{id}', name: 'reservations.edit.reservation', methods: ['GET'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function editReservationAction(ManagerRegistry $doctrine, RequestStack $requestStack, Request $request, $id, $error = false)
    {
        $em = $doctrine->getManager();
        $objects = $em->getRepository(Subsidiary::class)->findAll();
        $reservation = $em->getRepository(Reservation::class)->findById($id)[0];
        $reservationStatus = $em->getRepository(ReservationStatus::class)->findAll();

        // clear session variable
        $requestStack->getSession()->set('reservationInCreation', []);

        $origins = $em->getRepository(ReservationOrigin::class)->findAll();
        $guestCategories = $em->getRepository(GuestCategory::class)->findActiveOrdered();

        return $this->render('Reservations/reservation_form_edit.html.twig', [
            'objects' => $objects,
            'objectSelected' => $request->query->get('object'),
            'reservation' => $reservation,
            'error' => $error,
            'origins' => $origins,
            'reservationStatus' => $reservationStatus,
            'guestCategories' => $guestCategories,
        ]);
    }

    #[Route(path: '/{id}/edit/remark', name: 'reservations.edit.remark', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function editReservationRemark(ManagerRegistry $doctrine, PricePromiseService $pricePromises, TranslatorInterface $translator, Request $request, Reservation $reservation): Response
    {
        $priceBefore = $request->isMethod('POST') ? $pricePromises->total($reservation) : 0.0;
        $form = $this->createForm(ReservationMetaType::class, $reservation);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            // Another origin may have other price rows; the stay is then priced anew.
            $pricePromises->reconcile($reservation);
            $doctrine->getManager()->flush();

            // add succes message
            $this->addFlash('success', 'reservation.flash.update.success');
            $this->addPriceChangeFlash($translator, $priceBefore, $pricePromises->total($reservation));

            // on success edit
            return $this->forward('App\Controller\ReservationServiceController::getReservationAction', [
                'id' => $reservation->getId(),
                'error' => true,
            ]);
        }

        return $this->render('Reservations/reservation_form_edit_remark.html.twig', [
            'reservation' => $reservation,
            'form' => $form->createView(),
        ]);
    }

    #[Route('/edit/{id}', name: 'reservations.edit.reservation.change', methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function editChangeReservationAction(
        ManagerRegistry $doctrine,
        AvailabilityService $availabilityService,
        ReservationService $rs,
        PricePromiseService $pricePromises,
        TranslatorInterface $translator,
        Request $request,
        Reservation $reservation,
    ): Response {
        $priceBefore = $pricePromises->total($reservation);
        $apartment = $doctrine->getManager()->getRepository(Appartment::class)
            ->find($request->request->getInt('aid'));
        $guestCountsRaw = $request->request->get('guestCounts', '{}');
        $guestCounts = is_string($guestCountsRaw) ? (json_decode($guestCountsRaw, true) ?: []) : [];
        $persons = [] !== $guestCounts
            ? $rs->computePersonsFromCounts($guestCounts)
            : $request->request->getInt('persons');

        // Reject an oversized move before updateReservation() can mutate the
        // managed entity. isRoomAvailable() repeats this as the source of truth.
        if ($apartment instanceof Appartment && !$rs->isSameKindOfRoom($reservation, $apartment)) {
            $this->addFlash('warning', 'reservation.move.other_kind');
        } elseif ($apartment instanceof Appartment && !$availabilityService->hasCapacity($apartment, $persons)) {
            $this->addFlash('warning', 'reservation.move.capacity');
        } elseif (!$rs->updateReservation($request, $reservation)) {
            $this->addFlash('warning', 'reservation.flash.update.conflict');
        } else {
            $this->addFlash('success', 'reservation.flash.update.success');
            $this->addPriceChangeFlash($translator, $priceBefore, $pricePromises->total($reservation));
        }

        return $this->forward('App\Controller\ReservationServiceController::editReservationAction', [
            'id' => $reservation->getId(),
            'error' => true,
        ]);
    }

    #[Route('/{id}/move', name: 'reservations.move', methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    /** called when moving a reservation via drag and drop */
    public function moveReservationAction(
        ManagerRegistry $doctrine,
        AvailabilityService $availabilityService,
        ReservationService $reservationService,
        PricePromiseService $pricePromises,
        TranslatorInterface $translator,
        Request $request,
        Reservation $reservation,
    ): JsonResponse {
        if (!$this->isCsrfTokenValid('reservation_move', $request->request->getString('_token'))) {
            return new JsonResponse([
                'success' => false,
                'message' => $translator->trans('reservation.move.error'),
            ], Response::HTTP_FORBIDDEN);
        }

        $apartmentId = $request->request->getInt('apartmentId');
        $startDateValue = (string) $request->request->get('startDate');
        $startDate = \DateTime::createFromFormat('!Y-m-d', $startDateValue, new \DateTimeZone('UTC'));
        $validStartDate = false !== $startDate && $startDate->format('Y-m-d') === $startDateValue;
        $apartment = $doctrine->getManager()->getRepository(Appartment::class)->find($apartmentId);

        if (!$validStartDate || !$apartment instanceof Appartment || !$apartment->isActive()) {
            return new JsonResponse([
                'success' => false,
                'message' => $translator->trans('reservation.move.error'),
            ], Response::HTTP_BAD_REQUEST);
        }

        if (!$reservationService->isSameKindOfRoom($reservation, $apartment)) {
            return new JsonResponse([
                'success' => false,
                'message' => $translator->trans('reservation.move.other_kind'),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (!$availabilityService->hasCapacity($apartment, $reservation->getPersons())) {
            return new JsonResponse([
                'success' => false,
                'message' => $translator->trans('reservation.move.capacity'),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Only the new start date comes from the UI; keep the existing duration.
        $duration = (int) $reservation->getStartDate()->diff($reservation->getEndDate())->days;
        $endDate = (clone $startDate)->modify('+'.$duration.' days');

        $priceBefore = $pricePromises->total($reservation);
        // The central availability check includes room blocks and overlapping
        // reservations; the moved reservation itself is ignored there.
        if (!$reservationService->moveReservation($reservation, $apartment, $startDate, $endDate)) {
            return new JsonResponse([
                'success' => false,
                'message' => $translator->trans('reservation.flash.update.conflict'),
            ], Response::HTTP_CONFLICT);
        }

        $message = $translator->trans('reservation.move.success');
        $priceChange = $this->describePriceChange($translator, $priceBefore, $pricePromises->total($reservation));

        return new JsonResponse([
            'success' => true,
            'message' => null === $priceChange ? $message : $message.' '.$priceChange,
        ]);
    }

    /**
     * @param int|string $id Route ID, including numeric strings
     *
     * @return Response
     */
    #[Route('/edit/{id}/customer', name: 'reservations.edit.reservation.customer', methods: ['GET'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function editReservationCustomerAction(ManagerRegistry $doctrine, Request $request, $id)
    {
        $em = $doctrine->getManager();
        if ('new' != $id) {
            $reservation = $em->getRepository(Reservation::class)->findById($id)[0];
        } else {
            $reservation = new Reservation();
            $reservation->setId('new');
        }

        return $this->render('Reservations/reservation_form_edit_change_customer.html.twig', [
            'reservation' => $reservation,
            'tab' => $request->query->get('tab', 'booker'), // from which tab this method was called
            'appartmentId' => $request->query->get('appartmentId', 0), // for which appartment we want to change customer (0 = booker of the reservation)
        ]);
    }

    /**
     * @param int|string $id Route ID, including numeric strings
     *
     * @return Response
     */
    #[Route('/edit/{id}/customer/create', name: 'reservations.edit.reservation.customer.create', methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function editReservationCustomerCreateAction(ManagerRegistry $doctrine, CSRFProtectionService $csrf, RequestStack $requestStack, ReservationService $rs, CustomerService $cs, Request $request, $id)
    {
        $em = $doctrine->getManager();

        $error = false;
        if ($csrf->validateCSRFToken($request)) {
            $customer = $cs->getCustomerFromForm($request);

            if (0 == strlen($customer->getLastname())) {
                $error = true;
                $this->addFlash('warning', 'flash.mandatory');
            } else {
                $em->persist($customer);
                $em->flush();
                // add succes message
                $this->addFlash('success', 'customer.flash.create.success');

                $tab = $request->request->get('tab', 'booker');
                if ('new' !== $id) {
                    $reservation = $em->getRepository(Reservation::class)->find($id);
                    $rs->updateReservationCustomers($reservation, $customer, $tab);
                } else {
                    $customersInReservation = $requestStack->getSession()->get('customersInReservation');
                    $customersInReservation[] = ['id' => $customer->getId(), 'appartmentId' => $request->request->get('appartmentId')];
                    $requestStack->getSession()->set('customersInReservation', $customersInReservation);
                }
            }
        }

        return $this->render('feedback.html.twig', [
            'error' => $error,
        ]);
    }

    /**
     * @return Response
     */
    #[Route('/edit/customers/get', name: 'reservations.edit.customers.get', methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function editReservationCustomersGetAction(ManagerRegistry $doctrine, Request $request)
    {
        $search = $request->request->get('lastname', '');
        $page = $request->request->get('page', 1);
        // The registration book picks with an action of its own; the reservation dialog's is the template's default
        $selectAction = $request->request->get('selectAction');
        $changeUrl = $request->request->get('changeUrl', null);

        $em = $doctrine->getManager();
        $customers = $em->getRepository(Customer::class)->getCustomersLike('%'.$request->request->get('lastname').'%', $page, $this->perPage);
        $page = $customers->getPageNumber();

        // calculate the number of pages for pagination
        $pages = ceil($customers->getTotalCount() / $this->perPage);

        return $this->render('Reservations/reservation_form_edit_show_customers.html.twig', [
            'customers' => $customers,
            'page' => $page,
            'pages' => $pages,
            'search' => $search,
            'tab' => $request->request->get('tab', 'booker'), // from wihich tab this method was called
            'appartmentId' => $request->request->get('appartmentId', 0), // for which appartment we want to change customer (0 = booker of the reservation)
            'selectAction' => $selectAction,
            'changeUrl' => $changeUrl,
        ]);
    }

    /**
     * @param int|string $id Route ID, including numeric strings
     *
     * @return Response
     */
    #[Route('/edit/{id}/customer/change', name: 'reservations.edit.customer.change', methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function editReservationCustomerChangeAction(ManagerRegistry $doctrine, HttpKernelInterface $kernel, RequestStack $requestStack, ReservationService $rs, Request $request, $id)
    {
        $tab = $request->request->get('tab', 'booker');
        $appartmentId = $request->request->get('appartmentId', 0);
        $customerId = $request->request->get('customerId');

        if ('new' != $id) {
            $em = $doctrine->getManager();
            $customer = $em->getRepository(Customer::class)->find($customerId);

            /* @var $reservation Reservation */
            $reservation = $em->getRepository(Reservation::class)->find($id);

            $rs->updateReservationCustomers($reservation, $customer, $tab);

            $forwardController = 'App\Controller\ReservationServiceController::getReservationAction';
            $params = ['id' => $id];
            $query = ['tab' => $tab];

            return $this->forward($forwardController, $params, $query);
        }
        $customersInReservation = $requestStack->getSession()->get('customersInReservation');
        $customerIsAlreadyInReservation = false;

        if (null == $customersInReservation) {
            $customersInReservation = [];
        } else {
            foreach ($customersInReservation as $customer) {
                if ($customer['id'] == $customerId && $customer['appartmentId'] == $appartmentId) {
                    $customerIsAlreadyInReservation = true;
                    break;
                }
            }
        }

        if (!$customerIsAlreadyInReservation) {
            $customersInReservation[] = ['id' => $customerId, 'appartmentId' => $appartmentId];
            $requestStack->getSession()->set('customersInReservation', $customersInReservation);
        }

        $request2 = $request->duplicate([], []);
        $request2->attributes->set('_controller', 'App\Controller\ReservationServiceController::previewNewReservationAction');
        $request2->request->add([
            'tab' => $tab,
        ]);

        return $kernel->handle($request2, HttpKernelInterface::SUB_REQUEST);
    }

    /**
     * @return string
     */
    /**
     * Deletes a reservation from the details dialog's delete popover. The outcome is returned as a
     * message for the overview to show above the reloaded table, instead of a flash for a page reload.
     */
    #[Route('/reservation/delete', name: 'reservations.dodelete.reservation', methods: ['DELETE'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function deleteReservationAction(CSRFProtectionService $csrf, ReservationService $rs, TranslatorInterface $translator, Request $request): JsonResponse
    {
        if (!$csrf->validateCSRFToken($request, true)) {
            return new JsonResponse(['type' => 'danger', 'message' => $translator->trans('flash.invalidtoken')]);
        }

        if ($rs->deleteReservation($request->request->get('id'))) {
            return new JsonResponse(['type' => 'success', 'message' => $translator->trans('reservation.flash.delete.success')]);
        }

        return new JsonResponse(['type' => 'warning', 'message' => $translator->trans('reservation.flash.delete.not.possible')]);
    }

    /**
     * Deletes Customer that is in the appartment if user clicks the delete icon in tab "Gäste in diesem Zimmer".
     *
     * @return Response
     */
    #[Route('/edit/delete/customer', name: 'reservations.edit.delete.customer', methods: ['DELETE'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function deleteReservationCustomerAction(ManagerRegistry $doctrine, HttpKernelInterface $kernel, CSRFProtectionService $csrf, RequestStack $requestStack, Request $request)
    {
        $customerId = $request->request->get('customer-id');
        $reservationId = $request->request->get('reservation-id');
        $tab = $request->request->get('tab', 'booker');

        if ('new' != $reservationId) {
            if ($csrf->validateCSRFToken($request)) {
                $em = $doctrine->getManager();
                $customer = $em->getRepository(Customer::class)->findById($customerId)[0];

                /* @var $reservation Reservation */
                $reservation = $em->getRepository(Reservation::class)->findById($reservationId)[0];
                $reservation->removeCustomer($customer);
                $em->persist($reservation);
                $em->flush();
                $this->addFlash('success', 'reservation.flash.delete.customer.success');
            }

            $forwardController = 'App\Controller\ReservationServiceController::getReservationAction';
            $params = ['id' => $reservationId];
            $query = ['tab' => $tab];

            return $this->forward($forwardController, $params, $query);
        }
        $guestsInReservation = $requestStack->getSession()->get('customersInReservation');
        $appartmentId = $request->request->get('appartmentId', 0);

        foreach ($guestsInReservation as $key => $guest) {
            if ($guest['id'] == $customerId && $guest['appartmentId'] == $appartmentId) {
                unset($guestsInReservation[$key]);
                $requestStack->getSession()->set('customersInReservation', $guestsInReservation);
                break;
            }
        }

        $request2 = $request->duplicate([], []);
        $request2->attributes->set('_controller', 'App\Controller\ReservationServiceController::previewNewReservationAction');
        $request2->request->add([
            'tab' => $tab,
        ]);

        return $kernel->handle($request2, HttpKernelInterface::SUB_REQUEST);
    }

    /**
     * @return Response
     */
    #[Route('/edit/customer/edit', name: 'reservations.edit.customer.edit', methods: ['POST'])]
    public function getEditCustomerAction(ManagerRegistry $doctrine, CSRFProtectionService $csrf, Request $request)
    {
        $em = $doctrine->getManager();
        $customerId = $request->request->get('customer-id');
        $reservationId = $request->request->get('reservation-id');
        $tab = $request->request->get('tab', 'booker');
        $customer = $em->getRepository(Customer::class)->find($customerId);

        if ('new' != $reservationId) {
            $reservation = $em->getRepository(Reservation::class)->findById($reservationId)[0];
        } else {
            $reservation = new Reservation();
            $reservation->setId('new');
        }

        // Get the country names for a locale
        $countries = Countries::getNames($request->getLocale());

        return $this->render('Reservations/reservation_form_edit_customer_edit.html.twig', [
            'customer' => $customer,
            'reservation' => $reservation,
            'token' => $csrf->getCSRFTokenForForm(),
            'countries' => $countries,
            'addresstypes' => CustomerServiceController::$addessTypes,
            'tab' => $tab,
            'cardTypes' => IDCardType::cases(),
        ]);
    }

    /**
     * @return Response
     */
    #[Route('/edit/customer/edit/save', name: 'reservations.edit.customer.edit.save', methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function saveEditCustomerAction(ManagerRegistry $doctrine, HttpKernelInterface $kernel, CSRFProtectionService $csrf, CustomerService $cs, Request $request)
    {
        $id = $request->request->get('customer-id');
        $reservationId = $request->request->get('reservation-id');
        $tab = $request->request->get('tab');
        $error = false;
        if ($csrf->validateCSRFToken($request)) {
            /* @var $customer Customer */
            $customer = $cs->getCustomerFromForm($request, $id);

            // check for mandatory fields
            if (0 == strlen($customer->getLastname())) {
                $error = true;
                $this->addFlash('warning', 'flash.mandatory');
            } else {
                $em = $doctrine->getManager();
                $em->persist($customer);
                $em->flush();

                // add succes message
                $this->addFlash('success', 'customer.flash.edit.success');
            }
        }

        if ('new' != $reservationId) {
            $forwardController = 'App\Controller\ReservationServiceController::getReservationAction';
            $params = ['id' => $reservationId];
            $query = ['tab' => $tab];
        } else {
            $forwardController = 'App\Controller\ReservationServiceController::previewNewReservationAction';
            $params = ['tab' => $tab];
            $query = [];
        }

        return $this->forward($forwardController, $params, $query);
    }

    /**
     * Shown in conversations when clicking on next after reservation selection.
     *
     * @return Response
     */
    #[Route('/select/template', name: 'reservations.select.template', methods: ['POST'])]
    public function selectTemplateAction(ManagerRegistry $doctrine, RequestStack $requestStack, TemplatesService $ts, ReservationService $rs, EInvoiceReadinessService $readinessService, InvoiceMailService $invoiceMails, Request $request)
    {
        $em = $doctrine->getManager();
        $progress = $request->request->get('inProcess', 'false');
        // if email is inProcess, you can attach other files but no other emails
        if ('true' == $request->request->get('inProcess')) {
            $search = ['TEMPLATE_FILE%', 'TEMPLATE_RESERVATION_PDF'];
            $requestStack->getSession()->set('selectedTemplateId', $request->request->get('templateId'));
            $requestStack->getSession()->set(self::EMAIL_DRAFT_SESSION_KEY, [
                'to' => (string) $request->request->get('to', ''),
                'subject' => (string) $request->request->get('subject', ''),
                'msg' => (string) $request->request->get('msg', ''),
            ]);
            $correspondences = $ts->getCorrespondencesForAttachment();
            $invoices = $rs->getInvoicesForReservationsInProgress();
        } else {
            $search = ['TEMPLATE_RESERVATION_%', 'TEMPLATE_FILE%'];
            // reset do defaults at start of progress
            $requestStack->getSession()->set('selectedTemplateId', null);
            $requestStack->getSession()->set('templateAttachmentIds', []);
            $requestStack->getSession()->remove(self::EMAIL_DRAFT_SESSION_KEY);
            $invoiceMails->forget();
            $correspondences = [];
            $invoices = [];
        }

        $templates = $em->getRepository(Template::class)->loadByTypeName($search);

        return $this->render('Reservations/reservation_form_select_template.html.twig', [
            'templates' => $templates,
            'selectedTemplateId' => $request->request->get('templateId'),
            'inProcess' => $progress,
            'correspondences' => $correspondences,
            'invoices' => $invoices,
            'einvoiceReadiness' => $readinessService->checkAll($invoices),
        ]);
    }

    /**
     * @return Response
     */
    #[Route('/select/template/{id}', name: 'reservations.select.template.preview', methods: ['POST'])]
    public function previewTemplateAction(ManagerRegistry $doctrine, CSRFProtectionService $csrf, RequestStack $requestStack, TemplatesService $ts, Request $request, ReservationService $rs, ReservationMailRecipientResolver $recipients, InvoiceMailService $invoiceMails, int $id)
    {
        $em = $doctrine->getManager();
        $inProcess = $request->request->get('inProcess');

        $reservations = $rs->getSelectedReservations();
        $selectedTemplateId = $requestStack->getSession()->get('selectedTemplateId');
        // now we came back from attachment and view previously mail (with new attachment)

        if ('false' == $inProcess && null != $selectedTemplateId) {
            $id = $selectedTemplateId;
        }

        /* @var $template Template */
        $template = $em->getRepository(Template::class)->find($id);
        // An invoice mail (openInvoiceMail) is written about its invoice, and may return to it
        $renderInput = $reservations;
        $detailsUrl = null;
        if ('TEMPLATE_INVOICE_EMAIL' === $template->getTemplateType()?->getName()) {
            $renderInput = $invoiceMails->invoice() ?? throw $this->createNotFoundException();
            if ($invoiceMails->returnsToInvoice()) {
                $detailsUrl = $this->generateUrl('invoices.get.invoice', ['id' => $renderInput->getId()]);
            }
        }
        $templateOutput = $ts->renderTemplate($template->getId(), $renderInput);
        try {
            $templateSubject = $ts->renderTemplateSubject($template, $renderInput);
        } catch (\Throwable $e) {
            $templateSubject = (string) $template->getName();
        }
        $emailDraft = $requestStack->getSession()->get(self::EMAIL_DRAFT_SESSION_KEY, []);

        // add attachments
        $attachments = [];
        $attachmentIds = $requestStack->getSession()->get('templateAttachmentIds', []);

        foreach ($attachmentIds as $attId) {
            $aId = array_values($attId)[0]; // we only need the first id, it doesent matter how many reseervations are selected, in this view only one file is needed
            $attachments[] = $em->getRepository(Correspondence::class)->find($aId);
        }

        return $this->render('Reservations/reservation_form_preview_template.html.twig', [
            // Attachments the booking confirmation could not add (openConfirmationAction)
            'warnings' => $request->attributes->get('warnings', []),
            'templateOutput' => $templateOutput,
            'templateSubject' => $templateSubject,
            'template' => $template,
            'reservations' => $reservations,
            'token' => $csrf->getCSRFTokenForForm(),
            'inProcess' => $inProcess,
            'attachmentIds' => $requestStack->getSession()->get('templateAttachmentIds'),
            'attachments' => $attachments,
            'emailDraft' => $emailDraft,
            'defaultRecipient' => $recipients->defaultRecipient($reservations),
            'detailsUrl' => $detailsUrl,
        ]);
    }

    /**
     * @param int|string $reservationId Reservation ID, or 'new' during reservation creation
     */
    /**
     * The status picked at the badge of a reservation's details, saved at once; the dialog shows
     * the details again and tells the plan, whose bar takes the status's colour.
     */
    #[Route('/{id}/status', name: 'reservations.update.status', requirements: ['id' => '\\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function updateStatusAction(ManagerRegistry $doctrine, ReservationService $rs, Request $request, Reservation $reservation): Response
    {
        if (!$this->isCsrfTokenValid('reservation-status-update', $request->request->getString('_token'))) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }
        $status = $doctrine->getManager()->getRepository(ReservationStatus::class)->find($request->request->getInt('status'));
        if (!$status instanceof ReservationStatus) {
            return new Response('', Response::HTTP_BAD_REQUEST);
        }
        $rs->changeStatus($reservation, $status);

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    /**
     * @param int|string $reservationId Reservation ID, or 'new' during reservation creation
     */
    #[Route(path: '/{reservationId}/edit/kurtaxe-waived/toggle', name: 'reservations.update.kurtaxe.waived', methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function toggleKurtaxeWaivedForReservation($reservationId, ManagerRegistry $doctrine, RequestStack $requestStack, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('reservation-update-kurtaxe-waived', $request->request->get('_token'))) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }

        if ('new' === $reservationId) {
            // In-creation flow: flip kurtaxeWaived on every ReservationObject in the session.
            $array = $requestStack->getSession()->get('reservationInCreation', []);
            foreach ($array as $info) {
                if ($info instanceof ReservationObject) {
                    $info->setKurtaxeWaived(!$info->isKurtaxeWaived());
                }
            }
            $requestStack->getSession()->set('reservationInCreation', $array);

            return new Response('', Response::HTTP_OK);
        }

        $em = $doctrine->getManager();
        /* @var $reservation Reservation */
        $reservation = $em->getRepository(Reservation::class)->find($reservationId);
        if (null === $reservation) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }
        $reservation->setKurtaxeWaived(!$reservation->isKurtaxeWaived());
        $em->persist($reservation);
        $em->flush();

        return new Response('', Response::HTTP_OK);
    }

    /**
     * @param int|string $reservationId Reservation ID, or 'new' during reservation creation
     */
    #[Route(path: '/{reservationId}/edit/prices/{id}/update', name: 'reservations.update.misc.price', methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function updateMiscPriceForReservation($reservationId, Price $price, ManagerRegistry $doctrine, ReservationService $rs, PricePromiseService $pricePromises, RequestStack $requestStack, Request $request): Response
    {
        if ($this->isCsrfTokenValid('reservation-update-misc-price', $request->request->get('_token'))) {
            // during reservation create process
            if ('new' === $reservationId) {
                $rs->toggleInCreationPrice($price, $requestStack);
            } else { // during reservation edit process
                $em = $doctrine->getManager();
                /* @var $reservation Reservation */
                $reservation = $em->getRepository(Reservation::class)->find($reservationId);
                $prices = $reservation->getPrices();

                if ($prices->contains($price)) {
                    $reservation->removePrice($price);
                } else {
                    $reservation->addPrice($price);
                }
                $pricePromises->reconcile($reservation);

                $em->persist($reservation);
                $em->flush();
            }
        }

        return new Response('', Response::HTTP_OK);
    }

    /**
     * @return Response
     */
    #[Route('/get/reservations/in/period', name: 'reservations.get.reservations.in.period', methods: ['POST'])]
    public function getReservationsInPeriodAction(ManagerRegistry $doctrine, ReservationService $reservationService, Request $request)
    {
        $em = $doctrine->getManager();
        $reservations = [];

        $potentialReservations = $em->getRepository(
            Reservation::class
        )->loadReservationsForPeriod($request->request->get('from'), $request->request->get('end'));

        foreach ($potentialReservations as $reservation) {
            // make sure that already selected reservation can not be choosen twice
            if (!$reservationService->isReservationAlreadySelected($reservation->getId())) {
                $reservations[] = $reservation;
            }
        }

        return $this->render(
            'Reservations/reservation_matching_reservations.html.twig',
            [
                'reservations' => $reservations,
            ]
        );
    }

    /**
     * @return Response
     */
    #[Route('/get/reservations/for/customer', name: 'reservations.get.reservations.for.customer', methods: ['POST'])]
    public function getReservationsForCustomerAction(ManagerRegistry $doctrine, ReservationService $reservationService, Request $request)
    {
        $em = $doctrine->getManager();
        $reservations = [];

        $customer = $em->getRepository(Customer::class)->findOneByLastname(
            $request->request->get('lastname')
        );

        if ($customer instanceof Customer) {
            $potentialReservations = $em->getRepository(
                Reservation::class
            )->loadReservationsWithoutInvoiceForCustomer($customer);

            foreach ($potentialReservations as $reservation) {
                if (!$reservationService->isReservationAlreadySelected($reservation->getId())) {
                    $reservations[] = $reservation;
                }
            }
        }

        return $this->render(
            'Reservations/reservation_matching_reservations.html.twig',
            [
                'reservations' => $reservations,
            ]
        );
    }

    #[Route('/conflicts', name: 'reservations.conflicts', methods: ['GET'])]
    /** Render the conflict list modal. */
    public function getConflictsAction(ManagerRegistry $doctrine, Request $request): Response
    {
        $em = $doctrine->getManager();
        $conflicts = $em->getRepository(Reservation::class)->findActiveConflicts();
        $page = (int) ($request->query->get('page') ?? 1);
        $total = $em->getRepository(Reservation::class)->countImportedWithoutBooker();
        $pages = (int) max(1, ceil($total / $this->perPage));
        $page = max(1, min($pages, $page));
        $reviewReservations = $em->getRepository(Reservation::class)->findImportedWithoutBookerPaginated($page, $this->perPage);

        return $this->render('Reservations/reservation_conflicts.html.twig', [
            'conflicts' => $conflicts,
            'reviewReservations' => $reviewReservations,
            'reviewPage' => $page,
            'reviewPages' => $pages,
            'reviewTotal' => $total,
        ]);
    }

    #[Route('/conflicts/{id}/ignore', name: 'reservations.conflicts.ignore', methods: ['DELETE'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    /** Mark a conflict reservation as ignored. */
    public function ignoreConflictAction(ManagerRegistry $doctrine, Request $request, Reservation $reservation): Response
    {
        // The shared delete popover builds its token as 'delete' ~ id; the conflict list passes
        // "conflict<id>" so the token stays distinct from other entities' delete tokens.
        if (!$this->isCsrfTokenValid('deleteconflict'.$reservation->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        if ($reservation->isConflict()) {
            $reservation->setIsConflictIgnored(true);
            $doctrine->getManager()->flush();
        }

        $em = $doctrine->getManager();
        $conflicts = $em->getRepository(Reservation::class)->findActiveConflicts();
        $page = (int) ($request->query->get('page') ?? 1);
        $total = $em->getRepository(Reservation::class)->countImportedWithoutBooker();
        $pages = (int) max(1, ceil($total / $this->perPage));
        $page = max(1, min($pages, $page));
        $reviewReservations = $em->getRepository(Reservation::class)->findImportedWithoutBookerPaginated($page, $this->perPage);

        return $this->render('Reservations/reservation_conflicts.html.twig', [
            'conflicts' => $conflicts,
            'reviewReservations' => $reviewReservations,
            'reviewPage' => $page,
            'reviewPages' => $pages,
            'reviewTotal' => $total,
        ]);
    }

    #[Route('/conflicts/{id}/resolve', name: 'reservations.conflicts.resolve', methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    /** Try to resolve a conflict by rechecking current overlaps. */
    public function resolveConflictAction(ImportedReservationSynchronizer $calendarImportService, Request $request, Reservation $reservation): Response
    {
        if (!$this->isCsrfTokenValid('resolveconflict'.$reservation->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $success = false;
        if ($reservation->isConflict()) {
            $success = $calendarImportService->resolveConflictReservation($reservation);
        }

        if (!$success) {
            $this->addFlash('warning', 'reservation.conflict.resolve.failed');

            return $this->render('feedback.html.twig');
        }

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    #[Route('/calendar-reminder', name: 'reservations.calendar_reminder', methods: ['GET'])]
    /** Render the day-before/day-of reminder modal for all calendars that require confirmation. */
    public function getCalendarReminderAction(CalendarEntryRepository $calendarEntryRepository, RequestStack $requestStack): Response
    {
        $showCalendarEntries = (bool) $requestStack->getSession()->get('reservation-overview-show-calendar-entries', true);

        return $this->render('Reservations/calendar_entry_reminder.html.twig', [
            'pendingReminders' => $showCalendarEntries ? $calendarEntryRepository->findPendingReminders() : [],
        ]);
    }

    #[Route('/calendar-reminder/{id}/confirm', name: 'reservations.calendar_reminder.confirm', requirements: ['id' => '\\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    /** Acknowledge a single pending calendar-entry reminder. */
    public function confirmCalendarReminderAction(Request $request, ManagerRegistry $doctrine, CalendarEntry $calendarEntry): Response
    {
        if (!$this->isCsrfTokenValid('confirmcalendarentry'.$calendarEntry->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        if (!$calendarEntry->isConfirmed()) {
            $calendarEntry->setConfirmedAt(new \DateTime());
            $calendarEntry->setConfirmedBy($this->getUser() instanceof User ? $this->getUser() : null);
            $doctrine->getManager()->flush();
        }

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    #[Route('/calendar-reminder/{id}/unconfirm', name: 'reservations.calendar_reminder.unconfirm', requirements: ['id' => '\\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    /** Undo an accidental confirmation, reopening the reminder. */
    public function unconfirmCalendarReminderAction(Request $request, ManagerRegistry $doctrine, CalendarEntry $calendarEntry): Response
    {
        if (!$this->isCsrfTokenValid('unconfirmcalendarentry'.$calendarEntry->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        if ($calendarEntry->isConfirmed()) {
            $calendarEntry->setConfirmedAt(null);
            $calendarEntry->setConfirmedBy(null);
            $doctrine->getManager()->flush();
        }

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    #[Route('/calendar-entry/new', name: 'reservations.calendar_entry.new', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    /**
     * Manually add an entry to a calendar, independent of any ICS source.
     * Reached from the "+ new entry" link in the year overview popover,
     * which passes the clicked day via the date query param.
     */
    public function newCalendarEntryAction(Request $request, CalendarRepository $calendarRepository, CalendarEntryService $calendarEntryService, TranslatorInterface $translator): Response
    {
        $calendars = $calendarRepository->findAllOrdered();
        if ([] === $calendars) {
            throw $this->createNotFoundException('No calendars configured yet.');
        }

        $dateParam = $request->query->get('date');
        $date = $dateParam ? \DateTimeImmutable::createFromFormat('!Y-m-d', $dateParam) : false;

        $requestedCalendarId = (int) $request->query->get('calendar', 0);
        $defaultCalendar = $requestedCalendarId > 0 ? $calendarRepository->find($requestedCalendarId) : null;

        $calendarEntry = new CalendarEntry();
        $calendarEntry->setCalendar($defaultCalendar ?? $calendars[0]);
        $calendarEntry->setDate($date instanceof \DateTimeImmutable ? $date : new \DateTimeImmutable('today'));
        $calendarEntry->setTitle('');

        $form = $this->createForm(CalendarEntryType::class, $calendarEntry, ['include_calendar' => true, 'include_date_to' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $dateTo = $form->get('dateTo')->getData();
            $violations = $calendarEntryService->validateRange($calendarEntry, $dateTo instanceof \DateTimeImmutable ? $dateTo : null);
            $this->addViolationsToForm($form, $violations, $translator);

            if ([] === $violations) {
                $calendarEntryService->createRange($calendarEntry, $dateTo instanceof \DateTimeImmutable ? $dateTo : null);

                if ($request->isXmlHttpRequest()) {
                    return new Response('', Response::HTTP_NO_CONTENT);
                }
                $this->addFlash('success', 'calendar_entry.flash.saved');

                return $this->redirectToRoute('start');
            }
        }

        return $this->render('Reservations/calendar_entry_edit.html.twig', [
            'form' => $form->createView(),
            'calendarEntry' => $calendarEntry,
            'isNew' => true,
        ]);
    }

    #[Route('/calendar-entry/{id}/edit', name: 'reservations.calendar_entry.edit', requirements: ['id' => '\\d+'], methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    /**
     * Edit a single calendar entry, reached via the popover link in the
     * year overview - opened in the shared reservation modal, same as
     * "+ Reservierung hinzufügen".
     */
    public function editCalendarEntryAction(Request $request, ManagerRegistry $doctrine, CalendarEntry $calendarEntry, CalendarEntryService $calendarEntryService, TranslatorInterface $translator): Response
    {
        $form = $this->createForm(CalendarEntryType::class, $calendarEntry);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $violations = $calendarEntryService->validateSingle($calendarEntry);
            $this->addViolationsToForm($form, $violations, $translator);

            if ([] === $violations) {
                $doctrine->getManager()->flush();

                if ($request->isXmlHttpRequest()) {
                    return new Response('', Response::HTTP_NO_CONTENT);
                }
                $this->addFlash('success', 'calendar_entry.flash.saved');

                return $this->redirectToRoute('start');
            }
        }

        return $this->render('Reservations/calendar_entry_edit.html.twig', [
            'form' => $form->createView(),
            'calendarEntry' => $calendarEntry,
            'isNew' => false,
        ]);
    }

    /**
     * Attaches the service's rule violations to the form fields they name, so
     * each message appears under the input that caused it.
     *
     * @param list<CalendarEntryViolation> $violations
     */
    private function addViolationsToForm(FormInterface $form, array $violations, TranslatorInterface $translator): void
    {
        foreach ($violations as $violation) {
            $form->get($violation->field)->addError(new FormError(
                $translator->trans($violation->messageKey, $violation->parameters),
            ));
        }
    }

    #[Route('/calendar-entry/{id}/delete', name: 'reservations.calendar_entry.delete', requirements: ['id' => '\\d+'], methods: ['DELETE'])]
    #[IsGranted('ROLE_RESERVATIONS')]
    public function deleteCalendarEntryAction(Request $request, ManagerRegistry $doctrine, CalendarEntry $calendarEntry): Response
    {
        // 'delete' ~ id, where both call sites pass id as
        // "calendarentry<id>" - the shared delete_popover component builds
        // the token that way, and the prefix keeps it distinct from other
        // entities' delete tokens.
        if (!$this->isCsrfTokenValid('deletecalendarentry'.$calendarEntry->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $em = $doctrine->getManager();
        $em->remove($calendarEntry);
        $em->flush();

        if ($request->isXmlHttpRequest()) {
            return new Response('', Response::HTTP_NO_CONTENT);
        }
        $this->addFlash('success', 'calendar_entry.flash.deleted');

        return $this->redirectToRoute('start');
    }

    private function createTimeFromRequestValue(?string $value): ?\DateTime
    {
        if (null === $value) {
            return null;
        }
        $value = trim($value);
        if ('' === $value) {
            return null;
        }
        $time = \DateTime::createFromFormat('H:i', $value);

        return false === $time ? null : $time;
    }

    /**
     * Tells the user when a change to a booking changed its price. Nights that remain keep their
     * promised price, so this only shows when new nights, guests or another room category were
     * priced from the current price list.
     */
    private function addPriceChangeFlash(TranslatorInterface $translator, float $before, float $after): void
    {
        $message = $this->describePriceChange($translator, $before, $after);
        if (null !== $message) {
            $this->addFlash('info', $message);
        }
    }

    private function describePriceChange(TranslatorInterface $translator, float $before, float $after): ?string
    {
        if (abs($after - $before) < 0.005) {
            return null;
        }

        return $translator->trans('reservation.price.changed', [
            '%before%' => $this->formatAmount($before),
            '%after%' => $this->formatAmount($after),
        ]);
    }

    private function formatAmount(float $amount): string
    {
        return number_format($amount, 2, ',', '.').' '.$this->appSettings->getSettings()->getCurrencySymbol();
    }
}
