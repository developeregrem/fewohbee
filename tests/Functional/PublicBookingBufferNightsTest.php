<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Appartment;
use App\Entity\Customer;
use App\Entity\CustomerAddresses;
use App\Entity\Enum\PublicBookingMode;
use App\Entity\Enum\PublicBookingTheme;
use App\Entity\OnlineBookingConfig;
use App\Entity\Reservation;
use App\Entity\ReservationOrigin;
use App\Entity\ReservationStatus;
use App\Exception\PublicBookingException;
use App\Service\OnlineBooking\OnlineBookingConfigService;
use App\Service\OnlineBooking\PublicAvailabilityService;
use App\Service\OnlineBooking\PublicBookingCalendarService;
use App\Service\OnlineBooking\PublicBookingService;
use App\Service\ReservationService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Buffer nights against the real queries: the search, the offer for a room picked in the
 * calendar and the calendar itself all have to keep them, staff do not. Also covers the second
 * check when a booking is saved, against another guest who was faster.
 */
final class PublicBookingBufferNightsTest extends KernelTestCase
{
    private Appartment $room;
    private Reservation $reservation;
    private \DateTimeImmutable $arrival;
    private ?Reservation $rival = null;
    /** Runs once while a booking is under way, after its availability check */
    private ?\Closure $meanwhile = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $rooms = array_values(array_filter(
            $this->em()->getRepository(Appartment::class)->findBy(['active' => true], ['id' => 'ASC']),
            static fn (Appartment $room): bool => !$room->isMultipleOccupancy() && !$room->isEventSpace() && null !== $room->getRoomCategory(),
        ));
        self::assertNotEmpty($rooms);
        $this->room = $rooms[0];
        $this->useConfig();

        // The tenth of a month: every stay below lies in the one month the calendar loads.
        $this->arrival = new \DateTimeImmutable('first day of +8 months')->setTime(0, 0)->modify('+9 days');
        $this->reservation = $this->reserve($this->arrival, $this->arrival->modify('+5 days'));
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $this->room->getRoomCategory()?->setBufferNights(0);
        $em->remove($this->reservation);
        if (null !== $this->rival) {
            $em->remove($this->rival);
        }
        $em->flush();
        parent::tearDown();
    }

    public function testWithoutBufferGuestsMayArriveOnADepartureDay(): void
    {
        self::assertTrue($this->isOffered(5, 7));
        self::assertTrue($this->isOffered(-2, 0));
    }

    public function testABufferNightKeepsArrivalAndDepartureOnDifferentDays(): void
    {
        $this->room->getRoomCategory()?->setBufferNights(1);
        $this->em()->flush();

        self::assertFalse($this->isOffered(5, 7), 'arrival on the departure day');
        self::assertTrue($this->isOffered(6, 8), 'arrival the day after');
        self::assertFalse($this->isOffered(-2, 0), 'departure on the arrival day');
        self::assertTrue($this->isOffered(-3, -1), 'departure the day before');
    }

    public function testStaffMayStillBookBackToBack(): void
    {
        $this->room->getRoomCategory()?->setBufferNights(1);
        $this->em()->flush();

        self::assertTrue(self::getContainer()->get(ReservationService::class)->isApartmentAvailable($this->day(5), $this->day(7), $this->room, 1));
    }

    /** The guest stays from day 10 to 12 while somebody else gets the room in the same moment. */
    #[DataProvider('rivalStays')]
    public function testARoomTakenDuringTheBookingIsNotBookedAgain(int $bufferNights, int $from, int $to): void
    {
        $this->room->getRoomCategory()?->setBufferNights($bufferNights);
        $this->em()->flush();
        self::assertTrue($this->isOffered(10, 12));
        $before = $this->em()->getRepository(Reservation::class)->count([]);
        $this->meanwhile = function () use ($from, $to): void {
            $this->rival = $this->reserve($this->day($from), $this->day($to));
        };

        $this->assertBookingIsRefused('online_booking.error.room_type_no_longer_available');

        self::assertNotNull($this->rival);
        self::assertSame($before + 1, $this->em()->getRepository(Reservation::class)->count([]), 'Only the other guest has a reservation.');
        self::assertFalse($this->em()->getConnection()->isTransactionActive());
    }

    public function testAPriceChangedMeanwhileLeavesNoGuestDataBehind(): void
    {
        $this->assertBookingIsRefused('online_booking.error.price_changed', quotedTotal: 1);
    }

    /** Tries to book day 10 to 12: the guest gets the error, and nothing about them is stored. */
    private function assertBookingIsRefused(string $error, ?int $quotedTotal = null): void
    {
        $email = 'refused-'.bin2hex(random_bytes(4)).'@example.com';
        $customers = $this->em()->getRepository(Customer::class)->count([]);

        try {
            self::getContainer()->get(PublicBookingService::class)->createBooking(
                $this->day(10), $this->day(12), 1, 1,
                ['category:'.$this->room->getRoomCategory()?->getId() => [1 => 1]],
                ['salutation' => 'Frau', 'firstname' => 'Zu', 'lastname' => 'Spät', 'email' => $email, 'address' => 'Weg 1', 'zip' => '12345', 'city' => 'Ort', 'country' => 'DE'],
                calendarRoom: $this->room,
                quotedTotal: $quotedTotal,
            );
            self::fail('The booking must be refused.');
        } catch (PublicBookingException $e) {
            self::assertSame($error, $e->getMessage());
        }

        self::assertSame(0, $this->em()->getRepository(CustomerAddresses::class)->count(['email' => $email]), 'No address may be kept.');
        self::assertSame($customers, $this->em()->getRepository(Customer::class)->count([]));
    }

    /** @return iterable<string, array{int, int, int}> */
    public static function rivalStays(): iterable
    {
        yield 'the same nights' => [0, 10, 12];
        yield 'up to the arrival day, with a buffer night' => [1, 8, 10];
    }

    /** Asks all three public paths, which must agree, for a stay relative to the reservation's arrival. */
    private function isOffered(int $from, int $to): bool
    {
        $availability = self::getContainer()->get(PublicAvailabilityService::class);
        $calendar = self::getContainer()->get(PublicBookingCalendarService::class)
            ->getAvailability((string) $this->room->getUuid(), $this->arrival->format('Y-m'), 1);
        self::assertNotNull($calendar);

        // Only this room is released, so any row of the search is this room.
        $inSearch = [] !== $availability->getAvailability($this->day($from), $this->day($to), 1, 1);
        $forRoom = [] !== $availability->getAvailabilityForRoom($this->room, $this->day($from), $this->day($to));
        $inCalendar = array_all(range($from, $to - 1), fn (int $night): bool => $calendar->nights[$this->day($night)->format('Y-m-d')]);

        self::assertSame($inSearch, $forRoom, 'Search and room offer must agree.');
        self::assertSame($inSearch, $inCalendar, 'Search and calendar must agree.');

        return $inSearch;
    }

    private function day(int $offset): \DateTimeImmutable
    {
        return $this->arrival->modify(sprintf('%+d days', $offset));
    }

    private function reserve(\DateTimeImmutable $from, \DateTimeImmutable $to): Reservation
    {
        $em = $this->em();
        $reservation = new Reservation();
        $reservation->setAppartment($this->room);
        $reservation->setStartDate(\DateTime::createFromImmutable($from));
        $reservation->setEndDate(\DateTime::createFromImmutable($to));
        $reservation->setPersons(1);
        $reservation->setReservationStatus($em->getRepository(ReservationStatus::class)->findOneBy(['isBlocking' => true]));
        $reservation->setReservationOrigin($em->getRepository(ReservationOrigin::class)->findOneBy([]));
        $reservation->setUuid(Uuid::v4());
        $em->persist($reservation);
        $em->flush();

        return $reservation;
    }

    /** Online booking in calendar mode with this one room released. */
    private function useConfig(): void
    {
        $config = new OnlineBookingConfig();
        $config->setEnabled(true);
        $config->setTheme(PublicBookingTheme::MODERN);
        $config->setMode(PublicBookingMode::CALENDAR);
        $service = $this->createStub(OnlineBookingConfigService::class);
        $service->method('getConfig')->willReturn($config);
        $service->method('getAllowedRoomIds')->willReturn([(int) $this->room->getId()]);
        $service->method('getAllowedSubsidiaryIds')->willReturn([(int) $this->room->getObject()->getId()]);
        $service->method('getReservationOrigin')->willReturn($this->em()->getRepository(ReservationOrigin::class)->findOneBy([]));
        $status = $this->em()->getRepository(ReservationStatus::class)->findOneBy(['isBlocking' => true]);
        $service->method('getBookingStatus')->willReturn($status);
        // Asked twice per booking: to check the configuration, and after the availability check.
        $calls = 0;
        $service->method('getInquiryStatus')->willReturnCallback(function () use (&$calls, $status): ?ReservationStatus {
            if (2 === ++$calls && null !== $this->meanwhile) {
                ($this->meanwhile)();
            }

            return $status;
        });
        self::getContainer()->set(OnlineBookingConfigService::class, $service);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
