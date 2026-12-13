<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Appartment;
use App\Entity\User;
use App\Service\ReservationObject;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The rooms picked for a new booking: a room's buttons send its place in the step, which must
 * name the same room in the session after another room was taken out.
 */
final class NewReservationRoomsTest extends WebTestCase
{
    private const FROM = '2041-07-10';
    private const END = '2041-07-13';
    /** A picked room's name, within its item */
    private const NAME = '[data-action$="#toggleRoom"] > .fw-semibold';

    public function testTheRoomTakenOutIsTheOnePressed(): void
    {
        $client = $this->authenticatedClient();
        [$first, $second, $third] = $this->rooms(3);
        $step = $this->pick($client, $first, $second, $third);

        $step = $this->remove($client, $step, $first);
        $step = $this->remove($client, $step, $third);

        self::assertSame([$this->label($second)], $this->roomsShown($step));
    }

    public function testTheRoomLeftCanStillBeEditedAndTakenOut(): void
    {
        $client = $this->authenticatedClient();
        [$first, $second] = $this->rooms(2);
        $step = $this->pick($client, $first, $second);
        $step = $this->remove($client, $step, $first);

        $client->request('POST', '/reservation/appartments/modify/options', [
            'appartmentid' => $this->placeOf($step, $second),
            'guestCounts' => '{}',
            'persons' => '7',
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame([(int) $second->getId() => 7], $this->personsInSession($client));

        $step = $this->remove($client, $client->getCrawler(), $second);
        self::assertSame([], $this->roomsShown($step));
    }

    private function pick(KernelBrowser $client, Appartment ...$rooms): Crawler
    {
        $step = $client->request('POST', '/reservation/appartments/selectable/add/to/reservation', [
            'createNewReservation' => 'true',
            'apartments' => array_map(static fn (Appartment $room): array => [
                'id' => (string) $room->getId(), 'from' => self::FROM, 'end' => self::END,
            ], $rooms),
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame(array_map($this->label(...), $rooms), $this->roomsShown($step));

        return $step;
    }

    /** Presses the delete button of `room` in the step */
    private function remove(KernelBrowser $client, Crawler $step, Appartment $room): Crawler
    {
        $answer = $client->request('POST', '/reservation/appartments/remove/from/reservation', [
            'appartmentid' => $this->placeOf($step, $room),
        ]);
        self::assertResponseIsSuccessful();

        return $answer;
    }

    /** The place the step gives `room`, which its buttons send */
    private function placeOf(Crawler $step, Appartment $room): string
    {
        $item = $step->filter('[data-selected-room]')
            ->reduce(fn (Crawler $item): bool => $item->filter(self::NAME)->text() === $this->label($room));
        self::assertCount(1, $item, 'The step does not show '.$this->label($room).'.');

        return (string) $item->attr('data-selected-room');
    }

    /** @return list<string> */
    private function roomsShown(Crawler $step): array
    {
        return $step->filter('[data-selected-room] '.self::NAME)->each(static fn (Crawler $name): string => $name->text());
    }

    private function label(Appartment $room): string
    {
        return $room->getNumber().' · '.$room->getDescription();
    }

    /** @return array<int, int> persons by room id, as the session holds them */
    private function personsInSession(KernelBrowser $client): array
    {
        $session = self::getContainer()->get('session.factory')->createSession();
        $cookie = $client->getCookieJar()->get($session->getName()) ?? throw new \RuntimeException('No session cookie.');
        $session->setId($cookie->getValue());
        $session->start();
        $persons = [];
        foreach ($session->get('reservationInCreation', []) as $room) {
            self::assertInstanceOf(ReservationObject::class, $room);
            $persons[(int) $room->getAppartmentId()] = $room->getPersons();
        }

        return $persons;
    }

    /** @return list<Appartment> */
    private function rooms(int $count): array
    {
        $rooms = $this->em()->getRepository(Appartment::class)->findBy(['active' => true], ['id' => 'ASC'], $count);
        self::assertCount($count, $rooms, 'The sample data need '.$count.' active rooms.');

        return $rooms;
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
