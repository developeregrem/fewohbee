<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Dto\PublicBooking\RoomTotal;
use App\Dto\TouristTaxBreakdown;
use App\Entity\Appartment;
use App\Entity\Customer;
use App\Entity\Enum\GuestStatisticalGroup;
use App\Entity\GuestCategory;
use App\Entity\InvoicePosition;
use App\Entity\OnlineBookingConfig;
use App\Entity\Price;
use App\Entity\Reservation;
use App\Entity\ReservationOrigin;
use App\Entity\ReservationStatus;
use App\Entity\RoomCategory;
use App\Entity\Subsidiary;
use App\Event\OnlineBookingCreatedEvent;
use App\Exception\PublicBookingException;
use App\Repository\AppartmentRepository;
use App\Repository\CustomerRepository;
use App\Repository\GuestCategoryRepository;
use App\Service\OnlineBooking\OnlineBookingConfigService;
use App\Service\OnlineBooking\PublicAvailabilityService;
use App\Service\OnlineBooking\PublicBookingService;
use App\Service\OnlineBooking\PublicPricingService;
use App\Service\TouristTaxService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Regression tests for the public booking grand total: the total returned by
 * createBooking() must match the preview total, including the tourist tax.
 */
final class PublicBookingGrandTotalTest extends TestCase
{
    public function testCreateBookingGrandTotalMatchesPreviewAndIncludesTouristTax(): void
    {
        $service = $this->makeService();

        $dateFrom = new \DateTimeImmutable('2026-06-01');
        $dateTo = new \DateTimeImmutable('2026-06-03');
        $selection = ['category:1' => [2 => 1]];
        $guestCounts = [1 => 2];

        $preview = $service->buildSelectionPreview($dateFrom, $dateTo, 2, 1, $selection, [], $guestCounts);
        $booking = $service->createBooking($dateFrom, $dateTo, 2, 1, $selection, $this->booker(), [], $guestCounts);

        // 3.0 per night × 2 nights × 2 guests = 12.0 tourist tax; room/extras totals are zero-stubbed.
        self::assertSame(12.0, $preview['touristTaxTotal']);
        self::assertSame(12.0, $booking['touristTaxTotal']);
        self::assertSame($preview['grandTotal'], $booking['grandTotal']);
        self::assertSame($preview['grandTotalFormatted'], $booking['grandTotalFormatted']);
        self::assertSame(12.0, $booking['grandTotal']);
        self::assertSame('12,00', $booking['grandTotalFormatted']);
    }

    /**
     * Price rules follow occupancy and lead time, so the total can move between the summary
     * and the click on "book". The guest must never be booked at a price they did not see.
     */
    public function testABookingIsRefusedWhenTheTotalDiffersFromTheSummary(): void
    {
        $service = $this->makeService();
        $dateFrom = new \DateTimeImmutable('2026-06-01');
        $dateTo = new \DateTimeImmutable('2026-06-03');
        $selection = ['category:1' => [2 => 1]];

        $booking = $service->createBooking($dateFrom, $dateTo, 2, 1, $selection, $this->booker(), [], [1 => 2], quotedTotal: 1200);
        self::assertSame(12.0, $booking['grandTotal']);

        $this->expectException(PublicBookingException::class);
        $this->expectExceptionMessage('online_booking.error.price_changed');
        $service->createBooking($dateFrom, $dateTo, 2, 1, $selection, $this->booker(), [], [1 => 2], quotedTotal: 1100);
    }

    /**
     * The rooms and tax of this service cost the same for every case below, so the total
     * never gives the change away: only the selection itself does.
     *
     * @param array<int, int> $extras
     */
    #[DataProvider('changesAfterTheSummary')]
    public function testABookingIsRefusedWhenTheSelectionDiffersFromTheSummary(string $dateFrom, string $dateTo, bool $sameRoom, array $extras): void
    {
        $service = $this->makeService(extras: [$this->optionalExtra(7), $this->optionalExtra(8)]);
        $selection = ['category:1' => [2 => 1]];
        $room = new Appartment();

        $summary = $service->buildSelectionPreview(new \DateTimeImmutable('2026-06-01'), new \DateTimeImmutable('2026-06-03'), 2, 1, $selection, [7 => 1], [1 => 2], $room);

        $this->expectException(PublicBookingException::class);
        $this->expectExceptionMessage('online_booking.error.selection_changed');
        $service->createBooking(
            new \DateTimeImmutable($dateFrom),
            new \DateTimeImmutable($dateTo),
            2,
            1,
            $selection,
            $this->booker(),
            $extras,
            [1 => 2],
            $sameRoom ? $room : new Appartment(),
            (int) round($summary['grandTotal'] * 100),
            $summary['selectionKey'],
        );
    }

    /** @return iterable<string, array{string, string, bool, array<int, int>}> */
    public static function changesAfterTheSummary(): iterable
    {
        yield 'another room of the same category' => ['2026-06-01', '2026-06-03', false, [7 => 1]];
        yield 'another period of the same length' => ['2026-06-08', '2026-06-10', true, [7 => 1]];
        yield 'another extra at the same price' => ['2026-06-01', '2026-06-03', true, [8 => 1]];
    }

    public function testABookingThatMatchesItsSummaryIsAccepted(): void
    {
        $service = $this->makeService(extras: [$this->optionalExtra(7)]);
        $dateFrom = new \DateTimeImmutable('2026-06-01');
        $dateTo = new \DateTimeImmutable('2026-06-03');
        $room = new Appartment();

        // An extra the offer does not have (left over from an earlier one) is no selection.
        $summary = $service->buildSelectionPreview($dateFrom, $dateTo, 2, 1, ['category:1' => [2 => 1, 1 => 0]], [7 => 1, 99 => 1], [1 => 2], $room);
        $booking = $service->createBooking($dateFrom, $dateTo, 2, 1, ['category:1' => [2 => 1]], $this->booker(), [7 => 1], [1 => 2], $room, 1200, $summary['selectionKey']);

        self::assertCount(1, $booking['reservations']);
    }

    /**
     * Per-guest adjustments live on their own summary line, which means they are no
     * longer part of the room total — and therefore have to be added to the grand
     * total explicitly. Dropping that addition would quietly overcharge the guest.
     */
    public function testGrandTotalIncludesGuestAdjustmentsThatLeftTheRoomTotal(): void
    {
        $position = $this->createStub(InvoicePosition::class);
        $position->method('getDescription')->willReturn('Kind 6–17 — Pauschalpreis 14,00 (2 Nächte × 1 Person)');
        $position->method('getAmount')->willReturn(2);
        $position->method('getPrice')->willReturn('-16.00');

        $service = $this->makeService(roomTotal: new RoomTotal(270.0, -32.0, [$position]));

        $dateFrom = new \DateTimeImmutable('2026-06-01');
        $dateTo = new \DateTimeImmutable('2026-06-03');
        $preview = $service->buildSelectionPreview($dateFrom, $dateTo, 2, 1, ['category:1' => [2 => 1]], [], [1 => 2]);

        self::assertSame(270.0, $preview['roomTotal'], 'the room line keeps the advertised list price');
        self::assertSame(-32.0, $preview['modifierTotal']);
        self::assertSame('-32,00', $preview['modifierTotalFormatted']);
        self::assertSame([[
            'label' => 'Kind 6–17 — Pauschalpreis 14,00 (2 Nächte × 1 Person)',
            'total' => -32.0,
            'totalFormatted' => '-32,00',
        ]], $preview['modifierBreakdown']);
        // 270 room − 32 adjustment + 12 tourist tax
        self::assertSame(250.0, $preview['grandTotal']);
    }

    public function testCreateBookingDispatchesWorkflowEventInsteadOfSendingMailDirectly(): void
    {
        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(static function (object $event): bool {
                return $event instanceof OnlineBookingCreatedEvent
                    && 1 === count($event->reservations)
                    && 'Muster' === $event->booker?->getLastname();
            }))
            ->willReturnArgument(0);

        $service = $this->makeService($eventDispatcher);
        $service->createBooking(
            new \DateTimeImmutable('2026-06-01'),
            new \DateTimeImmutable('2026-06-03'),
            2,
            1,
            ['category:1' => [2 => 1]],
            $this->booker(),
            [],
            [1 => 2],
        );
    }

    public function testGuestLanguageIsStoredWhileWorkflowsRunInTheInstallationLanguage(): void
    {
        $localeSwitcher = new LocaleSwitcher('de', []);
        $localeSwitcher->setLocale('en');
        $intlDefault = \Locale::getDefault();

        $dispatchedIn = null;
        $booker = null;
        $eventDispatcher = $this->createStub(EventDispatcherInterface::class);
        $eventDispatcher->method('dispatch')->willReturnCallback(
            static function (object $event) use ($localeSwitcher, &$dispatchedIn, &$booker): object {
                $dispatchedIn = $localeSwitcher->getLocale();
                $booker = $event instanceof OnlineBookingCreatedEvent ? $event->booker : null;

                return $event;
            }
        );

        try {
            $result = $this->makeService($eventDispatcher, null, $localeSwitcher)->createBooking(
                new \DateTimeImmutable('2026-06-01'),
                new \DateTimeImmutable('2026-06-03'),
                2,
                1,
                ['category:1' => [2 => 1]],
                $this->booker(),
                [],
                [1 => 2],
            );

            self::assertSame('de', $dispatchedIn);
            self::assertSame('en', $localeSwitcher->getLocale());
            self::assertInstanceOf(Customer::class, $booker);
            self::assertSame('en', $booker->getLocale());
            self::assertSame('12.00', $result['grandTotalFormatted']);
        } finally {
            \Locale::setDefault($intlDefault);
        }
    }

    /** @return array<string, string> */
    private function booker(): array
    {
        return [
            'salutation' => 'Herr',
            'firstname' => 'Max',
            'lastname' => 'Muster',
            'email' => 'max@example.com',
            'address' => 'Musterweg 1',
            'zip' => '12345',
            'city' => 'Musterstadt',
            'country' => 'DE',
        ];
    }

    /**
     * A free optional extra, so choosing it does not move the total.
     *
     * @return array<string, mixed>
     */
    private function optionalExtra(int $id): array
    {
        return [
            'id' => $id,
            'description' => 'Extra '.$id,
            'categoryIds' => [],
            'categoryName' => null,
            'calculationType' => 'flat',
            'isMandatory' => false,
            'autoQuantity' => false,
            'quantity' => 1,
            'pricePerUnit' => 0.0,
            'lineTotal' => 0.0,
            'lineTotalFormatted' => '0,00',
            'price' => new Price(),
        ];
    }

    /** @param list<array<string, mixed>> $extras optional extras the property offers */
    private function makeService(?EventDispatcherInterface $eventDispatcher = null, ?RoomTotal $roomTotal = null, ?LocaleSwitcher $localeSwitcher = null, array $extras = []): PublicBookingService
    {
        $config = new OnlineBookingConfig();
        $config->setEnabled(true);

        $configService = $this->createStub(OnlineBookingConfigService::class);
        $configService->method('getConfig')->willReturn($config);
        $configService->method('getReservationOrigin')->willReturn(new ReservationOrigin());
        $configService->method('getInquiryStatus')->willReturn(new ReservationStatus());
        $configService->method('getBookingStatus')->willReturn(new ReservationStatus());
        $touristTaxService = $this->createStub(TouristTaxService::class);
        $touristTaxService->method('calculateForReservation')->willReturnCallback(
            function (Reservation $r) {
                if ($r->getCountForCategory(1) <= 0) {
                    return [];
                }

                return [new TouristTaxBreakdown(
                    taxId: 1, taxName: 'Kurtaxe', categoryId: 1, categoryName: 'Erw.',
                    pricePerNight: 3.0, nights: 2, count: 2,
                    reportGroup: null, taxRate: null, revenueAccount: null, includesVat: false,
                )];
            }
        );

        $adult = new GuestCategory();
        $adult->setName('Erwachsene');
        $adult->setAcronym('ERW');
        $adult->setStatisticalGroup(GuestStatisticalGroup::ADULT);
        $adult->setIsCountedInOccupancy(true);
        (new \ReflectionProperty(GuestCategory::class, 'id'))->setValue($adult, 1);

        $catRepo = $this->createStub(GuestCategoryRepository::class);
        $catRepo->method('findAll')->willReturn([$adult]);

        $customerRepo = $this->createStub(CustomerRepository::class);
        $customerRepo->method('findOneByEmailCaseInsensitive')->willReturn(null);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(
            fn (string $class) => match ($class) {
                Customer::class => $customerRepo,
                default => throw new \LogicException('Unexpected repository request: '.$class),
            }
        );

        $room = new Appartment();
        $room->setRoomCategory(new RoomCategory());
        $room->setBedsMax(3);
        $room->setNumber('R101');
        $room->setDescription('Room 101');
        $room->setObject(new Subsidiary());
        (new \ReflectionProperty(Appartment::class, 'id'))->setValue($room, 101);

        $appartmentRepo = $this->createStub(AppartmentRepository::class);
        $appartmentRepo->method('findByIdsWithRelations')->willReturn([$room]);

        $availability = [[
            'typeKey' => 'category:1',
            'typeLabel' => 'Double',
            'typeDescription' => null,
            'maxGuests' => 2,
            'availableCount' => 1,
            'roomIds' => [101],
            'subsidiaryIds' => [1],
            'occupancyOptions' => [2 => ['persons' => 2, 'totalPrice' => 0.0, 'totalPriceFormatted' => '0,00']],
        ]];
        $availabilityService = $this->createStub(PublicAvailabilityService::class);
        $availabilityService->method('getAvailability')->willReturn($availability);
        $availabilityService->method('getAvailabilityForRoom')->willReturn($availability);
        $availabilityService->method('isRoomFreeForGuests')->willReturn(true);

        return new PublicBookingService(
            $em,
            $appartmentRepo,
            $configService,
            $availabilityService,
            $eventDispatcher ?? $this->createStub(EventDispatcherInterface::class),
            $this->zeroPricingService($roomTotal, $extras),
            $catRepo,
            $touristTaxService,
            localeSwitcher: $localeSwitcher,
            installationLocale: null !== $localeSwitcher ? 'de' : null,
        );
    }

    /**
     * Room pricing is exercised in PublicPricingServiceTest; here it only has to be
     * silent, so every reservation costs nothing and carries no adjustment.
     *
     * @param list<array<string, mixed>> $extras
     */
    private function zeroPricingService(?RoomTotal $roomTotal, array $extras): PublicPricingService
    {
        $pricingService = $this->createStub(PublicPricingService::class);
        $pricingService->method('calculateReservationRoomTotal')->willReturn($roomTotal ?? new RoomTotal(0.0, 0.0));
        $pricingService->method('resolveExtras')->willReturnCallback(
            static fn (array $buckets, \DateTimeImmutable $from, \DateTimeImmutable $to, int $persons, int $rooms, array $selected): array => array_values(
                array_filter($extras, static fn (array $extra): bool => isset($selected[$extra['id']])),
            ),
        );

        return $pricingService;
    }
}
