<?php

declare(strict_types=1);

namespace App\Service\OnlineBooking;

use App\Dto\PublicBooking\RoomTotal;
use App\Entity\Appartment;
use App\Entity\Enum\ModifierType;
use App\Entity\GuestCategoryModifier;
use App\Entity\Price;
use App\Entity\Reservation;
use App\Entity\ReservationOrigin;
use App\Entity\RoomCategory;
use App\Repository\GuestCategoryModifierRepository;
use App\Repository\GuestCategoryRepository;
use App\Repository\PriceRepository;
use App\Service\InvoiceService;
use App\Service\Localization\ContentTranslator;
use App\Service\PriceService;
use Doctrine\Common\Collections\ArrayCollection;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * Calculate room prices for specific occupancy levels in the public booking flow.
 *
 * @phpstan-type ExtraCalculationType 'flat'|'per_room_night'|'per_person_night'
 * @phpstan-type BookableExtra array{id: int, description: string, categoryIds: list<int>, categoryName: ?string, calculationType: ExtraCalculationType, unitPrice: float, unitPriceFormatted: string, pricePerUnit: float, pricePerUnitFormatted: string, validNights: int, maxQuantity: int, isMandatory: bool, autoQuantity: bool}
 */
class PublicPricingService
{
    /** Every adjustment on this room lowers the price. */
    public const ADJUSTMENT_REDUCTION = 'reduction';

    /** Every adjustment on this room raises it. */
    public const ADJUSTMENT_SURCHARGE = 'surcharge';

    /** Direction is not decidable before the guests are assigned to rooms. */
    public const ADJUSTMENT_MIXED = 'mixed';

    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly OnlineBookingConfigService $configService,
        private readonly PriceService $priceService,
        private readonly PriceRepository $priceRepository,
        private readonly GuestCategoryRepository $guestCategoryRepository,
        private readonly GuestCategoryModifierRepository $modifierRepository,
        private readonly ?ContentTranslator $contentTranslator = null,
        private readonly ?LocaleSwitcher $localeSwitcher = null,
    ) {
    }

    /**
     * For a given room category, date range and max occupancy, compute the total stay price
     * for each valid number-of-persons (1..maxGuests) that has a matching price category.
     *
     * Every option is priced as the plain list price for that many guests. Per-guest
     * adjustments are deliberately left out: which room a discounted child ends up in
     * is only decided one step later, so pricing a row with the party's mix would be a
     * guess that changes the moment the guest picks differently. The wizard signals the
     * pending adjustment instead (see {@see describeGuestPriceAdjustment()}) and shows
     * the concrete amount as its own line in the summary.
     *
     * Tourist tax is intentionally **not** applied here — it is shown as a separate line at
     * the end of the booking flow, not bundled into the room rate.
     * Results are indexed by person count and exclude options without a price.
     *
     * @return array<int, array{persons: int, totalPrice: float, totalPriceFormatted: string}>
     */
    public function getOccupancyPrices(
        // Not used for the calculation — kept so callers stay explicit about the
        // type they are pricing. Nullable because rooms without a category exist.
        ?RoomCategory $category,
        Appartment $sampleRoom,
        \DateTimeImmutable $dateFrom,
        \DateTimeImmutable $dateTo,
        int $maxGuests,
    ): array {
        $origin = $this->configService->getReservationOrigin();
        $options = [];

        for ($persons = 1; $persons <= $maxGuests; ++$persons) {
            $reservation = $this->buildSampleReservation($sampleRoom, $persons, $dateFrom, $dateTo, $origin);

            $singleTotal = $this->calculateReservationRoomTotal($reservation)->total();
            if ($singleTotal <= 0.0) {
                continue;
            }

            $options[$persons] = [
                'persons' => $persons,
                'totalPrice' => $singleTotal,
                'totalPriceFormatted' => $this->money($singleTotal),
            ];
        }

        return $options;
    }

    /**
     * Build the catalogue of bookable-online extras for the room-selection step (step 2),
     * spanning every available room category. Optional global extras (no room category) keep
     * their guest-selectable quantity; category-bound extras are flagged `autoQuantity` — their
     * quantity is derived from the actual booking later (see {@see resolveExtras()}) and is
     * therefore not user-editable. The concrete line totals are only known once rooms are
     * selected, so the catalogue intentionally exposes per-unit prices, not totals.
     *
     * An extra bound to several room categories is listed once; categoryIds/categoryName name
     * every offered category it serves (categoryIds is empty for global extras).
     * Each sample is one representative room per available type and category.
     *
     * An extra with a negative price is a discount the guest can claim (e.g. for pilgrims) and is
     * offered like any other extra; only free extras (exactly 0) are left out, as they would add
     * a line without changing the price.
     *
     * @param array<int, array{categoryId: ?int, categoryName: ?string, sampleRoom: Appartment}> $samples
     *
     * @return list<BookableExtra>
     */
    public function catalogExtras(
        array $samples,
        \DateTimeImmutable $dateFrom,
        \DateTimeImmutable $dateTo,
        int $totalPersons,
        int $totalRooms,
    ): array {
        $origin = $this->configService->getReservationOrigin();
        if (null === $origin || [] === $samples) {
            return [];
        }

        $nights = max(1, (int) $dateFrom->diff($dateTo)->days);
        $global = [];
        $byCategory = [];

        foreach ($samples as $sample) {
            $reservation = $this->buildSampleReservation($sample['sampleRoom'], max(1, $totalPersons), $dateFrom, $dateTo, $origin);
            foreach ($this->priceRepository->findBookableOnlineExtras($reservation) as $price) {
                $id = (int) $price->getId();
                $isGlobal = $price->getRoomCategories()->isEmpty();
                if ($isGlobal && isset($global[$id])) {
                    continue;
                }
                if (!$isGlobal && isset($byCategory[$id])) {
                    // Seen for another sample already: only add this sample's category to the label.
                    // Several samples (room types) can share one category.
                    $categoryId = $sample['categoryId'];
                    if (null !== $categoryId && !in_array($categoryId, $byCategory[$id]['categoryIds'], true)) {
                        $byCategory[$id]['categoryIds'][] = $categoryId;
                        $byCategory[$id]['categoryName'] = implode(', ', array_filter([$byCategory[$id]['categoryName'], $sample['categoryName']]));
                    }
                    continue;
                }

                $validDays = $this->countValidDays($reservation, $price, $nights);
                if (0 === $validDays && !$price->getIsFlatPrice()) {
                    continue;
                }

                $unitPrice = (float) $price->getPrice();
                [$calculationType, $perUnit] = $this->unitPricing($price, $unitPrice, $validDays, $isGlobal ? $totalPersons : 1);
                if (0.0 === $perUnit) {
                    continue;
                }

                $entry = [
                    'id' => $id,
                    'description' => (string) ($this->contentTranslator?->text($price, 'description') ?? $price->getDescription()),
                    'categoryIds' => $isGlobal || null === $sample['categoryId'] ? [] : [$sample['categoryId']],
                    'categoryName' => $isGlobal ? null : $sample['categoryName'],
                    'calculationType' => $calculationType,
                    'unitPrice' => $unitPrice,
                    'unitPriceFormatted' => $this->money($unitPrice),
                    'pricePerUnit' => $perUnit,
                    'pricePerUnitFormatted' => $this->money($perUnit),
                    'validNights' => $validDays,
                    'maxQuantity' => $isGlobal ? max(1, $totalRooms) : 1,
                    'isMandatory' => $price->getIsMandatoryOnline(),
                    'autoQuantity' => !$isGlobal,
                ];

                if ($isGlobal) {
                    $global[$id] = $entry;
                } else {
                    $byCategory[$id] = $entry;
                }
            }
        }

        return $this->sortExtras([...array_values($global), ...array_values($byCategory)]);
    }

    /**
     * Add the compulsory amount attributable to one room at each offered occupancy.
     * The catalogue already resolved the applicable rates and nights for the stay.
     *
     * @param array<int, array<string, mixed>> $availability
     * @param list<BookableExtra>              $mandatoryRoomExtras
     *
     * @return array<int, array<string, mixed>>
     */
    public function addMandatoryRoomPrices(array $availability, array $mandatoryRoomExtras): array
    {
        if ([] === $mandatoryRoomExtras) {
            return $availability;
        }

        foreach ($availability as &$row) {
            $typeKey = $row['typeKey'];
            $categoryId = str_starts_with($typeKey, 'category:') ? (int) substr($typeKey, strlen('category:')) : null;
            $applicableExtras = array_filter(
                $mandatoryRoomExtras,
                static fn (array $extra): bool => !$extra['autoQuantity'] || in_array($categoryId, $extra['categoryIds'], true),
            );
            if ([] === $applicableExtras) {
                continue;
            }

            foreach ($row['occupancyOptions'] as &$option) {
                $total = $option['totalPrice'];
                $lines = [];
                foreach ($applicableExtras as $extra) {
                    $amount = $this->calculateExtraUnitPrice($extra['calculationType'], $extra['unitPrice'], $extra['validNights'], $option['persons']);
                    $total += $amount;
                    $lines[] = [
                        'description' => $extra['description'],
                        'calculationType' => $extra['calculationType'],
                        'unitPriceFormatted' => $extra['unitPriceFormatted'],
                        'validNights' => $extra['validNights'],
                        'totalFormatted' => $this->money($amount),
                    ];
                }
                $option['mandatoryExtras'] = $lines;
                $option['totalWithMandatoryExtrasFormatted'] = $this->money($total);
            }
            unset($option);
        }
        unset($row);

        return $availability;
    }

    /**
     * Resolve bookable-online extras against the concrete booked composition. Category-bound
     * extras receive a quantity derived from how many rooms / persons of their categories are
     * actually booked (locked); an extra bound to several categories counts the rooms and persons
     * of all booked ones. Optional global extras keep the guest-selected quantity.
     * Mandatory extras apply to every room in scope, including global ones, so each of them
     * is part of a room's price and the room card can show it.
     * Each entry carries its Price for downstream reservation attachment.
     * Buckets group booked rooms by category; a null category ID means the rooms
     * have no category. Result category IDs list the categories an extra serves;
     * an empty list means the extra is global.
     *
     * @param array<int, array{categoryId: ?int, categoryName: ?string, sampleRoom: Appartment, roomCount: int, persons: int}> $buckets
     * @param array<int, int> $selectedExtras Price ID => quantity or flag from the guest
     *
     * @return array<int, array{id: int, description: string, categoryIds: list<int>, categoryName: ?string, calculationType: string, isMandatory: bool, autoQuantity: bool, quantity: int, pricePerUnit: float, lineTotal: float, lineTotalFormatted: string, price: Price}>
     */
    public function resolveExtras(
        array $buckets,
        \DateTimeImmutable $dateFrom,
        \DateTimeImmutable $dateTo,
        int $totalPersons,
        int $totalRooms,
        array $selectedExtras,
    ): array {
        $origin = $this->configService->getReservationOrigin();
        if (null === $origin || [] === $buckets) {
            return [];
        }

        $nights = max(1, (int) $dateFrom->diff($dateTo)->days);

        // Gather candidate prices, remembering every category bucket each one applies to.
        $candidates = [];
        foreach ($buckets as $bucket) {
            $reservation = $this->buildSampleReservation($bucket['sampleRoom'], max(1, (int) $bucket['persons']), $dateFrom, $dateTo, $origin);
            foreach ($this->priceRepository->findBookableOnlineExtras($reservation) as $price) {
                $id = (int) $price->getId();
                $candidates[$id] ??= [
                    'price' => $price,
                    'reservation' => $reservation,
                    'buckets' => [],
                ];
                if (!$price->getRoomCategories()->isEmpty()) {
                    $candidates[$id]['buckets'][] = $bucket;
                }
            }
        }

        $result = [];
        foreach ($candidates as $id => $candidate) {
            $price = $candidate['price'];
            $isGlobal = $price->getRoomCategories()->isEmpty();
            // Buckets are grouped by category, so summing them never counts a room twice.
            $scopeRooms = $isGlobal ? $totalRooms : (int) array_sum(array_column($candidate['buckets'], 'roomCount'));
            $scopePersons = $isGlobal ? $totalPersons : (int) array_sum(array_column($candidate['buckets'], 'persons'));

            $validDays = $this->countValidDays($candidate['reservation'], $price, $nights);
            if (0 === $validDays && !$price->getIsFlatPrice()) {
                continue;
            }

            $unitPrice = (float) $price->getPrice();
            $mandatory = $price->getIsMandatoryOnline();
            $selected = (int) ($selectedExtras[$id] ?? 0);
            $isOn = $mandatory || $selected >= 1;

            [$calculationType, $perUnit] = $this->unitPricing($price, $unitPrice, $validDays, $scopePersons);
            if ('per_person_night' === $calculationType) {
                // One unit spans all persons in scope.
                $quantity = $isOn && $scopePersons > 0 ? 1 : 0;
            } elseif (!$isGlobal || $mandatory) {
                // Like the back office bills it: once per reservation, i.e. for each room in scope.
                $quantity = $isOn ? $scopeRooms : 0;
            } else {
                // Optional global extras: as many as the guest chose, at most one per room.
                $quantity = min(max($selected, 0), max(1, $scopeRooms));
            }

            if ($quantity < 1 || 0.0 === $perUnit) {
                continue;
            }

            $lineTotal = $perUnit * $quantity;
            $result[] = [
                'id' => $id,
                'description' => (string) ($this->contentTranslator?->text($price, 'description') ?? $price->getDescription()),
                'categoryIds' => array_values(array_filter(array_column($candidate['buckets'], 'categoryId'), static fn (?int $categoryId): bool => null !== $categoryId)),
                'categoryName' => $isGlobal ? null : implode(', ', array_filter(array_column($candidate['buckets'], 'categoryName'))),
                'calculationType' => $calculationType,
                'isMandatory' => $mandatory,
                'autoQuantity' => !$isGlobal,
                'quantity' => $quantity,
                'pricePerUnit' => $perUnit,
                'lineTotal' => $lineTotal,
                'lineTotalFormatted' => $this->money($lineTotal),
                'price' => $price,
            ];
        }

        return $this->sortExtras($result);
    }

    /**
     * Orders extras the same way in every booking step: global extras first, then the
     * category-bound ones grouped by category, each by the name the guest reads.
     *
     * @template T of array{categoryIds: list<int>, categoryName: ?string, description: string}
     *
     * @param list<T> $extras
     *
     * @return list<T>
     */
    private function sortExtras(array $extras): array
    {
        $collator = new \Collator(\Locale::getDefault());
        usort($extras, static fn (array $a, array $b): int => ([] !== $a['categoryIds']) <=> ([] !== $b['categoryIds'])
            ?: (int) $collator->compare((string) $a['categoryName'], (string) $b['categoryName'])
            ?: (int) $collator->compare($a['description'], $b['description']));

        return $extras;
    }

    /**
     * Determine the calculation type label and per-unit price for an extra.
     *
     * @return array{0: ExtraCalculationType, 1: float} [calculationType, pricePerUnit]
     */
    public function unitPricing(Price $price, float $unitPrice, int $validDays, int $persons): array
    {
        $type = match (true) {
            $price->getIsFlatPrice() => 'flat',
            $price->getIsPerRoom() => 'per_room_night',
            default => 'per_person_night',
        };

        return [$type, $this->calculateExtraUnitPrice($type, $unitPrice, $validDays, $persons)];
    }

    /** @param ExtraCalculationType $type */
    private function calculateExtraUnitPrice(string $type, float $unitPrice, int $validDays, int $persons): float
    {
        return match ($type) {
            'flat' => $unitPrice,
            'per_room_night' => $unitPrice * $validDays,
            'per_person_night' => $unitPrice * max(1, $persons) * $validDays,
        };
    }

    /**
     * Count how many nights of the stay the extra is valid for (season/weekday aware).
     * Day 0 is the arrival day and is skipped (same as InvoiceService::prefillMiscPositions).
     */
    public function countValidDays(Reservation $reservation, Price $price, int $nights): int
    {
        $pricesPerDay = $this->priceService->getPricesForReservationDays(
            $reservation,
            1,
            new ArrayCollection([$price]),
        );

        $validDays = 0;
        for ($i = 1; $i <= $nights; ++$i) {
            if (isset($pricesPerDay[$i])) {
                ++$validDays;
            }
        }

        return $validDays;
    }

    /**
     * Whether the party carries guests whose price differs from the plain per-head rate,
     * so the room list can say so before the concrete amount is known.
     *
     * The amount stays out of reach on purpose: it depends on which room each discounted
     * guest ends up in, and that is decided one step later. Everything else *is* knowable
     * here, because a modifier hangs off a guest category rather than off a room:
     *
     *  - a room priced flat, or per room without a surcharge per additional person, is never
     *    touched by modifiers → no hint at all; with that surcharge the modifiers change it;
     *  - `DISCOUNT_PERCENT` and `FREE` always reduce, `SURCHARGE_ABSOLUTE` always adds;
     *  - `FLAT_RATE` depends on this room's per-head rate (or surcharge) — 14 € against a
     *    30 € rate is a reduction, against a 12 € rate it is a surcharge;
     *  - with `minFullPayers` set, the first guests pay full fare regardless, so whether the
     *    adjustment applies at all depends on the allocation → the direction is left open.
     *
     * @param array<int, int> $guestCounts guest category id => count
     *
     * @return array{direction: string, labels: array<int, string>}|null null when nothing applies
     */
    public function describeGuestPriceAdjustment(
        Appartment $sampleRoom,
        \DateTimeImmutable $dateFrom,
        \DateTimeImmutable $dateTo,
        array $guestCounts,
    ): ?array {
        if ([] === $guestCounts) {
            return null;
        }

        $basePerHead = $this->resolveModifiableRate($sampleRoom, $dateFrom, $dateTo);
        if (null === $basePerHead) {
            return null;
        }

        $directions = [];
        $labels = [];
        foreach ($this->guestCategoryRepository->findActiveOrdered() as $category) {
            $count = (int) ($guestCounts[(int) $category->getId()] ?? 0);
            if ($count <= 0 || !$category->isCountedInOccupancy()) {
                continue;
            }

            $modifier = $this->modifierRepository->findApplicable($category, $dateFrom);
            if (null === $modifier) {
                continue;
            }

            $direction = $this->resolveAdjustmentDirection($modifier, $basePerHead, $sampleRoom);
            if (null === $direction) {
                continue;
            }

            $directions[$direction] = true;
            $labels[] = (string) ($this->contentTranslator?->text($category, 'name') ?? $category->getName());
        }

        if ([] === $labels) {
            return null;
        }

        return [
            'direction' => 1 === count($directions) ? array_key_first($directions) : self::ADJUSTMENT_MIXED,
            'labels' => $labels,
        ];
    }

    /**
     * The per-person amount guest category modifiers change in this room: its per-head rate
     * or, for a per-room price, its surcharge per additional person. Null when it has neither.
     *
     * Flat and per-room rates are paid once for the whole room, so a per-guest modifier
     * has nothing to attach to — {@see InvoiceService::buildApartmentModifierPositions()}
     * skips them for exactly that reason, except for the surcharge of a per-room price.
     */
    private function resolveModifiableRate(Appartment $room, \DateTimeImmutable $dateFrom, \DateTimeImmutable $dateTo): ?float
    {
        $origin = $this->configService->getReservationOrigin();
        $reservation = $this->buildSampleReservation($room, 1, $dateFrom, $dateTo, $origin);

        // Night rates, so the comparison uses the price after price rules.
        foreach ($this->priceService->getNightRates($reservation) as $rate) {
            if (null === $rate) {
                continue;
            }
            if ($rate->isPerRoom && null !== $rate->extraPersonSurcharge && !$room->isEventSpace()) {
                return (float) $rate->extraPersonSurcharge;
            }
            if ($rate->isFlatPrice || $rate->isPerRoom) {
                return null;
            }

            return (float) $rate->unit;
        }

        return null;
    }

    /** Which way a modifier moves this room's price, or null when it changes nothing. */
    private function resolveAdjustmentDirection(GuestCategoryModifier $modifier, float $basePerHead, Appartment $room): ?string
    {
        // The room type may reserve the first seats for full-fare guests. Whether the
        // adjustment survives that then depends on who shares the room — unknowable here.
        if (($room->getRoomCategory()?->getMinFullPayers() ?? 0) > 0) {
            return self::ADJUSTMENT_MIXED;
        }

        return match ($modifier->getType()) {
            ModifierType::DISCOUNT_PERCENT, ModifierType::FREE => self::ADJUSTMENT_REDUCTION,
            ModifierType::SURCHARGE_ABSOLUTE => self::ADJUSTMENT_SURCHARGE,
            ModifierType::FLAT_RATE => match (true) {
                $modifier->getValueAsFloat() < $basePerHead => self::ADJUSTMENT_REDUCTION,
                $modifier->getValueAsFloat() > $basePerHead => self::ADJUSTMENT_SURCHARGE,
                default => null,
            },
        };
    }

    /**
     * The one factory for the throw-away reservations the public pricing works on.
     *
     * Never persisted — it only carries enough state for the price engine to answer
     * "what would this room cost for this party in this period".
     *
     * @param array<int, int> $guestCounts guest category id => count, empty for the adult-only baseline
     */
    public function buildSampleReservation(
        Appartment $room,
        int $persons,
        \DateTimeImmutable $dateFrom,
        \DateTimeImmutable $dateTo,
        ?ReservationOrigin $origin,
        array $guestCounts = [],
    ): Reservation {
        $reservation = new Reservation();
        $reservation->setAppartment($room);
        $reservation->setStartDate(new \DateTime($dateFrom->format('Y-m-d')));
        $reservation->setEndDate(new \DateTime($dateTo->format('Y-m-d')));
        $reservation->setPersons($persons);
        if (null !== $origin) {
            $reservation->setReservationOrigin($origin);
        }
        if ([] !== $guestCounts) {
            $reservation->setGuestCounts($guestCounts);
        }

        return $reservation;
    }

    /**
     * What one reservation costs — the single definition used by the price table,
     * the preview and the finished booking alike.
     *
     * Room rate and modifier deltas come back separately. Both belong to the same
     * scope the booking journal uses (apartment_modifier groups with apartment), so
     * {@see RoomTotal::total()} is the figure to bill; the split exists so the guest
     * can be shown *why* their total differs from the room's list price. A period
     * without an applicable price yields no positions and hence no modifiers either,
     * so the total is 0.0 and callers can treat that as "not bookable".
     */
    public function calculateReservationRoomTotal(Reservation $reservation): RoomTotal
    {
        $positions = $this->invoiceService->buildAppartmentPositions($reservation);
        $modifierPositions = $this->invoiceService->buildApartmentModifierPositions([$reservation]);

        $vatSums = [];
        $brutto = 0.0;
        $netto = 0.0;
        $singleTotal = 0.0;
        $miscTotal = 0.0;
        $this->invoiceService->calculateSums(
            new ArrayCollection($positions),
            new ArrayCollection($modifierPositions),
            $vatSums,
            $brutto,
            $netto,
            $singleTotal,
            $miscTotal,
        );

        return new RoomTotal($singleTotal, $miscTotal, $modifierPositions);
    }

    /**
     * Money as the public booking pages print it, grouped like $locale (1.234,50 in German,
     * 1,234.50 in English). Without a locale it keeps the German grouping the pages always used.
     *
     * One definition so every total on the page reads the same.
     */
    public static function formatAmount(float $amount, ?string $locale = null): string
    {
        if (null === $locale) {
            return number_format($amount, 2, ',', '.');
        }

        $formatter = new \NumberFormatter($locale, \NumberFormatter::DECIMAL);
        $formatter->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, 2);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 2);

        return (string) $formatter->format($amount);
    }

    /** {@see formatAmount()} in the language of the page. */
    private function money(float $amount): string
    {
        return self::formatAmount($amount, $this->localeSwitcher?->getLocale());
    }
}
