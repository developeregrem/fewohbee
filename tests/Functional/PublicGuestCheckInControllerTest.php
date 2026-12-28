<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Dto\GuestCheckIn\GuestCheckInApplyRequest;
use App\Entity\Appartment;
use App\Entity\AppSettings;
use App\Entity\Customer;
use App\Entity\CustomerAddresses;
use App\Entity\Enum\GuestCheckInFieldMode;
use App\Entity\Enum\GuestCheckInStatus;
use App\Entity\Enum\IDCardType;
use App\Entity\Enum\RoomCategoryKind;
use App\Entity\GuestCheckIn;
use App\Entity\GuestCheckInConfig;
use App\Entity\Price;
use App\Entity\Reservation;
use App\Entity\ReservationOrigin;
use App\Entity\ReservationStatus;
use App\Entity\RoomCategory;
use App\Entity\Subsidiary;
use App\Entity\User;
use App\Service\GuestCheckIn\GuestCheckInApplyService;
use App\Service\GuestCheckIn\GuestCheckInLinkService;
use App\Service\GuestCheckIn\GuestCheckInRateLimiter;
use App\Service\GuestCheckIn\GuestCheckInTokenSigner;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie as BrowserKitCookie;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\Uid\Uuid;

/**
 * The public check-in page: nothing without a valid link, nothing but the house name before the
 * booking-details check, and guest input never reaches the guest records directly.
 */
final class PublicGuestCheckInControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private ?int $reservationId = null;
    private ?int $bookerId = null;
    private ?int $extraPriceId = null;
    private ?int $hallId = null;
    private ?int $hallCategoryId = null;
    /** @var list<int> further customers created by a test */
    private array $extraCustomerIds = [];
    private string $start;
    private string $end;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
        $this->start = (new \DateTimeImmutable('+10 days'))->format('Y-m-d');
        $this->end = (new \DateTimeImmutable('+12 days'))->format('Y-m-d');

        $config = $this->em()->getRepository(GuestCheckInConfig::class)->findOneBy([]) ?? throw new \RuntimeException('Config row missing.');
        // Independent of what other tests left behind: every group shown, ID and contact optional.
        $config->setEnabled(true)
            ->setExtrasEnabled(true)
            ->setAddressMode(GuestCheckInFieldMode::REQUIRED)
            ->setBirthdayMode(GuestCheckInFieldMode::REQUIRED)
            ->setNationalityMode(GuestCheckInFieldMode::REQUIRED)
            ->setIdDocumentMode(GuestCheckInFieldMode::OPTIONAL)
            ->setContactMode(GuestCheckInFieldMode::OPTIONAL)
            ->setCompanionsMode(GuestCheckInFieldMode::OPTIONAL)
            ->setCompanyMode(GuestCheckInFieldMode::HIDDEN);
        $this->em()->getRepository(AppSettings::class)->findOneBy([])?->setPublicBaseUrl('https://fewohbee.example.com');
        $this->em()->flush();
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $connection = $em->getConnection();
        if (null !== $this->reservationId) {
            $connection->executeStatement('DELETE FROM guest_check_in WHERE reservation_id = ?', [$this->reservationId]);
            $connection->executeStatement('DELETE FROM reservations_has_customers WHERE reservation_id = ?', [$this->reservationId]);
            $connection->executeStatement('DELETE FROM reservation_price WHERE reservation_id = ?', [$this->reservationId]);
            $connection->executeStatement('DELETE FROM reservations WHERE id = ?', [$this->reservationId]);
        }
        if (null !== $this->hallId) {
            $em->clear();
            $em->remove($em->find(Appartment::class, $this->hallId));
            $em->flush();
            $em->remove($em->find(RoomCategory::class, $this->hallCategoryId));
            $em->flush();
        }
        if (null !== $this->extraPriceId) {
            $connection->executeStatement('DELETE FROM prices_has_reservation_origins WHERE price_id = ?', [$this->extraPriceId]);
            $connection->executeStatement('DELETE FROM prices WHERE id = ?', [$this->extraPriceId]);
        }
        foreach (array_filter([$this->bookerId, ...$this->extraCustomerIds]) as $customerId) {
            $addressIds = $connection->fetchFirstColumn('SELECT customer_addresses_id FROM customer_has_address WHERE customer_id = ?', [$customerId]);
            $connection->executeStatement('DELETE FROM customer_has_address WHERE customer_id = ?', [$customerId]);
            foreach ($addressIds as $addressId) {
                $connection->executeStatement('DELETE FROM customer_addresses WHERE id = ?', [$addressId]);
            }
            $connection->executeStatement('DELETE FROM customers WHERE id = ?', [$customerId]);
        }
        $connection->executeStatement("UPDATE guest_check_in_config SET enabled = 0, extras_enabled = 1, translations = NULL, company_mode = 'hidden'");
        $connection->executeStatement('UPDATE app_settings SET public_base_url = NULL, guest_locales = NULL');
        parent::tearDown();
    }

    public function testGateShowsOnlyTheHouseAndSetsNoCookie(): void
    {
        $path = $this->linkPath($this->createReservation());

        $crawler = $this->client->request('GET', $path);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[name="guest_check_in_verification"] input[name="guest_check_in_verification[lastname]"]');
        self::assertSelectorNotExists('form[name="guest_check_in"]');
        self::assertStringNotContainsString('Müller', $crawler->html());
        self::assertSame([], $this->client->getResponse()->headers->getCookies());
        $this->assertPrivacyHeaders();
    }

    public function testForgedAndRevokedLinksGetTheSameNeutralPage(): void
    {
        $reservation = $this->createReservation();
        $path = $this->linkPath($reservation);
        self::getContainer()->get(GuestCheckInLinkService::class)->regenerate($reservation);

        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(404);
        $revoked = (string) $this->client->getResponse()->getContent();
        $this->assertPrivacyHeaders();

        $this->client->request('GET', '/checkin/'.str_repeat('A', GuestCheckInTokenSigner::TOKEN_LENGTH));
        self::assertResponseStatusCodeSame(404);
        self::assertSame($revoked, (string) $this->client->getResponse()->getContent());
    }

    public function testWrongBookingDetailsSetNoCookie(): void
    {
        $path = $this->linkPath($this->createReservation());

        $this->verify($path, 'Schmidt');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-test="verify-failed"]');
        self::assertSame([], $this->client->getResponse()->headers->getCookies());
    }

    public function testCorrectDetailsOpenTheFormWithAStrictPathCookie(): void
    {
        $path = $this->linkPath($this->createReservation());

        // Spelling variants of the stored "Müller" are accepted.
        $this->verify($path, 'mueller');

        self::assertResponseStatusCodeSame(303);
        $cookies = $this->client->getResponse()->headers->getCookies();
        self::assertCount(1, $cookies);
        self::assertSame($path, $cookies[0]->getPath());
        self::assertTrue($cookies[0]->isHttpOnly());
        self::assertSame(Cookie::SAMESITE_STRICT, $cookies[0]->getSameSite());

        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[name="guest_check_in"]');
        // Main guest plus one fellow traveller, each in a block of their own.
        self::assertSelectorCount(2, 'details.fhb-gci-person');
        $number = (string) $this->em()->find(Reservation::class, $this->reservationId)?->getAppartment()?->getNumber();
        $facts = $crawler->filter('.fhb-gci-facts')->text();
        self::assertStringContainsString($number.' · ', $facts);
        self::assertMatchesRegularExpression('/2 (Nächte|nights)/', $facts);
    }

    public function testSubmissionIsStoredWithoutTouchingGuestRecords(): void
    {
        $reservation = $this->createReservation();
        $path = $this->linkPath($reservation);
        $this->verify($path, 'Müller');
        $crawler = $this->client->followRedirect();

        $form = $crawler->filter('form[name="guest_check_in"]')->form();
        $form['guest_check_in[arrivalTime]'] = '18:00';
        $form['guest_check_in[mainGuest][salutation]'] = 'Frau';
        $form['guest_check_in[mainGuest][firstname]'] = 'Anna';
        $form['guest_check_in[mainGuest][lastname]'] = 'Müller';
        $form['guest_check_in[mainGuest][birthday]'] = '1980-05-01';
        $form['guest_check_in[mainGuest][nationality]'] = 'AT';
        $form['guest_check_in[mainGuest][street]'] = 'Hauptstraße 1';
        $form['guest_check_in[mainGuest][zip]'] = '1010';
        $form['guest_check_in[mainGuest][city]'] = 'Wien';
        $form['guest_check_in[mainGuest][country]'] = 'AT';
        $form['guest_check_in[mainGuest][idType]'] = 'customer.id.type.passport';
        $form['guest_check_in[mainGuest][idNumber]'] = 'P1234567';
        $form['guest_check_in[companions][0][salutation]'] = 'Herr';
        $form['guest_check_in[companions][0][firstname]'] = 'Max';
        $form['guest_check_in[companions][0][lastname]'] = 'Müller';
        $form['guest_check_in[companions][0][birthday]'] = '1982-02-02';
        $form['guest_check_in[companions][0][nationality]'] = 'AT';
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(303);
        $this->em()->clear();
        $checkIn = $this->checkIn();
        self::assertSame(GuestCheckInStatus::SUBMITTED, $checkIn->getStatus());
        self::assertSame('P1234567', $checkIn->getPayload()['mainGuest']['idNumber'] ?? null);
        self::assertSame('Max', $checkIn->getPayload()['companions'][0]['firstname'] ?? null);
        // The stored wording, whatever language the guest read the form in.
        self::assertSame('Herr', $checkIn->getPayload()['companions'][0]['salutation'] ?? null);

        $stored = $this->em()->find(Reservation::class, $reservation->getId());
        self::assertSame('18:00', $stored?->getArrivalTime()?->format('H:i'));
        $booker = $this->em()->find(Customer::class, $this->bookerId);
        self::assertNull($booker?->getBirthday(), 'The public form never writes guest records.');
        self::assertNull($booker->getNationality());
        self::assertCount(1, $stored->getCustomers());

        // The stay page shows names and time, never the ID number.
        $crawler = $this->client->followRedirect();
        self::assertSelectorExists('[data-test="checkin-sent"]');
        self::assertSelectorTextContains('.fhb-gci-checklist', '18:00');
        self::assertStringContainsString('Max Müller', $crawler->html());
        self::assertStringNotContainsString('P1234567', $crawler->html());
        self::assertSelectorNotExists('form[name="guest_check_in"]');
        self::assertSelectorExists('.fhb-actions a[href*="edit=1"]');
    }

    public function testCompanyDetailsAreOnlyAskedWhenOfferedAndNeedAName(): void
    {
        $reservation = $this->createReservation();
        $path = $this->linkPath($reservation);
        $this->verify($path, 'Müller');
        $crawler = $this->client->followRedirect();
        self::assertCount(0, $crawler->filter('[name="guest_check_in[mainGuest][company]"]'), 'Off by default.');

        $config = $this->em()->getRepository(GuestCheckInConfig::class)->findOneBy([]) ?? throw new \RuntimeException('Config row missing.');
        $config->setCompanyMode(GuestCheckInFieldMode::OPTIONAL);
        $this->em()->flush();
        $crawler = $this->client->request('GET', $path);
        self::assertSelectorExists('details.fhb-gci-address:not([open]) [name="guest_check_in[mainGuest][company]"]');

        $form = $crawler->filter('form[name="guest_check_in"]')->form();
        $this->fillMainGuest($form);
        $form['guest_check_in[mainGuest][vatId]'] = 'DE123456789';
        $crawler = $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('details.fhb-gci-address[open] #guest_check_in_mainGuest_company_error1');

        $form = $crawler->filter('form[name="guest_check_in"]')->form();
        $form['guest_check_in[mainGuest][company]'] = 'Muster GmbH';
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(303);
        $this->em()->clear();
        self::assertSamePayloadFields(['name' => 'Muster GmbH', 'vatId' => 'DE123456789', 'address' => null], $this->checkIn()->getPayload()['mainGuest']['company'] ?? null);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.fhb-gci-checklist', 'Muster GmbH');
    }

    public function testCompanionWithOnlyACountryOnFileNeedsNoAddress(): void
    {
        $reservation = $this->createReservation();
        $companion = new Customer();
        $companion->setSalutation('');
        $companion->setFirstname('Swetlana');
        $companion->setLastname('Müller');
        $contact = (new CustomerAddresses())->setType('CUSTOMER_ADDRESS_TYPE_BUSINESS')->setCountry('KZ')->setEmail('swetlana@example.com');
        $this->em()->persist($contact);
        $companion->addCustomerAddress($contact);
        $this->em()->persist($companion);
        $reservation->addCustomer($companion);
        $this->em()->flush();
        $this->extraCustomerIds[] = (int) $companion->getId();
        $path = $this->linkPath($reservation);
        $this->verify($path, 'Müller');
        $crawler = $this->client->followRedirect();

        $form = $crawler->filter('form[name="guest_check_in"]')->form();
        self::assertSame('', $form['guest_check_in[companions][0][country]']->getValue(), 'No half address prefilled.');
        $form['guest_check_in[mainGuest][birthday]'] = '1980-05-01';
        $form['guest_check_in[mainGuest][nationality]'] = 'KZ';
        $form['guest_check_in[mainGuest][street]'] = 'Hauptstraße 1';
        $form['guest_check_in[mainGuest][zip]'] = '1010';
        $form['guest_check_in[mainGuest][city]'] = 'Wien';
        $form['guest_check_in[mainGuest][country]'] = 'AT';
        $form['guest_check_in[companions][0][nationality]'] = 'KZ';
        $form['guest_check_in[companions][0][birthday]'] = '1982-02-02';
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(303);
        $this->em()->clear();
        $payload = $this->checkIn()->getPayload();
        self::assertSame('Swetlana', $payload['companions'][0]['firstname'] ?? null);
        self::assertNull($payload['companions'][0]['address'] ?? null, 'Lives with the main guest.');
    }

    public function testHalfFilledCompanionAddressExplainsHowToResolveIt(): void
    {
        $reservation = $this->createReservation();
        $path = $this->linkPath($reservation);
        $this->verify($path, 'Müller');
        $crawler = $this->client->followRedirect();

        $form = $crawler->filter('form[name="guest_check_in"]')->form();
        $form['guest_check_in[companions][0][firstname]'] = 'Max';
        $form['guest_check_in[companions][0][lastname]'] = 'Müller';
        $form['guest_check_in[companions][0][city]'] = 'Graz';
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('or clear all address fields if this person lives with the main guest', (string) $this->client->getResponse()->getContent());
    }

    public function testMainGuestNeedsNoSalutationAndTheLanguageSwitchKeepsEditing(): void
    {
        $reservation = $this->createReservation();
        $path = $this->linkPath($reservation);
        $this->verify($path, 'Müller');
        $crawler = $this->client->followRedirect();

        $form = $crawler->filter('form[name="guest_check_in"]')->form();
        $form['guest_check_in[mainGuest][salutation]'] = '';
        $form['guest_check_in[mainGuest][firstname]'] = 'Anna';
        $form['guest_check_in[mainGuest][lastname]'] = 'Müller';
        $form['guest_check_in[mainGuest][birthday]'] = '1980-05-01';
        $form['guest_check_in[mainGuest][nationality]'] = 'AT';
        $form['guest_check_in[mainGuest][street]'] = 'Hauptstraße 1';
        $form['guest_check_in[mainGuest][zip]'] = '1010';
        $form['guest_check_in[mainGuest][city]'] = 'Wien';
        $form['guest_check_in[mainGuest][country]'] = 'AT';
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(303);
        self::assertNull($this->checkIn()->getPayload()['mainGuest']['salutation'] ?? null);

        $this->client->request('GET', $path, ['edit' => 1]);
        self::assertSelectorExists('form[name="guest_check_in"]');
        self::assertSelectorExists('.fhb-gci-lang button[form="guest_check_in"][formaction*="lang=en"][formaction*="edit=1"]');
    }

    public function testGuestCheckedInAtTheDeskSeesTheStayInsteadOfTheForm(): void
    {
        $reservation = $this->createReservation();
        $path = $this->linkPath($reservation);
        $this->checkIn()->markCheckedInAtDesk(new \DateTimeImmutable());
        $this->em()->flush();

        $this->verify($path, 'Müller');
        $this->client->followRedirect();

        self::assertSelectorNotExists('form[name="guest_check_in"]');
        self::assertSelectorExists('.fhb-gci-checklist');
        self::assertSelectorExists('[data-test="checkin-sent"]');
    }

    public function testSwitchingLanguageKeepsWhatWasTypedAndStoresNothing(): void
    {
        $reservation = $this->createReservation();
        $path = $this->linkPath($reservation);
        $this->verify($path, 'Müller');
        $crawler = $this->client->followRedirect();

        $form = $crawler->filter('form[name="guest_check_in"]')->form();
        $form['guest_check_in[arrivalTime]'] = '18:30';
        $form['guest_check_in[mainGuest][firstname]'] = 'Annabell';
        $form['guest_check_in[mainGuest][lastname]'] = '';
        $form['guest_check_in[companions][0][firstname]'] = 'Max';
        $switch = (string) $crawler->filter('.fhb-gci-lang button[lang="en"]')->attr('formaction');
        $crawler = $this->client->request('POST', $switch, $form->getPhpValues() + ['switch_language' => '1']);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('html[lang="en"]');
        self::assertSame('18:30', $crawler->filter('[name="guest_check_in[arrivalTime]"]')->attr('value'));
        self::assertSame('Annabell', $crawler->filter('[name="guest_check_in[mainGuest][firstname]"]')->attr('value'));
        self::assertSame('Max', $crawler->filter('[name="guest_check_in[companions][0][firstname]"]')->attr('value'));
        self::assertSelectorNotExists('[id$="_error1"]', 'The empty last name is not complained about yet.');
        self::assertSelectorNotExists('[data-test="form-invalid"]');
        $this->em()->clear();
        self::assertFalse($this->checkIn()->hasPayload());
        self::assertNull($this->em()->find(Reservation::class, $reservation->getId())?->getArrivalTime());
    }

    public function testReturningGuestFindsTheFormPrefilledButNoIdNumber(): void
    {
        $reservation = $this->createReservation();
        $booker = $reservation->getBooker();
        self::assertInstanceOf(Customer::class, $booker);
        $booker->setBirthday(new \DateTime('1980-05-01'));
        $booker->setIDNumber('P99887766');
        $address = (new CustomerAddresses())->setType('CUSTOMER_ADDRESS_TYPE_PRIVATE')->setAddress('Herrengasse 3')->setZip('8010')->setCity('Graz')->setCountry('AT');
        $this->em()->persist($address);
        $booker->addCustomerAddress($address);
        $companion = new Customer();
        $companion->setSalutation('Herr');
        $companion->setFirstname('Lena');
        $companion->setLastname('Müller');
        $this->em()->persist($companion);
        $reservation->addCustomer($companion);
        $this->em()->flush();
        $this->extraCustomerIds[] = (int) $companion->getId();

        $path = $this->linkPath($reservation);
        $this->verify($path, 'Müller');
        $crawler = $this->client->followRedirect();

        $value = static fn (string $name): ?string => $crawler->filter(sprintf('[name="%s"]', $name))->attr('value');
        self::assertSame('Anna', $value('guest_check_in[mainGuest][firstname]'));
        self::assertSame('1980-05-01', $value('guest_check_in[mainGuest][birthday]'));
        self::assertSame('Graz', $value('guest_check_in[mainGuest][city]'));
        self::assertSame('Lena', $value('guest_check_in[companions][0][firstname]'));
        $selected = $crawler->filter('[name="guest_check_in[companions][0][salutation]"] option[selected]');
        self::assertSame('Herr', $selected->attr('value'));
        self::assertSame('Mr', trim($selected->text()), 'Read in the language of the page.');
        self::assertSame('', (string) $value('guest_check_in[mainGuest][idNumber]'));
        self::assertStringNotContainsString('P99887766', $crawler->html());
        self::assertStringContainsString('•••766', $crawler->html());

        $crawler = $this->client->request('GET', $path.'?main=other');
        self::assertSame('', (string) $crawler->filter('[name="guest_check_in[mainGuest][firstname]"]')->attr('value'));
        self::assertSame('', (string) $crawler->filter('[name="guest_check_in[mainGuest][lastname]"]')->attr('value'));
        self::assertStringNotContainsString('•••766', $crawler->html());
        self::assertStringContainsString('You are entering the details of another arriving guest.', $crawler->html());

        $checkIn = $this->checkIn();
        $checkIn->recordSubmission([
            'v' => 1,
            'mainGuest' => ['firstname' => 'Anna', 'lastname' => 'Müller', 'idNumber' => 'P99887766'],
            'companions' => [],
        ], new \DateTimeImmutable());
        $this->em()->flush();
        $crawler = $this->client->request('GET', $path.'?edit=1&main=other');
        self::assertSame('', (string) $crawler->filter('[name="guest_check_in[mainGuest][firstname]"]')->attr('value'));
        self::assertStringNotContainsString('•••766', $crawler->html());
    }

    public function testAnotherArrivingGuestNeedsARequiredIdNumberOfTheirOwn(): void
    {
        [, $form] = $this->openFormWithRequiredIdNumberOnFile('?edit=1&main=other');
        $form['guest_check_in[mainGuest][firstname]'] = 'Bernd';
        $form['guest_check_in[mainGuest][lastname]'] = 'Neumann';

        $crawler = $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->checkIn()->getPayload());
        self::assertStringNotContainsString('•••766', $crawler->html());

        $form = $crawler->filter('form[name="guest_check_in"]')->form();
        $form['guest_check_in[mainGuest][idNumber]'] = 'X1234567';
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(303);
        $this->em()->clear();
        $mainGuest = $this->checkIn()->getPayload()['mainGuest'] ?? [];
        self::assertSame('Bernd', $mainGuest['firstname'] ?? null);
        self::assertSame('X1234567', $mainGuest['idNumber'] ?? null);
    }

    public function testOverwritingThePrefilledNameNeedsARequiredIdNumber(): void
    {
        [, $form] = $this->openFormWithRequiredIdNumberOnFile();
        $form['guest_check_in[mainGuest][firstname]'] = 'Bernd';
        $form['guest_check_in[mainGuest][lastname]'] = 'Neumann';

        $crawler = $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->checkIn()->getPayload());
        self::assertStringContainsString('Please enter the ID number of this person.', $crawler->html());
    }

    public function testTheGuestOnRecordKeepsTheRequiredIdNumberByLeavingItEmpty(): void
    {
        [, $form] = $this->openFormWithRequiredIdNumberOnFile();

        $this->client->submit($form);

        self::assertResponseStatusCodeSame(303);
        $this->em()->clear();
        self::assertSame('Anna', $this->checkIn()->getPayload()['mainGuest']['firstname'] ?? null);
    }

    public function testASubmittedIdNumberOnlyStaysWithTheSameName(): void
    {
        [$path, $form] = $this->openFormWithRequiredIdNumberOnFile();
        $form['guest_check_in[mainGuest][idNumber]'] = 'P11223344';
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(303);

        $form = $this->client->request('GET', $path.'?edit=1')->filter('form[name="guest_check_in"]')->form();
        $form['guest_check_in[mainGuest][firstname]'] = 'Bernd';
        $form['guest_check_in[mainGuest][lastname]'] = 'Neumann';
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);

        $form = $this->client->request('GET', $path.'?edit=1')->filter('form[name="guest_check_in"]')->form();
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(303);
        $this->em()->clear();
        self::assertSame('P11223344', $this->checkIn()->getPayload()['mainGuest']['idNumber'] ?? null);
    }

    public function testEventGuestGetsInWithTheLastDayAndSeesDaysInsteadOfNights(): void
    {
        $path = $this->eventLinkPath();
        $lastDay = $this->start;

        $this->client->request('GET', $path.'?lang=de');
        self::assertSelectorTextContains('html', 'Erster Tag');
        self::assertSelectorTextContains('html', 'Letzter Tag');

        $this->end = $lastDay;
        $this->verify($path, 'Müller');
        self::assertResponseStatusCodeSame(303);

        $crawler = $this->client->request('GET', $path.'?lang=de');
        self::assertResponseIsSuccessful();
        $facts = $crawler->filter('.fhb-gci-facts')->text();
        $shown = (new \DateTimeImmutable($lastDay))->format('d.m.Y');
        self::assertStringContainsString($shown.' – '.$shown, $facts);
        self::assertStringContainsString('1 Tag', $facts);
        self::assertStringNotContainsString('Nacht', $facts);
    }

    public function testEventGuestAlsoGetsInWithTheDayAfterAnOwnMailMayShow(): void
    {
        $path = $this->eventLinkPath();

        $this->verify($path, 'Müller');

        self::assertResponseStatusCodeSame(303);
    }

    public function testEventGuestIsRefusedWithAnyOtherLastDay(): void
    {
        $path = $this->eventLinkPath();
        $this->end = (new \DateTimeImmutable($this->end))->modify('+1 day')->format('Y-m-d');

        $this->verify($path, 'Müller');

        self::assertResponseStatusCodeSame(422);
    }

    public function testOptionalServiceUsesTheExistingPriceAndWaitsForHotelierReview(): void
    {
        $reservation = $this->createReservation();
        $price = (new Price())->setIsBookableOnline(true)->setIsFlatPrice(false)->setIsPerRoom(false);
        $price->setDescription('Breakfast');
        $price->setPrice('7.50');
        $price->setVat(7.0);
        $price->setActive(true);
        $price->setType(1);
        $price->setAllDays(true);
        $price->addReservationOrigin($reservation->getReservationOrigin());
        $this->em()->persist($price);
        $this->em()->flush();
        $this->extraPriceId = (int) $price->getId();

        $this->em()->getRepository(GuestCheckInConfig::class)->findOneBy([])?->setExtrasEnabled(false);
        $this->em()->flush();
        $path = $this->linkPath($reservation);
        $this->verify($path, 'Müller');
        $crawler = $this->client->followRedirect();
        self::assertSelectorNotExists('.fhb-gci-extra-choice');
        self::assertStringNotContainsString('Breakfast', $crawler->html());

        $this->em()->getRepository(GuestCheckInConfig::class)->findOneBy([])?->setExtrasEnabled(true);
        $this->em()->flush();
        $crawler = $this->client->request('GET', $path);
        self::assertSelectorExists('.fhb-gci-extra-choice input[type="checkbox"]');
        self::assertSelectorNotExists('.fhb-gci-extra-choice label');
        self::assertSelectorTextContains('.fhb-gci-extra-name', 'Breakfast');
        // The test browser asks for English, so the amount is grouped the English way.
        self::assertSelectorTextContains('.fhb-gci-extra-price', '30.00');
        self::assertSelectorExists('.fhb-gci-extra-choice input[value="'.$this->extraPriceId.':30.00"]');

        $form = $crawler->filter('form[name="guest_check_in"]')->form();
        $form['guest_check_in[arrivalTime]'] = '18:00';
        $form['guest_check_in[mainGuest][salutation]'] = 'Frau';
        $form['guest_check_in[mainGuest][firstname]'] = 'Anna';
        $form['guest_check_in[mainGuest][lastname]'] = 'Müller';
        $form['guest_check_in[mainGuest][birthday]'] = '1980-05-01';
        $form['guest_check_in[mainGuest][nationality]'] = 'AT';
        $form['guest_check_in[mainGuest][street]'] = 'Hauptstraße 1';
        $form['guest_check_in[mainGuest][zip]'] = '1010';
        $form['guest_check_in[mainGuest][city]'] = 'Wien';
        $form['guest_check_in[mainGuest][country]'] = 'AT';
        $extraFields = $form->get('guest_check_in[extras]');
        self::assertIsArray($extraFields);
        $extraField = reset($extraFields);
        self::assertInstanceOf(ChoiceFormField::class, $extraField);
        $extraField->tick();
        $this->em()->find(Price::class, $this->extraPriceId)?->setPrice('8.50');
        $this->em()->flush();
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-test="form-invalid"]', 'Please check');
        self::assertStringContainsString('A service or its price has changed', (string) $this->client->getResponse()->getContent());
        self::assertNull($this->checkIn()->getPayload());

        $this->em()->find(Price::class, $this->extraPriceId)?->setPrice('7.50');
        $this->em()->flush();
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(303);
        $this->em()->clear();
        $checkIn = $this->checkIn();
        $this->assertRequestedExtra($checkIn, 'Breakfast', '30.00');
        self::assertCount(0, $checkIn->getReservation()->getPrices());

        $this->em()->getRepository(GuestCheckInConfig::class)->findOneBy([])?->setExtrasEnabled(false);
        $this->em()->flush();
        $crawler = $this->client->request('GET', $path.'?edit=1');
        self::assertStringContainsString('already requested', $crawler->html());
        self::assertSelectorNotExists('.fhb-gci-extra-choice');
        $this->client->submit($crawler->filter('form[name="guest_check_in"]')->form());
        self::assertResponseStatusCodeSame(303);
        $this->em()->clear();
        $this->assertRequestedExtra($this->checkIn(), 'Breakfast', '30.00');

        $this->em()->getRepository(GuestCheckInConfig::class)->findOneBy([])?->setExtrasEnabled(true);
        $this->em()->flush();

        $this->em()->find(Price::class, $this->extraPriceId)?->setIsBookableOnline(false);
        $this->em()->flush();
        $this->client->request('GET', $path.'?edit=1');
        self::assertSelectorTextContains('[data-test="extras-unavailable"]', 'no longer available');
        self::assertSelectorNotExists('.fhb-gci-extra-choice');

        $this->em()->find(Price::class, $this->extraPriceId)?->setIsBookableOnline(true);
        $this->em()->flush();
        $this->client->request('GET', $path.'?edit=1');
        self::assertSelectorExists('.fhb-gci-extra-choice input[checked]');

        $this->em()->getRepository(GuestCheckInConfig::class)->findOneBy([])?->setExtrasEnabled(false);
        $this->em()->flush();
        $this->em()->clear();
        $checkIn = $this->checkIn();
        self::getContainer()->get(GuestCheckInApplyService::class)->apply($checkIn, new GuestCheckInApplyRequest('booker', false, []));
        $this->em()->clear();
        self::assertCount(1, $this->em()->find(Reservation::class, $reservation->getId())?->getPrices() ?? []);
    }

    public function testGuestCanClaimADiscountThatTheHotelierTakesOver(): void
    {
        $reservation = $this->createReservation();
        $price = (new Price())->setIsBookableOnline(true)->setIsFlatPrice(false)->setIsPerRoom(false);
        $price->setDescription('Pilgrim discount');
        $price->setPrice('-2.00');
        $price->setVat(7.0);
        $price->setActive(true);
        $price->setType(1);
        $price->setAllDays(true);
        $price->addReservationOrigin($reservation->getReservationOrigin());
        $this->em()->persist($price);
        $this->em()->flush();
        $this->extraPriceId = (int) $price->getId();

        $path = $this->linkPath($reservation);
        $this->verify($path, 'Müller');
        $crawler = $this->client->followRedirect();
        // -2 × 2 persons × 2 nights
        self::assertSelectorTextContains('.fhb-gci-extra-name', 'Pilgrim discount');
        self::assertSelectorTextContains('.fhb-gci-extra-price', '-8.00');

        $form = $crawler->filter('form[name="guest_check_in"]')->form();
        $form['guest_check_in[arrivalTime]'] = '18:00';
        $form['guest_check_in[mainGuest][salutation]'] = 'Frau';
        $this->fillMainGuest($form);
        $extraFields = $form->get('guest_check_in[extras]');
        self::assertIsArray($extraFields);
        $extraField = reset($extraFields);
        self::assertInstanceOf(ChoiceFormField::class, $extraField);
        $extraField->tick();
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(303);
        $this->em()->clear();
        $checkIn = $this->checkIn();
        $this->assertRequestedExtra($checkIn, 'Pilgrim discount', '-8.00');

        self::getContainer()->get(GuestCheckInApplyService::class)->apply($checkIn, new GuestCheckInApplyRequest('booker', false, []));
        $this->em()->clear();
        $prices = $this->em()->find(Reservation::class, $reservation->getId())?->getPrices();
        self::assertSame([$this->extraPriceId], array_values(array_map(static fn (Price $p): ?int => $p->getId(), $prices?->toArray() ?? [])));
    }

    public function testChangedServiceCanBeDeferredWhileGuestDetailsAreApplied(): void
    {
        $reservation = $this->createReservation();
        $this->linkPath($reservation);
        $price = (new Price())->setIsBookableOnline(true)->setIsFlatPrice(false)->setIsPerRoom(false);
        $price->setDescription('Breakfast');
        $price->setPrice('7.50');
        $price->setVat(7.0);
        $price->setActive(true);
        $price->setType(1);
        $price->setAllDays(true);
        $price->addReservationOrigin($reservation->getReservationOrigin());
        $this->em()->persist($price);
        $this->em()->flush();
        $this->extraPriceId = (int) $price->getId();

        $checkIn = $this->checkIn();
        $checkIn->recordSubmission([
            'v' => 1,
            'mainGuest' => ['firstname' => 'Anna', 'lastname' => 'Müller', 'nationality' => 'AT'],
            'companions' => [],
            'extras' => [['id' => $this->extraPriceId, 'description' => 'Breakfast', 'total' => '30.00']],
        ], new \DateTimeImmutable());
        $this->em()->flush();

        $admin = $this->em()->getRepository(User::class)->findOneBy(['username' => 'test-admin']);
        self::assertInstanceOf(User::class, $admin);
        $this->client->loginUser($admin, 'main');
        $url = '/reservation/get/'.$reservation->getId();
        $this->client->request('GET', $url, ['tab' => 'checkin']);
        self::assertSelectorExists('input[name="applyExtras"][checked]');

        $price->setPrice('8.50');
        $this->em()->flush();
        $crawler = $this->client->request('GET', $url, ['tab' => 'checkin']);
        self::assertStringContainsString('Preis hat sich geändert', (string) $this->client->getResponse()->getContent());
        self::assertSelectorExists('input[name="applyExtras"][disabled]');
        $token = (string) $crawler->filter('[data-controller="guest-checkin"]')->attr('data-guest-checkin-token-value');
        $version = (string) $crawler->filter('input[name="submissionVersion"]')->attr('value');

        $this->client->request('POST', '/reservation/'.$reservation->getId().'/checkin/apply', [
            '_token' => $token,
            'submissionVersion' => $version,
            'mainTarget' => 'booker',
            'applyExtras' => '1',
        ]);
        self::assertSame(GuestCheckInStatus::SUBMITTED, $this->checkIn()->getStatus());

        $this->client->request('POST', '/reservation/'.$reservation->getId().'/checkin/apply', [
            '_token' => $token,
            'submissionVersion' => $version,
            'mainTarget' => 'booker',
        ]);
        self::assertResponseIsSuccessful();
        $this->em()->clear();
        $stored = $this->em()->find(Reservation::class, $reservation->getId());
        self::assertInstanceOf(Reservation::class, $stored);
        self::assertSame('AT', $stored->getBooker()?->getNationality());
        self::assertCount(0, $stored->getPrices());
        self::assertStringContainsString('Breakfast · 30,00 €', (string) $stored->getRemark());
        self::assertSame(GuestCheckInStatus::APPLIED, $this->checkIn()->getStatus());
    }

    public function testFormPostWithoutCheckStoresNothing(): void
    {
        $path = $this->linkPath($this->createReservation());

        $this->client->request('POST', $path, ['guest_check_in' => ['arrivalTime' => '18:00']]);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[name="guest_check_in_verification"]');
        self::assertFalse($this->checkIn()->hasPayload());
    }

    public function testTamperedCookieLeadsBackToTheCheck(): void
    {
        $path = $this->linkPath($this->createReservation());
        $this->client->getCookieJar()->set(new BrowserKitCookie('fhb_gci', 'v1.'.(time() + 3600).'.'.str_repeat('0', 64), null, $path));

        $this->client->request('GET', $path);

        self::assertSelectorExists('form[name="guest_check_in_verification"]');
    }

    public function testBookingWithoutNameIsCheckedByDatesOnly(): void
    {
        $path = $this->linkPath($this->createReservation(withBooker: false));

        $crawler = $this->client->request('GET', $path);
        self::assertSelectorNotExists('input[name="guest_check_in_verification[lastname]"]');

        $form = $crawler->filter('form[name="guest_check_in_verification"]')->form();
        $form['guest_check_in_verification[arrival]'] = $this->start;
        $form['guest_check_in_verification[departure]'] = $this->end;
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(303);
    }

    public function testLanguageFollowsTheBrowserAndTheSwitcher(): void
    {
        $path = $this->linkPath($this->createReservation());

        $this->client->request('GET', $path, server: ['HTTP_ACCEPT_LANGUAGE' => 'en-GB,en;q=0.9']);
        self::assertSelectorTextContains('html', 'Please confirm your booking first');

        $this->client->request('GET', $path.'?lang=de', server: ['HTTP_ACCEPT_LANGUAGE' => 'en-GB']);
        self::assertSelectorTextContains('html', 'Bitte bestätigen Sie zuerst Ihre Buchung');
    }

    public function testOnlyTheLanguagesOfferedToGuestsCanBeChosen(): void
    {
        $this->em()->getRepository(AppSettings::class)->findOneBy([])?->setGuestLocales(['de']);
        $this->em()->flush();
        $path = $this->linkPath($this->createReservation());

        $crawler = $this->client->request('GET', $path.'?lang=en', server: ['HTTP_ACCEPT_LANGUAGE' => 'en-GB']);

        self::assertSelectorExists('html[lang="de"]');
        self::assertCount(0, $crawler->filter('.fhb-gci-lang [lang="en"]'));
    }

    public function testIntroTextIsShownInTheGuestLanguage(): void
    {
        $config = $this->em()->getRepository(GuestCheckInConfig::class)->findOneBy([]) ?? throw new \RuntimeException('Config row missing.');
        $previousIntro = $config->getIntroText();
        $config->setIntroText('Schön, dass Sie kommen.');
        $config->setContentTranslations(['en' => ['introText' => 'Glad you are coming.']]);
        $this->em()->flush();
        $path = $this->linkPath($this->createReservation());

        try {
            $this->verify($path.'?lang=en', 'Müller');
            $this->client->request('GET', $path.'?lang=en');

            $content = (string) $this->client->getResponse()->getContent();
            self::assertStringContainsString('Glad you are coming.', $content);
            self::assertStringNotContainsString('Schön, dass Sie kommen.', $content);

            $this->client->request('GET', $path.'?lang=de');
            self::assertStringContainsString('Schön, dass Sie kommen.', (string) $this->client->getResponse()->getContent());
        } finally {
            $this->em()->getConnection()->executeStatement('UPDATE guest_check_in_config SET intro_text = ?', [$previousIntro]);
        }
    }

    public function testCancelledReservationHasNoCheckIn(): void
    {
        $reservation = $this->createReservation();
        $path = $this->linkPath($reservation);
        $cancelled = $this->em()->getRepository(ReservationStatus::class)->findOneBy(['isBlocking' => false]);
        if (!$cancelled instanceof ReservationStatus) {
            self::markTestSkipped('The sample data has no non-blocking status.');
        }
        $reservation->setReservationStatus($cancelled);
        $this->em()->flush();

        $this->client->request('GET', $path);

        self::assertResponseStatusCodeSame(404);
    }

    public function testTooManyChecksAreRefused(): void
    {
        $path = $this->linkPath($this->createReservation());
        $limiter = $this->createStub(GuestCheckInRateLimiter::class);
        $limiter->method('isLinkGuessingBlocked')->willReturn(false);
        $limiter->method('isVerificationBlocked')->willReturn(true);
        $this->client->disableReboot();
        self::getContainer()->set(GuestCheckInRateLimiter::class, $limiter);

        $this->verify($path, 'Müller');

        self::assertResponseStatusCodeSame(429);
        self::assertSame([], $this->client->getResponse()->headers->getCookies());
    }

    /** The fields the setup of this test makes required for the main guest. */
    /**
     * The check-in form for a booker whose ID number is on file, with the number required and
     * everything but that number filled in.
     *
     * @return array{0: string, 1: Form} link path and form
     */
    private function openFormWithRequiredIdNumberOnFile(string $query = ''): array
    {
        $this->em()->getRepository(GuestCheckInConfig::class)->findOneBy([])?->setIdDocumentMode(GuestCheckInFieldMode::REQUIRED);
        $reservation = $this->createReservation();
        $booker = $reservation->getBooker();
        self::assertInstanceOf(Customer::class, $booker);
        $booker->setIDNumber('P99887766');
        $this->em()->flush();

        $path = $this->linkPath($reservation);
        $this->verify($path, 'Müller');
        $crawler = $this->client->followRedirect();
        if ('' !== $query) {
            $crawler = $this->client->request('GET', $path.$query);
        }

        $form = $crawler->filter('form[name="guest_check_in"]')->form();
        $this->fillMainGuest($form);
        $form['guest_check_in[mainGuest][idType]'] = IDCardType::PASSPORT->value;

        return [$path, $form];
    }

    private function fillMainGuest(Form $form): void
    {
        $form['guest_check_in[mainGuest][firstname]'] = 'Anna';
        $form['guest_check_in[mainGuest][lastname]'] = 'Müller';
        $form['guest_check_in[mainGuest][birthday]'] = '1980-05-01';
        $form['guest_check_in[mainGuest][nationality]'] = 'AT';
        $form['guest_check_in[mainGuest][street]'] = 'Hauptstraße 1';
        $form['guest_check_in[mainGuest][zip]'] = '1010';
        $form['guest_check_in[mainGuest][city]'] = 'Wien';
        $form['guest_check_in[mainGuest][country]'] = 'AT';
    }

    private function verify(string $path, string $lastname): void
    {
        $crawler = $this->client->request('GET', $path);
        $form = $crawler->filter('form[name="guest_check_in_verification"]')->form();
        $form['guest_check_in_verification[arrival]'] = $this->start;
        $form['guest_check_in_verification[departure]'] = $this->end;
        $form['guest_check_in_verification[lastname]'] = $lastname;
        $this->client->submit($form);
    }

    private function assertPrivacyHeaders(): void
    {
        $headers = $this->client->getResponse()->headers;
        self::assertSame('no-referrer', $headers->get('Referrer-Policy'));
        self::assertSame('noindex, nofollow', $headers->get('X-Robots-Tag'));
        self::assertStringContainsString('no-store', (string) $headers->get('Cache-Control'));
        self::assertStringContainsString("script-src 'none'", (string) $headers->get('Content-Security-Policy'));
    }

    private function linkPath(Reservation $reservation): string
    {
        $url = self::getContainer()->get(GuestCheckInLinkService::class)->url($reservation);
        self::assertIsString($url);

        return (string) parse_url($url, \PHP_URL_PATH);
    }

    private function assertRequestedExtra(GuestCheckIn $checkIn, string $description, string $total): void
    {
        $extras = $checkIn->getPayload()['extras'] ?? null;
        self::assertIsArray($extras);
        self::assertSame([0], array_keys($extras));
        self::assertSamePayloadFields(['id' => $this->extraPriceId, 'description' => $description, 'total' => $total], $extras[0]);
    }

    /** @param array<string, mixed> $expected */
    private static function assertSamePayloadFields(array $expected, mixed $actual): void
    {
        self::assertIsArray($actual);
        // MySQL may reorder JSON object keys on persistence.
        ksort($expected);
        ksort($actual);
        self::assertSame($expected, $actual);
    }

    private function checkIn(): GuestCheckIn
    {
        return $this->em()->getRepository(GuestCheckIn::class)->findOneBy(['reservation' => $this->reservationId])
            ?? throw new \RuntimeException('Check-in row missing.');
    }

    /** One day at $this->start; $this->end is then the day after it, as stored. */
    private function eventLinkPath(): string
    {
        $em = $this->em();
        $category = (new RoomCategory())->setName('Check-in hall')->setKind(RoomCategoryKind::EVENT_SPACE);
        $em->persist($category);
        $hall = new Appartment();
        $hall->setNumber('CHK-HALL');
        $hall->setDescription('Festsaal');
        $hall->setBedsMax(60);
        $hall->setObject($em->getRepository(Subsidiary::class)->findOneBy([], ['id' => 'ASC']) ?? throw new \RuntimeException('No subsidiary in the test database.'));
        $hall->setRoomCategory($category);
        $em->persist($hall);
        $em->flush();
        $this->hallId = $hall->getId();
        $this->hallCategoryId = $category->getId();

        $this->end = (new \DateTimeImmutable($this->start))->modify('+1 day')->format('Y-m-d');

        return $this->linkPath($this->createReservation(room: $hall));
    }

    private function createReservation(bool $withBooker = true, ?Appartment $room = null): Reservation
    {
        $em = $this->em();
        $apartment = $room ?? $em->getRepository(Appartment::class)->findOneBy([]) ?? throw new \RuntimeException('No apartment in the test data.');
        $status = $em->getRepository(ReservationStatus::class)->findOneBy(['isBlocking' => true]) ?? throw new \RuntimeException('No blocking status.');

        $reservation = new Reservation();
        $reservation->setReservationOrigin($em->getRepository(ReservationOrigin::class)->findOneBy([]));
        $reservation->setReservationStatus($status);
        $reservation->setPersons(2);
        $reservation->setStartDate(new \DateTime($this->start));
        $reservation->setEndDate(new \DateTime($this->end));
        $reservation->setAppartment($apartment);
        $reservation->setReservationDate(new \DateTime());
        $reservation->setIsConflict(false);
        $reservation->setIsConflictIgnored(false);
        $reservation->setUuid(Uuid::v4());

        if ($withBooker) {
            $booker = new Customer();
            $booker->setSalutation('Ms');
            $booker->setFirstname('Anna');
            $booker->setLastname('Müller');
            $em->persist($booker);
            $reservation->setBooker($booker);
            $reservation->addCustomer($booker);
        }

        $em->persist($reservation);
        $em->flush();
        $this->reservationId = $reservation->getId();
        $this->bookerId = $withBooker ? $reservation->getBooker()?->getId() : null;

        return $reservation;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
