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

use App\Dto\OriginFee;
use App\Dto\PriceBreakdown;
use App\Dto\Pricing\GuestAdjustment;
use App\Dto\Pricing\NightRate;
use App\Dto\Pricing\PricePromise;
use App\Dto\TouristTaxBreakdown;
use App\Entity\Customer;
use App\Entity\CustomerAddresses;
use App\Entity\Enum\InvoiceStatus;
use App\Entity\Enum\ModifierType;
use App\Entity\Enum\TaxCalculationMode;
use App\Entity\Invoice;
use App\Entity\InvoiceAppartment;
use App\Entity\InvoicePosition;
use App\Entity\InvoiceSettingsData;
use App\Entity\Price;
use App\Entity\Reservation;
use App\Entity\Subsidiary;
use App\Entity\Template;
use App\Exception\InvoiceReservationSelectionException;
use App\Service\EInvoice\EInvoiceExportService;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\EntityManagerInterface;
use horstoeko\zugferd\ZugferdDocumentPdfMerger;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @phpstan-import-type VatTotals from InvoiceSumCalculator
 * @phpstan-type MiscPriceAggregate array{price: Price, amount: int, reservationId: int|string|null, unit: string|null, includesVat: bool|null}
 */
class InvoiceService
{
    /**
     * Session key holding the number this service last suggested. Comparing against it is
     * how {@see prepareInCreationInvoice()} tells an untouched suggestion — which may be
     * regenerated — from a number the user typed, which must never be overwritten.
     */
    public const SESSION_SUGGESTED_NUMBER = 'newInvoiceSuggestedNumber';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PriceService $ps,
        private readonly TranslatorInterface $translator,
        private readonly AppSettingsService $appSettingsService,
        private readonly InvoiceSumCalculator $sums,
        private readonly OriginFeeCalculator $originFees,
        private readonly ?TouristTaxService $touristTaxService = null,
        private readonly ?InvoiceNumberGenerator $numberGenerator = null,
    ) {
    }

    /**
     * Calculates the sums and vats for an invoice.
     *
     * The arithmetic itself lives in InvoiceSumCalculator; this stays as the
     * way every existing caller reaches it.
     *
     * @param Collection<int, InvoiceAppartment> $apps            The invoice positions for apartment prices
     * @param Collection<int, InvoicePosition>   $poss            The invoice positions for miscellaneous prices
     * @param array<array-key, mixed>            $vats            Overwritten with the VAT totals; previous contents are discarded
     * @param float                             $brutto          Returns the total price including vat
     * @param float                             $netto           Returns the VAT total
     * @param float                             $appartmentTotal Returns the total sum for all apartment prices
     * @param float                             $miscTotal       Returns the total price for all miscellaneous prices
     *
     * @param-out VatTotals $vats
     */
    public function calculateSums(Collection $apps, Collection $poss, array &$vats, float &$brutto, float &$netto, float &$appartmentTotal, float &$miscTotal): void
    {
        $this->sums->calculate($apps, $poss, $vats, $brutto, $netto, $appartmentTotal, $miscTotal);
    }

    /**
     * Loops through all Periods and removes dublicate (same) entries.
     *
     * @param Invoice $invoice
     *
     * @return list<array{startDate: \DateTimeImmutable, endDate: \DateTimeImmutable}>
     */
    public function getUniqueReservationPeriods($invoice)
    {
        $arr = [];
        $i = 0;
        foreach ($invoice->getAppartments() as $appartment) {
            $found = false;
            foreach ($arr as $periods) {
                if ($periods['startDate'] == $appartment->getStartDate() && $periods['endDate'] == $appartment->getEndDate()) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $arr[$i]['startDate'] = $appartment->getStartDate();
                $arr[$i]['endDate'] = $appartment->getEndDate();
                ++$i;
            }
        }

        return $arr;
    }

    /**
     * Loops through all Appartments and removes dublicate (same) entries (by number).
     *
     * @param Invoice $invoice
     *
     * @return list<array{number: int|string|null}>
     */
    public function getUniqueAppartmentsNumber($invoice)
    {
        $arr = [];
        foreach ($invoice->getAppartments() as $appartment) {
            $found = false;
            foreach ($arr as $numbers) {
                if ($numbers['number'] == $appartment->getNumber()) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $arr[]['number'] = $appartment->getNumber();
            }
        }

        return $arr;
    }

    /**
     * Deletes an invoice and its positions, detaching it from its reservations.
     *
     * The request value is forwarded unchanged to Doctrine; lookup errors are not handled here.
     *
     * @param scalar|null $id Raw identifier from the delete request
     *
     * @return bool
     */
    public function deleteInvoice($id)
    {
        $invoice = $this->em->getRepository(Invoice::class)->find($id);

        if ($invoice instanceof Invoice) {
            $reservations = $invoice->getReservations();
            foreach ($reservations as $reservation) {
                $reservation->removeInvoice($invoice);
                $this->em->persist($reservation);
            }
            $positions = $invoice->getPositions();
            foreach ($positions as $position) {
                $this->em->remove($position);
            }
            $appartments = $invoice->getAppartments();
            foreach ($appartments as $appartment) {
                $this->em->remove($appartment);
            }
            $this->em->persist($invoice);

            $this->em->remove($invoice);
            $this->em->flush();

            return true;
        }

        return false;
    }

    /**
     * Build all invoice variables required by template rendering.
     *
     * @return array{
     *     invoice: Invoice,
     *     vats: VatTotals,
     *     brutto: float,
     *     netto: float,
     *     bruttoFormated: string,
     *     nettoFormated: string,
     *     periods: list<array{startDate: \DateTimeImmutable, endDate: \DateTimeImmutable}>,
     *     numbers: list<array{number: int|string|null}>,
     *     appartmentTotal: string,
     *     miscTotal: string,
     *     paymentDueDate: \DateTimeImmutable|null,
     *     originName: string|null,
     *     originCommission: float|null,
     *     originCommissionFormated: string,
     *     originPaymentFee: float|null,
     *     originPaymentFeeFormated: string
     * }
     */
    public function buildTemplateRenderParams(Template $template, Invoice $invoice): array
    {
        $vatSums = [];
        $brutto = 0;
        $netto = 0;
        $appartmantTotal = 0;
        $miscTotal = 0;
        // calculate needed values for template
        $this->calculateSums(
            $invoice->getAppartments(),
            $invoice->getPositions(),
            $vatSums,
            $brutto,
            $netto,
            $appartmantTotal,
            $miscTotal
        );

        $periods = $this->getUniqueReservationPeriods($invoice);
        $appartmentNumbers = $this->getUniqueAppartmentsNumber($invoice);

        $originFees = $this->originFees->calculate($invoice);

        $params = [
            'invoice' => $invoice,
            'vats' => $vatSums,
            'brutto' => $brutto,
            'netto' => $netto,
            'bruttoFormated' => number_format($brutto, 2, ',', '.'),
            'nettoFormated' => number_format($brutto - $netto, 2, ',', '.'),
            'periods' => $periods,
            'numbers' => $appartmentNumbers,
            'appartmentTotal' => number_format($appartmantTotal, 2, ',', '.'),
            'miscTotal' => number_format($miscTotal, 2, ',', '.'),
            // Stored on the invoice when it is created; null when the issuer states no period.
            'paymentDueDate' => $invoice->getPaymentDueDate(),
            // The portal's commission and payment fee for a booking through the
            // reservation's origin, worked out by OriginFeeCalculator - the same
            // one the deduction is booked from, so the guest is shown what the
            // journal records. Amounts are zero (not null) when no origin
            // applies, and originName is null then. A total, if wanted, is
            // originCommission + originPaymentFee - left to the template rather
            // than provided.
            //
            // Null where the invoice does not yield one figure: reservations
            // taken at different rates, or stays settled partly through the
            // portal and partly with the house. The journal refuses such an
            // invoice too (see CreatePercentageEntryAction), and the two must
            // not disagree - printing the first reservation's rate across the
            // whole invoice would state a figure nobody can stand behind. The
            // portal is still named, so a template can say what it cannot say -
            // which is also why a template printing an amount has to guard on
            // the amount itself, not on originName.
            'originName' => $originFees->originName,
            'originCommission' => $this->settledAmount($originFees->commission),
            'originCommissionFormated' => $this->settledAmountFormatted($originFees->commission),
            'originPaymentFee' => $this->settledAmount($originFees->paymentFee),
            'originPaymentFeeFormated' => $this->settledAmountFormatted($originFees->paymentFee),
        ];

        return $params;
    }

    public function generateInvoicePdfXml(TemplatesService $ts, EInvoiceExportService $einvoice, Invoice $invoice, Template $template, InvoiceSettingsData $invoiceSettings): string
    {
        $templateOutput = $ts->renderTemplate($template->getId(), $invoice->getId());
        $pdfOutput = $ts->getPDFOutput($templateOutput, $this->buildInvoiceExportFilename($invoice, true), $template);
        $xml = $einvoice->generateInvoiceData($invoice, $invoiceSettings);

        return new ZugferdDocumentPdfMerger($xml, $pdfOutput)
            ->generateDocument()
            ->downloadString();
    }

    /**
     * Prepares the invoice held in the session during creation: defaults the date to today,
     * assigns the branch derived from the selected reservations and fills in the next free
     * number of that branch's range. A number the user has already typed is never overwritten.
     *
     * Falls back to incrementing the most recent invoice number when no range is configured,
     * so installations that never set a pattern keep behaving exactly as before.
     *
     * Re-runs on every render of the positions screen, so going back and swapping to a
     * reservation of another branch moves the number into that branch's range. A number the
     * user edited by hand is recognised by differing from the last suggestion and is kept.
     *
     * @param list<Reservation> $reservations
     */
    public function prepareInCreationInvoice(Invoice $invoice, array $reservations, RequestStack $requestStack): void
    {
        // Date first — the number range renders year and month from it. Passing null keeps
        // this call to the date default; the number is resolved below.
        $this->ensureInvoiceCreationMeta($invoice, null);
        $invoice->setSubsidiary($this->resolveSubsidiary($reservations));

        $session = $requestStack->getSession();
        $current = trim((string) $invoice->getNumber());
        $lastSuggestion = (string) $session->get(self::SESSION_SUGGESTED_NUMBER, '');

        // Anything the user typed themselves wins and is never regenerated.
        if ('' !== $current && $current !== $lastSuggestion) {
            return;
        }

        $suggestion = $this->numberGenerator?->generateNext($invoice->getSubsidiary(), $invoice->getDate());
        if (null === $suggestion) {
            // No range configured: keep incrementing the most recent number as before.
            $suggestion = $this->determineNextInvoiceNumber(
                $this->em->getRepository(Invoice::class)->getLastInvoiceId()
            );
        }

        if (null !== $suggestion) {
            $invoice->setNumber($suggestion);
            $session->set(self::SESSION_SUGGESTED_NUMBER, $suggestion);
        }
    }

    /**
     * Branch the given reservations belong to, via Reservation -> Appartment -> Subsidiary.
     *
     * Returns null when there are no reservations, when none of them carries a room, or when
     * they span more than one branch. In all three cases the caller falls back to the global
     * number range and the global issuer settings — a cross-branch invoice is a legitimate
     * operation and must not be blocked.
     *
     * @param list<Reservation> $reservations
     */
    public function resolveSubsidiary(array $reservations): ?Subsidiary
    {
        $found = null;

        foreach ($reservations as $reservation) {
            $subsidiary = $reservation?->getAppartment()?->getObject();
            if (!$subsidiary instanceof Subsidiary) {
                continue;
            }

            if (null === $found) {
                $found = $subsidiary;
                continue;
            }

            if ($found->getId() !== $subsidiary->getId()) {
                return null;
            }
        }

        return $found;
    }

    /**
     * Ensures the in-creation invoice always carries a date (default today) and a suggested number,
     * so no separate submit is needed and the e-invoice readiness reflects the real values.
     */
    public function ensureInvoiceCreationMeta(Invoice $invoice, ?string $lastInvoiceNumber): void
    {
        // Invoice::getDate() is typed non-nullable and throws when the date is unset.
        try {
            $invoice->getDate();
        } catch (\TypeError) {
            $invoice->setDate(new \DateTime());
        }

        if (empty($invoice->getNumber())) {
            $next = $this->determineNextInvoiceNumber($lastInvoiceNumber);
            if (null !== $next) {
                $invoice->setNumber($next);
            }
        }
    }

    /**
     * Suggests the next invoice number by incrementing the trailing digit group of the last one,
     * keeping zero-padding and any prefix (e.g. 'RE-0726-0004' -> 'RE-0726-0005').
     * Returns null when no suggestion is possible (no trailing digits).
     */
    public function determineNextInvoiceNumber(?string $lastInvoiceNumber): ?string
    {
        if (null === $lastInvoiceNumber || '' === trim($lastInvoiceNumber)) {
            return null;
        }

        if (1 !== preg_match('/^(.*?)(\d+)$/', trim($lastInvoiceNumber), $match)) {
            return null;
        }

        $next = str_pad((string) ((int) $match[2] + 1), strlen($match[2]), '0', STR_PAD_LEFT);

        return $match[1].$next;
    }

    /**
     * Builds a sanitized invoice export filename (without extension) from the configured pattern.
     */
    public function buildInvoiceExportFilename(Invoice $invoice, bool $appendEinvoiceSuffix = false): string
    {
        $fileNamePattern = $this->appSettingsService->getSettings()->getInvoiceFilenamePattern();
        $pattern = trim($fileNamePattern);
        if ('' === $pattern) {
            $pattern = $this->translator->trans('invoice.number.short').'-<number>';
        }

        $statusLabel = '';
        $statusEnum = InvoiceStatus::fromStatus($invoice->getStatus());
        if (null !== $statusEnum) {
            $statusLabel = $this->translator->trans($statusEnum->labelKey());
        }

        $paymentLabel = '';
        $paymentMeans = $invoice->getPaymentMeans();
        if (null !== $paymentMeans) {
            $paymentLabel = $this->translator->trans($paymentMeans->name);
        }

        $replacements = [
            'company' => (string) $invoice->getCompany(),
            'lastname' => (string) $invoice->getLastname(),
            'firstname' => (string) $invoice->getFirstname(),
            'status' => $statusLabel,
            'payment' => $paymentLabel,
            'paymentmeans' => $paymentLabel,
            'payment_means' => $paymentLabel,
            'number' => (string) $invoice->getNumber(),
            'date' => $invoice->getDate()->format('Y-m-d'),
        ];

        $filename = preg_replace_callback('/<([a-zA-Z_|]+)>/', static function (array $matches) use ($replacements): string {
            $keys = array_filter(array_map('trim', explode('|', strtolower($matches[1]))));
            foreach ($keys as $key) {
                $value = $replacements[$key] ?? '';
                if ('' !== trim((string) $value)) {
                    return (string) $value;
                }
            }

            return '';
        }, $pattern);

        if ($appendEinvoiceSuffix) {
            $filename .= '_einvoice';
        }

        return $this->sanitizeFilename($filename);
    }

    /**
     * Converts a raw filename to a safe ASCII-only filename.
     */
    public function sanitizeFilename(string $value): string
    {
        $value = $this->replaceGermanUmlauts($value);
        $value = transliterator_transliterate('Any-Latin; Latin-ASCII', $value);
        $value = preg_replace('/\s+/', '_', $value);
        $value = preg_replace('/[^A-Za-z0-9._-]/', '', $value);
        $value = preg_replace('/_+/', '_', $value);
        $value = preg_replace('/-+/', '-', $value);
        $value = trim($value, '._-');

        return '' !== $value ? $value : 'invoice';
    }

    /**
     * Replaces German umlauts and Eszett with ASCII equivalents.
     */
    private function replaceGermanUmlauts(string $value): string
    {
        return strtr($value, [
            'ä' => 'ae',
            'ö' => 'oe',
            'ü' => 'ue',
            'Ä' => 'Ae',
            'Ö' => 'Oe',
            'Ü' => 'Ue',
            'ß' => 'ss',
        ]);
    }

    /**
     * Both reservation dialogs can open alongside an invoice draft in another tab.
     * Keep all preview positions local so the draft retains its own lines.
     *
     * @param array<Reservation> $reservations
     *
     * @return array{
     *     positionsApartment: list<InvoiceAppartment>, positionsMiscellaneous: list<InvoicePosition>,
     *     vats: VatTotals, brutto: float, netto: float, apartmentTotal: float, miscTotal: float
     * }
     */
    public function buildReservationPricePreview(array $reservations): array
    {
        $positionsApartment = [];
        foreach ($reservations as $reservation) {
            array_push($positionsApartment, ...$this->buildAppartmentPositions($reservation));
        }
        $positionsMiscellaneous = [
            ...$this->buildMiscPositions($reservations, useExistingPrices: true),
            ...$this->buildTouristTaxPositions($reservations),
            ...$this->buildApartmentModifierPositions($reservations),
        ];

        $vats = [];
        $brutto = $netto = $apartmentTotal = $miscTotal = 0.0;
        $this->calculateSums(
            new ArrayCollection($positionsApartment),
            new ArrayCollection($positionsMiscellaneous),
            $vats,
            $brutto,
            $netto,
            $apartmentTotal,
            $miscTotal
        );

        return [
            'positionsApartment' => $positionsApartment,
            'positionsMiscellaneous' => $positionsMiscellaneous,
            'vats' => $vats,
            'brutto' => $brutto,
            'netto' => $netto,
            'apartmentTotal' => $apartmentTotal,
            'miscTotal' => $miscTotal,
        ];
    }

    /**
     * Retrieves valid prices for each day of stay and prefills the apartment position for the reservation
     * each day has exactly one valid price category.
     */
    public function prefillAppartmentPositions(Reservation $reservation, RequestStack $requestStack): void
    {
        foreach ($this->buildAppartmentPositions($reservation) as $position) {
            $this->saveNewAppartmentPosition($position, $requestStack);
        }

        // Modifier delta lines (per non-adult category surcharges/discounts)
        // belong to apartment pricing — but technically they are
        // InvoicePosition entities, so they share the misc session collection
        // (templates split them out via positionGroup="apartment_modifier").
        foreach ($this->buildApartmentModifierPositions([$reservation]) as $modPosition) {
            $this->saveNewMiscPosition($modPosition, $requestStack);
        }
    }

    /**
     * Build apartment invoice positions for a reservation without session dependency.
     *
     * @return list<InvoiceAppartment>
     */
    public function buildAppartmentPositions(Reservation $reservation): array
    {
        // Promised nights carry their own unit price, so a position ends wherever
        // the price row or the billed unit price changes.
        $rates = $this->ps->getNightRates($reservation);
        $days = $this->getDateDiff($reservation->getStartDate(), $reservation->getEndDate());

        $positions = [];
        $curDate = $reservation->getStartDate();
        $lastRate = $rates[0] ?? null;
        $start = $reservation->getStartDate();

        for ($i = 0; $i <= $days; ++$i) {
            // here we need to ignore the price of the last day because it's not the valid price e.g. booked from 01.01 - 02.01 we need to use the price for 01.01.
            // thats why we apply the prevois price for the last loop
            if ($i < $days) {
                $rate = $rates[$i] ?? null;
            } else {
                $rate = $lastRate;
            }

            $curDate = $curDate->add(new \DateInterval('P'.(0 === $i ? 0 : 1).'D'));
            if (null !== $rate && null !== $lastRate && ($lastRate->positionKey() !== $rate->positionKey() || $i == $days)) {
                $positions[] = $this->makeAparmtentPosition($start, $curDate, $reservation, $lastRate);

                $start = $curDate;
            }
            $lastRate = $rate;
        }    // loop must run one more time to add the position for the last day of stay

        return $positions;
    }

    /**
     * Retrieves valid prices for each day of stay and prefills the miscellaneous position for the reservation
     * each day can have more than one active price category.
     *
     * @param array<Reservation> $reservations      Reservations; input keys are not used
     * @param bool               $useExistingPrices whether to use existing prices of the reservation or load prices based on price categories
     */
    public function prefillMiscPositionsWithReservations(array $reservations, RequestStack $requestStack, bool $useExistingPrices = false): void
    {
        $this->prefillMiscPositions($reservations, $requestStack, $useExistingPrices);
    }

    /**
     * Retrieves valid prices for each day of stay and prefills the miscellaneous position for the reservation
     * each day can have more than one active price category.
     *
     * @param array<int|string> $reservationIds    Reservation IDs; gaps in the keys are allowed
     * @param bool              $useExistingPrices whether to use existing prices of the reservation or load prices based on price categories
     */
    public function prefillMiscPositionsWithReservationIds(array $reservationIds, RequestStack $requestStack, bool $useExistingPrices = false): void
    {
        $reservations = [];
        foreach ($reservationIds as $resId) {
            $reservation = $this->em->getRepository(Reservation::class)->find($resId);
            if ($reservation instanceof Reservation) {
                $reservations[] = $reservation;
            }
        }
        $this->prefillMiscPositions($reservations, $requestStack, $useExistingPrices);
    }

    /**
     * Retrieves valid prices for each day of stay and prefills the miscellaneous position for the reservation
     * each day can have more than one active price category.
     *
     * @param array<Reservation> $reservations
     * @param bool $useExistingPrices whether to use existing prices of the reservation or load prices based on price categories
     */
    private function prefillMiscPositions(array $reservations, RequestStack $requestStack, bool $useExistingPrices = false): void
    {
        $tmpMiscArr = $this->computeMiscPriceAggregates($reservations, $useExistingPrices);
        $this->makeMiscPositions($tmpMiscArr, $requestStack);

        // Tourist-tax positions live in the same session collection but are
        // tagged with positionGroup="tourist_tax" so templates can render them
        // in a separate block. Apartment-modifier positions are seeded from
        // prefillAppartmentPositions instead — they belong to apartment
        // pricing, not to misc services.
        foreach ($this->buildTouristTaxPositions($reservations) as $touristTaxPosition) {
            $this->saveNewMiscPosition($touristTaxPosition, $requestStack);
        }
    }

    /**
     * Build miscellaneous invoice positions without writing to the session.
     *
     * @param array<Reservation> $reservations
     *
     * @return list<InvoicePosition>
     */
    public function buildMiscPositions(array $reservations, bool $useExistingPrices = false): array
    {
        $tmpMiscArr = $this->computeMiscPriceAggregates($reservations, $useExistingPrices);

        return $this->createMiscPositionsFromAggregates($tmpMiscArr);
    }

    /**
     * Build tourist-tax invoice positions for the given reservations. One
     * position per aggregated (TouristTax × GuestCategory × rate) breakdown, marked with
     * positionGroup="tourist_tax" so templates can render them in a separate
     * block. Returns an empty array when no TouristTaxService is configured
     * or no active tax matches.
     *
     * @param Reservation[] $reservations
     *
     * @return InvoicePosition[]
     */
    public function buildTouristTaxPositions(array $reservations): array
    {
        if (null === $this->touristTaxService) {
            return [];
        }

        $aggregates = [];
        foreach ($reservations as $reservation) {
            if (!$reservation instanceof Reservation) {
                continue;
            }
            foreach ($this->touristTaxService->calculateForReservation($reservation) as $row) {
                $key = $this->touristTaxAggregateKey($row);
                if (!isset($aggregates[$key])) {
                    $aggregates[$key] = $row;
                    continue;
                }
                $aggregates[$key] = $this->mergeTouristTaxBreakdowns($aggregates[$key], $row);
            }
        }

        $brokered = $this->touristTaxIsCollectedByPortal($reservations);

        return array_map(fn (TouristTaxBreakdown $row): InvoicePosition => $this->makeTouristTaxPosition($row, $brokered), array_values($aggregates));
    }

    /** The fee's amount, or null where the invoice does not state one. */
    private function settledAmount(OriginFee $fee): ?float
    {
        return $fee->isSettled() ? $fee->amount : null;
    }

    /** The same figure ready to print; an empty string where there is none. */
    private function settledAmountFormatted(OriginFee $fee): string
    {
        return $fee->isSettled() ? number_format($fee->amount, 2, ',', '.') : '';
    }

    /**
     * Whether the portal collects the tourist tax for these reservations, which
     * decides whether its payment fee is charged on it. Commission is not at
     * stake here: a separately billed tourist tax carries none either way.
     *
     * What the reservation recorded wins over what its origin says today, as
     * with the rates and the payment: an origin that starts collecting the tax
     * must not change how bookings taken before were settled. Where nothing was
     * recorded the origin answers, and a booking without an origin never says
     * a portal took anything.
     *
     * Every reservation has to agree. The positions are aggregated across
     * reservations and no longer know which one they came from, and a stay
     * whose tax the house collects must not be swept into a portal's payment
     * fee by a booking sharing the invoice with it.
     *
     * @param array<Reservation|null> $reservations
     */
    private function touristTaxIsCollectedByPortal(array $reservations): bool
    {
        $reservations = array_filter($reservations, static fn ($r): bool => $r instanceof Reservation);
        if ([] === $reservations) {
            return false;
        }

        foreach ($reservations as $reservation) {
            $collection = $reservation->getTouristTaxCollection()
                ?? $reservation->getReservationOrigin()?->getTouristTaxCollection();

            if (null === $collection || !$collection->isPortal()) {
                return false;
            }
        }

        return true;
    }

    private function touristTaxAggregateKey(TouristTaxBreakdown $row): string
    {
        return implode('|', [
            $row->calculationMode->value,
            $row->taxId,
            $row->categoryId,
            number_format($row->pricePerNight, 6, '.', ''),
            $row->nights,
            null === $row->percentageRate ? '' : number_format($row->percentageRate, 6, '.', ''),
            $this->entityKey($row->taxRate),
            $this->entityKey($row->revenueAccount),
            $row->includesVat ? '1' : '0',
            (string) $row->reportGroup,
        ]);
    }

    private function mergeTouristTaxBreakdowns(TouristTaxBreakdown $left, TouristTaxBreakdown $right): TouristTaxBreakdown
    {
        if (TaxCalculationMode::PER_NIGHT_FLAT === $left->calculationMode) {
            return new TouristTaxBreakdown(
                taxId: $left->taxId,
                taxName: $left->taxName,
                categoryId: $left->categoryId,
                categoryName: $left->categoryName,
                pricePerNight: $left->pricePerNight,
                nights: $left->nights,
                count: $left->count + $right->count,
                reportGroup: $left->reportGroup,
                taxRate: $left->taxRate,
                revenueAccount: $left->revenueAccount,
                includesVat: $left->includesVat,
                calculationMode: $left->calculationMode,
            );
        }

        return new TouristTaxBreakdown(
            taxId: $left->taxId,
            taxName: $left->taxName,
            categoryId: $left->categoryId,
            categoryName: $left->categoryName,
            pricePerNight: $left->pricePerNight,
            nights: $left->nights,
            count: 1,
            reportGroup: $left->reportGroup,
            taxRate: $left->taxRate,
            revenueAccount: $left->revenueAccount,
            includesVat: $left->includesVat,
            calculationMode: $left->calculationMode,
            percentageRate: $left->percentageRate,
            apartmentBase: null === $left->apartmentBase && null === $right->apartmentBase
                ? null
                : (float) ($left->apartmentBase ?? 0.0) + (float) ($right->apartmentBase ?? 0.0),
            precomputedTotal: $left->total() + $right->total(),
        );
    }

    private function entityKey(?object $entity): string
    {
        if (null === $entity) {
            return 'none';
        }
        if (method_exists($entity, 'getId') && null !== $entity->getId()) {
            return $entity::class.':'.$entity->getId();
        }

        return $entity::class.':object:'.spl_object_id($entity);
    }

    /**
     * Build apartment-rate modifier delta positions per non-adult category.
     * The base apartment line keeps billing the full persons × adult-rate; for
     * each per-night breakdown line that carries a modifier we emit one
     * aggregated InvoicePosition with the *delta* against the adult rate
     * (negative for discounts/free, positive for surcharges).
     *
     * Skips reservations / nights priced per flat-rate or per-room — those
     * have no per-person base rate against which a delta could meaningfully
     * be computed. A per-room night instead emits the surcharge for every
     * person beyond the ones its price includes, aggregated the same way: one
     * position for those paying the full surcharge and one per guest category
     * whose modifier changes it, at the surcharge that category pays.
     *
     * @param Reservation[] $reservations
     *
     * @return InvoicePosition[]
     */
    public function buildApartmentModifierPositions(array $reservations): array
    {
        $positions = [];
        foreach ($reservations as $reservation) {
            if (!$reservation instanceof Reservation) {
                continue;
            }

            // Aggregate per (modifierId, categoryId) across nights. Each entry
            // tracks: total nights, count (constant across nights for a single
            // reservation since guestCounts doesn't vary), the unit delta and
            // metadata copied from the base price.
            //
            // Modifiers only apply when:
            //  * the apartment is priced per-head (not flat-rate / per-room).
            //    Per-room rates are paid as a single fee for the whole room
            //    regardless of occupancy — emitting a per-category delta would
            //    be semantically incorrect (the category was never priced in).
            //    Only their surcharge is priced per person, and the breakdown
            //    has already applied the modifiers to it.
            //  * the category counts toward room occupancy. Non-occupancy
            //    categories (e.g. infants in a cot) are not part of `persons`
            //    and therefore never billed by the apartment line; emitting a
            //    delta would subtract a charge that was never added.
            //
            // Nights are only aggregated while their delta is the same: a stay
            // across two price rows (weekday/weekend, season change, a promise
            // kept for some nights only) has a different delta per row.
            $aggregates = [];
            $surcharges = [];
            foreach ($this->ps->getPriceBreakdownForReservation($reservation) as $breakdown) {
                $base = $breakdown->basePrice;
                $rate = $breakdown->rate;
                if (null === $base || null === $rate) {
                    continue;
                }
                $shares = $rate->isPerRoom && null !== $rate->extraPersonSurcharge ? $this->extraPersonShares($breakdown, $reservation->getPersons()) : [];
                foreach ($shares as $share) {
                    $key = implode(':', [
                        $share['category']?->getId() ?? '-',
                        $share['adjustment']?->key() ?? '-',
                        $share['count'],
                        $share['unit'],
                        $rate->includesVat ? 'g' : 'n',
                        $base->getId(),
                    ]);
                    $surcharges[$key] ??= $share + [
                        'nights' => 0,
                        'vat' => $base->getVat(),
                        'includesVat' => $rate->includesVat,
                        'revenueAccount' => $base->getRevenueAccount(),
                    ];
                    ++$surcharges[$key]['nights'];
                }
                if ($rate->isFlatPrice || $rate->isPerRoom) {
                    continue;
                }
                $basePerHead = (float) $rate->unit;

                foreach ($breakdown->lines as $line) {
                    if (null === $line->adjustment) {
                        continue;
                    }
                    if (!$line->category->isCountedInOccupancy()) {
                        continue;
                    }
                    $delta = $line->unitPrice - $basePerHead;
                    if (0.0 === round($delta, 2)) {
                        continue;
                    }
                    $key = implode(':', [
                        $line->adjustment->key(),
                        $line->category->getId(),
                        $line->count,
                        number_format($delta, 2, '.', ''),
                        $rate->includesVat ? 'g' : 'n',
                        $base->getId(),
                    ]);
                    if (!isset($aggregates[$key])) {
                        $aggregates[$key] = [
                            'adjustment' => $line->adjustment,
                            'category' => $line->category,
                            'count' => $line->count,
                            'nights' => 0,
                            'unitDelta' => $delta,
                            'vat' => $base->getVat(),
                            'includesVat' => $rate->includesVat,
                            'revenueAccount' => $base->getRevenueAccount(),
                        ];
                    }
                    ++$aggregates[$key]['nights'];
                }
            }

            $byDay = $reservation->isEventSpace();
            foreach ($surcharges as $a) {
                $positions[] = $this->makeExtraPersonPosition($a, $byDay);
            }
            foreach ($aggregates as $a) {
                $positions[] = $this->makeApartmentModifierPosition($a, $byDay);
            }
        }

        return $positions;
    }

    /**
     * @param array{adjustment: GuestAdjustment, category: \App\Entity\GuestCategory, count: int, nights: int, unitDelta: float, vat: float, includesVat: bool, revenueAccount: ?\App\Entity\AccountingAccount} $a
     */
    private function makeApartmentModifierPosition(array $a, bool $byDay): InvoicePosition
    {
        $modifierLabel = $this->describeAdjustment($a['adjustment']);
        $description = $this->translator->trans('invoice.apartment_modifier.position', [
            '%category%' => $a['category']->getName(),
            '%modifier%' => $modifierLabel,
            '%nights%' => $this->nightsOrDays($a['nights'], $byDay),
            '%count%' => $this->translator->trans('invoice.tourist_tax.position.persons', [
                '%count%' => $a['count'],
            ]),
        ]);

        $position = new InvoicePosition();
        $position->setAmount($a['nights'] * $a['count']);
        $position->setDescription($description);
        $position->setPrice(number_format($a['unitDelta'], 2, '.', ''));
        $position->setVat($a['vat']);
        $position->setIncludesVat($a['includesVat']);
        $position->setIsFlatPrice(false);
        $position->setIsPerRoom(false);
        $position->setRevenueAccount($a['revenueAccount']);
        $position->setPositionGroup('apartment_modifier');

        return $position;
    }

    /**
     * Who of the persons beyond the ones a per-room price includes pays which surcharge on one
     * night: those at the full surcharge together, every guest category whose modifier changes
     * it on its own. A guest who pays nothing (a free child) needs no position, like a zero delta.
     *
     * @return list<array{category: ?\App\Entity\GuestCategory, adjustment: ?GuestAdjustment, count: int, unit: string}>
     */
    private function extraPersonShares(PriceBreakdown $breakdown, int $persons): array
    {
        $rate = $breakdown->rate;
        if (null === $rate || !$rate->isPerRoom || null === $rate->extraPersonSurcharge) {
            return [];
        }
        if (null === $breakdown->extraPersonLines) {
            $count = $rate->extraPersons($persons);

            return $count > 0 ? [['category' => null, 'adjustment' => null, 'count' => $count, 'unit' => $rate->extraPersonSurcharge]] : [];
        }

        $surcharge = number_format((float) $rate->extraPersonSurcharge, 2, '.', '');
        $atFullSurcharge = 0;
        $shares = [];
        foreach ($breakdown->extraPersonLines as $line) {
            $unit = number_format($line->unitPrice, 2, '.', '');
            if (null === $line->adjustment || $unit === $surcharge) {
                $atFullSurcharge += $line->count;
            } elseif (0.0 !== round($line->unitPrice, 2)) {
                $shares[] = ['category' => $line->category, 'adjustment' => $line->adjustment, 'count' => $line->count, 'unit' => $unit];
            }
        }
        if ($atFullSurcharge > 0) {
            array_unshift($shares, ['category' => null, 'adjustment' => null, 'count' => $atFullSurcharge, 'unit' => $surcharge]);
        }

        return $shares;
    }

    /**
     * The surcharge for the persons a per-room price does not include. It belongs to the room price
     * like the guest category adjustments, so it shares their position group. A guest category
     * whose modifier changes the surcharge gets a position of its own that names it.
     *
     * @param array{category: ?\App\Entity\GuestCategory, adjustment: ?GuestAdjustment, count: int, nights: int, unit: string, vat: float|null, includesVat: bool, revenueAccount: ?\App\Entity\AccountingAccount} $a
     */
    private function makeExtraPersonPosition(array $a, bool $byDay): InvoicePosition
    {
        $params = [
            '%nights%' => $this->nightsOrDays($a['nights'], $byDay),
            '%count%' => $this->translator->trans('invoice.tourist_tax.position.persons', ['%count%' => $a['count']]),
        ];
        $position = new InvoicePosition();
        $position->setAmount($a['nights'] * $a['count']);
        $position->setDescription(null !== $a['category'] && null !== $a['adjustment']
            ? $this->translator->trans('invoice.apartment_extra_person.category_position', $params + [
                '%category%' => $a['category']->getName(),
                '%modifier%' => $this->describeAdjustment($a['adjustment']),
            ])
            : $this->translator->trans('invoice.apartment_extra_person.position', $params));
        $position->setPrice($a['unit']);
        $position->setVat($a['vat']);
        $position->setIncludesVat($a['includesVat']);
        $position->setIsFlatPrice(false);
        $position->setIsPerRoom(false);
        $position->setRevenueAccount($a['revenueAccount']);
        $position->setPositionGroup('apartment_modifier');

        return $position;
    }

    /** An event space is booked by the day, accommodation by the night. */
    private function nightsOrDays(int $count, bool $byDay): string
    {
        return $this->translator->trans($byDay ? 'reservation.summary.days' : 'invoice.tourist_tax.position.nights', ['%count%' => $count]);
    }

    private function describeAdjustment(GuestAdjustment $adjustment): string
    {
        $value = $adjustment->value;
        $key = 'invoice.apartment_modifier.label.'.$adjustment->type->value;

        return match ($adjustment->type) {
            ModifierType::DISCOUNT_PERCENT => $this->translator->trans($key, ['%value%' => number_format($value, 0, ',', '.')]),
            ModifierType::SURCHARGE_ABSOLUTE,
            ModifierType::FLAT_RATE => $this->translator->trans($key, ['%value%' => number_format($value, 2, ',', '.')]),
            ModifierType::FREE => $this->translator->trans($key),
        };
    }

    private function makeTouristTaxPosition(TouristTaxBreakdown $row, bool $brokered = false): InvoicePosition
    {
        $position = new InvoicePosition();
        $position->setVat(null !== $row->taxRate ? $row->taxRate->getRateFloat() : 0.0);
        $position->setIncludesVat($row->includesVat);
        $position->setIsFlatPrice(false);
        $position->setIsPerRoom(false);
        $position->setRevenueAccount($row->revenueAccount);
        $position->setPositionGroup('tourist_tax');
        // Billed as a position of its own, which is taken to carry no commission
        // - an assumption, see InvoicePosition::$commissionable. Whether the
        // portal processed the money is a separate question, and the one the
        // caller answers.
        $position->setCommissionable(false);
        $position->setBrokered($brokered);

        if (TaxCalculationMode::PER_NIGHT_FLAT === $row->calculationMode) {
            $description = $this->translator->trans('invoice.tourist_tax.position', [
                '%tax%' => $row->taxName,
                '%category%' => $row->categoryName,
                '%nights%' => $this->translator->trans('invoice.tourist_tax.position.nights', [
                    '%count%' => $row->nights,
                ]),
                '%count%' => $this->translator->trans('invoice.tourist_tax.position.persons', [
                    '%count%' => $row->count,
                ]),
            ]);
            $position->setDescription($description);
            $position->setAmount($row->nights * $row->count);
            $position->setPrice(number_format($row->pricePerNight, 2, '.', ''));

            return $position;
        }

        // PERCENT_PER_ROOM: amount = 1, price = total. Avoids rounding artifacts
        // from dividing the total over nights when apartment prices vary per night.
        $description = $this->translator->trans('invoice.tourist_tax.position.percent_per_room', [
            '%tax%' => $row->taxName,
            '%percent%' => number_format((float) ($row->percentageRate ?? 0.0), 2, ',', '.'),
            '%nights%' => $this->translator->trans('invoice.tourist_tax.position.nights', [
                '%count%' => $row->nights,
            ]),
        ]);
        $position->setDescription($description);
        $position->setAmount(1);
        $position->setPrice(number_format($row->total(), 2, '.', ''));

        return $position;
    }

    /**
     * Aggregates price amounts across all reservations and days into a keyed array, without any session involvement.
     * The key separates price rows, promised unit prices and gross/net modes. Null promise fields
     * keep the live price row as the source; a transient reservation may have no ID yet.
     * The aggregates are ordered by price name, as the days of a stay can bring up the extras
     * in any order.
     *
     * @param array<Reservation> $reservations
     *
     * @return array<string, MiscPriceAggregate>
     */
    private function computeMiscPriceAggregates(array $reservations, bool $useExistingPrices = false): array
    {
        $tmpMiscArr = [];
        $existingPrices = null;
        // loop over all selected reservations, this avoids dublicate entries in the result, prices that are equal will be aggregated
        foreach ($reservations as $reservation) {
            if (!$reservation instanceof Reservation) {
                continue;
            }

            $promise = null;
            if ($useExistingPrices) {
                // A booked extra keeps its promised unit price, even once its price
                // row has been deactivated; only unpromised extras need to be active.
                $promise = $this->ps->promiseOf($reservation);
                $existingPrices = $reservation->getPrices()->filter(
                    static fn (Price $price) => $price->getActive() || null !== $promise?->extra((int) $price->getId())
                );
            }
            $prices = $this->ps->getPricesForReservationDays($reservation, 1, $existingPrices);

            $days = max(1, $this->getDateDiff($reservation->getStartDate(), $reservation->getEndDate()));

            // loop through each day and create the position based on the retrieved prices for this day
            for ($i = 1; $i <= $days; ++$i) {
                if (null === $prices[$i]) {
                    continue;
                }
                foreach ($prices[$i] as $price) {
                    $amount = ($price->getIsFlatPrice() || $price->getIsPerRoom() ? 1 : $reservation->getPersons());
                    $promised = $promise?->extra((int) $price->getId());
                    // Reservations booked at different times may hold different unit prices
                    // for the same extra; those must not share a position.
                    $key = implode('|', [
                        $price->getId(),
                        $promised->unit ?? PricePromise::money($price->getPrice()),
                        ($promised->includesVat ?? (bool) $price->getIncludesVat()) ? 'g' : 'n',
                    ]);

                    // if key exists, add the current amount to the existing one, to have only one entry in the results list
                    // with the same price id but a total amount if the same price category occurs more than once
                    if (array_key_exists($key, $tmpMiscArr)) {
                        // add amount to an existing one only when it is not flat price or for another reservation (same flat price only once per reservation)
                        if (!$price->getIsFlatPrice() || $tmpMiscArr[$key]['reservationId'] !== $reservation->getId()) {
                            $tmpMiscArr[$key]['amount'] += $amount;
                            $tmpMiscArr[$key]['reservationId'] = $reservation->getId();
                        }
                    } else {
                        $tmpMiscArr[$key] = [
                            'price' => $price,
                            'amount' => $amount,
                            'reservationId' => $reservation->getId(),
                            // null: not promised, the price row answers
                            'unit' => $promised?->unit,
                            'includesVat' => $promised?->includesVat,
                        ];
                    }
                }
            }
        }

        $collator = new \Collator(\Locale::getDefault());
        uasort($tmpMiscArr, static fn (array $a, array $b): int => (int) $collator->compare((string) $a['price']->getDescription(), (string) $b['price']->getDescription())
            ?: $a['price']->getId() <=> $b['price']->getId());

        return $tmpMiscArr;
    }

    /**
     * Stores a new apartment position in the session.
     */
    public function saveNewAppartmentPosition(InvoiceAppartment $position, RequestStack $requestStack): void
    {
        $newInvoicePositionsAppartmentsArray = $requestStack->getSession()->get('invoicePositionsAppartments', new ArrayCollection());
        $newInvoicePositionsAppartmentsArray[] = $position;

        $requestStack->getSession()->set('invoicePositionsAppartments', $newInvoicePositionsAppartmentsArray);
    }

    /**
     * Stores a new miscellaneous position in the session.
     */
    public function saveNewMiscPosition(InvoicePosition $position, RequestStack $requestStack): void
    {
        $newInvoicePositionsMiscArray = $requestStack->getSession()->get('invoicePositionsMiscellaneous', new ArrayCollection());
        $newInvoicePositionsMiscArray[] = $position;

        $requestStack->getSession()->set('invoicePositionsMiscellaneous', $newInvoicePositionsMiscArray);
    }

    /**
     * Sets the default customer.
     */
    public function setDefaultCustomer(Customer $customer, RequestStack $requestStack): void
    {
        $invoice = $this->getInvoiceInCreation($requestStack);
        $invoice->setSalutation($customer->getSalutation());
        $invoice->setFirstname($customer->getFirstname());
        $invoice->setLastname($customer->getLastname());

        $address = $this->getPreferredAddress($customer);
        // set first address as default address for invoice
        if ($address) {
            $invoice->setCompany($address->getCompany());
            $invoice->setAddress($address->getAddress());
            $invoice->setZip($address->getZip());
            $invoice->setCity($address->getCity());
            $invoice->setCountry($address->getCountry());
            $invoice->setPhone($address->getPhone());
            $invoice->setEmail($address->getEffectiveInvoiceEmail());
            $invoice->setBuyerVatId($address->getBuyerVatId());
            $invoice->setBuyerReference($address->getBuyerReference());
            $invoice->setCustomerIBAN($address->getCustomerIBAN());
        }
        $this->saveInvoiceInCreation($invoice, $requestStack);
    }

    /**
     * Get the preferred address for a customer (busniness address preferred, fallback to first).
     */
    private function getPreferredAddress(Customer $customer): ?CustomerAddresses
    {
        $addresses = $customer->getCustomerAddresses();
        foreach ($addresses as $address) {
            if ('CUSTOMER_ADDRESS_TYPE_BUSINESS' === $address->getType()) {
                return $address;
            }
        }

        return $addresses->first() ?: null;
    }

    /**
     * Returns the stored invoice used during creation process from session.
     */
    public function getInvoiceInCreation(RequestStack $requestStack): Invoice
    {
        if (!$requestStack->getSession()->has('newInvoice')) {
            $requestStack->getSession()->set('newInvoice', new Invoice());
        }

        return $requestStack->getSession()->get('newInvoice');
    }

    public function saveInvoiceInCreation(Invoice $invoice, RequestStack $requestStack): void
    {
        $requestStack->getSession()->set('newInvoice', $invoice);
    }

    /**
     * Reset session variables used during invoice creation process.
     */
    public function unsetInvoiceInCreation(RequestStack $requestStack): void
    {
        $requestStack->getSession()->remove('invoiceInCreation');
        $requestStack->getSession()->remove(ReservationService::SESSION_SELECTED_RESERVATIONS);
        $requestStack->getSession()->remove('invoicePositionsMiscellaneous');
        $requestStack->getSession()->remove('invoicePositionsAppartments');
        $requestStack->getSession()->remove('new-invoice-id');
        $requestStack->getSession()->remove('invoiceDate');
        $requestStack->getSession()->remove('newInvoice');
        $requestStack->getSession()->remove(self::SESSION_SUGGESTED_NUMBER);
    }

    /**
     * Resolves the complete draft selection without silently dropping missing reservations.
     *
     * @return list<Reservation> Empty for manual invoices without selected reservations.
     *
     * @throws InvoiceReservationSelectionException when a selected reservation no longer exists
     */
    public function getInvoiceReservationsInCreation(RequestStack $requestStack): array
    {
        $reservationIds = $requestStack->getSession()->get(ReservationService::SESSION_SELECTED_RESERVATIONS, []);

        // legacy support if old session key is still present
        if (0 === count($reservationIds)) {
            $reservationIds = $requestStack->getSession()->get('invoiceInCreation', []);
        }
        $reservations = [];
        foreach ($reservationIds as $reservationId) {
            $reservation = $this->em->getRepository(Reservation::class)->find($reservationId);
            if (!$reservation instanceof Reservation) {
                throw new InvoiceReservationSelectionException('invoice.reservations.unavailable');
            }
            $reservations[] = $reservation;
        }

        return $reservations;
    }

    /**
     * Collect all unique bookers and customers for recommendation list.
     *
     * @param array<int, Reservation>|Collection<int, Reservation> $reservations
     *
     * @return Customer[]
     */
    public function getCustomersForRecommendation(array|Collection $reservations): array
    {
        $result = [];
        foreach ($reservations as $reservation) {
            $booker = $reservation->getBooker();
            $customers = $reservation->getCustomers();
            foreach ($customers as $customer) {
                if (!array_key_exists($customer->getId(), $result)) {
                    $result[$customer->getId()] = $customer;
                }
            }
            if (null !== $booker && !array_key_exists($booker->getId(), $result)) {
                $result[$booker->getId()] = $booker;
            }
        }

        return $result;
    }

    /**
     * Creates a new InvoicePosition object based on the input.
     */
    private function makeAparmtentPosition(\DateTimeInterface $start, \DateTimeInterface $end, Reservation $reservation, NightRate $rate): InvoiceAppartment
    {
        $price = $rate->price;
        $positionAppartment = new InvoiceAppartment();
        $positionAppartment->setDescription($reservation->getAppartment()->getDescription());
        $positionAppartment->setNumber($reservation->getAppartment()->getNumber());
        $positionAppartment->setStartDate($start);
        $positionAppartment->setEndDate($end);
        $positionAppartment->setVat($price->getVat());
        $positionAppartment->setPrice($rate->unit);
        // A per-room price with a surcharge includes only some of the persons; the others are on
        // the surcharge line, so the room line names the included ones and the two add up.
        $persons = $reservation->getPersons();
        $positionAppartment->setPersons($persons - $rate->extraPersons($persons));
        $positionAppartment->setBeds($reservation->getAppartment()->getBedsMax());
        $positionAppartment->setIncludesVat($rate->includesVat);
        $positionAppartment->setIsFlatPrice($rate->isFlatPrice);
        $positionAppartment->setIsPerRoom($rate->isPerRoom);
        $positionAppartment->setRevenueAccount($price->getRevenueAccount());
        $positionAppartment->setEventSpace($reservation->isEventSpace());

        return $positionAppartment;
    }

    /** @param array<string, MiscPriceAggregate> $tmpPricesArr */
    private function makeMiscPositions(array $tmpPricesArr, RequestStack $requestStack): void
    {
        foreach ($this->createMiscPositionsFromAggregates($tmpPricesArr) as $position) {
            $this->saveNewMiscPosition($position, $requestStack);
        }
    }

    /**
     * @param array<string, MiscPriceAggregate> $tmpPricesArr
     *
     * @return list<InvoicePosition>
     */
    private function createMiscPositionsFromAggregates(array $tmpPricesArr): array
    {
        $positions = [];
        foreach ($tmpPricesArr as $tmpPrice) {
            $price = $tmpPrice['price'];
            if ($price instanceof Price && $price->isPackage()) {
                foreach ($this->expandPackageAggregate($tmpPrice) as $packagePos) {
                    $positions[] = $packagePos;
                }
                continue;
            }

            $position = new InvoicePosition();
            $position->setAmount($tmpPrice['amount']);
            $position->setDescription($price->getDescription());
            $position->setPrice($tmpPrice['unit'] ?? $price->getPrice());
            $position->setVat($price->getVat());
            $position->setIncludesVat($tmpPrice['includesVat'] ?? $price->getIncludesVat());
            $position->setIsFlatPrice($this->isFlatAggregate($price, (int) $tmpPrice['amount']));
            $position->setIsPerRoom($price->getIsPerRoom());
            $position->setRevenueAccount($price->getRevenueAccount());
            $position->setPositionGroup('misc');
            // What a portal brokers is decided per service and recorded here, so
            // a price whose answer changes next season leaves this invoice as it
            // was.
            $position->markBrokered($price->isBrokered());
            $positions[] = $position;
        }

        return $positions;
    }

    /**
     * Expand a single package-price aggregate into one InvoicePosition per component, preserving
     * quantity + flags. Component unit prices are derived via PriceService::expandPackage().
     *
     * @param MiscPriceAggregate $tmpPrice
     *
     * @return list<InvoicePosition>
     */
    private function expandPackageAggregate(array $tmpPrice): array
    {
        /** @var Price $price */
        $price = $tmpPrice['price'];
        $expanded = $this->ps->expandPackage(
            $price,
            (float) ($tmpPrice['unit'] ?? $price->getPrice()),
            (int) $tmpPrice['amount'],
            (bool) ($tmpPrice['includesVat'] ?? $price->getIncludesVat()),
        );

        $positions = [];
        foreach ($expanded as $component) {
            $position = new InvoicePosition();
            $position->setAmount($component['amount']);
            $position->setDescription($price->getDescription().' – '.$component['component']->getDescription());
            $position->setPrice(number_format($component['unitPrice'], 2, '.', ''));
            $position->setVat($component['component']->getVat());
            $position->setIncludesVat($component['includesVat']);
            $position->setIsFlatPrice($this->isFlatAggregate($price, (int) $tmpPrice['amount']));
            $position->setIsPerRoom($price->getIsPerRoom());
            $position->setRevenueAccount($component['component']->getRevenueAccount() ?? $price->getRevenueAccount());
            $position->setPositionGroup('misc');
            // The package is what was booked, so its answer covers the components
            // it is broken into.
            $position->markBrokered($price->isBrokered());
            $positions[] = $position;
        }

        return $positions;
    }

    /**
     * Whether an aggregated price stays a flat-price position. A flat price is counted once per
     * reservation, so an invoice covering several reservations carries one unit per reservation.
     * Such a position is billed as a regular quantity — as a flat price it would be charged once.
     */
    private function isFlatAggregate(Price $price, int $amount): bool
    {
        return $price->getIsFlatPrice() && 1 === $amount;
    }

    /**
     * Helper function to get number of days between two dates.
     */
    private function getDateDiff(\DateTimeInterface $start, \DateTimeInterface $end): int
    {
        $interval = date_diff($start, $end);

        // return number of days
        return (int) $interval->format('%a');
    }
}
