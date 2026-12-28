<?php

declare(strict_types=1);

namespace App\Tests\Unit\OnlineBooking;

use App\Entity\Customer;
use App\Entity\CustomerAddresses;
use App\Service\OnlineBooking\KnownGuestDetails;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

/** What the host is told when an online booking gives other details than its guest is stored with. */
final class KnownGuestDetailsTest extends TestCase
{
    private const GIVEN = [
        'salutation' => 'Herr', 'firstname' => 'Max', 'lastname' => 'Müller', 'company' => '',
        'address' => 'Alte Straße 1', 'zip' => '10115', 'city' => 'Berlin', 'country' => 'DE', 'phone' => '',
    ];

    /** @param array<string, string> $changes */
    #[DataProvider('differences')]
    public function testTheNoteNamesWhatDiffers(array $changes, string $expected): void
    {
        self::assertSame('Abweichend: '.$expected, $this->details()->noteOnDifferences($this->guest(), $changes + self::GIVEN));
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function differences(): iterable
    {
        yield 'moved' => [['address' => 'Neue Allee 9', 'zip' => '80331', 'city' => 'München'], 'Neue Allee 9, 80331 München'];
        yield 'moved abroad' => [['address' => 'Ring 2', 'zip' => '1010', 'city' => 'Wien', 'country' => 'AT'], 'Ring 2, 1010 Wien, Österreich'];
        yield 'partner' => [['salutation' => 'Frau', 'firstname' => 'Erika'], 'Frau Erika Müller'];
        yield 'colleague' => [['lastname' => 'Schulz', 'company' => 'Bau GmbH', 'phone' => '0172 99999'], 'Herr Max Schulz, Bau GmbH, 0172 99999'];
        yield 'other phone number' => [['phone' => '030 555555'], '030 555555'];
        yield 'line breaks do not leave their detail' => [['address' => "Neue\nAllee 9"], 'Neue Allee 9, 10115 Berlin'];
    }

    /** @param array<string, string> $changes */
    #[DataProvider('sameDetails')]
    public function testTheSameDetailsWrittenDifferentlyNeedNoNote(array $changes): void
    {
        self::assertNull($this->details()->noteOnDifferences($this->guest(), $changes + self::GIVEN));
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function sameDetails(): iterable
    {
        yield 'unchanged' => [[]];
        yield 'case and spaces' => [['firstname' => ' max', 'city' => 'BERLIN ']];
        yield 'umlaut written out' => [['lastname' => 'Mueller']];
        yield 'street abbreviated' => [['address' => 'Alte Str. 1']];
        yield 'other salutation only' => [['salutation' => 'Divers']];
        yield 'phone with country code' => [['phone' => '+49 (171) 23456']];
        yield 'second stored address' => [['company' => 'Müller KG', 'address' => 'Werkstr. 7', 'zip' => '14467', 'city' => 'Potsdam']];
    }

    public function testANameNotStoredYetFitsAnyBooker(): void
    {
        $guest = $this->guest();
        $guest->setFirstname(null);

        self::assertTrue($this->details()->isSamePerson($guest, self::GIVEN));
        self::assertFalse($this->details()->isSamePerson($guest, ['lastname' => 'Schulz'] + self::GIVEN));
    }

    private function guest(): Customer
    {
        $home = new CustomerAddresses();
        $home->setAddress('Alte Straße 1');
        $home->setZip('10115');
        $home->setCity('Berlin');
        $home->setCountry('DE');
        $home->setMobilePhone('0171 23456');
        $work = new CustomerAddresses();
        $work->setCompany('Müller KG');
        $work->setAddress('Werkstraße 7');
        $work->setZip('14467');
        $work->setCity('Potsdam');
        $work->setCountry('DE');
        $guest = new Customer();
        $guest->setSalutation('Herr');
        $guest->setFirstname('Max');
        $guest->setLastname('Müller');
        $guest->addCustomerAddress($home);
        $guest->addCustomerAddress($work);

        return $guest;
    }

    private function details(): KnownGuestDetails
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['online_booking.remark.different_details' => 'Abweichend: %details%'], 'de');

        return new KnownGuestDetails($translator, 'de');
    }
}
