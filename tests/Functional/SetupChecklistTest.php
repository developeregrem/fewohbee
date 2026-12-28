<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\AppSettings;
use App\Entity\ReservationOrigin;
use App\Entity\ReservationStatus;
use App\Entity\Role;
use App\Entity\RoomCategory;
use App\Entity\Template;
use App\Entity\TemplateType;
use App\Entity\User;
use App\Service\MailService;
use App\Service\ReservationService;
use App\Service\Setup\ReservationDefaultsSeeder;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;

/** The setup checklist of the start page and the defaults a new installation gets. */
final class SetupChecklistTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        // Keep the same connection so that every test can be rolled back
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $this->em->getConnection();
        $this->connection->beginTransaction();
        // Other tests may have set these up; here every recommendation starts out open
        $this->connection->executeStatement('DELETE FROM invoice_settings_data');
        $this->connection->executeStatement('UPDATE online_booking_config SET enabled = 0');

        $admin = $this->em->getRepository(User::class)->findOneBy(['username' => 'test-admin']);
        self::assertInstanceOf(User::class, $admin);
        $this->client->loginUser($admin, 'main');
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        parent::tearDown();
    }

    public function testNothingIsShownOnceTheSetupIsOver(): void
    {
        $this->setSkippedSteps(null);

        self::assertCount(0, $this->startPage()->filter('[data-test="setup-checklist"]'));
    }

    public function testARunningSetupShowsRecommendationsFolded(): void
    {
        $this->setSkippedSteps([]);

        $crawler = $this->startPage();

        self::assertCount(1, $crawler->filter('[data-test="setup-checklist"]:not([open])'));
        foreach (['category', 'room', 'price', 'origin', 'status'] as $step) {
            self::assertSame('done', $this->state($crawler, $step), $step);
        }
        self::assertSame('open', $this->state($crawler, 'invoice_issuer'));
        self::assertSame('open', $this->state($crawler, 'online_booking'));
        self::assertCount(self::getContainer()->get(MailService::class)->isMailEnabled() ? 1 : 0, $crawler->filter('[data-setup-step="mail"]'));
        self::assertCount(1, $crawler->filter('[data-test="setup-finish"]'));
    }

    public function testAMissingOriginBringsTheChecklistBackWithoutRecommendations(): void
    {
        $this->setSkippedSteps(null);
        $this->removeOrigins();

        $crawler = $this->startPage();

        self::assertCount(1, $crawler->filter('[data-test="setup-checklist"][open]'));
        self::assertSame('open', $this->state($crawler, 'origin'));
        self::assertCount(1, $crawler->filter('[data-setup-phase="incomplete"]'), 'Nobody is welcomed twice.');
        self::assertCount(5, $crawler->filter('[data-setup-step]'));
        self::assertCount(0, $crawler->filter('[data-test="setup-finish"]'), 'It must stay until reservations are possible.');
    }

    public function testTheSystemStatusAloneIsNotEnough(): void
    {
        $this->setSkippedSteps(null);
        $this->leaveOnlySystemStatuses();

        self::assertSame('open', $this->state($this->startPage(), 'status'));
    }

    public function testACategoryWithoutAPriceIsNamed(): void
    {
        $this->setSkippedSteps([]);
        $category = $this->em->getRepository(RoomCategory::class)->findOneBy([], ['id' => 'ASC']);
        self::assertInstanceOf(RoomCategory::class, $category);
        $this->connection->executeStatement(
            'UPDATE prices SET active = 0 WHERE id IN (SELECT price_id FROM prices_has_room_categories WHERE room_category_id = ?)',
            [$category->getId()],
        );

        $crawler = $this->startPage();

        self::assertCount(1, $crawler->filter('[data-test="setup-checklist"][open]'));
        self::assertSame('open', $this->state($crawler, 'price'));
        self::assertStringContainsString((string) $category->getName(), $crawler->filter('[data-setup-step="price"]')->text());

        // Saved as it opens, plus name and amount, the price ticks the step off
        $url = (string) $crawler->filter('[data-setup-step="price"] a')->attr('data-url');
        $form = $this->client->request('GET', $url)->filter('#entry-form-new');
        self::assertSame('2', $form->filter('[name="type-new"] option[selected]')->attr('value'));
        self::assertCount(1, $form->filter('[name="active-new"][checked]'));
        self::assertSame('1', $form->filter('[name="min-stay-new"]')->attr('value'));
        self::assertSame([(string) $category->getId()], $form->filter('[name="category-new[]"] option[selected]')->extract(['value']));
    }

    /** Operators who do not keep prices would otherwise see the checklist for good. */
    public function testAMissingPriceDoesNotBringTheChecklistBack(): void
    {
        $this->setSkippedSteps(null);
        $this->connection->executeStatement('UPDATE prices SET active = 0');

        self::assertCount(0, $this->startPage()->filter('[data-test="setup-checklist"]'));
    }

    public function testTemplatesWithTheSampleAddressAreNamed(): void
    {
        $this->setSkippedSteps([]);
        $this->connection->executeStatement("UPDATE templates SET text = 'Pension Seeblick'");
        self::assertSame('done', $this->state($this->startPage(), 'templates'));

        $template = new Template();
        $template->setName('Rechnung mit Muster');
        $template->setText('<p>12345 Musterhausen</p>');
        $template->setIsDefault(false);
        $template->setTemplateType($this->em->getRepository(TemplateType::class)->findOneBy(['name' => 'TEMPLATE_INVOICE_PDF']));
        $this->em->persist($template);
        $this->em->flush();

        $crawler = $this->startPage();
        self::assertSame('open', $this->state($crawler, 'templates'));
        self::assertStringContainsString('Rechnung mit Muster', $crawler->filter('[data-setup-step="templates"]')->text());
    }

    public function testAWorkflowTheOperatorSwitchedOnCounts(): void
    {
        $this->setSkippedSteps([]);
        $this->connection->executeStatement('UPDATE workflows SET is_enabled = is_system');
        $this->connection->executeStatement("UPDATE workflows SET is_enabled = 0 WHERE system_code = 'confirm_online_booking'");
        self::assertSame('open', $this->state($this->startPage(), 'workflows'), 'Notifications run from the start.');

        $this->connection->executeStatement("UPDATE workflows SET is_enabled = 1 WHERE system_code = 'confirm_online_booking'");
        self::assertSame('done', $this->state($this->startPage(), 'workflows'));
    }

    public function testARecommendationIsSkippedAndTakenUpAgain(): void
    {
        $this->setSkippedSteps([]);

        $this->client->submit($this->startPage()->filter('[data-setup-step="online_booking"] form')->form());
        self::assertResponseRedirects('/reservation/', 303);
        self::assertSame('skipped', $this->state($this->client->followRedirect(), 'online_booking'));
        self::assertSame(['online_booking'], $this->skippedSteps());

        $this->client->submit($this->client->getCrawler()->filter('[data-setup-step="online_booking"] form')->form());
        self::assertSame('open', $this->state($this->client->followRedirect(), 'online_booking'));
        self::assertSame([], $this->skippedSteps());
    }

    public function testAFetchGetsTheChecklistInPlace(): void
    {
        $this->setSkippedSteps([]);
        $token = $this->startPage()->filter('[data-test="setup-finish"] [name="_token"]')->attr('value');

        $crawler = $this->client->xmlHttpRequest('POST', '/settings/setup/skip/online_booking', ['_token' => $token, 'skip' => '1']);
        self::assertResponseIsSuccessful();
        self::assertSame('skipped', $this->state($crawler, 'online_booking'));
        self::assertCount(0, $crawler->filter('nav'), 'Only the checklist is exchanged.');

        $this->client->xmlHttpRequest('POST', '/settings/setup/finish', ['_token' => $token]);
        self::assertResponseStatusCodeSame(204);
    }

    public function testFoldedOrNotIsRemembered(): void
    {
        $this->setSkippedSteps([]);

        $this->client->getCookieJar()->set(new Cookie('feb_setup', 'open'));
        self::assertCount(1, $this->startPage()->filter('[data-test="setup-checklist"][open]'));

        $this->removeOrigins();
        $this->client->getCookieJar()->set(new Cookie('feb_setup', 'closed'));
        self::assertCount(1, $this->startPage()->filter('[data-test="setup-checklist"]:not([open])'));
    }

    public function testTheChecklistIsHiddenForGood(): void
    {
        $this->setSkippedSteps(['online_booking']);

        $this->client->submit($this->startPage()->filter('[data-test="setup-finish"]')->form());

        self::assertCount(0, $this->client->followRedirect()->filter('[data-test="setup-checklist"]'));
        self::assertNull($this->skippedSteps());
    }

    public function testRequiredStepsCannotBeSkipped(): void
    {
        $this->setSkippedSteps([]);
        $token = $this->startPage()->filter('[data-test="setup-finish"] [name="_token"]')->attr('value');

        $this->client->request('POST', '/settings/setup/skip/price', ['_token' => $token, 'skip' => '1']);
        self::assertResponseStatusCodeSame(404);

        $this->client->request('POST', '/settings/setup/skip/unknown', ['_token' => $token, 'skip' => '1']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->skippedSteps());
    }

    public function testDecisionsNeedAValidToken(): void
    {
        $this->setSkippedSteps([]);

        foreach (['/settings/setup/finish', '/settings/setup/skip/mail'] as $path) {
            $this->client->request('POST', $path, ['_token' => 'wrong', 'skip' => '1']);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertSame([], $this->skippedSteps());
    }

    public function testStaffSeesNoChecklistAndDecidesNothing(): void
    {
        $this->setSkippedSteps([]);
        $this->removeOrigins();
        $this->client->loginUser($this->reservationsUser(), 'main');

        self::assertCount(0, $this->startPage()->filter('[data-test="setup-checklist"]'));

        $this->client->request('POST', '/settings/setup/finish');
        self::assertResponseStatusCodeSame(403);
    }

    public function testInvoiceDetailsOpenOnTheirTab(): void
    {
        $this->setSkippedSteps([]);
        $url = $this->startPage()->filter('[data-setup-step="invoice_issuer"] a')->attr('data-url');

        $crawler = $this->client->request('GET', (string) $url);

        self::assertResponseIsSuccessful();
        self::assertSame('true', $crawler->filter('#nav-einvoice-tab')->attr('aria-selected'));
    }

    public function testANewInstallationCanBookRightAway(): void
    {
        $this->removeOrigins();
        $this->leaveOnlySystemStatuses();
        $seeder = self::getContainer()->get(ReservationDefaultsSeeder::class);

        $seeder->seedDefaults();
        $seeder->seedDefaults();

        self::assertSame(2, $this->em->getRepository(ReservationOrigin::class)->count([]));
        self::assertSame(2, $this->em->getRepository(ReservationStatus::class)->count(['code' => null]));
        $preselected = $this->em->find(ReservationStatus::class, self::getContainer()->get(ReservationService::class)->getDefaultSelectableReservationStatusId());
        self::assertTrue($preselected?->isBlocking(), 'The first reservation must keep its room.');
    }

    public function testDefaultsLeaveTheOperatorsOwnAlone(): void
    {
        $this->removeOrigins();
        $own = new ReservationOrigin();
        $own->setName('Own origin');
        $this->em->persist($own);
        $this->em->flush();
        $statuses = $this->em->getRepository(ReservationStatus::class)->count([]);

        self::getContainer()->get(ReservationDefaultsSeeder::class)->seedDefaults();

        self::assertSame(1, $this->em->getRepository(ReservationOrigin::class)->count([]));
        self::assertSame($statuses, $this->em->getRepository(ReservationStatus::class)->count([]));
    }

    private function startPage(): Crawler
    {
        $crawler = $this->client->request('GET', '/reservation/');
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function state(Crawler $crawler, string $step): ?string
    {
        return $crawler->filter(sprintf('[data-setup-step="%s"]', $step))->attr('data-setup-state');
    }

    /** @param list<string>|null $steps */
    private function setSkippedSteps(?array $steps): void
    {
        $this->settings()->setSetupSkippedSteps($steps);
        $this->em->flush();
    }

    /** @return list<string>|null */
    private function skippedSteps(): ?array
    {
        $settings = $this->settings();
        $this->em->refresh($settings);

        return $settings->getSetupSkippedSteps();
    }

    private function settings(): AppSettings
    {
        return $this->em->getRepository(AppSettings::class)->findOneBy([]) ?? throw new \RuntimeException('Application settings missing.');
    }

    private function removeOrigins(): void
    {
        $this->connection->executeStatement('UPDATE reservations SET reservation_origin_id = NULL, calendar_sync_import_id = NULL');
        $this->connection->executeStatement('DELETE FROM calendar_sync_import');
        $this->connection->executeStatement('DELETE FROM reservation_origins');
    }

    /** Reservations keep their status, so the operator's own ones become system statuses. */
    private function leaveOnlySystemStatuses(): void
    {
        $this->connection->executeStatement("UPDATE reservation_status SET code = CONCAT('test_', id) WHERE code IS NULL");
    }

    private function reservationsUser(): User
    {
        $role = $this->em->getRepository(Role::class)->findOneBy(['role' => 'ROLE_RESERVATIONS'])
            ?? throw new \RuntimeException('Role ROLE_RESERVATIONS missing.');
        $user = new User();
        $user->setUsername('setup-staff');
        $user->setFirstname('Setup');
        $user->setLastname('Staff');
        $user->setEmail('setup-staff@example.com');
        $user->setPassword('unused');
        $user->setActive(true);
        $user->setRoleEntities([$role]);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
