<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Appartment;
use App\Entity\Customer;
use App\Entity\ReservationOrigin;
use App\Entity\ReservationStatus;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The times, status, origin and remark in the preview of a new booking are kept in the session as
 * they change, so the preview shows them again whenever it loads anew; a new booking starts
 * without them. Nothing is stored in the database.
 */
final class NewReservationDetailsTest extends WebTestCase
{
    private const FROM = '2041-06-10';
    private const END = '2041-06-13';

    public function testThePreviewDoesNotCreateInvoicePositionsInTheSession(): void
    {
        $client = $this->authenticatedClient();
        $this->startPreview($client);

        $session = $client->getRequest()->getSession();
        self::assertFalse($session->has('invoicePositionsAppartments'));
        self::assertFalse($session->has('invoicePositionsMiscellaneous'));
    }

    public function testThePreviewShowsTheDetailsSavedAgain(): void
    {
        $client = $this->authenticatedClient();
        $preview = $this->startPreview($client);
        $status = $this->other(ReservationStatus::class, $this->pickedStatus($preview));
        $origin = $this->other(ReservationOrigin::class, $this->selected($preview, '#reservation-origin'));

        $client->request('POST', '/reservation/reservation/new/details', [
            '_token' => $preview->filter('[data-details-token]')->attr('data-details-token'),
            'arrivalTime' => '17:30',
            'departureTime' => 'later',
            'reservation-status' => (string) $status,
            'reservation-origin' => (string) $origin,
            'remark' => 'Late arrival',
        ]);
        self::assertResponseStatusCodeSame(204);

        $preview = $client->request('POST', '/reservation/reservation/new/preview', ['tab' => 'prices']);
        self::assertResponseIsSuccessful();
        self::assertSame((string) $status, $this->pickedStatus($preview));
        // The menu at the top marks it as well
        self::assertSame((string) $status, $preview->filter('.reservation-status-option[aria-current="true"]')->attr('data-reservation-new-status-param'));
        self::assertSame((string) $origin, $this->selected($preview, '#reservation-origin'));
        self::assertSame('Late arrival', $preview->filter('#reservation-remark')->text());
        self::assertSame('17:30', $preview->filter('#reservation-arrivalTime')->attr('value'));
        // Not a time: left empty
        self::assertSame('', $preview->filter('#reservation-departureTime')->attr('value'));

        // A new booking starts without them
        $preview = $this->startPreview($client);
        self::assertSame('', $preview->filter('#reservation-remark')->text());
        self::assertSame('', $preview->filter('#reservation-arrivalTime')->attr('value'));
    }

    public function testAForgedTokenSavesNothing(): void
    {
        $client = $this->authenticatedClient();
        $this->startPreview($client);

        $client->request('POST', '/reservation/reservation/new/details', ['_token' => 'forged', 'remark' => 'Forged']);
        self::assertResponseStatusCodeSame(403);

        $preview = $client->request('POST', '/reservation/reservation/new/preview');
        self::assertSame('', $preview->filter('#reservation-remark')->text());
    }

    /** A room of the sample data for the period, the guest of the sample data, and the preview */
    private function startPreview(KernelBrowser $client): Crawler
    {
        $room = $this->em()->getRepository(Appartment::class)->findOneBy([]) ?? throw new \RuntimeException('No room in the sample data.');
        $client->request('POST', '/reservation/appartments/selectable/add/to/reservation', [
            'createNewReservation' => 'true',
            'appartmentid' => (string) $room->getId(),
            'from' => self::FROM,
            'end' => self::END,
        ]);
        self::assertResponseIsSuccessful();

        $guest = $this->em()->getRepository(Customer::class)->findOneBy(['lastname' => 'Mustermann']) ?? throw new \RuntimeException('No guest in the sample data.');
        $preview = $client->request('POST', '/reservation/reservation/new/preview', ['customerid' => (string) $guest->getId()]);
        self::assertResponseIsSuccessful();

        return $preview;
    }

    /** The status is picked from a menu into a hidden field */
    private function pickedStatus(Crawler $preview): string
    {
        return (string) $preview->filter('input#reservation-status')->attr('value');
    }

    private function selected(Crawler $preview, string $select): string
    {
        return (string) $preview->filter($select.' option[selected]')->attr('value');
    }

    /**
     * Another entity of the class than the one with `$id`.
     *
     * @param class-string<ReservationStatus|ReservationOrigin> $class
     */
    private function other(string $class, string $id): int
    {
        foreach ($this->em()->getRepository($class)->findAll() as $entity) {
            if ((string) $entity->getId() !== $id) {
                return (int) $entity->getId();
            }
        }
        throw new \RuntimeException('The sample data need a second '.$class.'.');
    }

    private function authenticatedClient(): KernelBrowser
    {
        $client = self::createClient();
        $admin = $this->em()->getRepository(User::class)->findOneBy(['username' => 'test-admin']) ?? throw new \RuntimeException('Prepared test admin missing.');
        $client->loginUser($admin, 'main');

        return $client;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
