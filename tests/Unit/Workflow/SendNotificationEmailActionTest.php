<?php

declare(strict_types=1);

namespace App\Tests\Unit\Workflow;

use App\Entity\Appartment;
use App\Entity\CalendarSyncImport;
use App\Entity\Customer;
use App\Entity\Enum\RoomCategoryKind;
use App\Entity\Reservation;
use App\Entity\RoomCategory;
use App\Service\AppSettingsService;
use App\Service\MailService;
use App\Service\PublicUrlService;
use App\Workflow\Action\SendNotificationEmailAction;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatorInterface;

final class SendNotificationEmailActionTest extends TestCase
{
    public function testEventIsAnnouncedWithItsLastDay(): void
    {
        $hall = (new Appartment())->setRoomCategory((new RoomCategory())->setKind(RoomCategoryKind::EVENT_SPACE));
        $hall->setNumber('Saal');
        $event = new Reservation();
        $event->setAppartment($hall);
        $event->setStartDate(new \DateTime('2030-01-12'));
        $event->setEndDate(new \DateTime('2030-01-13'));
        $event->setPersons(40);

        $sent = '';
        $sentSubject = '';
        $mail = $this->createStub(MailService::class);
        $mail->method('sendHTMLMail')->willReturnCallback(static function (string $to, string $subject, string $body) use (&$sent, &$sentSubject): void {
            $sent = $body;
            $sentSubject = $subject;
        });
        $settings = $this->createStub(AppSettingsService::class);
        $settings->method('getNotificationEmail')->willReturn('office@example.com');

        (new SendNotificationEmailAction($settings, $mail, $this->translator(), $this->createStub(UrlGeneratorInterface::class), $this->createStub(PublicUrlService::class)))
            ->execute([], $event, []);

        self::assertStringContainsString('12.01.2030', $sent);
        self::assertStringNotContainsString('13.01.2030', $sent);
        self::assertStringEndsWith('12.01.2030 – 12.01.2030', $sentSubject);
    }

    public function testEveryRoomOfABookingLinksToItsReservation(): void
    {
        $reservations = [];
        foreach ([7, 8] as $id) {
            $reservation = new Reservation();
            $reservation->setId($id);
            $reservation->setStartDate(new \DateTime('2030-01-12'));
            $reservation->setEndDate(new \DateTime('2030-01-13'));
            $reservation->setPersons(2);
            $reservations[] = $reservation;
        }

        $sent = '';
        $mail = $this->createStub(MailService::class);
        $mail->method('sendHTMLMail')->willReturnCallback(static function (string $to, string $subject, string $body) use (&$sent): void {
            $sent = $body;
        });
        $settings = $this->createStub(AppSettingsService::class);
        $settings->method('getNotificationEmail')->willReturn('office@example.com');
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(static fn (string $route, array $parameters): string => 'https://example.com/'.$route.'?'.http_build_query($parameters));

        (new SendNotificationEmailAction($settings, $mail, $this->createStub(TranslatorInterface::class), $urls, $this->createStub(PublicUrlService::class)))
            ->execute([], $reservations[0], ['allReservations' => $reservations]);

        self::assertStringContainsString('href="https://example.com/start?reservation=7"', $sent);
        self::assertStringContainsString('href="https://example.com/start?reservation=8"', $sent);
    }

    public function testTheSubjectNamesGuestOrPortalAndThePeriod(): void
    {
        $booker = new Customer();
        $booker->setFirstname('Max');
        $booker->setLastname('Mustermann');
        $online = new Reservation();
        $online->setBooker($booker);
        $imported = new Reservation();
        $imported->setCalendarSyncImport((new CalendarSyncImport())->setName('Portal'));
        $nameless = new Reservation();

        $subjects = [];
        $mail = $this->createStub(MailService::class);
        $mail->method('sendHTMLMail')->willReturnCallback(static function (string $to, string $subject) use (&$subjects): void {
            $subjects[] = $subject;
        });
        $settings = $this->createStub(AppSettingsService::class);
        $settings->method('getNotificationEmail')->willReturn('office@example.com');
        $action = new SendNotificationEmailAction($settings, $mail, $this->translator(), $this->createStub(UrlGeneratorInterface::class), $this->createStub(PublicUrlService::class));

        foreach ([$online, $imported, $nameless] as $reservation) {
            $reservation->setStartDate(new \DateTime('2030-01-12'));
            $reservation->setEndDate(new \DateTime('2030-01-14'));
            $reservation->setPersons(2);
            $action->execute([], $reservation, []);
        }

        self::assertSame([
            'Neue Onlinebuchung: Max Mustermann, 12.01.2030 – 14.01.2030',
            'Neue Buchung via Kalenderimport: Portal, 12.01.2030 – 14.01.2030',
            'Neue Onlinebuchung: 12.01.2030 – 14.01.2030',
        ], $subjects);
    }

    public function testTheDatesAreWrittenAsTheLanguageDoes(): void
    {
        $reservation = new Reservation();
        // Midnight here is still the day before in UTC
        $reservation->setStartDate(new \DateTime('2030-01-12', new \DateTimeZone('Europe/Berlin')));
        $reservation->setEndDate(new \DateTime('2030-01-14', new \DateTimeZone('Europe/Berlin')));
        $reservation->setPersons(2);

        $sent = '';
        $sentSubject = '';
        $mail = $this->createStub(MailService::class);
        $mail->method('sendHTMLMail')->willReturnCallback(static function (string $to, string $subject, string $body) use (&$sent, &$sentSubject): void {
            $sent = $body;
            $sentSubject = $subject;
        });
        $settings = $this->createStub(AppSettingsService::class);
        $settings->method('getNotificationEmail')->willReturn('office@example.com');

        (new SendNotificationEmailAction($settings, $mail, $this->translator('en'), $this->createStub(UrlGeneratorInterface::class), $this->createStub(PublicUrlService::class)))
            ->execute([], $reservation, []);

        self::assertSame('New online booking: Jan 12, 2030 – Jan 14, 2030', $sentSubject);
        self::assertStringContainsString('Jan 12, 2030 – Jan 14, 2030', $sent);
    }

    public function testLinksUseThePublicAddressWhereOneIsKnown(): void
    {
        $reservation = new Reservation();
        $reservation->setId(7);
        $reservation->setStartDate(new \DateTime('2030-01-12'));
        $reservation->setEndDate(new \DateTime('2030-01-14'));
        $reservation->setPersons(2);
        $reservation->setCalendarSyncImport((new CalendarSyncImport())->setName('Portal'));

        $sent = '';
        $mail = $this->createStub(MailService::class);
        $mail->method('sendHTMLMail')->willReturnCallback(static function (string $to, string $subject, string $body) use (&$sent): void {
            $sent = $body;
        });
        $settings = $this->createStub(AppSettingsService::class);
        $settings->method('getNotificationEmail')->willReturn('office@example.com');
        // What the router knows in a cron job
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('http://localhost/');
        $publicUrls = $this->createStub(PublicUrlService::class);
        $publicUrls->method('generate')->willReturnCallback(static fn (string $route, array $parameters): string => 'https://example.com/'.$route.'?'.http_build_query($parameters));

        (new SendNotificationEmailAction($settings, $mail, $this->createStub(TranslatorInterface::class), $urls, $publicUrls))
            ->execute([], $reservation, []);

        self::assertStringContainsString('href="https://example.com/start?reservation=7"', $sent);
        self::assertStringNotContainsString('localhost', $sent);
    }

    /** The texts as they are shipped */
    private function translator(string $locale = 'de'): Translator
    {
        $translator = new Translator($locale);
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', __DIR__.'/../../../translations/AppSettings/messages.'.$locale.'.yaml', $locale);

        return $translator;
    }
}
