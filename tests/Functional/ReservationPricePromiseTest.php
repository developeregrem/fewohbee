<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Appartment;
use App\Entity\DayPrice;
use App\Entity\Enum\DayPriceSource;
use App\Entity\Enum\InvoiceStatus;
use App\Entity\Enum\ModifierType;
use App\Entity\Enum\PercentageBase;
use App\Entity\Enum\PriceRuleCondition;
use App\Entity\Enum\TaxCalculationMode;
use App\Entity\GuestCategory;
use App\Entity\GuestCategoryModifier;
use App\Entity\Invoice;
use App\Entity\Price;
use App\Entity\PriceRule;
use App\Entity\Reservation;
use App\Entity\ReservationOrigin;
use App\Entity\ReservationStatus;
use App\Entity\Template;
use App\Entity\TemplateType;
use App\Entity\TouristTax;
use App\Entity\User;
use App\Repository\ReservationRepository;
use App\Service\InvoiceService;
use App\Service\OnlineBooking\PublicPricingService;
use App\Service\Pricing\PricePromiseService;
use App\Service\ReservationService;
use App\Service\TemplatesService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Bookings keep the price they were booked at when the price list changes afterwards.
 */
final class ReservationPricePromiseTest extends WebTestCase
{
    // An occupancy no sample price row uses, so the row created here is the only one that applies.
    private const PERSONS = 8;

    public function testPriceListChangesDoNotReachExistingBookings(): void
    {
        $client = $this->authenticatedClient();
        $price = $this->createRoomPrice('80.00');
        $promised = $this->createReservation('+800 days', withPromise: true);
        // A booking from before the update, without a promise yet: it must be promised the
        // current price before the change is saved.
        $legacy = $this->createReservation('+810 days', withPromise: false);

        $this->editRoomPrice($client, $price, '95,00');
        self::assertResponseIsSuccessful();

        $this->em()->clear();
        self::assertSame(95.0, (float) $this->em()->find(Price::class, $price->getId())?->getPrice());
        foreach ([$promised, $legacy] as $reservation) {
            $booked = $this->em()->find(Reservation::class, $reservation->getId());
            self::assertInstanceOf(Reservation::class, $booked);
            self::assertNotNull($booked->getPricePromise());
            $positions = self::getContainer()->get(InvoiceService::class)->buildAppartmentPositions($booked);
            self::assertCount(1, $positions);
            self::assertSame('80.00', (string) $positions[0]->getPrice());
        }

        // A new booking is priced from the changed list.
        $new = $this->createReservation('+820 days', withPromise: true);
        $positions = self::getContainer()->get(InvoiceService::class)->buildAppartmentPositions($new);
        self::assertSame('95.00', (string) $positions[0]->getPrice());
    }

    public function testExtendingAOneNightStayPricesBothNightsForTwoNights(): void
    {
        $this->createRoomPrice('205.00');
        $twoNights = $this->createRoomPrice('194.00', minStay: 2);
        try {
            $reservation = $this->createReservation('+830 days', withPromise: true, nights: 1);

            $reservation->setEndDate((clone $reservation->getStartDate())->modify('+2 days'));
            self::getContainer()->get(PricePromiseService::class)->reconcile($reservation);
            $this->em()->flush();

            $positions = self::getContainer()->get(InvoiceService::class)->buildAppartmentPositions($reservation);
            self::assertSame(388.0, array_sum(array_map(static fn ($position): float => $position->getTotalPriceRaw(), $positions)),
                'Both nights cost the price for two nights, the first one keeps no price for a single night');
        } finally {
            // Rows from two nights on would win the two-night stays of the other tests.
            $twoNights->setActive(false);
            $this->em()->flush();
        }
    }

    public function testThePriceTabOnlyOffersTodaysPricesWhenThePriceListChanged(): void
    {
        $client = $this->authenticatedClient();
        $price = $this->createRoomPrice('80.00');
        $extra = $this->createExtra('12.00');
        $reservation = $this->createReservation('+830 days', withPromise: true);
        $tax = $this->createPercentageTouristTax($reservation);
        $viewUrl = sprintf('/reservation/get/%d?tab=prices', $reservation->getId());

        try {
            // Adding an extra raises the total but needs no decision: it is priced today anyway.
            $crawler = $client->request('GET', $viewUrl);
            self::assertCount(0, $crawler->filter('form[action$="/price/reprice"]'));
            $toggle = $crawler->filter(sprintf('#update-misc-price-%d', $extra->getId()));
            $client->request('POST', (string) $toggle->attr('action'), ['_token' => $toggle->filter('input[name="_token"]')->attr('value')]);
            $crawler = $client->request('GET', $viewUrl);
            self::assertCount(0, $crawler->filter('form[action$="/price/reprice"]'));
            self::assertCount(0, $crawler->filter('a[href="#prices"] [data-test="price-list-changed-mark"]'));

            $this->em()->find(Price::class, $price->getId())?->setPrice('99.00');
            $this->em()->flush();

            $crawler = $client->request('GET', $viewUrl);
            self::assertCount(1, $crawler->filter('a[href="#prices"] [data-test="price-list-changed-mark"]'));
            $notice = $crawler->filter('[data-test="price-list-changed"]:has(form[action$="/price/reprice"])');
            self::assertCount(1, $notice);
            // The same totals the tab shows: 2 nights per room, the extra for 8 guests on
            // 2 nights and the tourist tax of 10 % on the room, which follows the room price.
            self::assertStringContainsString('368,00', $notice->text());
            self::assertStringContainsString('409,80', $notice->text());
            $token = $notice->filter('input[name="_token"]')->attr('value');

            $client->request('POST', sprintf('/reservation/%d/price/reprice', $reservation->getId()), ['_token' => 'forged']);
            $this->em()->clear();
            self::assertSame('80.00', $this->promisedUnit($reservation));

            $crawler = $client->request('POST', sprintf('/reservation/%d/price/reprice', $reservation->getId()), ['_token' => $token]);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('form[action$="/price/reprice"]'));
            self::assertCount(0, $crawler->filter('a[href="#prices"] [data-test="price-list-changed-mark"]'));
            $this->em()->clear();
            self::assertSame('99.00', $this->promisedUnit($reservation));
        } finally {
            $this->em()->remove($this->em()->find(TouristTax::class, $tax->getId()));
            $this->em()->flush();
        }
    }

    public function testOnlyAnInvoiceThatIsNotCanceledFixesTheBookingsPrice(): void
    {
        $client = $this->authenticatedClient();
        $price = $this->createRoomPrice('80.00');
        $reservation = $this->createReservation('+840 days', withPromise: true);
        $invoice = new Invoice();
        $invoice->setNumber('T-'.bin2hex(random_bytes(3)));
        $invoice->setDate(new \DateTime());
        $invoice->setStatus(InvoiceStatus::CANCELED->value);
        $this->em()->persist($invoice);
        $reservation->addInvoice($invoice);
        $this->em()->find(Price::class, $price->getId())?->setPrice('99.00');
        $this->em()->flush();
        $viewUrl = sprintf('/reservation/get/%d?tab=prices', $reservation->getId());
        $reservations = self::getContainer()->get(ReservationRepository::class);
        // Without a promise, the booking is one of those still to be promised a price.
        $withoutPromise = function () use ($reservations, $reservation): bool {
            $this->em()->getConnection()->executeStatement('UPDATE reservations SET price_promise = NULL WHERE id = ?', [$reservation->getId()]);

            return \in_array($reservation->getId(), $reservations->findIdsWithoutPricePromise(new \DateTimeImmutable('-1 year')), true);
        };

        try {
            // A canceled invoice states no price: the booking can still take today's.
            $notice = $client->request('GET', $viewUrl)->filter('[data-test="price-list-changed"]:has(form[action$="/price/reprice"])');
            self::assertCount(1, $notice);
            $token = $notice->filter('input[name="_token"]')->attr('value');

            $this->em()->find(Invoice::class, $invoice->getId())?->setStatus(InvoiceStatus::OPEN->value);
            $this->em()->flush();

            self::assertCount(0, $client->request('GET', $viewUrl)->filter('form[action$="/price/reprice"]'));
            $client->request('POST', sprintf('/reservation/%d/price/reprice', $reservation->getId()), ['_token' => $token]);
            $this->em()->clear();
            self::assertSame('80.00', $this->promisedUnit($reservation));

            self::assertFalse($withoutPromise(), 'An open invoice states the price.');
            $this->em()->find(Invoice::class, $invoice->getId())?->setStatus(InvoiceStatus::CANCELED->value);
            $this->em()->flush();
            self::assertTrue($withoutPromise(), 'A canceled invoice does not.');
        } finally {
            $this->em()->clear();
            $booked = $this->em()->find(Reservation::class, $reservation->getId());
            $stored = $this->em()->find(Invoice::class, $invoice->getId());
            if (null !== $booked && null !== $stored) {
                $booked->removeInvoice($stored);
                $this->em()->remove($stored);
                $this->em()->flush();
            }
        }
    }

    public function testANewBookingIsPromisedThePriceAfterPriceRules(): void
    {
        $this->createRoomPrice('80.00');
        $arrival = new \DateTimeImmutable('+860 days');
        $rule = new PriceRule();
        $rule->setName('Messe');
        $rule->setPercent(10.0);
        $rule->setPeriod($arrival->setTime(0, 0), $arrival->setTime(0, 0)->modify('+2 days'));
        $this->em()->persist($rule);
        $this->em()->flush();

        try {
            $reservation = $this->createReservation('+860 days', withPromise: true);

            $night = $reservation->getPricePromise()['n'][0] ?? [];
            self::assertSame('88.00', $night['u'] ?? null);
            self::assertSame('80.00', $night['d']['b'] ?? null);
            self::assertSame([['Messe', '10.00']], $night['d']['r'] ?? null);
        } finally {
            $this->em()->remove($this->em()->find(PriceRule::class, $rule->getId()));
            $this->em()->flush();
        }
    }

    public function testATemplateShowsATextOnlyForBookingsAPriceRuleApplied(): void
    {
        $client = $this->authenticatedClient();
        $type = $this->em()->getRepository(TemplateType::class)->findOneBy(['name' => 'TEMPLATE_RESERVATION_PDF']);
        $client->request('GET', '/settings/templates/snippets/'.$type?->getId());
        self::assertResponseIsSuccessful();
        $snippets = array_column(json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR), 'content', 'id');
        $snippet = $snippets['reservation.price_rule_text'] ?? '';

        $this->createRoomPrice('80.00');
        $rule = new PriceRule();
        $rule->setName('Frühbucher');
        $rule->setCondition(PriceRuleCondition::EARLY_BIRD, days: 720);
        $rule->setPercent(-10.0);
        $this->em()->persist($rule);
        $this->em()->flush();
        $ruleId = $rule->getId();

        try {
            $early = $this->createReservation('+725 days', withPromise: true);
            $late = $this->createReservation('+712 days', withPromise: true);

            self::assertStringContainsString('Für diese Buchung gelten besondere Bedingungen.', $this->renderTemplate($snippet, $early));
            self::assertSame('', $this->renderTemplate($snippet, $late), 'The stay is too near for the rule');
            self::assertSame('Frühbucher', $this->renderTemplate("[[ appliedPriceRuleNames|join(', ') ]]", $late, $early));

            $rule->setName('Frühbucher 2027');
            $this->em()->flush();
            self::assertSame('Frühbucher', $this->renderTemplate("[[ appliedPriceRuleNames|join(', ') ]]", $early), 'The booking keeps the name it was made with');
        } finally {
            $this->em()->remove($this->em()->find(PriceRule::class, $ruleId));
            $this->em()->flush();
        }
    }

    /**
     * The online booking refuses a total that differs from the one shown, so a discount landing on
     * half a cent must not make the price before the promise differ from the promised one.
     */
    public function testADiscountFallingOnHalfACentCostsTheSameBeforeAndAfterThePromise(): void
    {
        $this->createRoomPrice('44.50')->setIsPerRoom(false);
        $reservation = $this->createReservation('+880 days', withPromise: false);
        $categories = $this->em()->getRepository(GuestCategory::class)->findAll();
        $adult = array_find($categories, static fn (GuestCategory $category): bool => $category->isAdult());
        $child = array_find($categories, static fn (GuestCategory $category): bool => !$category->isAdult() && $category->isCountedInOccupancy());
        self::assertInstanceOf(GuestCategory::class, $adult);
        self::assertInstanceOf(GuestCategory::class, $child);
        $reservation->setGuestCounts([$adult->getId() => self::PERSONS - 1, $child->getId() => 1]);
        // Limited to this stay, so other tests are not affected.
        $modifier = (new GuestCategoryModifier())
            ->setCategory($child)
            ->setType(ModifierType::DISCOUNT_PERCENT)
            ->setValue('25')
            ->setValidFrom($reservation->getStartDate())
            ->setValidTo($reservation->getEndDate())
            ->setActive(true)
            ->setSortOrder(-1);
        $this->em()->persist($modifier);
        $this->em()->flush();

        try {
            $pricing = self::getContainer()->get(PublicPricingService::class);
            $shown = $pricing->calculateReservationRoomTotal($reservation);
            self::getContainer()->get(PricePromiseService::class)->reconcile($reservation);
            $promised = $pricing->calculateReservationRoomTotal($reservation);

            // 44.50 less 25 % is 33.375, billed as 33.38: 11.12 off on each of the two nights.
            self::assertEqualsWithDelta(-22.24, $shown->modifiers, 0.001);
            self::assertEqualsWithDelta($shown->room + $shown->modifiers, $promised->room + $promised->modifiers, 0.001);
        } finally {
            $this->em()->remove($this->em()->find(GuestCategoryModifier::class, $modifier->getId()));
            $this->em()->flush();
        }
    }

    public function testASavedBookingWithoutPromiseKeepsItsPlainPriceWhenPromised(): void
    {
        $this->createRoomPrice('80.00');
        // Saved before promises existed, or invoiced back then: priced from the plain price list.
        $reservation = $this->createReservation('+870 days', withPromise: false);
        $arrival = \DateTimeImmutable::createFromInterface($reservation->getStartDate())->setTime(0, 0);
        $rule = new PriceRule();
        $rule->setName('Kurzfristig');
        $rule->setPercent(-10.0);
        $rule->setPeriod($arrival, $arrival->modify('+2 days'));
        $this->em()->persist($rule);
        $this->em()->flush();
        $promises = self::getContainer()->get(PricePromiseService::class);

        try {
            $before = $promises->total($reservation);
            // E.g. saving the remarks: nothing about the stay changed, so neither may its price.
            $promises->reconcile($reservation);

            self::assertSame('80.00', $reservation->getPricePromise()['n'][0]['u'] ?? null);
            self::assertEqualsWithDelta($before, $promises->total($reservation), 0.001);

            // Today's prices, including the rule, only on request.
            $promises->reconcile($reservation, repriceAll: true);
            self::assertSame('72.00', $reservation->getPricePromise()['n'][0]['u'] ?? null);
        } finally {
            $this->em()->remove($this->em()->find(PriceRule::class, $rule->getId()));
            $this->em()->flush();
        }
    }

    public function testANewBookingIsPromisedTheDayPriceOfItsNight(): void
    {
        $this->createRoomPrice('80.00');
        $arrival = (new \DateTimeImmutable('+870 days'))->setTime(0, 0);
        $room = $this->apartment();
        $dayPrice = new DayPrice($room->getObject(), $room->getRoomCategory(), $arrival);
        $dayPrice->set(120.0, self::PERSONS, DayPriceSource::MANUAL, null, new \DateTimeImmutable());
        $this->em()->persist($dayPrice);
        $this->em()->flush();

        try {
            $reservation = $this->createReservation('+870 days', withPromise: true);

            $nights = $reservation->getPricePromise()['n'] ?? [];
            self::assertSame('120.00', $nights[0]['u'] ?? null);
            self::assertSame('manual', $nights[0]['d']['s'] ?? null);
            // The second night has no day price and keeps the price list.
            self::assertSame('80.00', $nights[1]['u'] ?? null);
        } finally {
            $this->em()->remove($this->em()->find(DayPrice::class, $dayPrice->getId()));
            $this->em()->flush();
        }
    }

    public function testAPriceStillPromisedToABookingIsSwitchedOffInsteadOfDeleted(): void
    {
        $client = $this->authenticatedClient();
        $price = $this->createRoomPrice('80.00');
        $this->createReservation('+840 days', withPromise: true);

        $this->deletePrice($client, $price);

        $this->em()->clear();
        $kept = $this->em()->find(Price::class, $price->getId());
        self::assertInstanceOf(Price::class, $kept);
        self::assertFalse((bool) $kept->getActive());
    }

    public function testAPricePromisedToAnInvoicedBookingIsSwitchedOffInsteadOfDeleted(): void
    {
        $client = $this->authenticatedClient();
        $price = $this->createRoomPrice('80.00');
        $reservation = $this->createReservation('+845 days', withPromise: true);
        // The invoice may still be canceled and issued anew from the promise.
        $invoice = new Invoice();
        $invoice->setNumber('T-'.bin2hex(random_bytes(3)));
        $invoice->setDate(new \DateTime());
        $invoice->setStatus(InvoiceStatus::OPEN->value);
        $this->em()->persist($invoice);
        $reservation->addInvoice($invoice);
        $this->em()->flush();

        try {
            $this->deletePrice($client, $price);

            $this->em()->clear();
            $kept = $this->em()->find(Price::class, $price->getId());
            self::assertInstanceOf(Price::class, $kept);
            self::assertFalse((bool) $kept->getActive());
        } finally {
            $this->em()->clear();
            $booked = $this->em()->find(Reservation::class, $reservation->getId());
            $stored = $this->em()->find(Invoice::class, $invoice->getId());
            if (null !== $booked && null !== $stored) {
                $booked->removeInvoice($stored);
                $this->em()->remove($stored);
                $this->em()->flush();
            }
        }
    }

    /** Deletes the price through the delete popover of the price list. */
    private function deletePrice(KernelBrowser $client, Price $price): void
    {
        $crawler = $client->request('GET', '/settings/prices/');
        $popover = $crawler->filter(sprintf('[data-bs-content*="/settings/prices/%d/delete"]', $price->getId()));
        self::assertCount(1, $popover);
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', (string) $popover->attr('data-bs-content'), $match));

        $client->request('DELETE', sprintf('/settings/prices/%d/delete', $price->getId()), ['_token' => $match[1]]);
    }

    private function promisedUnit(Reservation $reservation): ?string
    {
        $booked = $this->em()->find(Reservation::class, $reservation->getId());

        return $booked?->getPricePromise()['n'][0]['u'] ?? null;
    }

    private function editRoomPrice(KernelBrowser $client, Price $price, string $amount): void
    {
        // The legacy CSRF token lives in the session and is created by rendering the form.
        $form = $client->request('GET', '/settings/prices/new');
        $token = $form->filter('input[name="_csrf_token"]')->attr('value');
        $id = (string) $price->getId();

        $client->request('POST', sprintf('/settings/prices/%s/edit', $id), [
            '_csrf_token' => $token,
            'description-'.$id => (string) $price->getDescription(),
            'price-'.$id => $amount,
            'vat-'.$id => '7',
            'type-'.$id => '2',
            'origin-'.$id => [(string) $this->origin()->getId()],
            'category-'.$id => [(string) $this->apartment()->getRoomCategory()?->getId()],
            'calculation-type-'.$id => 'per_room',
            'active-'.$id => '1',
            'alldays-'.$id => '1',
            'allperiods-'.$id => '1',
            'number-of-persons-'.$id => (string) self::PERSONS,
            'min-stay-'.$id => '1',
        ]);
    }

    private function createRoomPrice(string $amount, int $minStay = 1): Price
    {
        $price = new Price();
        $price->setType(2);
        $price->setDescription('promise-test '.bin2hex(random_bytes(3)));
        $price->setPrice($amount);
        $price->setVat(7);
        $price->setIncludesVat(true);
        $price->setIsPerRoom(true);
        $price->setIsFlatPrice(false);
        $price->setNumberOfPersons(self::PERSONS);
        $price->setMinStay($minStay);
        $price->setActive(true);
        $price->setAllDays(true);
        $price->setAllPeriods(true);
        $price->addReservationOrigin($this->origin());
        $price->addRoomCategory($this->apartment()->getRoomCategory());
        // Rows of earlier tests in this class would compete for the same nights.
        foreach ($this->em()->getRepository(Price::class)->findBy(['type' => 2, 'numberOfPersons' => self::PERSONS, 'minStay' => $minStay]) as $old) {
            $old->setActive(false);
        }
        $this->em()->persist($price);
        $this->em()->flush();

        return $price;
    }

    /** A tax that only applies to the nights of this reservation, so other tests are not affected. */
    private function createPercentageTouristTax(Reservation $reservation): TouristTax
    {
        $tax = new TouristTax();
        $tax->setName('promise-test tax');
        $tax->setCalculationMode(TaxCalculationMode::PERCENT_PER_ROOM);
        $tax->setPercentageRate('10.00');
        $tax->setPercentageBase(PercentageBase::GROSS);
        $tax->setIncludesVat(true);
        $tax->setValidFrom(clone $reservation->getStartDate());
        $tax->setValidTo(clone $reservation->getEndDate());
        $this->em()->persist($tax);
        $this->em()->flush();

        return $tax;
    }

    private function createExtra(string $amount): Price
    {
        $extra = new Price();
        $extra->setType(1);
        $extra->setDescription('promise-test extra '.bin2hex(random_bytes(3)));
        $extra->setPrice($amount);
        $extra->setVat(7);
        $extra->setIncludesVat(true);
        $extra->setIsPerRoom(false);
        $extra->setIsFlatPrice(false);
        $extra->setActive(true);
        $extra->setAllDays(true);
        $extra->setAllPeriods(true);
        $extra->addReservationOrigin($this->origin());
        $this->em()->persist($extra);
        $this->em()->flush();

        return $extra;
    }

    private function createReservation(string $arrival, bool $withPromise, int $nights = 2): Reservation
    {
        $start = new \DateTime($arrival);
        $reservation = new Reservation();
        $reservation->setAppartment($this->apartment());
        $reservation->setReservationOrigin($this->origin());
        $reservation->setReservationStatus($this->em()->getRepository(ReservationStatus::class)->findOneBy([], ['id' => 'ASC']));
        $reservation->setPersons(self::PERSONS);
        $reservation->setStartDate($start);
        $reservation->setEndDate((clone $start)->modify('+'.$nights.' days'));
        $reservation->setUuid(Uuid::v4());
        if ($withPromise) {
            self::getContainer()->get(PricePromiseService::class)->reconcile($reservation);
        }
        $this->em()->persist($reservation);
        $this->em()->flush();

        return $reservation;
    }

    private function renderTemplate(string $text, Reservation ...$reservations): string
    {
        $params = self::getContainer()->get(ReservationService::class)->buildTemplateRenderParams(new Template(), array_values($reservations));

        return trim(self::getContainer()->get(TemplatesService::class)->renderTemplateString($text, $params));
    }

    private function apartment(): Appartment
    {
        return $this->em()->getRepository(Appartment::class)->findOneBy(['active' => true], ['id' => 'ASC'])
            ?? throw new \RuntimeException('Sample data must contain an active room.');
    }

    private function origin(): ReservationOrigin
    {
        return $this->em()->getRepository(ReservationOrigin::class)->findOneBy([], ['id' => 'ASC'])
            ?? throw new \RuntimeException('Sample data must contain a reservation origin.');
    }

    private function authenticatedClient(): KernelBrowser
    {
        $client = self::createClient();
        $admin = $this->em()->getRepository(User::class)->findOneBy(['username' => 'test-admin'])
            ?? throw new \RuntimeException('Prepared test admin missing.');
        $client->loginUser($admin, 'main');

        return $client;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
