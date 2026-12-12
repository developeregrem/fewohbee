<?php

declare(strict_types=1);

namespace App\Tests\Unit\GuestCheckIn;

use App\Entity\Customer;
use App\Entity\CustomerAddresses;
use App\Entity\Enum\GuestCheckInFieldMode;
use App\Entity\Enum\IDCardType;
use App\Entity\GuestCheckInConfig;
use App\Entity\Reservation;
use App\Service\GuestCheckIn\GuestCheckInConfigService;
use App\Service\GuestCheckIn\GuestCheckInMissingData;
use App\Service\GuestCheckIn\GuestCheckInMissingDataService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class GuestCheckInMissingDataServiceTest extends TestCase
{
    private int $nextId = 1;

    public function testTheMainGuestIsAskedForMoreThanTheCompanions(): void
    {
        $booker = $this->guest('Main');
        $companion = $this->guest('Companion');
        $reservation = $this->reservation(2, $booker, [$booker, $companion]);

        $missing = $this->service($this->config())->find([$reservation])[$reservation->getId()];

        self::assertSame([GuestCheckInMissingData::BIRTHDAY, GuestCheckInMissingData::NATIONALITY, GuestCheckInMissingData::ID_DOCUMENT, GuestCheckInMissingData::ADDRESS, GuestCheckInMissingData::CONTACT], $missing->fieldsOf($booker));
        self::assertSame([GuestCheckInMissingData::BIRTHDAY, GuestCheckInMissingData::NATIONALITY], $missing->fieldsOf($companion));
        self::assertFalse($missing->lacksGuests());
    }

    public function testOnlyRequiredFieldsCount(): void
    {
        $config = $this->config()
            ->setBirthdayMode(GuestCheckInFieldMode::OPTIONAL)
            ->setNationalityMode(GuestCheckInFieldMode::HIDDEN)
            ->setIdDocumentMode(GuestCheckInFieldMode::OPTIONAL)
            ->setContactMode(GuestCheckInFieldMode::OPTIONAL);
        $booker = $this->guest('Main');
        $reservation = $this->reservation(1, $booker, [$booker]);

        $missing = $this->service($config)->find([$reservation]);

        self::assertSame([GuestCheckInMissingData::ADDRESS], $missing[$reservation->getId()]->fieldsOf($booker));
    }

    public function testACompleteStayIsLeftOut(): void
    {
        $booker = $this->guest('Main', complete: true);
        $reservation = $this->reservation(1, $booker, [$booker]);

        self::assertSame([], $this->service($this->config())->find([$reservation]));
    }

    public function testWithoutTheBookerAmongTheGuestsTheFirstGuestIsTheMainGuest(): void
    {
        $booker = $this->guest('Booker');
        $first = $this->guest('First');
        $second = $this->guest('Second');
        $reservation = $this->reservation(2, $booker, [$first, $second]);

        $missing = $this->service($this->config())->find([$reservation])[$reservation->getId()];

        self::assertContains(GuestCheckInMissingData::ID_DOCUMENT, $missing->fieldsOf($first));
        self::assertNotContains(GuestCheckInMissingData::ID_DOCUMENT, $missing->fieldsOf($second));
        self::assertSame([], $missing->fieldsOf($booker), 'The booker does not stay.');
    }

    public function testWithoutGuestsTheBookerIsCheckedAndTheGuestsCounted(): void
    {
        $booker = $this->guest('Booker');
        $reservation = $this->reservation(3, $booker, []);

        $missing = $this->service($this->config()->setCompanionsMode(GuestCheckInFieldMode::REQUIRED))->find([$reservation])[$reservation->getId()];

        self::assertContains(GuestCheckInMissingData::ID_DOCUMENT, $missing->fieldsOf($booker));
        self::assertSame([0, 3], [$missing->recordedGuests, $missing->bookedGuests]);
        self::assertTrue($missing->lacksGuests());
        self::assertTrue($missing->allGuestsRequired);
    }

    /** Without the online check-in no field is due; the count of recorded guests stays. */
    public function testWithTheCheckInOffOnlyTheGuestsAreCounted(): void
    {
        $booker = $this->guest('Main');
        $reservation = $this->reservation(2, $booker, [$booker]);

        $missing = $this->service($this->config()->setEnabled(false))->find([$reservation])[$reservation->getId()];

        self::assertSame([], $missing->fieldsByGuest);
        self::assertSame([1, 2], [$missing->recordedGuests, $missing->bookedGuests]);
        self::assertFalse($missing->allGuestsRequired);
    }

    private function service(GuestCheckInConfig $config): GuestCheckInMissingDataService
    {
        $configService = $this->createStub(GuestCheckInConfigService::class);
        $configService->method('findConfig')->willReturn($config);

        return new GuestCheckInMissingDataService($configService, $this->createStub(EntityManagerInterface::class));
    }

    /** Every field group required, the companions optional. */
    private function config(): GuestCheckInConfig
    {
        return (new GuestCheckInConfig())
            ->setEnabled(true)
            ->setBirthdayMode(GuestCheckInFieldMode::REQUIRED)
            ->setNationalityMode(GuestCheckInFieldMode::REQUIRED)
            ->setIdDocumentMode(GuestCheckInFieldMode::REQUIRED)
            ->setAddressMode(GuestCheckInFieldMode::REQUIRED)
            ->setContactMode(GuestCheckInFieldMode::REQUIRED)
            ->setCompanionsMode(GuestCheckInFieldMode::OPTIONAL);
    }

    private function guest(string $lastname, bool $complete = false): Customer
    {
        $guest = new Customer();
        $guest->setLastname($lastname);
        $this->setId($guest);
        if ($complete) {
            $guest->setBirthday(new \DateTimeImmutable('1980-05-01'));
            $guest->setNationality('AT');
            $guest->setIdType(IDCardType::PASSPORT);
            $guest->setIDNumber('X1234567');
            $guest->addCustomerAddress((new CustomerAddresses())->setAddress('Ring 1')->setZip('1010')->setCity('Wien')->setCountry('AT')->setEmail('main@example.com')->setPhone('+43 1 234'));
        }

        return $guest;
    }

    /** @param list<Customer> $guests */
    private function reservation(int $persons, ?Customer $booker, array $guests): Reservation
    {
        $reservation = new Reservation();
        $this->setId($reservation);
        $reservation->setPersons($persons);
        $reservation->setBooker($booker);
        foreach ($guests as $guest) {
            $reservation->addCustomer($guest);
        }

        return $reservation;
    }

    private function setId(object $entity): void
    {
        (new \ReflectionProperty($entity, 'id'))->setValue($entity, $this->nextId++);
    }
}
