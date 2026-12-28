<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Reservation;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The link to a reservation in emails and in the notification bell: /reservation/?reservation=<id>.
 */
final class ReservationLinkTest extends WebTestCase
{
    public function testThePlanIsToldToOpenTheReservation(): void
    {
        $client = $this->signedInClient();
        $reservation = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Reservation::class)->findOneBy([]);
        self::assertInstanceOf(Reservation::class, $reservation);

        $client->request('GET', '/reservation/?reservation='.$reservation->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorExists(sprintf('[data-reservations-open-url-value="/reservation/get/%d"]', $reservation->getId()));
        self::assertSelectorNotExists('[data-flash="warning"]');
    }

    public function testAReservationThatIsGoneShowsThePlanWithAWarning(): void
    {
        $client = $this->signedInClient();

        $client->request('GET', '/reservation/?reservation=99999999');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-reservations-open-url-value]');
        self::assertSelectorExists('[data-flash="warning"]');
    }

    #[DataProvider('addressesWithoutAReservation')]
    public function testThePlanShowsAsUsualWithoutAReservation(string $address): void
    {
        $client = $this->signedInClient();

        $client->request('GET', $address);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-reservations-open-url-value]');
        self::assertSelectorNotExists('[data-flash="warning"]');
    }

    /** @return iterable<string, array{string}> */
    public static function addressesWithoutAReservation(): iterable
    {
        yield 'no parameter' => ['/reservation/'];
        yield 'empty' => ['/reservation/?reservation='];
        yield 'not a number' => ['/reservation/?reservation=abc'];
    }

    public function testThePasskeySignInReturnsToTheReservation(): void
    {
        $client = static::createClient();
        $client->request('GET', '/reservation/?reservation=5');
        self::assertResponseRedirects();

        $crawler = $client->followRedirect();

        self::assertStringEndsWith('/reservation/?reservation=5', (string) $crawler->filter('form[data-webauthn-success-redirect-uri-value]')->attr('data-webauthn-success-redirect-uri-value'));
    }

    private function signedInClient(): KernelBrowser
    {
        $client = static::createClient();
        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['username' => 'test-admin']);
        self::assertNotNull($user);
        $client->loginUser($user);

        return $client;
    }
}
