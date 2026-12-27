<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Appartment;
use App\Entity\Customer;
use App\Entity\CustomerAddresses;
use App\Entity\Enum\PublicBookingMode;
use App\Entity\OnlineBookingConfig;
use App\Entity\Reservation;
use App\Entity\ReservationOrigin;
use App\Entity\ReservationStatus;
use App\Service\OnlineBooking\OnlineBookingConfigService;
use App\Service\OnlineBooking\PublicBookingService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * A booking with the e-mail address of a known guest is theirs and changes nothing stored about
 * them; what was given differently is noted on the reservation for the host.
 */
final class PublicBookingKnownGuestTest extends KernelTestCase
{
    private const NOTE = 'Angaben aus der Online-Buchung, die vom gespeicherten Gast abweichen: ';

    private Appartment $room;
    private Customer $guest;
    private string $email;
    /** @var list<Reservation> */
    private array $booked = [];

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

        $this->email = 'known-'.bin2hex(random_bytes(4)).'@example.com';
        $address = new CustomerAddresses();
        $address->setType('CUSTOMER_ADDRESS_TYPE_PRIVATE');
        $address->setEmail($this->email);
        $address->setAddress('Alte Straße 1');
        $address->setZip('10115');
        $address->setCity('Berlin');
        $address->setCountry('DE');
        $this->guest = new Customer();
        $this->guest->setSalutation('Herr');
        $this->guest->setFirstname('Max');
        $this->guest->setLastname('Testkandidat');
        $this->guest->addCustomerAddress($address);
        $this->em()->persist($address);
        $this->em()->persist($this->guest);
        $this->em()->flush();
    }

    protected function tearDown(): void
    {
        foreach ([...$this->booked, ...$this->guest->getCustomerAddresses(), $this->guest] as $entity) {
            $this->em()->remove($entity);
        }
        $this->em()->flush();
        parent::tearDown();
    }

    public function testMissingContactDetailsAreFilledInWithoutANote(): void
    {
        $reservation = $this->book(['phone' => '0171 23456', 'comment' => 'Late arrival']);

        self::assertSame($this->guest, $reservation->getBooker());
        self::assertSame('Late arrival', $reservation->getRemark());
        self::assertSame('0171 23456', $this->address()->getPhone());
    }

    public function testANewAddressIsNotedBelowTheCommentInTheHostsLanguage(): void
    {
        $reservation = $this->book(['address' => 'Neue Allee 9', 'zip' => '80331', 'city' => 'München', 'comment' => 'Late arrival']);

        self::assertSame("Late arrival\n\n".self::NOTE.'Neue Allee 9, 80331 München', $reservation->getRemark());
        self::assertSame('Alte Straße 1', $this->address()->getAddress());
    }

    public function testDetailsOfSomebodyElseAreNotedAndNotFilledIn(): void
    {
        $reservation = $this->book(['salutation' => 'Frau', 'firstname' => 'Erika', 'lastname' => 'Schulz', 'phone' => '0172 99999']);

        self::assertSame($this->guest, $reservation->getBooker());
        self::assertSame(self::NOTE.'Frau Erika Schulz, 0172 99999', $reservation->getRemark());
        self::assertSame('Testkandidat', $this->guest->getLastname());
        self::assertNull($this->address()->getPhone());
    }

    /** @param array<string, string> $details given differently from what is stored about the guest */
    private function book(array $details): Reservation
    {
        $arrival = new \DateTimeImmutable('first day of +9 months')->setTime(0, 0);
        $booker = $details + [
            'salutation' => 'Herr', 'firstname' => 'Max', 'lastname' => 'Testkandidat', 'email' => strtoupper($this->email),
            'address' => 'Alte Str. 1', 'zip' => '10115', 'city' => 'Berlin', 'country' => 'DE',
        ];
        // The guest books in English, the note is for the host.
        $result = self::getContainer()->get(LocaleSwitcher::class)->runWithLocale('en', fn (): array => self::getContainer()->get(PublicBookingService::class)->createBooking(
            $arrival, $arrival->modify('+2 days'), 1, 1,
            ['category:'.$this->room->getRoomCategory()?->getId() => [1 => 1]],
            $booker,
            calendarRoom: $this->room,
        ));
        $this->booked = array_values($result['reservations']);
        self::assertCount(1, $this->booked);

        return $this->booked[0];
    }

    private function address(): CustomerAddresses
    {
        $address = $this->guest->getCustomerAddresses()->first();
        self::assertInstanceOf(CustomerAddresses::class, $address);

        return $address;
    }

    /** Online booking in calendar mode with this one room released. */
    private function useConfig(): void
    {
        $config = new OnlineBookingConfig();
        $config->setEnabled(true);
        $config->setMode(PublicBookingMode::CALENDAR);
        $status = $this->em()->getRepository(ReservationStatus::class)->findOneBy(['isBlocking' => true]);
        $service = $this->createStub(OnlineBookingConfigService::class);
        $service->method('getConfig')->willReturn($config);
        $service->method('getAllowedRoomIds')->willReturn([(int) $this->room->getId()]);
        $service->method('getAllowedSubsidiaryIds')->willReturn([(int) $this->room->getObject()->getId()]);
        $service->method('getReservationOrigin')->willReturn($this->em()->getRepository(ReservationOrigin::class)->findOneBy([]));
        $service->method('getBookingStatus')->willReturn($status);
        $service->method('getInquiryStatus')->willReturn($status);
        self::getContainer()->set(OnlineBookingConfigService::class, $service);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
