<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Appartment;
use App\Entity\Reservation;
use App\Entity\ReservationOrigin;
use App\Entity\ReservationStatus;
use App\Entity\Role;
use App\Entity\User;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The status of a reservation is picked at the badge in its details and saved at once; the change
 * of period and room no longer asks for it. Only users who may change reservations get the menu.
 */
final class ReservationStatusUpdateTest extends WebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::ensureKernelShutdown();
    }

    public function testTheDetailsOfferEveryStatusAtTheBadge(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        [$reservation, $current] = $this->createReservation();

        $crawler = $client->request('GET', '/reservation/get/'.$reservation->getId());

        self::assertResponseIsSuccessful();
        $picker = $crawler->filter('[data-status-url]');
        self::assertSame('/reservation/'.$reservation->getId().'/status', $picker->attr('data-status-url'));
        self::assertCount(1, $picker->filter('.reservation-status-toggle .status-badge'));
        self::assertCount(count($this->statuses()), $picker->filter('button[data-action="reservation-dialog#changeStatus"]'));
        self::assertSame('true', $picker->filter('button[data-reservation-dialog-status-param="'.$current->getId().'"]')->attr('aria-current'));
    }

    public function testThePickedStatusIsStored(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        [$reservation, $current] = $this->createReservation();
        $other = $this->otherStatus($current);

        $this->postStatus($client, $reservation, (string) $other->getId(), $this->tokenFromDetails($client, $reservation));

        self::assertResponseStatusCodeSame(204);
        self::assertSame($other->getId(), $this->storedStatusId($reservation));
    }

    public function testWithoutAValidTokenTheStatusStays(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        [$reservation, $current] = $this->createReservation();
        $this->tokenFromDetails($client, $reservation);

        $this->postStatus($client, $reservation, (string) $this->otherStatus($current)->getId(), 'not-the-token');

        self::assertResponseStatusCodeSame(403);
        self::assertSame($current->getId(), $this->storedStatusId($reservation));
    }

    public function testAnUnknownStatusIsRefused(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        [$reservation, $current] = $this->createReservation();

        $this->postStatus($client, $reservation, '999999', $this->tokenFromDetails($client, $reservation));

        self::assertResponseStatusCodeSame(400);
        self::assertSame($current->getId(), $this->storedStatusId($reservation));
    }

    public function testReadOnlyUsersSeeThePlainBadgeAndCannotChangeIt(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser(['ROLE_RESERVATIONS_RO']));
        [$reservation, $current] = $this->createReservation();

        $crawler = $client->request('GET', '/reservation/get/'.$reservation->getId());

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-status-url]'));
        self::assertCount(1, $crawler->filter('.reservation-card .status-badge'));

        $this->postStatus($client, $reservation, (string) $this->otherStatus($current)->getId(), 'any');
        self::assertResponseStatusCodeSame(403);
        self::assertSame($current->getId(), $this->storedStatusId($reservation));
    }

    public function testTheChangeOfPeriodAndRoomAsksForNoStatus(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());
        [$reservation] = $this->createReservation();

        $crawler = $client->request('GET', '/reservation/edit/'.$reservation->getId());

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#reservation-period'));
        self::assertCount(0, $crawler->filter('select[name="status"]'));
    }

    /** @return list<ReservationStatus> */
    private function statuses(): array
    {
        return static::getContainer()->get(ManagerRegistry::class)->getManager()->getRepository(ReservationStatus::class)->findAll();
    }

    private function otherStatus(ReservationStatus $current): ReservationStatus
    {
        foreach ($this->statuses() as $status) {
            if ($status->getId() !== $current->getId()) {
                return $status;
            }
        }
        self::fail('The test data has only one reservation status.');
    }

    private function tokenFromDetails(KernelBrowser $client, Reservation $reservation): string
    {
        $crawler = $client->request('GET', '/reservation/get/'.$reservation->getId());

        return (string) $crawler->filter('[data-status-url]')->attr('data-status-token');
    }

    private function postStatus(KernelBrowser $client, Reservation $reservation, string $status, string $token): void
    {
        $client->request('POST', '/reservation/'.$reservation->getId().'/status', [
            'status' => $status,
            '_token' => $token,
        ], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    }

    private function storedStatusId(Reservation $reservation): ?int
    {
        $em = static::getContainer()->get(ManagerRegistry::class)->getManager();
        $em->clear();

        return $em->getRepository(Reservation::class)->find($reservation->getId())?->getReservationStatus()?->getId();
    }

    /** @return array{Reservation, ReservationStatus} */
    private function createReservation(): array
    {
        $em = static::getContainer()->get(ManagerRegistry::class)->getManager();
        $status = $this->statuses()[0];

        $reservation = new Reservation();
        $reservation->setReservationOrigin($em->getRepository(ReservationOrigin::class)->findOneBy([]));
        $reservation->setReservationStatus($status);
        $reservation->setPersons(2);
        $reservation->setStartDate(new \DateTime('+60 days'));
        $reservation->setEndDate(new \DateTime('+62 days'));
        $reservation->setAppartment($em->getRepository(Appartment::class)->findOneBy([]));
        $reservation->setReservationDate(new \DateTime());
        $reservation->setIsConflict(false);
        $reservation->setIsConflictIgnored(false);
        $reservation->setUuid(Uuid::v4());
        $em->persist($reservation);
        $em->flush();

        return [$reservation, $status];
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles = ['ROLE_RESERVATIONS']): User
    {
        $container = static::getContainer();
        $em = $container->get(ManagerRegistry::class)->getManager();

        $user = new User();
        $user->setUsername('rstatus_'.bin2hex(random_bytes(6)));
        $user->setFirstname('Test');
        $user->setLastname('Reservations');
        $user->setEmail(sprintf('rstatus+%s@example.com', bin2hex(random_bytes(4))));
        $user->setActive(true);
        $user->setPassword($container->get(UserPasswordHasherInterface::class)->hashPassword($user, 'ChangeMe123!'));
        $user->setLastSeenVersion('99.99.99');

        $user->setRoleEntities(array_values(array_filter(array_map(
            static fn (string $name): ?Role => $em->getRepository(Role::class)->findOneBy(['role' => $name]),
            $roles,
        ))));

        $em->persist($user);
        $em->flush();

        return $user;
    }
}
