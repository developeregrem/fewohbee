<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Price;
use App\Entity\Reservation;
use App\Repository\PriceRepository;
use App\Service\InvoiceService;
use App\Service\PriceService;
use App\Service\ReservationService;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class ReservationServiceMiscDefaultActivationTest extends TestCase
{
    public function testMiscPricesInCreationUsesDefaultActivationAndActiveFlag(): void
    {
        $priceEnabledByDefault = $this->createPrice(1, true, true);
        $priceDisabledByDefault = $this->createPrice(2, true, false);
        $priceInactive = $this->createPrice(3, false, true);

        $priceService = $this->createMock(PriceService::class);
        $priceService
            ->expects(self::once())
            ->method('getUniquePricesForReservations')
            ->with(self::isArray(), 1)
            ->willReturn(new ArrayCollection([
                $priceEnabledByDefault,
                $priceDisabledByDefault,
                $priceInactive,
            ]));

        $invoiceService = $this->createMock(InvoiceService::class);

        $requestStack = $this->createRequestStack();
        $invoiceService
            ->expects(self::once())
            ->method('prefillMiscPositionsWithReservations')
            ->with(self::isArray(), $requestStack, true)
            ->willReturnCallback(static function (array $reservations, RequestStack $stack): void {
                $stack->getSession()->set('invoicePositionsMiscellaneous', []);
            });

        $reservationService = $this->service($this->createStub(EntityManagerInterface::class), $requestStack, $invoiceService);

        $reservationService->getMiscPricesInCreation(
            $invoiceService,
            [new Reservation()],
            $priceService,
            $requestStack
        );

        self::assertSame([1], $requestStack->getSession()->get(ReservationService::SESSION_CREATION_PRICES));
    }

    public function testThePriceSelectionOfAnExistingDraftIsRestoredInItsOriginalOrder(): void
    {
        $requestStack = $this->createRequestStack();
        $session = $requestStack->getSession();
        $session->set(ReservationService::SESSION_CREATION_PRICES, new ArrayCollection([
            $this->createPrice(2, true, false),
            $this->createPrice(1, true, false),
        ]));
        $first = $this->createPrice(1, true, false);
        $second = $this->createPrice(2, true, false);
        $repository = $this->createMock(PriceRepository::class);
        $repository->expects(self::once())->method('findBy')->with(['id' => [2, 1]])->willReturn([$first, $second]);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $service = $this->service($em, $requestStack, $this->createStub(InvoiceService::class));

        self::assertSame([$second, $first], $service->getPricesInCreation($requestStack));
        self::assertSame([2, 1], $session->get(ReservationService::SESSION_CREATION_PRICES));
    }

    private function service(EntityManagerInterface $em, RequestStack $requestStack, InvoiceService $invoiceService): ReservationService
    {
        return new ReservationService(
            $em,
            $requestStack,
            $invoiceService,
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(\App\Repository\GuestCategoryRepository::class),
            $this->createStub(\App\Service\AvailabilityService::class),
            new \App\Service\ReservationPeriodService(),
            $this->createStub(\App\Service\Pricing\PricePromiseService::class),
        );
    }

    private function createRequestStack(): RequestStack
    {
        $session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($session);

        $requestStack = new RequestStack();
        $requestStack->push($request);

        return $requestStack;
    }

    private function createPrice(int $id, bool $active, bool $defaultActive): Price
    {
        $price = new Price();
        $price->setId($id);
        $price->setActive($active);
        $price->setIsDefaultActiveInReservationCreation($defaultActive);

        return $price;
    }
}
