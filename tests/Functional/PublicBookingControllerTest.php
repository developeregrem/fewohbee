<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Appartment;
use App\Entity\Enum\PublicBookingMode;
use App\Entity\Enum\PublicBookingTheme;
use App\Entity\OnlineBookingConfig;
use App\Entity\User;
use App\Exception\PublicBookingException;
use App\Repository\WorkflowRepository;
use App\Service\OnlineBooking\OnlineBookingConfigService;
use App\Service\OnlineBooking\PublicBookingAbuseProtectionService;
use App\Service\OnlineBooking\PublicBookingService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\Uid\Uuid;

/**
 * Exercises guest booking pages and settings through the HTTP kernel.
 * Checks that blocked submissions never reach the booking creation service.
 */
final class PublicBookingControllerTest extends WebTestCase
{
    /** Ensure the public booking page is reachable without authentication. */
    public function testBookPageIsPubliclyReachable(): void
    {
        $client = self::createClient();
        $client->request('GET', '/book');

        self::assertResponseStatusCodeSame(200);
    }

    /** Ensure embed mode renders and keeps the public booking route accessible. */
    public function testBookPageEmbedModeLoads(): void
    {
        $client = self::createClient();
        $client->request('GET', '/book?embed=1');

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('--fhb-primary', (string) $client->getResponse()->getContent());
    }

    /** Ensure online-booking settings expose the canonical confirmation workflow via its compact edit button. */
    public function testSettingsLinkToBookingConfirmationWorkflow(): void
    {
        $client = self::createClient();
        $client->loginUser($this->getAdminUser(), 'main');

        $workflow = self::getContainer()->get(WorkflowRepository::class)->findBySystemCode('confirm_online_booking');
        self::assertNotNull($workflow);

        $crawler = $client->request('GET', '/settings/online-booking');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter(sprintf(
            'a[href="/settings/workflows/%d/edit"] i.fa-pen',
            (int) $workflow->getId(),
        )));
        self::assertCount(0, $crawler->filter('[name="online_booking_config[confirmationEmailTemplateId]"]'));
    }

    /** Ensure submit validation errors keep the user on step three with availability and form input intact. */
    public function testSubmitValidationErrorKeepsPreviewState(): void
    {
        $client = self::createClient();
        $config = $this->createEnabledConfig();
        $publicBookingService = $this->createMock(PublicBookingService::class);
        $publicBookingService->expects(self::once())
            ->method('validateEnabledConfig')
            ->willReturn(null);
        $publicBookingService->expects(self::once())
            ->method('buildSelectionPreview')
            ->willReturn($this->singleRoomPreview());
        $publicBookingService->expects(self::once())
            ->method('createBooking')
            ->willThrowException(new PublicBookingException('online_booking.error.booker_required'));

        $this->overrideBookingServices($publicBookingService, $config, $this->createNoopAbuseProtectionService());

        $client->request('POST', '/book', [
            'intent' => 'submit',
            'dateFrom' => '2099-05-10',
            'dateTo' => '2099-05-12',
            'persons' => 1,
            'roomsCount' => 1,
            'occ_category:1_p1' => 1,
            'firstname' => 'Max',
            'lastname' => 'Mustermann',
            'email' => 'max@example.com',
            'address' => 'Musterstrasse 1',
            'zip' => '12345',
            'city' => 'Berlin',
            'country' => 'Deutschland',
        ]);

        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('alert alert-danger', $content);
        self::assertStringContainsString('value="Max"', $content);
        self::assertStringContainsString('value="Mustermann"', $content);
        self::assertStringContainsString('80,00', $content);
        self::assertStringContainsString('Einzelzimmer', $content);
        self::assertStringContainsString('name="comment"', $content);
        self::assertStringContainsString('name="intent" value="submit"', $content);
    }

    /** Ensure the configured placeholder reaches the comment field in both themes, escaped as plain text. */
    #[DataProvider('themes')]
    public function testCommentFieldShowsConfiguredPlaceholder(PublicBookingTheme $theme): void
    {
        $client = self::createClient();
        $config = $this->createEnabledConfig();
        $config->setTheme($theme);
        $config->setCommentPlaceholder('Wann reist du an? <b>"ca. 17 Uhr"</b>');

        $publicBookingService = $this->createStub(PublicBookingService::class);
        $publicBookingService->method('validateEnabledConfig')->willReturn(null);
        $publicBookingService->method('buildSelectionPreview')->willReturn($this->singleRoomPreview());
        $publicBookingService->method('createBooking')
            ->willThrowException(new PublicBookingException('online_booking.error.booker_required'));
        $this->overrideBookingServices($publicBookingService, $config, $this->createNoopAbuseProtectionService());

        $crawler = $client->request('POST', '/book', [
            'intent' => 'submit',
            'dateFrom' => '2099-05-10',
            'dateTo' => '2099-05-12',
            'persons' => 1,
            'roomsCount' => 1,
            'occ_category:1_p1' => 1,
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame('Wann reist du an? <b>"ca. 17 Uhr"</b>', $crawler->filter('textarea[name="comment"]')->attr('placeholder'));
        self::assertStringNotContainsString('<b>"ca. 17 Uhr"</b>', (string) $client->getResponse()->getContent());
    }

    /** Ensure the offer says which period its prices cover and the salutation starts with a readable prompt. */
    public function testOfferNamesThePeriodAndSalutationHasAPrompt(): void
    {
        $client = self::createClient();
        $config = $this->createEnabledConfig();

        $publicBookingService = $this->createStub(PublicBookingService::class);
        $publicBookingService->method('validateEnabledConfig')->willReturn(null);
        $publicBookingService->method('buildSelectionPreview')->willReturn($this->singleRoomPreview());
        $publicBookingService->method('createBooking')
            ->willThrowException(new PublicBookingException('online_booking.error.booker_required'));
        $this->overrideBookingServices($publicBookingService, $config, $this->createNoopAbuseProtectionService());

        $crawler = $client->request('POST', '/book', [
            'intent' => 'submit',
            'dateFrom' => '2099-05-10',
            'dateTo' => '2099-05-12',
            'persons' => 1,
            'roomsCount' => 1,
            'occ_category:1_p1' => 1,
        ]);

        self::assertResponseIsSuccessful();
        $translator = self::getContainer()->get('translator');
        $locale = $client->getRequest()->getLocale();
        self::assertStringContainsString(
            $translator->trans('online_booking.public.selection.price_period', ['%count%' => 2], null, $locale),
            $crawler->filter('.fhb-offer-hint')->text()
        );
        self::assertSame(
            $translator->trans('online_booking.public.select_placeholder', [], null, $locale),
            $crawler->filter('select[name="salutation"] option[value=""]')->text()
        );
        // Past step 1 the search button only re-runs the search, so it is not the main action.
        self::assertStringContainsString('btn-outline-primary', $crawler->filter('button[name="intent"][value="availability"]')->attr('class'));
    }

    /** Ensure an empty setting leaves the comment field without a placeholder. */
    public function testCommentFieldHasNoPlaceholderByDefault(): void
    {
        $client = self::createClient();

        $publicBookingService = $this->createStub(PublicBookingService::class);
        $publicBookingService->method('validateEnabledConfig')->willReturn(null);
        $publicBookingService->method('buildSelectionPreview')->willReturn($this->singleRoomPreview());
        $publicBookingService->method('createBooking')
            ->willThrowException(new PublicBookingException('online_booking.error.booker_required'));
        $this->overrideBookingServices($publicBookingService, $this->createEnabledConfig(), $this->createNoopAbuseProtectionService());

        $crawler = $client->request('POST', '/book', [
            'intent' => 'submit',
            'dateFrom' => '2099-05-10',
            'dateTo' => '2099-05-12',
            'persons' => 1,
            'roomsCount' => 1,
            'occ_category:1_p1' => 1,
        ]);

        self::assertResponseIsSuccessful();
        self::assertNull($crawler->filter('textarea[name="comment"]')->attr('placeholder'));
    }

    /** A guest who goes back to change the stay finds their details and extras again. */
    #[DataProvider('themes')]
    public function testGuestDetailsAndExtrasSurviveANewSearch(PublicBookingTheme $theme): void
    {
        $client = self::createClient();
        // Two requests: the replaced services must outlive the first one.
        $client->disableReboot();
        $config = $this->createEnabledConfig();
        $config->setTheme($theme);
        $preview = $this->singleRoomPreview();
        $preview['extras'] = [[
            'id' => 7,
            'description' => 'Parkplatz',
            'calculationType' => 'flat',
            'maxQuantity' => 1,
            'unitPriceFormatted' => '5,00',
            'pricePerUnitFormatted' => '5,00',
        ]];

        $publicBookingService = $this->createStub(PublicBookingService::class);
        $publicBookingService->method('validateEnabledConfig')->willReturn(null);
        $publicBookingService->method('buildSelectionPreview')->willReturn($preview);
        $this->overrideBookingServices($publicBookingService, $config, $this->createNoopAbuseProtectionService());

        $crawler = $client->request('POST', '/book', [
            'intent' => 'availability',
            'dateFrom' => '2099-05-10',
            'dateTo' => '2099-05-12',
            'persons' => 1,
            'roomsCount' => 1,
            'extra_7' => 1,
            'firstname' => 'Max "Maxi"',
            'comment' => 'Späte Anreise',
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame('hidden', $crawler->filter('[name="firstname"]')->attr('type'));
        self::assertSame('Max "Maxi"', $crawler->filter('[name="firstname"]')->attr('value'));
        self::assertSame('Späte Anreise', $crawler->filter('[name="comment"]')->attr('value'));
        self::assertCount(0, $crawler->filter('[name="lastname"]'));
        self::assertNotNull($crawler->filter('[name="extra_7"]')->attr('checked'));

        // Step 3 has the real fields; a hidden copy next to them would be sent as well.
        $crawler = $client->submit($crawler->filter('[data-fhb-continue]')->form());

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[name="firstname"]'));
        self::assertSame('Max "Maxi"', $crawler->filter('#firstname')->attr('value'));
        self::assertSame('summary-key', $crawler->filter('[name="quotedSelection"]')->attr('value'));
    }

    /** Three parking spaces for three rooms become two when only two rooms are left, not none. */
    #[DataProvider('themes')]
    public function testExtraQuantityIsLimitedToWhatTheNewSearchAllows(PublicBookingTheme $theme): void
    {
        $crawler = $this->postWithPreview($theme, 'availability', [
            'extras' => [[
                'id' => 7,
                'description' => 'Parkplatz',
                'calculationType' => 'flat',
                'maxQuantity' => 2,
                'unitPriceFormatted' => '5,00',
                'pricePerUnitFormatted' => '5,00',
            ]],
        ], ['roomsCount' => 2, 'extra_7' => 3]);

        self::assertSame('2', $crawler->filter('select[name="extra_7"] option[selected]')->attr('value'));
    }

    /** The page after a refused submit shows the same lines and total as the regular summary. */
    #[DataProvider('themes')]
    public function testSummaryAfterARefusedSubmitKeepsAdjustmentsAndTouristTax(PublicBookingTheme $theme): void
    {
        $crawler = $this->postWithPreview($theme, 'submit', [
            'modifierBreakdown' => [['label' => 'Kinderrabatt', 'total' => -20.0, 'totalFormatted' => '-20,00']],
            'modifierTotalFormatted' => '-20,00',
            'touristTaxLines' => [['label' => 'Kurtaxe Erwachsene', 'total' => 6.0, 'totalFormatted' => '6,00']],
            'touristTaxTotalFormatted' => '6,00',
            'grandTotal' => 66.0,
            'grandTotalFormatted' => '66,00',
        ]);

        self::assertStringContainsString('passte nicht mehr zur angezeigten Zusammenfassung', $crawler->filter('#fhb-form-error')->text());
        $details = $crawler->filter('[data-fhb-details]')->text();
        self::assertStringContainsString('Kurtaxe Erwachsene 6,00', $details);
        self::assertStringContainsString('Gesamtpreis 66,00', $details);
        self::assertSame('6600', $crawler->filter('[name="quotedTotal"]')->attr('value'));
        self::assertSame('summary-key', $crawler->filter('[name="quotedSelection"]')->attr('value'));
    }

    /** With nothing but a child discount the total must still be the one the guest pays. */
    #[DataProvider('themes')]
    public function testSummaryTotalIncludesAdjustmentsWithoutExtrasOrTouristTax(PublicBookingTheme $theme): void
    {
        $crawler = $this->postWithPreview($theme, 'preview', [
            'modifierBreakdown' => [['label' => 'Kinderrabatt', 'total' => -20.0, 'totalFormatted' => '-20,00']],
            'modifierTotalFormatted' => '-20,00',
            'grandTotal' => 60.0,
            'grandTotalFormatted' => '60,00',
        ]);

        self::assertStringContainsString('Gesamtpreis 60,00', $crawler->filter('[data-fhb-details]')->text());
    }

    /**
     * Post one step for a single room; a submit is refused because the selection changed.
     *
     * @param array<string, mixed>      $preview overrides for {@see singleRoomPreview()}
     * @param array<string, int|string> $fields  further or other form fields to post
     */
    private function postWithPreview(PublicBookingTheme $theme, string $intent, array $preview, array $fields = []): Crawler
    {
        $client = self::createClient();
        $config = $this->createEnabledConfig();
        $config->setTheme($theme);
        $publicBookingService = $this->createStub(PublicBookingService::class);
        $publicBookingService->method('validateEnabledConfig')->willReturn(null);
        $publicBookingService->method('buildSelectionPreview')->willReturn(array_merge($this->singleRoomPreview(), $preview));
        $publicBookingService->method('createBooking')
            ->willThrowException(new PublicBookingException('online_booking.error.selection_changed'));
        $this->overrideBookingServices($publicBookingService, $config, $this->createNoopAbuseProtectionService());

        $crawler = $client->request('POST', '/book', $fields + [
            'intent' => $intent,
            'dateFrom' => '2099-05-10',
            'dateTo' => '2099-05-12',
            'persons' => 1,
            'roomsCount' => 1,
            'occ_category:1_p1' => 1,
        ], server: ['HTTP_ACCEPT_LANGUAGE' => 'de-DE']);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /** @return iterable<string, array{PublicBookingTheme}> */
    public static function themes(): iterable
    {
        yield 'modern' => [PublicBookingTheme::MODERN];
        yield 'classic' => [PublicBookingTheme::CLASSIC];
    }

    public function testBusyProtectionStoreReturnsTemporaryErrorBeforeBooking(): void
    {
        $client = self::createClient();
        $service = $this->createMock(PublicBookingService::class);
        $service->expects(self::never())->method('createBooking');
        $this->overrideBookingServices($service, $this->createEnabledConfig(), $this->createNoopAbuseProtectionService());
        $db = $this->createStub(\Doctrine\DBAL\Connection::class);
        $db->method('fetchOne')->willReturn(0);
        $window = new \App\Security\AbuseWindow(new \Symfony\Component\Cache\Adapter\ArrayAdapter(), $db, 'test');
        self::getContainer()->set(\App\Service\OnlineBooking\PublicBookingQuota::class, new \App\Service\OnlineBooking\PublicBookingQuota($window, true));

        $client->request('POST', '/book', ['intent' => 'submit', 'submit_token' => 'test']);
        self::assertResponseStatusCodeSame(503);
        self::assertResponseHeaderSame('Retry-After', '30');
    }

    #[\PHPUnit\Framework\Attributes\BackupGlobals(true)]
    public function testExtendedQuotaStopsSubmitBeforeAnyBookingSideEffects(): void
    {
        $_SERVER['EXTENDED_ABUSE_PROTECTION'] = $_ENV['EXTENDED_ABUSE_PROTECTION'] = 'true';
        $client = self::createClient();
        $client->disableReboot();
        $ip = '2001:db8:1:'.bin2hex(random_bytes(2)).'::1';
        $client->setServerParameter('REMOTE_ADDR', $ip);
        $service = $this->createMock(PublicBookingService::class);
        $service->expects(self::never())->method('createBooking');
        $service->method('buildSelectionPreview')->willReturn($this->singleRoomPreview());
        $this->overrideBookingServices($service, $this->createEnabledConfig(), $this->createNoopAbuseProtectionService());

        $quota = self::getContainer()->get(\App\Service\OnlineBooking\PublicBookingQuota::class);
        for ($i = 0; $i < 3; ++$i) {
            $quota->submit($ip, $ip.$i.'@example.org', static fn () => true);
        }
        $client->request('POST', '/book', [
            'intent' => 'submit',
            'dateFrom' => '2099-05-10',
            'dateTo' => '2099-05-12',
            'persons' => 1,
            'roomsCount' => 1,
            'occ_category:1_p1' => 1,
            'salutation' => 'Mr',
            'firstname' => 'Max',
            'lastname' => 'Mustermann',
            'email' => 'max@example.com',
            'address' => 'Musterstrasse 1',
            'zip' => '12345',
            'city' => 'Berlin',
            'country' => 'Deutschland',
        ]);

        self::assertResponseStatusCodeSame(429);
        self::assertResponseHasHeader('Retry-After');
        self::assertSelectorExists('#fhb-form-fallback');
        self::assertSelectorExists('input[name="email"][value="max@example.com"]');
    }

    /** Ensure successful submit redirects and the GET success state no longer renders the form. */
    public function testSuccessfulSubmitUsesPrgAndDoesNotRenderFormAfterRedirect(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $config = $this->createEnabledConfig();
        $config->setSuccessMessageText('Danke fuer Ihre Anfrage.');

        $publicBookingService = $this->createMock(PublicBookingService::class);
        $publicBookingService->expects(self::exactly(2))
            ->method('validateEnabledConfig')
            ->willReturn(null);
        $publicBookingService->expects(self::once())
            ->method('createBooking')
            ->willReturn([
                'reservations' => [],
                'bookingGroupUuid' => Uuid::v4(),
                'roomTotal' => 80.0,
                'roomTotalFormatted' => '80,00',
                'roomPriceBreakdown' => [],
                'modifierTotal' => 0.0,
                'modifierBreakdown' => [],
            ]);

        $this->overrideBookingServices($publicBookingService, $config, $this->createNoopAbuseProtectionService());

        $client->followRedirects(false);
        $client->request('POST', '/book', [
            'intent' => 'submit',
            'dateFrom' => '2099-05-10',
            'dateTo' => '2099-05-12',
            'persons' => 1,
            'roomsCount' => 1,
            'occ_category:1_p1' => 1,
            'salutation' => 'Mr',
            'firstname' => 'Max',
            'lastname' => 'Mustermann',
            'email' => 'max@example.com',
            'address' => 'Musterstrasse 1',
            'zip' => '12345',
            'city' => 'Berlin',
            'country' => 'Deutschland',
        ]);

        self::assertResponseRedirects();
        self::assertStringContainsString('submitted=1', (string) $client->getResponse()->headers->get('Location'));

        $client->request('GET', '/book?submitted=1&mode=INQUIRY');
        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('alert alert-success', $content);
        self::assertStringContainsString('Danke fuer Ihre Anfrage.', $content);
        self::assertStringNotContainsString('<form method="post"', $content);
    }

    /** Ensure the classic theme keeps rendering its own frozen templates. */
    public function testClassicThemeRendersLegacyTemplates(): void
    {
        $client = self::createClient();
        $config = $this->createEnabledConfig();
        $config->setTheme(PublicBookingTheme::CLASSIC);
        $this->overrideBookingServices(
            $this->createEnabledBookingService(),
            $config,
            $this->createNoopAbuseProtectionService(),
        );

        $client->request('GET', '/book');

        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('--fhb-primary', $content);
        self::assertStringContainsString('class="fhb-booking-root"', $content);
        self::assertStringNotContainsString('public-booking-modern.css', $content);
    }

    /** The date fields stop at the booking horizon: departure on its last day, arrival the day before. */
    #[DataProvider('themes')]
    public function testDateFieldsStopAtTheBookingHorizon(PublicBookingTheme $theme): void
    {
        $client = self::createClient();
        $config = $this->createEnabledConfig();
        $config->setTheme($theme);
        $config->setBookingHorizonMonths(3);
        $this->overrideBookingServices(
            $this->createEnabledBookingService(),
            $config,
            $this->createNoopAbuseProtectionService(),
        );

        $crawler = $client->request('GET', '/book');

        self::assertResponseIsSuccessful();
        $lastDeparture = new \DateTimeImmutable('today')->modify('+3 months');
        self::assertSame($lastDeparture->format('Y-m-d'), $crawler->filter('#dateTo')->attr('max'));
        self::assertSame($lastDeparture->modify('-1 day')->format('Y-m-d'), $crawler->filter('#dateFrom')->attr('max'));
    }

    /** Without a booking horizon the date fields have no upper limit. */
    #[DataProvider('themes')]
    public function testDateFieldsHaveNoMaxWithoutABookingHorizon(PublicBookingTheme $theme): void
    {
        $client = self::createClient();
        $config = $this->createEnabledConfig();
        $config->setTheme($theme);
        $config->setBookingHorizonMonths(null);
        $this->overrideBookingServices(
            $this->createEnabledBookingService(),
            $config,
            $this->createNoopAbuseProtectionService(),
        );

        $crawler = $client->request('GET', '/book');

        self::assertResponseIsSuccessful();
        self::assertNull($crawler->filter('#dateTo')->attr('max'));
        self::assertNull($crawler->filter('#dateFrom')->attr('max'));
    }

    /** Ensure the modern theme is used by default and loads its dedicated stylesheet. */
    public function testModernThemeIsDefaultAndLoadsItsStylesheet(): void
    {
        $client = self::createClient();
        $this->overrideBookingServices(
            $this->createEnabledBookingService(),
            $this->createEnabledConfig(),
            $this->createNoopAbuseProtectionService(),
        );

        $client->request('GET', '/book');

        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('public-booking-modern.css', $content);
        self::assertStringContainsString('--fhb-primary', $content);
        self::assertStringContainsString('class="fhb-steps"', $content);
    }

    public function testCalendarUsesABookabilityMessageForAnEmptyAvailabilityResult(): void
    {
        $client = self::createClient();
        $room = $this->getCalendarRoom();
        $config = $this->createEnabledConfig();
        $config->setMode(PublicBookingMode::CALENDAR);

        $publicBookingService = $this->createMock(PublicBookingService::class);
        $publicBookingService->expects(self::once())
            ->method('validateEnabledConfig')
            ->willReturn(null);
        $publicBookingService->expects(self::once())
            ->method('buildSelectionPreview')
            ->willReturn(['availability' => [], 'extras' => []]);

        $configService = $this->createStub(OnlineBookingConfigService::class);
        $configService->method('getConfig')->willReturn($config);
        $configService->method('getAllowedRoomIds')->willReturn([(int) $room->getId()]);
        $configService->method('getAllowedSubsidiaryIds')->willReturn([(int) $room->getObject()->getId()]);
        $configService->method('countBookableRooms')->willReturn(1);

        self::getContainer()->set(PublicBookingService::class, $publicBookingService);
        self::getContainer()->set(OnlineBookingConfigService::class, $configService);
        self::getContainer()->set(PublicBookingAbuseProtectionService::class, $this->createNoopAbuseProtectionService());

        $dateFrom = new \DateTimeImmutable('tomorrow');
        $client->request('POST', '/book', [
            'intent' => 'availability',
            'room' => (string) $room->getUuid(),
            'dateFrom' => $dateFrom->format('Y-m-d'),
            'dateTo' => $dateFrom->modify('+2 days')->format('Y-m-d'),
            'persons' => 1,
            'roomsCount' => 1,
        ], server: ['HTTP_ACCEPT_LANGUAGE' => 'de-DE']);

        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString(
            'Dieser Aufenthalt kann leider nicht online gebucht werden.',
            $content,
        );
        self::assertStringNotContainsString(
            'Für Ihre gewünschten Suchkriterien konnte leider kein passendes Zimmer gefunden werden.',
            $content,
        );
    }

    /** Ensure anonymous visitors cannot switch the theme through the preview parameter. */
    public function testPreviewThemeParameterIsIgnoredForAnonymousVisitors(): void
    {
        $client = self::createClient();
        $this->overrideBookingServices(
            $this->createEnabledBookingService(),
            $this->createEnabledConfig(),
            $this->createNoopAbuseProtectionService(),
        );

        $client->request('GET', '/book?previewTheme=classic');

        self::assertResponseIsSuccessful();
        // Configured theme is modern, so the preview request must not fall back to classic.
        self::assertStringContainsString('public-booking-modern.css', (string) $client->getResponse()->getContent());
    }

    /** Ensure administrators can preview the other theme without changing the configuration. */
    public function testPreviewThemeParameterAppliesForAdmins(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $client->loginUser($this->getAdminUser(), 'main');
        $this->overrideBookingServices(
            $this->createEnabledBookingService(),
            $this->createEnabledConfig(),
            $this->createNoopAbuseProtectionService(),
        );

        $client->request('GET', '/book?previewTheme=classic');

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('public-booking-modern.css', (string) $client->getResponse()->getContent());
    }

    /**
     * A colour input can never submit an empty value, so a checkbox decides whether the
     * background colour applies at all. Both directions must survive a save.
     */
    public function testBackgroundColourFollowsItsCheckbox(): void
    {
        $client = self::createClient();
        $client->loginUser($this->getAdminUser(), 'main');

        // Switch it on with a colour …
        $crawler = $client->request('GET', '/settings/online-booking');
        $form = $crawler->filter('form[name="online_booking_config"]')->form();
        $useBackgroundColor = $form['online_booking_config[useBackgroundColor]'];
        self::assertInstanceOf(ChoiceFormField::class, $useBackgroundColor);
        $useBackgroundColor->tick();
        $form['online_booking_config[themeBackgroundColor]']->setValue('#123456');
        $client->submit($form);

        self::assertSame('#123456', $this->readConfig()->getThemeBackgroundColor());

        // Reloading must show the switch as on — otherwise the next save would clear
        // the colour again without the user touching anything.
        $crawler = $client->request('GET', '/settings/online-booking');
        self::assertNotEmpty(
            $crawler->filter('#online_booking_config_useBackgroundColor[checked]'),
            'The switch must be ticked while a colour is stored.'
        );

        // … and off again, which must clear it despite the colour still being submitted.
        $crawler = $client->request('GET', '/settings/online-booking');
        $form = $crawler->filter('form[name="online_booking_config"]')->form();
        $useBackgroundColor = $form['online_booking_config[useBackgroundColor]'];
        self::assertInstanceOf(ChoiceFormField::class, $useBackgroundColor);
        $useBackgroundColor->untick();
        $client->submit($form);

        self::assertNull($this->readConfig()->getThemeBackgroundColor());
    }

    /** Read the singleton config straight from the database. */
    private function readConfig(): OnlineBookingConfig
    {
        $em = $this->getEntityManager();
        $em->clear();

        $config = $em->getRepository(OnlineBookingConfig::class)->findOneBy([]);
        if (!$config instanceof OnlineBookingConfig) {
            self::fail('Online booking config not found.');
        }

        return $config;
    }

    /** Return the shared admin user from test fixtures. */
    private function getAdminUser(): User
    {
        $em = $this->getEntityManager();
        $user = $em->getRepository(User::class)->findOneBy(['username' => 'test-admin']);

        if (!$user instanceof User) {
            self::fail('Admin user not found in test database.');
        }

        return $user;
    }

    /** Return the default entity manager for test data setup helpers. */
    private function getEntityManager(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get('doctrine')->getManager();

        return $em;
    }

    /** Return one active room that the single-accommodation calendar can represent. */
    private function getCalendarRoom(): Appartment
    {
        $rooms = $this->getEntityManager()->getRepository(Appartment::class)->findBy(['active' => true]);
        foreach ($rooms as $room) {
            if (true !== $room->isMultipleOccupancy()) {
                return $room;
            }
        }

        self::fail('No usable room found in the test database.');
    }

    /**
     * Selection preview of one single room for 80 €, as step three needs it.
     *
     * @return array<string, mixed>
     */
    private function singleRoomPreview(): array
    {
        $availability = [[
            'typeKey' => 'category:1',
            'typeLabel' => 'Einzelzimmer',
            'typeDescription' => 'Ruhige Lage',
            'maxGuests' => 1,
            'availableCount' => 1,
            'roomIds' => [11],
            'subsidiaryIds' => [1],
            'occupancyOptions' => [['persons' => 1, 'totalPrice' => 80.0, 'totalPriceFormatted' => '80,00 €']],
        ]];


        return [
            'availability' => $availability,
            'selected' => ['category:1' => [1 => 1]],
            'roomTotal' => 80.0,
            'roomTotalFormatted' => '80,00',
            'roomPriceBreakdown' => [[
                'label' => 'Einzelzimmer',
                'quantity' => 1,
                'total' => 80.0,
                'totalFormatted' => '80,00',
            ]],
            'modifierTotal' => 0.0,
            'modifierTotalFormatted' => '0,00',
            'modifierBreakdown' => [],
            'roomReservations' => [],
            'touristTaxTotal' => 0.0,
            'touristTaxTotalFormatted' => '0,00',
            'touristTaxLines' => [],
            'extras' => [],
            'selectedExtras' => [],
            'extrasTotal' => 0.0,
            'extrasTotalFormatted' => '0,00',
            'extrasBreakdown' => [],
            'grandTotal' => 80.0,
            'grandTotalFormatted' => '80,00',
            'selectionKey' => 'summary-key',
        ];
    }

    /** Replace the booking services in the test container for controller-level flow assertions. */
    private function overrideBookingServices(
        PublicBookingService $publicBookingService,
        OnlineBookingConfig $config,
        PublicBookingAbuseProtectionService $abuseProtectionService
    ): void
    {
        $configService = $this->createStub(OnlineBookingConfigService::class);
        $configService->method('getConfig')
            ->willReturn($config);

        self::getContainer()->set(PublicBookingService::class, $publicBookingService);
        self::getContainer()->set(OnlineBookingConfigService::class, $configService);
        self::getContainer()->set(PublicBookingAbuseProtectionService::class, $abuseProtectionService);
    }

    /** Build a minimal enabled config used in public controller tests. */
    private function createEnabledConfig(): OnlineBookingConfig
    {
        $config = new OnlineBookingConfig();
        $config->setEnabled(true);
        $config->setBookingMode(OnlineBookingConfig::BOOKING_MODE_INQUIRY);

        return $config;
    }

    /**
     * The calendar decides which days have passed from the server's time and zone,
     * never from the guest's clock: arrivals are validated against the server's date.
     */
    public function testCalendarCountsDaysByTheServersClockAndZone(): void
    {
        $client = self::createClient();
        $room = $this->getCalendarRoom();
        $config = $this->createEnabledConfig();
        $config->setMode(PublicBookingMode::CALENDAR);

        $configService = $this->createStub(OnlineBookingConfigService::class);
        $configService->method('getConfig')->willReturn($config);
        $configService->method('getAllowedRoomIds')->willReturn([(int) $room->getId()]);
        $configService->method('getAllowedSubsidiaryIds')->willReturn([(int) $room->getObject()->getId()]);
        $configService->method('countBookableRooms')->willReturn(1);

        self::getContainer()->set(PublicBookingService::class, $this->createEnabledBookingService());
        self::getContainer()->set(OnlineBookingConfigService::class, $configService);
        self::getContainer()->set(PublicBookingAbuseProtectionService::class, $this->createNoopAbuseProtectionService());
        // Half an hour before midnight in a zone where few guests live.
        self::getContainer()->set(
            ClockInterface::class,
            new MockClock('2026-11-30 23:30:00', new \DateTimeZone('Pacific/Kiritimati')),
        );

        $crawler = $client->request('GET', '/book');

        self::assertResponseIsSuccessful();
        $calendar = $crawler->filter('[data-fhb-calendar]');
        self::assertSame('2026-11-30T23:30:00+14:00', $calendar->attr('data-fhb-calendar-now'));
        self::assertSame('Pacific/Kiritimati', $calendar->attr('data-fhb-calendar-timezone'));
        self::assertSame('2026-11-30', $crawler->filter('#dateFrom')->attr('min'));
        // A stored copy would run the calendar against a moment long past.
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
    }

    /** Booking service stub that reports a valid, enabled configuration. */
    private function createEnabledBookingService(): PublicBookingService
    {
        $service = $this->createStub(PublicBookingService::class);
        $service->method('validateEnabledConfig')->willReturn(null);

        return $service;
    }

    /** Create a no-op abuse protection service mock so controller tests can focus on flow behavior. */
    private function createNoopAbuseProtectionService(): PublicBookingAbuseProtectionService
    {
        $service = $this->createStub(PublicBookingAbuseProtectionService::class);
        $service->method('createFormState')
            ->willReturnCallback(static fn (bool $includeSubmitToken): array => [
                'formStartedAt' => time() - 5,
                'submitToken' => $includeSubmitToken ? 'test-token' : null,
            ]);

        return $service;
    }
}
