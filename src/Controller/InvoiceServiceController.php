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

use App\Entity\AccountingAccount;
use App\Entity\Invoice;
use App\Entity\InvoiceAppartment;
use App\Entity\InvoicePosition;
use App\Entity\InvoiceSettingsData;
use App\Entity\Price;
use App\Entity\Reservation;
use App\Entity\Subsidiary;
use App\Entity\Template;
use App\Event\InvoiceCreatedEvent;
use App\Event\InvoiceStatusChangedEvent;
use App\Form\InvoiceApartmentPositionType;
use App\Form\InvoiceCustomerType;
use App\Form\InvoiceMiscPositionType;
use App\Form\InvoicePaymentRemarkType;
use App\Form\InvoiceSettingsType;
use App\Repository\InvoiceRepository;
use App\Repository\ReservationOriginRepository;
use App\Service\CSRFProtectionService;
use App\Service\EInvoice\EInvoiceExportService;
use App\Service\EInvoice\EInvoiceReadinessService;
use App\Service\EInvoice\Validation\EInvoiceValidationException;
use App\Service\InvoiceNumberGenerator;
use App\Service\InvoiceService;
use App\Service\PriceService;
use App\Service\Invoice\InvoiceMailService;
use App\Service\ReservationService;
use App\Service\TemplatesService;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_INVOICES')]
#[Route('/invoices')]
class InvoiceServiceController extends AbstractController
{
    /** @var int */
    private $perPage = 20;

    /**
     * @return Response
     */
    #[Route('/', name: 'invoices.overview', methods: ['GET'])]
    public function indexAction(ManagerRegistry $doctrine, RequestStack $requestStack, TemplatesService $ts, EInvoiceReadinessService $readinessService, Request $request)
    {
        $em = $doctrine->getManager();

        $templateId = $ts->getTemplateId($doctrine, $requestStack, 'TEMPLATE_INVOICE_PDF', 'invoice-template-id');
        $search = $request->query->get('search', '');
        $page = $request->query->get('page', 1);

        $invoices = $em->getRepository(Invoice::class)->findByFilter($search, $page, $this->perPage);
        $page = $invoices->getPageNumber();

        // calculate the number of pages for pagination
        $pages = ceil($invoices->getTotalCount() / $this->perPage);

        return $this->render(
            'Invoices/index.html.twig',
            [
                'invoices' => $invoices,
                'templateId' => $templateId,
                'page' => $page,
                'pages' => $pages,
                'search' => $search,
                'einvoiceReadiness' => $readinessService->checkAll($invoices),
                'activeProfileKey' => $readinessService->getActiveProfileKey(),
            ]
        );
    }

    /**
     * @return Response
     */
    #[Route('/search', name: 'invoices.search', methods: ['POST'])]
    public function searchInvoicesAction(ManagerRegistry $doctrine, RequestStack $requestStack, TemplatesService $ts, EInvoiceReadinessService $readinessService, Request $request)
    {
        $em = $doctrine->getManager();
        $search = $request->request->get('search', '');
        $page = $request->request->get('page', 1);
        $invoices = $em->getRepository(Invoice::class)->findByFilter($search, $page, $this->perPage);
        $page = $invoices->getPageNumber();

        // calculate the number of pages for pagination
        $pages = ceil($invoices->getTotalCount() / $this->perPage);

        $templateId = $ts->getTemplateId($doctrine, $requestStack, 'TEMPLATE_INVOICE_PDF', 'invoice-template-id');

        $templateId = $requestStack->getSession()->get('invoice-template-id', $templateId); // get previously selected id

        return $this->render('Invoices/invoice_table.html.twig', [
            'invoices' => $invoices,
            'page' => $page,
            'pages' => $pages,
            'search' => $search,
            'templateId' => $templateId,
            'einvoiceReadiness' => $readinessService->checkAll($invoices),
            'activeProfileKey' => $readinessService->getActiveProfileKey(),
        ]);
    }

    /**
     * @param int|string $id Route ID, including numeric strings
     *
     * @return Response
     */
    #[Route('/get/{id}/', name: 'invoices.get.invoice', methods: ['GET'], defaults: ['id' => '0'])]
    public function getInvoiceAction(ManagerRegistry $doctrine, CSRFProtectionService $csrf, RequestStack $requestStack, TemplatesService $ts, InvoiceService $is, EInvoiceReadinessService $readinessService, InvoiceMailService $invoiceMails, $id)
    {
        $em = $doctrine->getManager();
        $invoice = $em->getRepository(Invoice::class)->find($id);
        $vatSums = [];
        $brutto = 0;
        $netto = 0;
        $apartmentTotal = 0;
        $miscTotal = 0;
        $is->calculateSums(
            $invoice->getAppartments(),
            $invoice->getPositions(),
            $vatSums,
            $brutto,
            $netto,
            $apartmentTotal,
            $miscTotal
        );

        $templates = $em->getRepository(Template::class)->loadByTypeName(['TEMPLATE_INVOICE_PDF']);
        $defaultTemplate = $ts->getDefaultTemplate($templates);

        $templateId = 1;
        if (null != $defaultTemplate) {
            $templateId = $defaultTemplate->getId();
        }

        $templateId = $requestStack->getSession()->get('invoice-template-id', $templateId); // get previously selected id

        return $this->render(
            'Invoices/invoice_form_show.html.twig',
            [
                'invoice' => $invoice,
                'vats' => $vatSums,
                'brutto' => $brutto,
                'netto' => $netto,
                'token' => $csrf->getCSRFTokenForForm(),
                'templateId' => $templateId,
                'apartmentTotal' => $apartmentTotal,
                'miscTotal' => $miscTotal,
                'error' => true,
                'readiness' => $readinessService->check($invoice),
                'activeProfileKey' => $readinessService->getActiveProfileKey(),
                // The mail editor belongs to the reservations
                'invoiceMailEnabled' => $this->isGranted('ROLE_RESERVATIONS') && $invoiceMails->canSend($invoice),
            ]
        );
    }

    /**
     * @return Response
     */
    #[Route('/new', name: 'invoices.new.invoice', methods: ['GET'])]
    public function newInvoiceAction(InvoiceService $is, ReservationService $reservationService, CSRFProtectionService $csrf, RequestStack $requestStack, Request $request)
    {
        if ('true' == $request->query->get('createNew')) {
            // reset session variables
            $reservationService->resetSelectedReservations();
            $is->unsetInvoiceInCreation($requestStack);
        }

        if (!$reservationService->hasSelectedReservations()) {
            $objectContainsReservations = 'false';
        } else {
            $objectContainsReservations = 'true';
        }

        return $this->render(
            'Invoices/invoice_form_select_reservation.html.twig',
            [
                'objectContainsReservations' => $objectContainsReservations,
            ]
        );
    }

    /**
     * @return Response
     */
    #[Route('/select/reservation', name: 'invoices.select.reservation', methods: ['POST'])]
    public function selectReservationAction(InvoiceService $is, ReservationService $reservationService, RequestStack $requestStack, Request $request)
    {
        if ('true' == $request->request->get('createNewInvoice')) {
            $reservationService->resetSelectedReservations();
            $is->unsetInvoiceInCreation($requestStack);
        }

        if (null != $request->request->get('reservationid')) {
            $reservationService->addReservationGroupToSelection((int) $request->request->get('reservationid'));
        }

        $reservations = $reservationService->getSelectedReservations();

        $arrayContainsReservations = count($reservations) > 0;

        return $this->render(
            'Invoices/invoice_form_show_selected_reservations.html.twig',
            [
                'reservations' => $reservations,
                'arrayContainsReservations' => $arrayContainsReservations,
            ]
        );
    }

    /**
     * @return Response
     */
    #[Route('/remove/reservation/from/selection', name: 'invoices.remove.reservation.from.selection', methods: ['POST'])]
    public function removeReservationFromSelectionAction(ReservationService $reservationService, Request $request)
    {
        if (null != $request->request->get('reservationkey')) {
            $reservationService->removeReservationFromSelection((int) $request->request->get('reservationkey'));
        }

        $reservations = $reservationService->getSelectedReservations();
        $arrayContainsReservations = count($reservations) > 0;

        return $this->render(
            'Invoices/invoice_form_show_selected_reservations.html.twig',
            [
                'reservations' => $reservations,
                'arrayContainsReservations' => $arrayContainsReservations,
            ]
        );
    }

    /**
     * @return Response
     */
    #[Route('/create/positions/create', name: 'invoices.create.invoice.positions', methods: ['GET', 'POST'])]
    public function showCreateInvoicePositionsFormAction(ManagerRegistry $doctrine, RequestStack $requestStack, InvoiceService $is, EInvoiceReadinessService $readinessService, InvoiceNumberGenerator $numberGenerator, Request $request)
    {
        $em = $doctrine->getManager();
        $reservations = $is->getInvoiceReservationsInCreation($requestStack);
        $selectedReservationIds = array_map(static fn (Reservation $reservation): int => $reservation->getId(), $reservations);

        if (!$requestStack->getSession()->has('invoicePositionsMiscellaneous')) {
            $requestStack->getSession()->set('invoicePositionsMiscellaneous', new ArrayCollection());
            // prefill positions for all selected reservations
            $is->prefillMiscPositionsWithReservationIds($selectedReservationIds, $requestStack, true);
        }
        $newInvoicePositionsMiscellaneousArray = $requestStack->getSession()->get('invoicePositionsMiscellaneous');

        if (!$requestStack->getSession()->has('invoicePositionsAppartments')) {
            $requestStack->getSession()->set('invoicePositionsAppartments', new ArrayCollection());
            // prefill positions for all selected reservations
            foreach ($reservations as $reservation) {
                $is->prefillAppartmentPositions($reservation, $requestStack);
            }
        }
        $newInvoicePositionsAppartmentsArray = $requestStack->getSession()->get('invoicePositionsAppartments');

        if (!$requestStack->getSession()->has('newInvoice') && count($reservations) > 0) {
            foreach ($reservations as $reservation) {
                $customer = $reservation->getBooker();
                if (null !== $customer) {
                    $is->setDefaultCustomer($customer, $requestStack);
                    break;
                }
            }
        }
        $invoice = $is->getInvoiceInCreation($requestStack);

        // Number and date now live directly on the in-creation invoice (not in separate session keys),
        // so the e-invoice readiness reflects them and no extra submit is needed. This also resolves
        // the branch, which decides both the number range and later the issuer data.
        $is->prepareInCreationInvoice($invoice, $reservations, $requestStack);

        // Values coming from a re-rendered fragment (back navigation still posts them).
        if (null != $request->request->get('invoiceid')) {
            $invoice->setNumber(trim((string) $request->request->get('invoiceid')));
        }
        $postedDate = (string) $request->request->get('invoiceDate', '');
        if ('' !== $postedDate) {
            try {
                $invoice->setDate(new \DateTime($postedDate));
            } catch (\Exception) {
                // keep the current date on unparsable input
            }
        }

        // The due date is chosen here, next to number and date, and starts with the settings' one.
        $settings = $readinessService->resolveSettingsFor($invoice);
        if (null === $invoice->getPaymentDueDate()) {
            $invoice->setPaymentDueDate($invoice->defaultPaymentDueDate($settings));
        }
        $is->saveInvoiceInCreation($invoice, $requestStack);

        // The invoice needs at least one position (apartment or miscellaneous) to be billable;
        // number/date are auto-filled, so they no longer gate the continue button.
        $canContinue = count($newInvoicePositionsAppartmentsArray) > 0 || count($newInvoicePositionsMiscellaneousArray) > 0;

        return $this->render(
            'Invoices/invoice_form_show_create_invoice_positions.html.twig',
            [
                'positionsMiscellaneous' => $newInvoicePositionsMiscellaneousArray,
                'positionsAppartment' => $newInvoicePositionsAppartmentsArray,
                'canContinue' => $canContinue,
                'numberRangeSubsidiary' => $invoice->getSubsidiary(),
                'numberRangeConfigured' => $numberGenerator->hasConfiguredPattern(),
                'lastinvoiceid' => $em->getRepository(Invoice::class)->getLastInvoiceId(),
                'invoiceid' => $invoice->getNumber(),
                'invoice' => $invoice,
                'invoiceDate' => $invoice->getDate(),
                'readiness' => $readinessService->check($invoice),
                'dueDateRequired' => null !== $settings?->getPaymentDueDays(),
                'settingsDueDays' => $settings?->getPaymentDueDays(),
                'firstArrival' => Invoice::firstArrivalOf($newInvoicePositionsAppartmentsArray),
                'lastDeparture' => Invoice::lastDepartureOf($newInvoicePositionsAppartmentsArray),
            ]
        );
    }

    // Auto-save endpoint for invoice number, date and due date while creating an invoice (no page submit needed).
    #[Route('/create/positions/meta', name: 'invoices.create.invoice.meta', methods: ['POST'])]
    public function saveInvoiceMetaAction(RequestStack $requestStack, InvoiceService $is, Request $request): Response
    {
        $invoice = $is->getInvoiceInCreation($requestStack);
        if (null !== $request->request->get('invoiceid')) {
            $invoice->setNumber(trim((string) $request->request->get('invoiceid')));
        }
        $dateRaw = (string) $request->request->get('invoiceDate', '');
        if ('' !== $dateRaw) {
            try {
                $invoice->setDate(new \DateTime($dateRaw));
            } catch (\Exception) {
                // unparsable input: keep the current date
            }
        }
        // Left empty, the invoice gets the settings' date when it is saved (InvoicePaymentDueDateListener).
        if ($request->request->has('paymentDueDate')) {
            $dueRaw = trim((string) $request->request->get('paymentDueDate'));
            $dueDate = '' === $dueRaw ? null : \DateTimeImmutable::createFromFormat('!Y-m-d', $dueRaw);
            if (false !== $dueDate) {
                $invoice->setPaymentDueDate($dueDate);
            }
        }
        $is->saveInvoiceInCreation($invoice, $requestStack);

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    /**
     * @return Response
     */
    #[Route('/create/invoice/customer/change', name: 'invoices.show.change.customer', methods: ['GET', 'POST'])]
    public function showChangeCustomerInvoiceFormAction(ManagerRegistry $doctrine, InvoiceService $is, EInvoiceReadinessService $readinessService, Request $request, RequestStack $requestStack)
    {
        $reservations = $is->getInvoiceReservationsInCreation($requestStack);
        $invoice = clone $is->getInvoiceInCreation($requestStack);

        $form = $this->createForm(InvoiceCustomerType::class, $invoice, [
            'action' => $this->generateUrl('invoices.show.change.customer'),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $is->saveInvoiceInCreation($invoice, $requestStack);

            return $this->forward('App\Controller\InvoiceServiceController::showCreateInvoicePositionsFormAction');
        }

        $customersArray = $is->getCustomersForRecommendation($reservations);

        return $this->render(
            'Invoices/invoice_form_show_change_customer.html.twig',
            [
                'reservations' => $reservations,
                'customers' => $customersArray,
                'invoice' => $invoice,
                'form' => $form->createView(),
                'readiness' => $readinessService->check($invoice),
            ]
        );
    }

    /**
     * @param int|string $invoiceId Invoice ID, or 'new' during invoice creation
     */
    #[Route('/{invoiceId}/position/apartment/new', name: 'invoices.new.apartment.position', methods: ['GET', 'POST'])]
    public function newApartmentPosition(ManagerRegistry $doctrine, $invoiceId, RequestStack $requestStack, InvoiceService $is, Request $request): Response
    {
        $invoicePosition = new InvoiceAppartment();
        $em = $doctrine->getManager();

        // during invoice create process
        if ('new' === $invoiceId) {
            $reservations = $is->getInvoiceReservationsInCreation($requestStack);
        } else { // during invoice edit process
            $invoice = $em->getRepository(Invoice::class)->find($invoiceId);
            $reservations = $invoice->getReservations();
        }

        $form = $this->createForm(InvoiceApartmentPositionType::class, $invoicePosition, [
            'action' => $this->generateUrl('invoices.new.apartment.position', ['invoiceId' => $invoiceId]),
            'reservations' => $reservations,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // float values must be converted to string for later calculation steps in calculateSums()
            $invoicePosition->setPrice(number_format($invoicePosition->getPrice(), 2, '.', ''));
            $invoicePosition->setVat(number_format($invoicePosition->getVat(), 2, '.', ''));

            // during invoice create process
            if ('new' === $invoiceId) {
                $is->saveNewAppartmentPosition($invoicePosition, $requestStack);

                return $this->forward('App\Controller\InvoiceServiceController::showCreateInvoicePositionsFormAction');
            }   // during edit process
            $em = $doctrine->getManager();
            $invoice = $em->getRepository(Invoice::class)->find($invoiceId);
            $invoicePosition->setInvoice($invoice);

            $em->persist($invoicePosition);
            $em->flush();

            $this->addFlash('success', 'invoice.flash.edit.success');

            return $this->forward('App\Controller\InvoiceServiceController::getInvoiceAction', [
                'id' => $invoiceId,
            ]);
        }

        $prices = $em->getRepository(Price::class)->getActiveAppartmentPrices();

        return $this->render(
            'Invoices/invoice_form_show_create_appartment_position.html.twig',
            [
                'reservations' => $reservations,
                'prices' => $prices,
                'invoiceId' => $invoiceId,
                'form' => $form->createView(),
            ]
        );
    }

    /**
     * @param int|string $invoiceId Invoice ID, or 'new' during invoice creation
     * @param int|string $id Position ID or session index during invoice creation
     */
    #[Route('/{invoiceId}/edit/position/apartment/{id}/edit', name: 'invoices.edit.apartment.position', methods: ['GET', 'POST'])]
    public function editApartmentPosition(ManagerRegistry $doctrine, $invoiceId, $id, Request $request, RequestStack $requestStack, InvoiceService $is): Response
    {
        $em = $doctrine->getManager();

        // during invoice create process
        if ('new' === $invoiceId) {
            $newInvoicePositionsAppartmentArray = $requestStack->getSession()->get('invoicePositionsAppartments');
            // Form mapping happens before validation; keep the session draft intact until a valid submit.
            $invoicePosition = clone $newInvoicePositionsAppartmentArray[$id];

            $reservations = $is->getInvoiceReservationsInCreation($requestStack);
        } else { // during edit process
            $invoicePosition = $em->getRepository(InvoiceAppartment::class)->find($id);

            $reservations = $invoicePosition->getInvoice()->getReservations();
        }

        $form = $this->createForm(InvoiceApartmentPositionType::class, $invoicePosition, [
            'action' => $this->generateUrl('invoices.edit.apartment.position', ['invoiceId' => $invoiceId, 'id' => $id]),
            'reservations' => $reservations,
        ]);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // float values must be converted to string for later calculation steps in calculateSums()
            $invoicePosition->setPrice(number_format($invoicePosition->getPrice(), 2, '.', ''));
            $invoicePosition->setVat(number_format($invoicePosition->getVat(), 2, '.', ''));

            // during invoice create process
            if ('new' === $invoiceId) {
                $newInvoicePositionsAppartmentArray[$id] = $invoicePosition;
                $requestStack->getSession()->set('invoicePositionsAppartments', $newInvoicePositionsAppartmentArray);

                return $this->forward('App\Controller\InvoiceServiceController::showCreateInvoicePositionsFormAction');
            }   // during edit process
            $em->persist($invoicePosition);
            $em->flush();

            $this->addFlash('success', 'invoice.flash.edit.success');

            return $this->forward('App\Controller\InvoiceServiceController::getInvoiceAction', [
                'id' => $invoicePosition->getInvoice()->getId(),
            ]);
        }

        $prices = $em->getRepository(Price::class)->getActiveAppartmentPrices();

        return $this->render('Invoices/invoice_form_show_edit_appartment_position.html.twig', [
            'reservations' => $reservations,
            'prices' => $prices,
            'invoiceId' => $invoiceId,
            'form' => $form->createView(),
        ]);
    }

    /**
     * @return Response
     */
    #[Route('/delete/invoice/appartment/position', name: 'invoices.delete.appartment.invoice.position', methods: ['POST'])]
    public function deleteAppartmentInvoicePositionAction(ManagerRegistry $doctrine, RequestStack $requestStack, Request $request)
    {
        $index = $request->request->get('appartmentInvoicePositionIndex', -1);       // during create process
        $positionId = $request->request->get('appartmentInvoicePositionEditId', -1); // during edit process

        if (-1 != $index) {
            $newInvoicePositionsAppartmentsArray = $requestStack->getSession()->get('invoicePositionsAppartments');
            unset($newInvoicePositionsAppartmentsArray[$index]);
            $requestStack->getSession()->set('invoicePositionsAppartments', $newInvoicePositionsAppartmentsArray);

            return $this->forward('App\Controller\InvoiceServiceController::showCreateInvoicePositionsFormAction');
        }
        $em = $doctrine->getManager();
        $invoiceAppartment = $em->getRepository(InvoiceAppartment::class)->find($positionId);
        $invoiceId = $invoiceAppartment->getInvoice()->getId();
        $em->remove($invoiceAppartment);
        $em->flush();

        $this->addFlash('success', 'invoice.flash.edit.success');

        return $this->forward('App\Controller\InvoiceServiceController::getInvoiceAction', [
            'id' => $invoiceId,
        ]);
    }

    /**
     * @param int|string $invoiceId Invoice ID, or 'new' during invoice creation
     */
    #[Route('/{invoiceId}/new/miscellaneous', name: 'invoices.new.miscellaneous.position', methods: ['GET', 'POST'])]
    public function newMiscellaneousPosition($invoiceId, ManagerRegistry $doctrine, RequestStack $requestStack, InvoiceService $is, PriceService $ps, ReservationOriginRepository $originRepository, Request $request): Response
    {
        $invoicePosition = new InvoicePosition();
        $form = $this->createForm(InvoiceMiscPositionType::class, $invoicePosition, [
            'action' => $this->generateUrl('invoices.new.miscellaneous.position', ['invoiceId' => $invoiceId]),
            'show_brokered' => $originRepository->hasOtaFees(),
        ]);
        $form->handleRequest($request);
        $em = $doctrine->getManager();

        $packagePriceId = $request->request->get('packagePriceId');
        if ($form->isSubmitted() && $packagePriceId) {
            $package = $em->getRepository(Price::class)->find($packagePriceId);
            if ($package && $package->isPackage()) {
                $amount = (int) $invoicePosition->getAmount();
                if ($amount < 1) {
                    $amount = 1;
                }
                $expanded = $ps->expandPackage(
                    $package,
                    (float) $package->getPrice(),
                    $amount,
                    (bool) $package->getIncludesVat(),
                );
                $positions = [];
                foreach ($expanded as $component) {
                    $pos = new InvoicePosition();
                    $pos->setAmount($component['amount']);
                    $pos->setDescription($package->getDescription().' – '.$component['component']->getDescription());
                    $pos->setPrice(number_format($component['unitPrice'], 2, '.', ''));
                    $pos->setVat(number_format((float) $component['component']->getVat(), 2, '.', ''));
                    $pos->setIncludesVat($component['includesVat']);
                    $pos->setIsFlatPrice($package->getIsFlatPrice());
                    $pos->setIsPerRoom($package->getIsPerRoom());
                    $pos->setRevenueAccount($component['component']->getRevenueAccount() ?? $package->getRevenueAccount());
                    // The switch in the form, which starts out on the package's own
                    // answer, covers the components it is broken into.
                    $pos->markBrokered($invoicePosition->isBrokered());
                    $positions[] = $pos;
                }

                return $this->saveMiscPositions($positions, $invoiceId, $doctrine, $requestStack, $is);
            }
        }

        if ($form->isSubmitted() && $form->isValid()) {
            // float values must be converted to string for later calculation steps in calculateSums()
            $invoicePosition->setPrice(number_format($invoicePosition->getPrice(), 2, '.', ''));
            $invoicePosition->setVat(number_format($invoicePosition->getVat(), 2, '.', ''));

            return $this->saveMiscPositions([$invoicePosition], $invoiceId, $doctrine, $requestStack, $is);
        }

        $prices = $em->getRepository(Price::class)->getActiveMiscellaneousPrices();

        // during invoice create process
        if ('new' === $invoiceId) {
            $reservations = $is->getInvoiceReservationsInCreation($requestStack);
        } else { // during invoice edit process
            $invoice = $em->getRepository(Invoice::class)->find($invoiceId);
            $reservations = $invoice->getReservations();
        }

        return $this->render(
            'Invoices/invoice_form_show_create_miscellaneous_position.html.twig',
            [
                'reservations' => $reservations,
                'prices' => $prices,
                'invoiceId' => $invoiceId,
                'form' => $form->createView(),
            ]
        );
    }

    /**
     * @param InvoicePosition[] $positions
     */
    private function saveMiscPositions(
        array $positions,
        string $invoiceId,
        ManagerRegistry $doctrine,
        RequestStack $requestStack,
        InvoiceService $is,
    ): Response {
        if ('new' === $invoiceId) {
            foreach ($positions as $pos) {
                $is->saveNewMiscPosition($pos, $requestStack);
            }

            return $this->forward('App\Controller\InvoiceServiceController::showCreateInvoicePositionsFormAction');
        }

        $em = $doctrine->getManager();
        $invoice = $em->getRepository(Invoice::class)->find($invoiceId);
        foreach ($positions as $pos) {
            $pos->setInvoice($invoice);
            $em->persist($pos);
        }
        $em->flush();
        $this->addFlash('success', 'invoice.flash.edit.success');

        return $this->forward('App\Controller\InvoiceServiceController::getInvoiceAction', [
            'id' => $invoiceId,
        ]);
    }

    /**
     * @param int|string $invoiceId Invoice ID, or 'new' during invoice creation
     * @param int|string $id Position ID or session index during invoice creation
     */
    #[Route('/{invoiceId}/edit/miscellaneous/{id}/edit', name: 'invoices.edit.miscellaneous.position', methods: ['GET', 'POST'])]
    public function editMiscellaneousPosition($invoiceId, $id, ManagerRegistry $doctrine, Request $request, RequestStack $requestStack, InvoiceService $is, ReservationOriginRepository $originRepository): Response
    {
        // during invoice create process
        if ('new' === $invoiceId) {
            $newInvoicePositionsMiscellaneousArray = $requestStack->getSession()->get('invoicePositionsMiscellaneous');
            // Form mapping happens before validation; keep the session draft intact until a valid submit.
            $positionMiscellaneous = clone $newInvoicePositionsMiscellaneousArray[$id];
        } else { // during edit process
            $em = $doctrine->getManager();
            $positionMiscellaneous = $em->getRepository(InvoicePosition::class)->find($id);
        }

        $form = $this->createForm(InvoiceMiscPositionType::class, $positionMiscellaneous, [
            'action' => $this->generateUrl('invoices.edit.miscellaneous.position', ['invoiceId' => $invoiceId, 'id' => $id]),
            'show_brokered' => $originRepository->hasOtaFees(),
        ]);
        $form->handleRequest($request);
        $em = $doctrine->getManager();

        if ($form->isSubmitted() && $form->isValid()) {
            // float values must be converted to string for later calculation steps in calculateSums()
            $positionMiscellaneous->setPrice(number_format($positionMiscellaneous->getPrice(), 2, '.', ''));
            $positionMiscellaneous->setVat(number_format($positionMiscellaneous->getVat(), 2, '.', ''));

            // during invoice create process
            if ('new' === $invoiceId) {
                $newInvoicePositionsMiscellaneousArray[$id] = $positionMiscellaneous;
                $requestStack->getSession()->set('invoicePositionsMiscellaneous', $newInvoicePositionsMiscellaneousArray);

                return $this->forward('App\Controller\InvoiceServiceController::showCreateInvoicePositionsFormAction');
            }   // during edit process
            $em->persist($positionMiscellaneous);
            $em->flush();

            $this->addFlash('success', 'invoice.flash.edit.success');

            return $this->forward('App\Controller\InvoiceServiceController::getInvoiceAction', [
                'id' => $positionMiscellaneous->getInvoice()->getId(),
            ]);
        }

        $prices = $em->getRepository(Price::class)->getActiveMiscellaneousPrices();

        // during invoice create process
        if ('new' === $invoiceId) {
            $reservations = $is->getInvoiceReservationsInCreation($requestStack);
        } else { // during edit process
            $reservations = $positionMiscellaneous->getInvoice()->getReservations();
        }

        return $this->render('Invoices/invoice_form_show_edit_miscellaneous_position.html.twig', [
            'reservations' => $reservations,
            'prices' => $prices,
            'invoiceId' => $invoiceId,
            'form' => $form->createView(),
        ]);
    }

    /**
     * @return Response
     */
    #[Route('/delete/invoice/miscellaneous/position', name: 'invoices.delete.miscellaneous.invoice.position', methods: ['POST'])]
    public function deleteMiscellaneousInvoicePositionAction(ManagerRegistry $doctrine, RequestStack $requestStack, Request $request)
    {
        $index = $request->request->get('miscellaneousInvoicePositionIndex', -1);       // during create process
        $positionId = $request->request->get('miscellaneousInvoicePositionEditId', -1); // during edit process

        if (-1 != $index) {
            $newInvoicePositionsMiscellaneousArray = $requestStack->getSession()->get('invoicePositionsMiscellaneous');
            unset($newInvoicePositionsMiscellaneousArray[$index]);
            $requestStack->getSession()->set('invoicePositionsMiscellaneous', $newInvoicePositionsMiscellaneousArray);

            return $this->forward('App\Controller\InvoiceServiceController::showCreateInvoicePositionsFormAction');
        }
        $em = $doctrine->getManager();
        $invoiceMisc = $em->getRepository(InvoicePosition::class)->find($positionId);
        $invoiceId = $invoiceMisc->getInvoice()->getId();

        $em->remove($invoiceMisc);
        $em->flush();

        $this->addFlash('success', 'invoice.flash.edit.success');

        return $this->forward('App\Controller\InvoiceServiceController::getInvoiceAction', [
            'id' => $invoiceId,
        ]);
    }

    /**
     * @return Response
     */
    #[Route('/new/invoice/preview', name: 'invoices.show.new.invoice.preview', methods: ['GET'])]
    public function showNewInvoicePreviewAction(ManagerRegistry $doctrine, RequestStack $requestStack, InvoiceService $is, InvoiceRepository $invoiceRepository)
    {
        // Stored positions may outlive a reservation selected when the draft was opened.
        $is->getInvoiceReservationsInCreation($requestStack);
        $em = $doctrine->getManager();
        $invoice = $is->getInvoiceInCreation($requestStack);

        $form = $this->createForm(InvoicePaymentRemarkType::class, $invoice, [
            'action' => $this->generateUrl('invoices.create.invoice'),
        ]);

        $newInvoicePositionsMiscellaneousArray = $requestStack->getSession()->get('invoicePositionsMiscellaneous');
        $newInvoicePositionsAppartmentsArray = $requestStack->getSession()->get('invoicePositionsAppartments');

        if ('' === trim((string) $invoice->getNumber())) {
            $this->addFlash('warning', 'invoice.number.missing.error');

            return $this->forward('App\Controller\InvoiceServiceController::showCreateInvoicePositionsFormAction');
        }

        if ($invoiceRepository->countByNumber(trim((string) $invoice->getNumber())) > 0) {
            $this->addFlash('warning', 'invoice.number.duplicate.error');

            return $this->forward('App\Controller\InvoiceServiceController::showCreateInvoicePositionsFormAction');
        }

        $vatSums = [];
        $brutto = 0;
        $netto = 0;
        $apartmentTotal = 0;
        $miscTotal = 0;
        $is->calculateSums(
            $newInvoicePositionsAppartmentsArray,
            $newInvoicePositionsMiscellaneousArray,
            $vatSums,
            $brutto,
            $netto,
            $apartmentTotal,
            $miscTotal
        );

        return $this->render(
            'Invoices/invoice_show_preview.html.twig',
            [
                'invoice' => $invoice,
                'vats' => $vatSums,
                'brutto' => $brutto,
                'netto' => $netto,
                'positionsApartment' => $newInvoicePositionsAppartmentsArray,
                'positionsMiscellaneous' => $newInvoicePositionsMiscellaneousArray,
                'apartmentTotal' => $apartmentTotal,
                'miscTotal' => $miscTotal,
                'form' => $form->createView(),
            ]
        );
    }

    /**
     * @return Response
     */
    #[Route('/create/new/invoice', name: 'invoices.create.invoice', methods: ['POST'])]
    public function createNewInvoiceAction(EntityManagerInterface $em, CSRFProtectionService $csrf, RequestStack $requestStack, InvoiceService $is, EventDispatcherInterface $eventDispatcher, InvoiceRepository $invoiceRepository, Request $request)
    {
        $error = false;
        $invoice = clone $is->getInvoiceInCreation($requestStack);

        $form = $this->createForm(InvoicePaymentRemarkType::class, $invoice, [
            'action' => $this->generateUrl('invoices.create.invoice'),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ('' === trim((string) $invoice->getNumber())) {
                $this->addFlash('warning', 'invoice.number.missing.error');

                return $this->render('feedback.html.twig', ['error' => true]);
            }

            if ($invoiceRepository->countByNumber(trim((string) $invoice->getNumber())) > 0) {
                $this->addFlash('warning', 'invoice.number.duplicate.error');

                return $this->render('feedback.html.twig', ['error' => true]);
            }

            $reservations = $is->getInvoiceReservationsInCreation($requestStack);

            $newInvoicePositionsMiscellaneousArray = $requestStack->getSession()->get('invoicePositionsMiscellaneous');
            $newInvoicePositionsAppartmentsArray = $requestStack->getSession()->get('invoicePositionsAppartments');

            // The subsidiary was resolved in an earlier request and lives detached in the
            // session; persisting the invoice with it would raise "a new entity was found
            // through the relationship". Same treatment as the revenue accounts below.
            if (null !== ($subsidiary = $invoice->getSubsidiary())) {
                $invoice->setSubsidiary($em->getReference(Subsidiary::class, $subsidiary->getId()));
            }

            $em->persist($invoice);

            foreach ($newInvoicePositionsAppartmentsArray as $appartmentPosition) {
                $appartmentPosition = clone $appartmentPosition;
                $appartmentPosition->setInvoice($invoice);
                if (null !== ($ra = $appartmentPosition->getRevenueAccount())) {
                    $appartmentPosition->setRevenueAccount($em->getReference(AccountingAccount::class, $ra->getId()));
                }
                $em->persist($appartmentPosition);
            }

            foreach ($newInvoicePositionsMiscellaneousArray as $miscellaneousPosition) {
                $miscellaneousPosition = clone $miscellaneousPosition;
                $miscellaneousPosition->setInvoice($invoice);
                // Position lives in session between requests → its revenueAccount is detached.
                // Re-attach via a managed reference so persist() doesn't treat it as a new entity.
                if (null !== ($ra = $miscellaneousPosition->getRevenueAccount())) {
                    $miscellaneousPosition->setRevenueAccount($em->getReference(AccountingAccount::class, $ra->getId()));
                }
                $em->persist($miscellaneousPosition);
            }

            foreach ($reservations as $reservation) {
                $reservation->addInvoice($invoice);
                $em->persist($reservation);
            }

            $em->flush();
            $is->unsetInvoiceInCreation($requestStack);
            $em->refresh($invoice);

            $eventDispatcher->dispatch(new InvoiceCreatedEvent($invoice));

            $this->addFlash('success', 'invoice.flash.create.success');
        } else {
            $this->addFlash('warning', 'flash.invalidtoken');
        }

        return $this->render(
            'feedback.html.twig',
            [
                'error' => $error,
            ]
        );
    }

    /**
     * @param int|string $id Route ID, including numeric strings
     *
     * @return Response
     */
    #[Route('/update/{id}/status', name: 'invoices.update.status', methods: ['POST'])]
    public function updateStatusAction(ManagerRegistry $doctrine, EventDispatcherInterface $eventDispatcher, Request $request, $id)
    {
        $em = $doctrine->getManager();

        // The dialog and the list badge save the status as soon as it is picked and confirm only a 2xx answer
        if (!$this->isCsrfTokenValid('invoice-status', $request->request->getString('_token'))) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }
        $invoice = $em->getRepository(Invoice::class)->find($id);
        if (!$invoice instanceof Invoice) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }
        $newStatus = $request->request->getInt('invoice-status');
        // 1 open, 2 paid, 3 partially paid, 4 cancelled
        if (!in_array($newStatus, [1, 2, 3, 4], true)) {
            return new Response('', Response::HTTP_BAD_REQUEST);
        }

        $previousStatus = (int) $invoice->getStatus();
        $invoice->setStatus($newStatus);
        $em->persist($invoice);
        $em->flush();

        if ($previousStatus !== $newStatus) {
            $eventDispatcher->dispatch(new InvoiceStatusChangedEvent($invoice, $previousStatus));
        }

        return new Response('');
    }

    #[Route('/{id}/edit/customer/change', name: 'invoices.get.invoice.customer.change', methods: ['GET', 'POST'])]
    public function showChangeCustomerInvoiceEditAction(ManagerRegistry $doctrine, InvoiceService $is, EInvoiceReadinessService $readinessService, Request $request, RequestStack $requestStack, Invoice $invoice): Response
    {
        $em = $doctrine->getManager();

        $form = $this->createForm(InvoiceCustomerType::class, $invoice, [
            'action' => $this->generateUrl('invoices.get.invoice.customer.change', ['id' => $invoice->getId()]),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $em->persist($invoice);
            $em->flush();

            $this->addFlash('success', 'invoice.flash.edit.success');

            return $this->forward('App\Controller\InvoiceServiceController::getInvoiceAction', [
                'id' => $invoice->getId(),
            ]);
        }
        $reservations = $invoice->getReservations();
        $customersArray = $is->getCustomersForRecommendation($reservations);

        return $this->render(
            'Invoices/invoice_form_show_change_customer.html.twig',
            [
                'reservations' => $reservations,
                'customers' => $customersArray,
                'invoice' => $invoice,
                'form' => $form->createView(),
                'readiness' => $readinessService->check($invoice),
            ]
        );
    }

    /**
     * @param int|string $id Route ID, including numeric strings
     *
     * @return Response
     */
    #[Route('/{id}/edit/number/show', name: 'invoices.edit.invoice.number.show', methods: ['GET'], defaults: ['id' => '0'])]
    public function showChangeNumberInvoiceEditAction(ManagerRegistry $doctrine, CSRFProtectionService $csrf, EInvoiceReadinessService $readinessService, $id)
    {
        $em = $doctrine->getManager();
        $invoice = $em->getRepository(Invoice::class)->find($id);
        $reservations = $invoice->getReservations();
        $settingsDueDays = $readinessService->resolveSettingsFor($invoice)?->getPaymentDueDays();

        return $this->render(
            'Invoices/invoice_form_show_change_number.html.twig',
            [
                'reservations' => $reservations,
                'invoice' => $invoice,
                'invoiceId' => $invoice->getId(),
                'token' => $csrf->getCSRFTokenForForm(),
                // An issuer with a payment period always gives a due date; one without may not.
                'dueDateRequired' => null !== $settingsDueDays,
                'settingsDueDays' => $settingsDueDays,
                'firstArrival' => Invoice::firstArrivalOf($invoice->getAppartments()),
                'lastDeparture' => Invoice::lastDepartureOf($invoice->getAppartments()),
            ]
        );
    }

    /**
     * @return Response
     */
    #[Route('/edit/number/save', name: 'invoices.edit.invoice.number.save', methods: ['POST'])]
    public function saveChangeNumberInvoiceEditAction(ManagerRegistry $doctrine, CSRFProtectionService $csrf, InvoiceRepository $invoiceRepository, EInvoiceReadinessService $readinessService, Request $request)
    {
        $em = $doctrine->getManager();
        $id = $request->request->get('invoice-id');
        if ($csrf->validateCSRFToken($request, true)) {
            $date = (string) $request->request->get('date', '');
            $number = trim((string) $request->request->get('number', ''));

            if ('' === $date || '' === $number) {
                $this->addFlash('warning', 'invoice.number.missing.error');

                return $this->showChangeNumberInvoiceEditAction($doctrine, $csrf, $readinessService, $id);
            }

            // Re-numbering must not collide with an existing invoice; the invoice being
            // edited is excluded so keeping its own number stays possible.
            if ($invoiceRepository->countByNumber($number, (int) $id) > 0) {
                $this->addFlash('warning', 'invoice.number.duplicate.error');

                return $this->showChangeNumberInvoiceEditAction($doctrine, $csrf, $readinessService, $id);
            }

            $invoice = $em->getRepository(Invoice::class)->find($id);

            $dueDateRaw = trim((string) $request->request->get('payment_due_date', ''));
            $dueDate = '' === $dueDateRaw ? null : \DateTimeImmutable::createFromFormat('!Y-m-d', $dueDateRaw);
            $dueDateRequired = null !== $readinessService->resolveSettingsFor($invoice)?->getPaymentDueDays();
            if (false === $dueDate || (null === $dueDate && $dueDateRequired)) {
                $this->addFlash('warning', 'invoice.payment_due.date.missing');

                return $this->showChangeNumberInvoiceEditAction($doctrine, $csrf, $readinessService, $id);
            }

            $invoice->setDate(new \DateTime($date));
            $invoice->setNumber($number);
            $invoice->setPaymentDueDate($dueDate);
            $em->persist($invoice);
            $em->flush();

            $this->addFlash('success', 'invoice.flash.edit.success');
        }

        return $this->forward('App\Controller\InvoiceServiceController::getInvoiceAction', [
            'id' => $id,
        ]);
    }

    /**
     * @return Response
     */
    #[Route('/{id}/edit/remark', name: 'invoices.edit.invoice.remark.show', methods: ['GET', 'POST'], defaults: ['id' => '0'])]
    public function showChangeRemarkInvoiceEditAction(ManagerRegistry $doctrine, Request $request, Invoice $invoice)
    {
        $em = $doctrine->getManager();
        $form = $this->createForm(InvoicePaymentRemarkType::class, $invoice, [
            'action' => $this->generateUrl('invoices.edit.invoice.remark.show', ['id' => $invoice->getId()]),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $em->persist($invoice);
            $em->flush();
            $this->addFlash('success', 'invoice.flash.edit.success');

            return $this->forward('App\Controller\InvoiceServiceController::getInvoiceAction', [
                'id' => $invoice->getId(),
            ]);
        }

        $reservations = $invoice->getReservations();

        return $this->render(
            'Invoices/invoice_form_show_change_remark.html.twig',
            [
                'reservations' => $reservations,
                'invoice' => $invoice,
                'form' => $form->createView(),
            ]
        );
    }

    #[Route('/export/pdf/{id}/{template}', name: 'invoices.export.pdf', methods: ['GET'])]
    public function exportToPdfAction(RequestStack $requestStack, TemplatesService $ts, InvoiceService $is, EInvoiceExportService $einvoice, EInvoiceReadinessService $readinessService, Invoice $invoice, Template $template): Response
    {
        // save id, after page reload template will be preselected in dropdown
        $requestStack->getSession()->set('invoice-template-id', $template->getId());
        // The link carries the template chosen in the settings; one bound to the invoice's payment
        // means takes precedence.
        $template = $ts->resolveInvoiceTemplate($invoice, $template);
        if (!$template instanceof Template) {
            $this->addFlash('warning', 'invoice.template.none_found');

            return $this->redirect($this->generateUrl('invoices.overview'));
        }

        // Default export is the hybrid PDF with embedded e-invoice XML; plain PDF is the fallback
        // when mandatory fields are missing or the merge fails.
        $pdfOutput = null;
        $filenameBase = null;
        $readiness = $readinessService->check($invoice);
        if ($readiness->ready) {
            try {
                $pdfOutput = $is->generateInvoicePdfXml($ts, $einvoice, $invoice, $template, $readinessService->resolveSettingsFor($invoice));
                $filenameBase = $is->buildInvoiceExportFilename($invoice, true);
            } catch (\Throwable $e) {
                $this->addFlash('warning', 'invoice.einvoice.export.fallback');
                $pdfOutput = null;
            }
        }

        if (null === $pdfOutput) {
            try {
                $templateOutput = $ts->renderTemplate($template->getId(), $invoice->getId());
            } catch (\InvalidArgumentException $e) {
                $this->addFlash('warning', $e->getMessage());

                return $this->redirect($this->generateUrl('invoices.overview'));
            }
            $filenameBase = $is->buildInvoiceExportFilename($invoice);
            $pdfOutput = $ts->getPDFOutput($templateOutput, $filenameBase, $template);
        }

        $response = new Response($pdfOutput);
        $response->headers->set('Content-Type', 'application/pdf');
        $disposition = HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            $filenameBase.'.pdf'
        );
        $response->headers->set('Content-Disposition', $disposition);

        return $response;
    }

    #[Route('/{id}/export/einvoice', name: 'invoices.export.xrechnung', methods: ['GET'])]
    public function exportToXRechnung(ManagerRegistry $doctrine, InvoiceService $is, EInvoiceExportService $einvoice, EInvoiceReadinessService $readinessService, Invoice $invoice): Response
    {
        $invoiceSettings = $readinessService->resolveSettingsFor($invoice);
        if (!$invoiceSettings instanceof InvoiceSettingsData) {
            $this->addFlash('danger', 'invoice.settings.active.error');

            return $this->redirect($this->generateUrl('invoices.overview'));
        }
        $xml = '';
        try {
            $xml = $einvoice->generateInvoiceData($invoice, $invoiceSettings);
        } catch (EInvoiceValidationException $e) {
            // Details are shown in the invoice detail readiness panel and the list tooltip.
            $this->addFlash('warning', 'invoice.einvoice.status.missing');

            return $this->redirect($this->generateUrl('invoices.overview'));
        }

        $filenameBase = $is->buildInvoiceExportFilename($invoice, true);
        $response = new Response($xml);
        $response->headers->set('Content-Type', 'text/xml');

        $disposition = HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            $filenameBase.'.xml'
        );
        $response->headers->set('Content-Disposition', $disposition);

        return $response;
    }

    #[Route('/settings', name: 'invoices.settings.get', methods: ['GET'])]
    public function getSettings(ManagerRegistry $doctrine, Request $request, RequestStack $requestStack, TemplatesService $ts): Response
    {
        $settings = $doctrine->getRepository(InvoiceSettingsData::class)->findBy([], ['isActive' => 'DESC']);
        $forms = [];
        $editSettingId = 0;
        foreach ($settings as $setting) {
            $form = $this->createForm(InvoiceSettingsType::class, $setting, [
                'action' => $this->generateUrl('invoices.settings.edit', ['id' => $setting->getId()]),
            ]);

            // here we handel the edit request which is forwarded to this route when clicking on save in the modal
            $parentRequest = $requestStack->getParentRequest();
            if ($parentRequest instanceof Request) {
                $routeParameters = $parentRequest->attributes->get('_route_params');
                if (null !== $routeParameters && isset($routeParameters['id']) && $routeParameters['id'] == $setting->getId()) {
                    $form->handleRequest($parentRequest);
                    $editSettingId = $setting->getId();
                }
            }
            $forms[] = $form->createView();
        }
        $em = $doctrine->getManager();
        $templates = $em->getRepository(Template::class)->loadByTypeName(['TEMPLATE_INVOICE_PDF']);

        $templateId = $ts->getTemplateId($doctrine, $requestStack, 'TEMPLATE_INVOICE_PDF', 'invoice-template-id');

        // getSettings is a sub-request (forwarded) only after a create/edit/delete of a setting;
        // in that case keep the user on the e-invoice tab instead of the default template tab.
        // The setup checklist opens that tab directly.
        $activeTab = $requestStack->getParentRequest() instanceof Request || 'einvoice' === $request->query->getString('tab') ? 'einvoice' : 'template';

        return $this->render('Invoices/invoice_form_settings.html.twig', [
            'settings' => $settings,
            'forms' => $forms,
            'templates' => $templates,
            'templateId' => $templateId,
            'editSettingId' => $editSettingId,
            'activeTab' => $activeTab,
            // Branches without their own record fall back to the default one; if none is
            // marked as default, they end up with no issuer data at all.
            'hasDefaultSetting' => null !== $doctrine->getRepository(InvoiceSettingsData::class)->findOneBy(['isActive' => true]),
        ]);
    }

    #[Route('/settings/new', name: 'invoices.settings.new', methods: ['GET', 'POST'])]
    public function newSettings(ManagerRegistry $doctrine, Request $request): Response
    {
        $setting = new InvoiceSettingsData();
        $form = $this->createForm(InvoiceSettingsType::class, $setting, [
            'action' => $this->generateUrl('invoices.settings.new'),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($setting->isActive()) {
                $doctrine->getRepository(InvoiceSettingsData::class)->setAllInactive();
            }
            $doctrine->getManager()->persist($setting);
            $doctrine->getManager()->flush();

            // add success message
            $this->addFlash('success', 'invoice.settings.flash.create.success');

            return $this->forward('App\Controller\InvoiceServiceController::getSettings');
        }

        return $this->render('Invoices/invoice_form_settings_new.html.twig', [
            'setting' => $setting,
            'form' => $form->createView(),
            'editSettingId' => 0,
        ]);
    }

    #[Route('/settings/{id}/edit', name: 'invoices.settings.edit', methods: ['POST'])]
    public function editSettings(ManagerRegistry $doctrine, Request $request, InvoiceSettingsData $setting): Response
    {
        $form = $this->createForm(InvoiceSettingsType::class, $setting, [
            'action' => $this->generateUrl('invoices.settings.edit', ['id' => $setting->getId()]),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($setting->isActive()) {
                $doctrine->getRepository(InvoiceSettingsData::class)->setAllInactive($setting->getId());
            }
            $doctrine->getManager()->flush();

            // add success message
            $this->addFlash('success', 'invoice.settings.flash.edit.success');
        }

        return $this->forward('App\Controller\InvoiceServiceController::getSettings');
    }

    #[Route('/settings/{id}/delete', name: 'invoices.settings.delete', methods: ['DELETE'])]
    public function delete(ManagerRegistry $doctrine, Request $request, InvoiceSettingsData $setting): Response
    {
        if ($this->isCsrfTokenValid('delete'.$setting->getId(), $request->request->get('_token'))) {
            $entityManager = $doctrine->getManager();
            $entityManager->remove($setting);
            $entityManager->flush();
            $this->addFlash('success', 'invoice.settings.flash.delete.success');
        }

        return $this->forward('App\Controller\InvoiceServiceController::getSettings');
    }

    /**
     * Will be called when clicking on the delete button in the show/edit modal.
     *
     * @return Response
     */
    #[Route('/invoice/delete', name: 'invoices.dodelete.invoice', methods: ['DELETE'])]
    public function deleteInvoiceAction(CSRFProtectionService $csrf, AuthorizationCheckerInterface $authChecker, InvoiceService $is, Request $request)
    {
        if ($authChecker->isGranted('ROLE_ADMIN')) {
            if ($csrf->validateCSRFToken($request, true)) {
                $delete = $is->deleteInvoice($request->request->get('id'));

                if ($delete) {
                    $this->addFlash('success', 'invoice.flash.delete.success');
                } else {
                    $this->addFlash('warning', 'invoice.flash.delete.not.possible');
                }
            }
        }

        return new Response('', Response::HTTP_NO_CONTENT);
    }
}
