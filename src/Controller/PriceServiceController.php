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
use App\Entity\Price;
use App\Entity\RoomCategory;
use App\Entity\TaxRate;
use App\Repository\ReservationOriginRepository;
use App\Service\BookingJournal\AccountingSettingsService;
use App\Service\CSRFProtectionService;
use App\Service\PriceService;
use App\Service\Pricing\PricePromiseService;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/settings/prices')]
class PriceServiceController extends AbstractController
{
    /**
     * @return Response
     */
    #[Route('/', name: 'prices.overview', methods: ['GET'])]
    public function indexAction(ManagerRegistry $doctrine, PriceService $ps)
    {
        $em = $doctrine->getManager();
        $prices = $em->getRepository(Price::class)->findAllOrdered();

        return $this->render('Prices/index.html.twig', [
            'priceGroups' => $ps->groupByRoomCategories($prices),
        ]);
    }

    /**
     * @param int|string $id Route ID, including numeric strings
     *
     * @return Response
     */
    #[Route('/{id}/get', name: 'prices.get.price', methods: ['GET'], defaults: ['id' => '0'])]
    public function getPriceAction(ManagerRegistry $doctrine, CSRFProtectionService $csrf, AccountingSettingsService $accountingSettings, ReservationOriginRepository $originRepository, $id)
    {
        $em = $doctrine->getManager();
        $price = $em->getRepository(Price::class)->find($id);

        $origins = $originRepository->findAll();
        $categories = $em->getRepository(RoomCategory::class)->findAll();
        $preset = $accountingSettings->getActivePreset();
        $taxRates = $em->getRepository(TaxRate::class)->findAllOrdered($preset);
        $accounts = $em->getRepository(AccountingAccount::class)->findRevenueOverrideCandidates($preset);

        $originIds = [];
        // extract ids for twig template
        foreach ($price->getReservationOrigins() as $origin) {
            $originIds[] = $origin->getId();
        }

        return $this->render('Prices/price_form_edit.html.twig', [
            'price' => $price,
            'token' => $csrf->getCSRFTokenForForm(),
            'origins' => $origins,
            'originPricesIds' => $originIds,
            'categories' => $categories,
            'taxRates' => $taxRates,
            'accounts' => $accounts,
            'otaFeesEnabled' => $originRepository->hasOtaFees(),
        ]);
    }

    /**
     * @return Response
     */
    #[Route('/new', name: 'prices.new.price', methods: ['GET'])]
    public function newPriceAction(ManagerRegistry $doctrine, CSRFProtectionService $csrf, AccountingSettingsService $accountingSettings, ReservationOriginRepository $originRepository, PriceService $ps, Request $request)
    {
        $em = $doctrine->getManager();

        $origins = $originRepository->findAll();
        $categories = $em->getRepository(RoomCategory::class)->findAll();
        $preset = $accountingSettings->getActivePreset();
        $taxRates = $em->getRepository(TaxRate::class)->findAllOrdered($preset);
        $accounts = $em->getRepository(AccountingAccount::class)->findRevenueOverrideCandidates($preset);

        $originIds = [];
        // extract ids for twig template, all origins will be preselected
        foreach ($origins as $origin) {
            $originIds[] = $origin->getId();
        }

        // ?room=1: the setup checklist asks for the price of a room
        $price = $request->query->getBoolean('room') ? $ps->draftRoomPrice() : new Price();
        $price->setId('new');

        return $this->render('Prices/price_form_create.html.twig', [
            'price' => $price,
            'token' => $csrf->getCSRFTokenForForm(),
            'origins' => $origins,
            'originPricesIds' => $originIds,
            'categories' => $categories,
            'taxRates' => $taxRates,
            'accounts' => $accounts,
            'otaFeesEnabled' => $originRepository->hasOtaFees(),
        ]);
    }

    /**
     * @return Response
     */
    #[Route('/create', name: 'prices.create.price', methods: ['POST'])]
    public function createPriceAction(ManagerRegistry $doctrine, CSRFProtectionService $csrf, PriceService $ps, PricePromiseService $pricePromises, Request $request)
    {
        $error = false;
        $conflicts = [];
        if ($csrf->validateCSRFToken($request)) {
            // Open bookings without a promise are promised today's price before the list changes.
            $pricePromises->promiseOpenReservations();
            $price = $ps->getPriceFromForm($request, 'new');

            // check for mandatory fields
            // apartment prices must name at least one room category, misc prices without one apply to all
            // Zero amounts and a 0% VAT rate are valid.
            if (0 == strlen($price->getDescription()) || 0 == strlen($price->getPrice())
                || 0 == count($price->getReservationOrigins())
                || (2 == $price->getType() && $price->getRoomCategories()->isEmpty())) {
                $error = true;
                $this->addFlash('warning', 'flash.mandatory');
            } else {
                $componentErrors = $ps->validate($price);
                if (!empty($componentErrors)) {
                    $error = true;
                    foreach ($componentErrors as $key) {
                        $this->addFlash('warning', $key);
                    }
                } else {
                    $conflicts = $ps->findConflictingPrices($price);

                    // complain conflicts only when current price is marked as acitve
                    if (!$price->getActive() || 0 === count($conflicts)) {
                        $em = $doctrine->getManager();
                        $em->persist($price);
                        $em->flush();
                        // add succes message
                        $this->addFlash('success', 'price.flash.create.success');
                    } else {
                        $error = true;
                        $this->addFlash('warning', 'price.flash.create.conflict');
                    }
                }
            }
        }

        return $this->render('Prices/feedback.html.twig', [
            'error' => $error,
            'conflicts' => $conflicts,
        ]);
    }

    /**
     * @param int|string $id Route ID, including numeric strings
     *
     * @return Response
     */
    #[Route('/{id}/edit', name: 'prices.edit.price', methods: ['POST'], defaults: ['id' => '0'])]
    public function editPriceAction(ManagerRegistry $doctrine, CSRFProtectionService $csrf, PriceService $ps, PricePromiseService $pricePromises, Request $request, $id)
    {
        $error = false;
        $conflicts = [];
        if ($csrf->validateCSRFToken($request)) {
            // Must run before the form is applied: the price row is changed in memory right away.
            $pricePromises->promiseOpenReservations();
            $price = $ps->getPriceFromForm($request, $id);
            $em = $doctrine->getManager();

            // check for mandatory fields
            // apartment prices must name at least one room category, misc prices without one apply to all
            // Zero amounts and a 0% VAT rate are valid.
            if (0 == strlen($price->getDescription()) || 0 == strlen($price->getPrice())
                || 0 == count($price->getReservationOrigins())
                || (2 == $price->getType() && $price->getRoomCategories()->isEmpty())) {
                $error = true;
                $this->addFlash('warning', 'flash.mandatory');
                // stop auto commit of doctrine with invalid field values
                $em->clear();
            } else {
                $componentErrors = $ps->validate($price);
                if (!empty($componentErrors)) {
                    $error = true;
                    foreach ($componentErrors as $key) {
                        $this->addFlash('warning', $key);
                    }
                    $em->clear();
                } else {
                    $conflicts = $ps->findConflictingPrices($price);
                    // during edit we need to remove the current item from the list
                    $conflicts->removeElement($price);

                    // complain conflicts only when current price is marked as acitve
                    if (!$price->getActive() || 0 === count($conflicts)) {
                        $em->persist($price);
                        $em->flush();

                        // add succes message
                        $this->addFlash('success', 'price.flash.edit.success');
                    } else {
                        $error = true;
                        $this->addFlash('warning', 'price.flash.create.conflict');
                        // stop auto commit of doctrine with invalid field values
                        $em->clear();
                    }
                }
            }
        }

        return $this->render('Prices/feedback.html.twig', [
            'error' => $error,
            'conflicts' => $conflicts,
        ]);
    }

    /**
     * @return Response
     */
    /**
     * Switches a price on or off from the list. Like saving the form, open reservations are
     * promised their prices first, and a price is only switched on while no other active price
     * conflicts with it. Answers a list's fetch with 204, or 409 with a flash message to show.
     */
    #[Route('/{id}/toggle', name: 'prices.toggle.price', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function togglePriceAction(PriceService $ps, PricePromiseService $pricePromises, ManagerRegistry $doctrine, Request $request, int $id): Response
    {
        $price = $doctrine->getRepository(Price::class)->find($id);
        if (!$price instanceof Price) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('price-toggle-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $activate = !$price->getActive();
        if ($activate) {
            $conflicts = $ps->findConflictingPrices($price);
            $conflicts->removeElement($price);
            if (count($conflicts) > 0) {
                $this->addFlash('warning', 'price.flash.create.conflict');

                return $request->isXmlHttpRequest()
                    ? new Response(status: Response::HTTP_CONFLICT)
                    : $this->redirectToRoute('prices.overview');
            }
        }

        $pricePromises->promiseOpenReservations();
        $price->setActive($activate);
        $doctrine->getManager()->flush();

        return $request->isXmlHttpRequest()
            ? new Response(status: Response::HTTP_NO_CONTENT)
            : $this->redirectToRoute('prices.overview');
    }

    #[Route('/{id}/delete', name: 'prices.delete.price', methods: ['DELETE'])]
    public function deletePriceAction(CSRFProtectionService $csrf, PriceService $ps, PricePromiseService $pricePromises, ManagerRegistry $doctrine, TranslatorInterface $translator, Request $request, Price $entry): Response
    {
        if ($this->isCsrfTokenValid('delete'.$entry->getId(), $request->request->get('_token'))) {
            $pricePromises->promiseOpenReservations();
            // Deleting would also drop it from bookings that were promised this price (booked
            // extras cascade away), also from invoiced ones whose invoice may still be canceled
            // and issued anew. So a price still in use is only switched off.
            $inUse = $pricePromises->countPromisesUsing((int) $entry->getId());
            if ($inUse > 0) {
                $entry->setActive(false);
                $doctrine->getManager()->flush();
                $this->addFlash('warning', $translator->trans('price.flash.delete.deactivated_in_use', ['%count%' => $inUse]));
            } else {
                $ps->deletePrice($entry);
                $this->addFlash('success', 'price.flash.delete.success');
            }
        } else {
            $this->addFlash('warning', 'flash.invalidtoken');
        }

        return new Response('', Response::HTTP_NO_CONTENT);
    }
}
