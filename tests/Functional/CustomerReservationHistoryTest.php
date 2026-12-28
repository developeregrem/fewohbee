<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Appartment;
use App\Entity\Customer;
use App\Entity\Reservation;
use App\Entity\ReservationOrigin;
use App\Entity\ReservationStatus;
use App\Entity\Role;
use App\Entity\Subsidiary;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The reservation history in the guest dialog: the stays of a guest, as booker or as fellow
 * guest, ten to a page, the latest first; further pages come from their own route.
 */
final class CustomerReservationHistoryTest extends WebTestCase
{
    private const STAYS = 12;

    private KernelBrowser $client;
    private Subsidiary $subsidiary;
    private Appartment $room;
    private Customer $guest;
    private Customer $otherBooker;
    /** @var list<int> */
    private array $reservationIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
        $em = $this->em();

        $this->subsidiary = new Subsidiary();
        $this->subsidiary->setName('Reservation history test');
        $this->subsidiary->setDescription('Reservation history test');
        $em->persist($this->subsidiary);
        $this->room = new Appartment();
        $this->room->setNumber('RH-1');
        $this->room->setDescription('Reservation history test');
        $this->room->setBedsMax(2);
        $this->room->setObject($this->subsidiary);
        $em->persist($this->room);

        $this->guest = $this->customer('Historytest');
        $this->otherBooker = $this->customer('Historybooker');
        $em->flush();

        // One stay booked by someone else, with the guest travelling along; the latest stay
        for ($stay = 0; $stay < self::STAYS; ++$stay) {
            $this->reservation(-1000 + 20 * $stay, self::STAYS - 1 === $stay ? $this->otherBooker : $this->guest);
        }

        $this->client->loginUser($this->userWithCustomers(), 'main');
    }

    protected function tearDown(): void
    {
        $connection = $this->em()->getConnection();
        foreach ($this->reservationIds as $id) {
            $connection->executeStatement('DELETE FROM reservations_has_customers WHERE reservation_id = ?', [$id]);
            $connection->executeStatement('DELETE FROM reservations WHERE id = ?', [$id]);
        }
        foreach ([$this->guest->getId(), $this->otherBooker->getId()] as $id) {
            $connection->executeStatement('DELETE FROM customers WHERE id = ?', [$id]);
        }
        // A new room gets its calendar export row on its own.
        $connection->executeStatement('DELETE FROM calendar_sync WHERE apartment_id = ?', [$this->room->getId()]);
        $connection->executeStatement('DELETE FROM appartments WHERE id = ?', [$this->room->getId()]);
        $connection->executeStatement('DELETE FROM objects WHERE id = ?', [$this->subsidiary->getId()]);
        parent::tearDown();
    }

    public function testTheGuestDialogShowsTheFirstTenStaysLatestFirst(): void
    {
        $crawler = $this->client->request('GET', sprintf('/customers/%d/get', $this->guest->getId()));

        self::assertResponseIsSuccessful();
        self::assertSame((string) self::STAYS, trim($crawler->filter('#reservationHistoryHeading [data-test="stay-count"]')->text()));
        $rows = $this->rows($crawler);
        self::assertCount(10, $rows);
        // The stay booked by someone else is the latest
        self::assertSame($this->period(self::STAYS - 1), trim($rows->first()->filter('.data-table-link-text')->text()));
        self::assertSame('1', $crawler->filter('#reservationHistoryCollapse #pagination [aria-current="page"]')->text());
        self::assertStringEndsWith(
            sprintf('/customers/%d/reservations', $this->guest->getId()),
            (string) $crawler->filter('[data-controller="fragment-pagination"]')->attr('data-fragment-pagination-url-value'),
        );
    }

    public function testAnotherPageComesFromItsOwnRoute(): void
    {
        $crawler = $this->client->request('GET', sprintf('/customers/%d/reservations?page=2', $this->guest->getId()));

        self::assertResponseIsSuccessful();
        $rows = $this->rows($crawler);
        self::assertCount(2, $rows);
        self::assertSame($this->period(0), trim($rows->last()->filter('.data-table-link-text')->text()));
        self::assertSame('2', $crawler->filter('#pagination [aria-current="page"]')->text());
    }

    public function testAnUnknownGuestHasNoHistory(): void
    {
        $this->client->request('GET', '/customers/999999999/reservations');

        self::assertResponseStatusCodeSame(404);
    }

    private function rows(Crawler $crawler): Crawler
    {
        return $crawler->filter('table.data-table-stack tbody tr');
    }

    /** The period a stay shows, as Reservations/_macros.html.twig writes it */
    private function period(int $stay): string
    {
        $arrival = new \DateTime(sprintf('%+d days', -1000 + 20 * $stay));
        $departure = (clone $arrival)->modify('+3 days');

        return $arrival->format('d.m.Y').' – '.$departure->format('d.m.Y');
    }

    private function customer(string $lastname): Customer
    {
        $customer = new Customer();
        $customer->setSalutation('Frau');
        $customer->setFirstname('Anna');
        $customer->setLastname($lastname);
        $this->em()->persist($customer);

        return $customer;
    }

    private function reservation(int $arrivalInDays, Customer $booker): void
    {
        $em = $this->em();
        $reservation = new Reservation();
        $reservation->setReservationOrigin($em->getRepository(ReservationOrigin::class)->findOneBy([]));
        $reservation->setReservationStatus($em->getRepository(ReservationStatus::class)->findOneBy([]));
        $reservation->setPersons(2);
        $reservation->setStartDate(new \DateTime(sprintf('%+d days', $arrivalInDays)));
        $reservation->setEndDate(new \DateTime(sprintf('%+d days', $arrivalInDays + 3)));
        $reservation->setAppartment($this->room);
        $reservation->setReservationDate(new \DateTime());
        $reservation->setIsConflict(false);
        $reservation->setIsConflictIgnored(false);
        $reservation->setUuid(Uuid::v4());
        $reservation->setBooker($booker);
        $reservation->addCustomer($this->guest);
        $em->persist($reservation);
        $em->flush();

        $this->reservationIds[] = (int) $reservation->getId();
    }

    private function userWithCustomers(): User
    {
        $em = $this->em();
        $user = new User();
        $user->setUsername('history_'.bin2hex(random_bytes(6)));
        $user->setFirstname('Test');
        $user->setLastname('Customers');
        $user->setEmail(sprintf('history+%s@example.com', bin2hex(random_bytes(4))));
        $user->setActive(true);
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, 'ChangeMe123!'));
        $user->setLastSeenVersion('99.99.99');
        $role = $em->getRepository(Role::class)->findOneBy(['role' => 'ROLE_CUSTOMERS']);
        $user->setRoleEntities(null !== $role ? [$role] : []);
        $em->persist($user);
        $em->flush();

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        $em = static::getContainer()->get(ManagerRegistry::class)->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
