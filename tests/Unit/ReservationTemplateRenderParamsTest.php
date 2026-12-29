<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\CustomerAddresses;
use App\Entity\InvoiceAppartment;
use App\Entity\InvoicePosition;
use App\Entity\Reservation;
use App\Entity\Template;
use App\Repository\GuestCategoryRepository;
use App\Service\AvailabilityService;
use App\Service\InvoiceService;
use App\Service\Pricing\PricePromiseService;
use App\Service\ReservationService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Covers the reservation context assembled for user-authored templates.
 */
final class ReservationTemplateRenderParamsTest extends TestCase
{
    public function testReservationWithoutBookerUsesAnEmptyAddress(): void
    {
        $invoiceService = $this->createStub(InvoiceService::class);
        $invoiceService->method('buildMiscPositions')->willReturn([]);
        $invoiceService->method('buildAppartmentPositions')->willReturn([]);

        $reservation = new Reservation();

        $params = $this->createService($invoiceService)->buildTemplateRenderParams(new Template(), [$reservation]);

        self::assertSame($reservation, $params['reservation1']);
        self::assertInstanceOf(CustomerAddresses::class, $params['address']);
    }

    public function testTheRoomSumIncludesTheSurchargeForFurtherPersons(): void
    {
        $room = new InvoiceAppartment();
        $room->setStartDate(new \DateTimeImmutable('2026-06-01'));
        $room->setEndDate(new \DateTimeImmutable('2026-06-05'));
        $room->setIsPerRoom(true);
        $room->setIsFlatPrice(false);
        $room->setPrice('80.00');
        $room->setPersons(2);

        $surcharge = new InvoicePosition();
        $surcharge->setAmount(12); // 4 nights × 3 further persons
        $surcharge->setPrice('15.00');
        $surcharge->setPositionGroup('apartment_modifier');

        $breakfast = new InvoicePosition();
        $breakfast->setAmount(1);
        $breakfast->setPrice('40.00');

        $invoiceService = $this->createStub(InvoiceService::class);
        $invoiceService->method('buildAppartmentPositions')->willReturn([$room]);
        $invoiceService->method('buildApartmentModifierPositions')->willReturn([$surcharge]);
        $invoiceService->method('buildMiscPositions')->willReturn([$breakfast]);

        $params = $this->createService($invoiceService)->buildTemplateRenderParams(new Template(), [new Reservation()]);

        self::assertSame([$surcharge], $params['apartmentModifierPositions']);
        self::assertSame([$breakfast], $params['miscPositions']);
        self::assertSame(500.0, $params['sumApartmentRaw']); // 4 × 80 + 12 × 15
        self::assertSame('500,00', $params['sumApartment']);
        self::assertSame('540,00', $params['totalPrice']);
    }

    public function testTheAppliedPriceRulesCoverAllReservationsOfTheTemplate(): void
    {
        $invoiceService = $this->createStub(InvoiceService::class);
        $first = new Reservation();
        $second = new Reservation();
        $pricePromises = $this->createStub(PricePromiseService::class);
        $pricePromises->method('appliedRuleNames')->willReturnMap([
            [$first, ['Wochenende']],
            [$second, ['Frühbucher', 'Wochenende']],
        ]);

        $params = $this->createService($invoiceService, $pricePromises)->buildTemplateRenderParams(new Template(), [$first, $second]);

        self::assertSame(['Wochenende', 'Frühbucher'], $params['appliedPriceRuleNames']);
    }

    private function createService(InvoiceService $invoiceService, ?PricePromiseService $pricePromises = null): ReservationService
    {
        return new ReservationService(
            $this->createStub(EntityManagerInterface::class),
            new RequestStack(),
            $invoiceService,
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(GuestCategoryRepository::class),
            $this->createStub(AvailabilityService::class),
            new \App\Service\ReservationPeriodService(),
            $pricePromises ?? $this->createStub(PricePromiseService::class),
        );
    }
}
