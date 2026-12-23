<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Appartment;
use App\Entity\Enum\PercentageBase;
use App\Entity\Enum\TaxCalculationMode;
use App\Entity\Price;
use App\Entity\Reservation;
use App\Entity\ReservationOrigin;
use App\Entity\ReservationStatus;
use App\Entity\Role;
use App\Entity\TouristTax;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Read-only reservation staff see the extras, the tourist tax waiver and the conflicts of
 * imported stays, but only staff who may change reservations can switch or settle them. The
 * read-only requests carry tokens valid in their own session, so only the role refuses them.
 */
final class ReservationWriteRoleTest extends WebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::ensureKernelShutdown();
    }

    public function testReadOnlyStaffSeeThePriceSwitchesDisabledAndCannotUseThem(): void
    {
        $client = self::createClient();
        $client->loginUser($this->createUser(['ROLE_RESERVATIONS_RO']));
        $extra = $this->createExtra();
        $reservation = $this->createReservation(conflict: false);
        $tax = $this->createTouristTax($reservation);

        try {
            $crawler = $client->request('GET', sprintf('/reservation/get/%d?tab=prices', $reservation->getId()));
            self::assertResponseIsSuccessful();
            $extraForm = $crawler->filter(sprintf('#update-misc-price-%d', $extra->getId()));
            $waiverForm = $crawler->filter('#update-kurtaxe-waived');
            self::assertNotNull($extraForm->filter('input[type="checkbox"]')->attr('disabled'));
            self::assertNotNull($waiverForm->filter('input[type="checkbox"]')->attr('disabled'));

            $client->request('POST', (string) $extraForm->attr('action'), ['_token' => $extraForm->filter('input[name="_token"]')->attr('value')]);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', (string) $waiverForm->attr('action'), ['_token' => $waiverForm->filter('input[name="_token"]')->attr('value')]);
            self::assertResponseStatusCodeSame(403);

            $stored = $this->reload($reservation);
            self::assertCount(0, $stored->getPrices());
            self::assertFalse($stored->isKurtaxeWaived());
        } finally {
            $this->cleanUp($extra, $tax);
        }
    }

    public function testStaffWhoMayChangeReservationsStillSwitchExtrasAndTheTouristTax(): void
    {
        $client = self::createClient();
        $client->loginUser($this->createUser(['ROLE_RESERVATIONS']));
        $extra = $this->createExtra();
        $reservation = $this->createReservation(conflict: false);
        $tax = $this->createTouristTax($reservation);

        try {
            $crawler = $client->request('GET', sprintf('/reservation/get/%d?tab=prices', $reservation->getId()));
            $extraForm = $crawler->filter(sprintf('#update-misc-price-%d', $extra->getId()));
            $waiverForm = $crawler->filter('#update-kurtaxe-waived');
            self::assertNull($extraForm->filter('input[type="checkbox"]')->attr('disabled'));
            self::assertNull($waiverForm->filter('input[type="checkbox"]')->attr('disabled'));

            $client->request('POST', (string) $extraForm->attr('action'), ['_token' => $extraForm->filter('input[name="_token"]')->attr('value')]);
            self::assertResponseIsSuccessful();
            $client->request('POST', (string) $waiverForm->attr('action'), ['_token' => $waiverForm->filter('input[name="_token"]')->attr('value')]);
            self::assertResponseIsSuccessful();

            $stored = $this->reload($reservation);
            self::assertCount(1, $stored->getPrices());
            self::assertTrue($stored->isKurtaxeWaived());
        } finally {
            $this->cleanUp($extra, $tax);
        }
    }

    public function testReadOnlyStaffGetNoConflictButtonsAndCannotIgnoreOrResolve(): void
    {
        $client = self::createClient();
        $client->loginUser($this->createUser(['ROLE_RESERVATIONS_RO']));
        $reservation = $this->createReservation(conflict: true);

        try {
            $crawler = $client->request('GET', '/reservation/conflicts');
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('[data-action="click->reservation-conflicts#resolve"]'));
            self::assertCount(0, $crawler->filter('[data-popover="delete"]'));

            $ignoreToken = $this->tokenInSession($client, 'deleteconflict'.$reservation->getId());
            $resolveToken = $this->tokenInSession($client, 'resolveconflict'.$reservation->getId());
            $client->request('DELETE', sprintf('/reservation/conflicts/%d/ignore', $reservation->getId()), ['_token' => $ignoreToken]);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', sprintf('/reservation/conflicts/%d/resolve', $reservation->getId()), ['_token' => $resolveToken]);
            self::assertResponseStatusCodeSame(403);

            $stored = $this->reload($reservation);
            self::assertTrue($stored->isConflict());
            self::assertFalse($stored->isConflictIgnored());
        } finally {
            $this->settle($reservation);
        }
    }

    public function testIgnoringAConflictNeedsTheTokenOfItsPopover(): void
    {
        $client = self::createClient();
        $client->loginUser($this->createUser(['ROLE_RESERVATIONS']));
        $reservation = $this->createReservation(conflict: true);

        try {
            $crawler = $client->request('GET', '/reservation/conflicts');
            $popover = $crawler->filter(sprintf('[data-bs-content*="/reservation/conflicts/%d/ignore"]', $reservation->getId()));
            self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', (string) $popover->attr('data-bs-content'), $match));

            $client->request('DELETE', sprintf('/reservation/conflicts/%d/ignore', $reservation->getId()), ['_token' => 'forged']);
            self::assertResponseStatusCodeSame(403);
            self::assertFalse($this->reload($reservation)->isConflictIgnored());

            $client->request('DELETE', sprintf('/reservation/conflicts/%d/ignore', $reservation->getId()), ['_token' => $match[1]]);
            self::assertResponseIsSuccessful();
            self::assertTrue($this->reload($reservation)->isConflictIgnored());
        } finally {
            $this->settle($reservation);
        }
    }

    public function testResolvingAConflictNeedsTheTokenOfItsButton(): void
    {
        $client = self::createClient();
        $client->loginUser($this->createUser(['ROLE_RESERVATIONS']));
        $reservation = $this->createReservation(conflict: true);

        try {
            $crawler = $client->request('GET', '/reservation/conflicts');
            $button = $crawler->filter(sprintf('[data-url="/reservation/conflicts/%d/resolve"]', $reservation->getId()));
            $token = (string) $button->attr('data-token');
            self::assertNotSame('', $token);

            $client->request('POST', sprintf('/reservation/conflicts/%d/resolve', $reservation->getId()), ['_token' => 'forged']);
            self::assertResponseStatusCodeSame(403);
            self::assertTrue($this->reload($reservation)->isConflict());

            $client->request('POST', sprintf('/reservation/conflicts/%d/resolve', $reservation->getId()), ['_token' => $token]);
            self::assertResponseIsSuccessful();
        } finally {
            $this->settle($reservation);
        }
    }

    /**
     * A token valid in the client's own session, as a page would have issued it. The conflict
     * list shows read-only staff no buttons and so no tokens; this keeps the CSRF check out of
     * the way so the request fails only for want of the role.
     */
    private function tokenInSession(KernelBrowser $client, string $tokenId): string
    {
        $session = $client->getRequest()->getSession();
        $container = $client->getContainer();
        $request = new Request();
        $request->setSession($session);
        $container->get('request_stack')->push($request);
        try {
            $token = $container->get('security.csrf.token_manager')->getToken($tokenId)->getValue();
            $session->save();
        } finally {
            $container->get('request_stack')->pop();
        }

        return $token;
    }

    private function createReservation(bool $conflict): Reservation
    {
        $start = new \DateTime(sprintf('+%d days', random_int(900, 1500)));
        $reservation = new Reservation();
        $reservation->setAppartment($this->apartment());
        $reservation->setReservationOrigin($this->origin());
        $reservation->setReservationStatus($this->em()->getRepository(ReservationStatus::class)->findOneBy([], ['id' => 'ASC']));
        $reservation->setPersons(2);
        $reservation->setStartDate($start);
        $reservation->setEndDate((clone $start)->modify('+2 days'));
        $reservation->setReservationDate(new \DateTime());
        $reservation->setIsConflict($conflict);
        $reservation->setIsConflictIgnored(false);
        $reservation->setUuid(Uuid::v4());
        $this->em()->persist($reservation);
        $this->em()->flush();

        return $reservation;
    }

    private function createExtra(): Price
    {
        $extra = new Price();
        $extra->setType(1);
        $extra->setDescription('write-role extra '.bin2hex(random_bytes(3)));
        $extra->setPrice('12.00');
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

    private function createTouristTax(Reservation $reservation): TouristTax
    {
        $tax = new TouristTax();
        $tax->setName('write-role tax');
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

    /** Other tests list the active extras and taxes; leave neither behind. */
    private function cleanUp(Price $extra, TouristTax $tax): void
    {
        $this->em()->find(Price::class, $extra->getId())?->setActive(false);
        $stored = $this->em()->find(TouristTax::class, $tax->getId());
        if (null !== $stored) {
            $this->em()->remove($stored);
        }
        $this->em()->flush();
    }

    /** An open conflict would show up in the conflict counts of other tests. */
    private function settle(Reservation $reservation): void
    {
        $this->em()->find(Reservation::class, $reservation->getId())?->setIsConflict(false);
        $this->em()->flush();
    }

    private function reload(Reservation $reservation): Reservation
    {
        $this->em()->clear();

        return $this->em()->find(Reservation::class, $reservation->getId())
            ?? throw new \RuntimeException('The reservation is gone.');
    }

    /** @param list<string> $roles */
    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername('writerole_'.bin2hex(random_bytes(6)));
        $user->setFirstname('Test');
        $user->setLastname('Write role');
        $user->setEmail(sprintf('writerole+%s@example.com', bin2hex(random_bytes(4))));
        $user->setActive(true);
        $user->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, 'ChangeMe123!'));
        $user->setLastSeenVersion('99.99.99');
        $user->setRoleEntities(array_values(array_filter(array_map(
            fn (string $name): ?Role => $this->em()->getRepository(Role::class)->findOneBy(['role' => $name]),
            $roles,
        ))));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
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

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
