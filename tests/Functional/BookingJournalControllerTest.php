<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\AccountingAccount;
use App\Entity\AccountingSettings;
use App\Entity\BookingBatch;
use App\Entity\BookingEntry;
use App\Entity\Role;
use App\Entity\TaxRate;
use App\Entity\User;
use App\Entity\Workflow;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;

final class BookingJournalControllerTest extends WebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::ensureKernelShutdown();
    }

    // ── Settings page ───────────────────────────────────────────────

    public function testSettingsPageIsAccessible(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        $client->request('GET', '/journal/settings');

        self::assertResponseIsSuccessful();
    }

    public function testSettingsPageIsForbiddenWithoutRole(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUserWithRoles([]));

        $client->request('GET', '/journal/settings');

        self::assertResponseStatusCodeSame(403);
    }

    // ── Preset loading ──────────────────────────────────────────────

    public function testLoadPresetCreatesAccountsAndTaxRates(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        // Clear any existing accounts and tax rates from previous test runs.
        // Entries booked by earlier tests reference both, and whether any exist
        // by now depends on the order the suite happens to run in - so they go
        // first rather than leaving this test to fail on a foreign key.
        $this->getEntityManager()->createQuery('DELETE FROM App\Entity\BookingEntry')->execute();
        $this->getEntityManager()->createQuery('DELETE FROM App\Entity\TaxRate')->execute();
        $this->getEntityManager()->createQuery('DELETE FROM App\Entity\AccountingAccount')->execute();

        $client->request('POST', '/journal/settings/preset/load', [
            'preset' => AccountingSettings::PRESET_SKR03,
        ]);

        self::assertResponseRedirects('/journal/settings?tab=tab-preset');

        $accounts = $this->getEntityManager()->getRepository(AccountingAccount::class)->findAll();
        $taxRates = $this->getEntityManager()->getRepository(TaxRate::class)->findAll();

        self::assertNotEmpty($accounts, 'Preset should create accounts');
        self::assertNotEmpty($taxRates, 'Preset should create tax rates');

        // Verify cash account exists
        $cashAccounts = array_filter($accounts, fn (AccountingAccount $a) => $a->isCashAccount());
        self::assertNotEmpty($cashAccounts, 'SKR03 must have a cash account');
    }

    public function testLoadPresetWithWorkflowsCreatesWorkflows(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        // Clear existing preset workflows
        $this->getEntityManager()
            ->createQuery("DELETE FROM App\Entity\Workflow w WHERE w.systemCode LIKE 'preset_skr03_%'")
            ->execute();

        $client->request('POST', '/journal/settings/preset/load', [
            'preset' => AccountingSettings::PRESET_SKR03,
            'seedWorkflows' => '1',
        ]);

        self::assertResponseRedirects('/journal/settings?tab=tab-preset');

        $workflows = $this->getEntityManager()->getRepository(Workflow::class)
            ->findBy(['systemCode' => [
                'preset_skr03_booking_cash',
                'preset_skr03_booking_transfer',
                'preset_skr03_booking_card',
            ]]);

        self::assertCount(3, $workflows, 'Loading preset with seedWorkflows should create 3 workflows');
    }

    public function testLoadPresetIsIdempotent(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        // Load twice
        $client->request('POST', '/journal/settings/preset/load', [
            'preset' => AccountingSettings::PRESET_SKR03,
            'seedWorkflows' => '1',
        ]);
        $client->request('POST', '/journal/settings/preset/load', [
            'preset' => AccountingSettings::PRESET_SKR03,
            'seedWorkflows' => '1',
        ]);

        self::assertResponseRedirects('/journal/settings?tab=tab-preset');

        // Count should not double
        $workflows = $this->getEntityManager()->getRepository(Workflow::class)
            ->findBy(['systemCode' => [
                'preset_skr03_booking_cash',
                'preset_skr03_booking_transfer',
                'preset_skr03_booking_card',
            ]]);

        self::assertCount(3, $workflows, 'Loading preset twice should still result in 3 workflows');
    }

    public function testLoadInvalidPresetShowsWarning(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        $client->request('POST', '/journal/settings/preset/load', [
            'preset' => 'invalid_preset',
        ]);

        self::assertResponseRedirects('/journal/settings');
    }

    // ── Journal overview ────────────────────────────────────────────

    public function testJournalOverviewIsAccessible(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        $client->request('GET', '/journal');

        self::assertResponseIsSuccessful();
    }

    // ── Batch CRUD ──────────────────────────────────────────────────

    public function testCreateBatchRedirectsToNewBatch(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        // Remove existing batch for this test month to avoid conflicts
        $this->getEntityManager()
            ->createQuery('DELETE FROM App\Entity\BookingEntry e WHERE e.bookingBatch IN (SELECT b.id FROM App\Entity\BookingBatch b WHERE b.year = 2099 AND b.month = 1)')
            ->execute();
        $this->getEntityManager()
            ->createQuery('DELETE FROM App\Entity\BookingBatch b WHERE b.year = 2099 AND b.month = 1')
            ->execute();

        $client->request('GET', '/journal/batch/new');
        self::assertResponseIsSuccessful();

        $client->submitForm('btn-save', [
            'booking_batch[year]' => 2099,
            'booking_batch[month]' => 1,
        ]);

        // Should redirect to the new batch entries page
        self::assertResponseRedirects();
        $location = $client->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#/journal/batch/\d+#', $location);
    }

    // ── Closed batch protection ─────────────────────────────────────

    public function testClosedBatchRejectsNewEntries(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        // Create a closed batch
        $batch = new BookingBatch();
        $batch->setYear(2098);
        $batch->setMonth(12);
        $batch->setIsClosed(true);
        $batch->setCashStart(0);
        $batch->setCashEnd(0);

        $em = $this->getEntityManager();
        $em->persist($batch);
        $em->flush();

        $client->request('POST', '/journal/entry/create', [
            'booking_entry' => [
                'date' => '2098-12-15',
                'documentNumber' => 1,
                'amount' => '100',
                'remark' => 'test',
            ],
            'batchId' => $batch->getId(),
        ]);

        // Should redirect with warning, not create entry
        self::assertResponseRedirects();
    }

    // ── Yearly view ─────────────────────────────────────────────────

    public function testYearViewShowsEntriesOfThatYear(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        $em = $this->getEntityManager();
        $em->createQuery('DELETE FROM App\Entity\BookingEntry e WHERE e.bookingBatch IN (SELECT b.id FROM App\Entity\BookingBatch b WHERE b.year = 2097)')->execute();
        $em->createQuery('DELETE FROM App\Entity\BookingBatch b WHERE b.year = 2097')->execute();

        $batch = new BookingBatch();
        $batch->setYear(2097);
        $batch->setMonth(3);
        $batch->setIsClosed(false);
        $batch->setCashStart(0);
        $batch->setCashEnd(0);
        $em->persist($batch);

        $entry = new BookingEntry();
        $entry->setBookingBatch($batch);
        $entry->setDate(new \DateTime('2097-03-15'));
        $entry->setDocumentNumber(1);
        $entry->setAmount('42.00');
        $entry->setRemark('Jahresansicht-Testbuchung');
        $em->persist($entry);
        $em->flush();

        $crawler = $client->request('GET', '/journal/year/2097');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Jahresansicht-Testbuchung');
        // Open-batch rows open the edit offcanvas and return to the yearly view.
        $row = $crawler->filter('tbody tr[data-action*="booking-journal#openOffcanvas"]');
        self::assertGreaterThan(0, $row->count());
        self::assertStringContainsString('return=year', (string) $row->first()->attr('data-url'));
    }

    public function testYearViewDoesNotOfferEditingForClosedMonths(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        $em = $this->getEntityManager();
        $em->createQuery('DELETE FROM App\Entity\BookingEntry e WHERE e.bookingBatch IN (SELECT b.id FROM App\Entity\BookingBatch b WHERE b.year = 2096)')->execute();
        $em->createQuery('DELETE FROM App\Entity\BookingBatch b WHERE b.year = 2096')->execute();

        $batch = new BookingBatch();
        $batch->setYear(2096);
        $batch->setMonth(5);
        $batch->setIsClosed(true);
        $batch->setCashStart(0);
        $batch->setCashEnd(0);
        $em->persist($batch);

        $entry = new BookingEntry();
        $entry->setBookingBatch($batch);
        $entry->setDate(new \DateTime('2096-05-10'));
        $entry->setDocumentNumber(1);
        $entry->setAmount('7.00');
        $entry->setRemark('Geschlossen-Testbuchung');
        $em->persist($entry);
        $em->flush();

        $crawler = $client->request('GET', '/journal/year/2096');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Geschlossen-Testbuchung');
        // No edit trigger on the rows of the closed month (the header's add menu has its own).
        self::assertCount(0, $crawler->filter('tbody [data-action*="booking-journal#openOffcanvas"]'));
    }

    // ── Duplicating an entry ────────────────────────────────────────

    public function testDuplicatingAnEntryKeepsTheDocumentFlag(): void
    {
        // The copy of an entry booked ahead of its document is waiting for one
        // just as much as the original; losing the flag would let the month be
        // closed on a deduction nothing documents.
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        $entry = $this->createEntryIn(2095, 4, static function (BookingEntry $entry): void {
            $entry->setRequiresDocumentNumber(true);
        });

        $crawler = $client->request('GET', '/journal/entry/'.$entry->getId().'/duplicate');

        self::assertResponseIsSuccessful();
        $checkbox = $crawler->filter('input[id$="_requiresDocumentNumber"]');
        self::assertGreaterThan(0, $checkbox->count(), 'the entry form does not offer the document flag');
        self::assertNotNull($checkbox->attr('checked'), 'the copy does not wait for the document the original waits for');
    }

    public function testDuplicatingAnOrdinaryEntryLeavesTheDocumentFlagOff(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        $entry = $this->createEntryIn(2095, 5);

        $crawler = $client->request('GET', '/journal/entry/'.$entry->getId().'/duplicate');

        self::assertResponseIsSuccessful();
        self::assertNull($crawler->filter('input[id$="_requiresDocumentNumber"]')->attr('checked'));
    }

    // ── Deleting a tax rate ─────────────────────────────────────────

    public function testTaxRateConfiguredInAWorkflowCannotBeDeleted(): void
    {
        // Without the guard the rate goes, the action keeps running, and every
        // entry it books from then on carries no tax rate at all - silently.
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        $em = $this->getEntityManager();
        $rate = new TaxRate();
        $rate->setName('Workflow-Satz '.bin2hex(random_bytes(3)));
        $rate->setRate('19.00');
        $em->persist($rate);
        $em->flush();

        $workflow = new Workflow();
        $workflow->setName('Portalgebühr '.bin2hex(random_bytes(3)));
        $workflow->setTriggerType('invoice.status_changed');
        $workflow->setActionType('create_percentage_entry');
        $workflow->setActionConfig(['percent' => '12', 'taxRateId' => (string) $rate->getId()]);
        $em->persist($workflow);
        $em->flush();

        $this->deleteTaxRate($client, $rate);

        $em = $this->getEntityManager();
        self::assertNotNull(
            $em->find(TaxRate::class, $rate->getId()),
            'a tax rate a workflow books with was deleted'
        );
        // Named as the workflow's doing, not the journal's: the way out differs.
        $session = $client->getRequest()->getSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);
        self::assertSame(['accounting.taxrates.flash.cannot_delete_in_workflow'], $session->getFlashBag()->peek('warning'));

        // Re-read: submitting the delete cleared the manager the entity came from.
        $em->remove($em->find(Workflow::class, $workflow->getId()));
        $em->flush();

        $this->deleteTaxRate($client, $rate);

        self::assertNull(
            $this->getEntityManager()->find(TaxRate::class, $rate->getId()),
            'the rate stayed undeletable although nothing references it any more'
        );
    }

    public function testEdgeArrowsPageThroughEntriesBeforeChangingTheMonth(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        $em = $this->getEntityManager();
        $em->createQuery('DELETE FROM App\Entity\BookingEntry e WHERE e.bookingBatch IN (SELECT b.id FROM App\Entity\BookingBatch b WHERE b.year = 2096)')->execute();
        $em->createQuery('DELETE FROM App\Entity\BookingBatch b WHERE b.year = 2096')->execute();

        // 41 entries make two pages of 40
        $may = $this->createEntryIn(2096, 5)->getBookingBatch();
        for ($i = 2; $i <= 41; ++$i) {
            $entry = new BookingEntry();
            $entry->setBookingBatch($may);
            $entry->setDate(new \DateTime('2096-05-20'));
            $entry->setDocumentNumber($i);
            $entry->setAmount('1.00');
            $em->persist($entry);
        }
        $em->flush();
        $june = $this->createEntryIn(2096, 6)->getBookingBatch();
        $mayId = $may->getId();
        $juneId = $june->getId();

        // First page of May: forward stays in May
        $crawler = $client->request('GET', '/journal/batch/'.$mayId);
        self::assertResponseIsSuccessful();
        $next = (string) $crawler->filter('.period-pager-next')->attr('href');
        self::assertStringContainsString('/journal/batch/'.$mayId, $next);
        self::assertStringContainsString('page=2', $next);

        // Last page of May: forward goes to June
        $crawler = $client->request('GET', '/journal/batch/'.$mayId.'?page=2');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('tbody tr'));
        self::assertStringContainsString('41', $crawler->filter('.data-footer > span')->text());
        $next = (string) $crawler->filter('.period-pager-next')->attr('href');
        self::assertStringContainsString('/journal/batch/'.$juneId, $next);
        self::assertStringNotContainsString('page=', $next);

        // June: back lands on the last page of May
        $crawler = $client->request('GET', '/journal/batch/'.$juneId);
        $previous = (string) $crawler->filter('.period-pager-previous')->attr('href');
        self::assertStringContainsString('/journal/batch/'.$mayId, $previous);
        self::assertStringContainsString('page=2', $previous);
    }

    public function testCashBookShowsTheBalanceAfterEachEntryAndMarksANegativeOne(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        $em = $this->getEntityManager();
        $em->createQuery('DELETE FROM App\Entity\BookingEntry e WHERE e.bookingBatch IN (SELECT b.id FROM App\Entity\BookingBatch b WHERE b.year = 2095)')->execute();
        $em->createQuery('DELETE FROM App\Entity\BookingBatch b WHERE b.year = 2095')->execute();

        $cash = (new AccountingAccount())
            ->setAccountNumber((string) random_int(600000, 699999))
            ->setName('Saldo Testkasse')
            ->setType(AccountingAccount::TYPE_ASSET)
            ->setIsCashAccount(true);
        $counter = (new AccountingAccount())
            ->setAccountNumber((string) random_int(500000, 599999))
            ->setName('Saldo Gegenkonto')
            ->setType(AccountingAccount::TYPE_EXPENSE);
        $em->persist($cash);
        $em->persist($counter);
        $em->flush();

        // March leaves 30.00 in the cash box; April spends 50.00 (-20.00) and takes in 100.00 (80.00)
        $this->createEntryIn(2095, 3, function (BookingEntry $e) use ($cash, $counter): void {
            $e->setAmount('30.00')->setDebitAccount($cash)->setCreditAccount($counter);
        });
        $april = $this->createEntryIn(2095, 4, function (BookingEntry $e) use ($cash, $counter): void {
            $e->setDate(new \DateTime('2095-04-10'));
            $e->setAmount('50.00')->setDebitAccount($counter)->setCreditAccount($cash)->setRemark('Saldo-Ausgabe');
        })->getBookingBatch();
        $income = (new BookingEntry())
            ->setBookingBatch($april)
            ->setDate(new \DateTime('2095-04-20'))
            ->setDocumentNumber(2)
            ->setAmount('100.00')
            ->setDebitAccount($cash)
            ->setCreditAccount($counter)
            ->setRemark('Saldo-Einnahme');
        $em->persist($income);
        $em->flush();

        $crawler = $client->request('GET', '/journal/batch/'.$april->getId().'?filter=cashbook');
        self::assertResponseIsSuccessful();
        $balances = $crawler->filter('tbody td.journal-balance');
        self::assertCount(2, $balances);
        self::assertStringContainsString('-20,00', $balances->eq(0)->text());
        self::assertStringContainsString('text-danger', (string) $balances->eq(0)->attr('class'));
        self::assertStringContainsString('80,00', $balances->eq(1)->text());
        self::assertStringNotContainsString('text-danger', (string) $balances->eq(1)->attr('class'));

        // A search keeps the balance of the whole month
        $crawler = $client->request('GET', '/journal/batch/'.$april->getId().'?filter=cashbook&search=Saldo-Einnahme');
        $balances = $crawler->filter('tbody td.journal-balance');
        self::assertCount(1, $balances);
        self::assertStringContainsString('80,00', $balances->text());

        // The view of all entries has no balance column
        $crawler = $client->request('GET', '/journal/batch/'.$april->getId());
        self::assertCount(0, $crawler->filter('td.journal-balance'));
    }

    public function testBankBookShowsANegativeBalanceWithoutWarning(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        $em = $this->getEntityManager();
        $em->createQuery('DELETE FROM App\Entity\BookingEntry e WHERE e.bookingBatch IN (SELECT b.id FROM App\Entity\BookingBatch b WHERE b.year = 2094)')->execute();
        $em->createQuery('DELETE FROM App\Entity\BookingBatch b WHERE b.year = 2094')->execute();

        $bank = (new AccountingAccount())
            ->setAccountNumber((string) random_int(600000, 699999))
            ->setName('Saldo Testbank')
            ->setType(AccountingAccount::TYPE_ASSET)
            ->setIsBankAccount(true);
        $counter = (new AccountingAccount())
            ->setAccountNumber((string) random_int(500000, 599999))
            ->setName('Saldo Gegenkonto Bank')
            ->setType(AccountingAccount::TYPE_EXPENSE);
        $em->persist($bank);
        $em->persist($counter);
        $em->flush();

        // A payment from the bank account takes it into the overdraft, which is ordinary for a bank
        $batch = $this->createEntryIn(2094, 4, function (BookingEntry $e) use ($bank, $counter): void {
            $e->setAmount('50.00')->setDebitAccount($counter)->setCreditAccount($bank);
        })->getBookingBatch();

        $crawler = $client->request('GET', '/journal/batch/'.$batch->getId().'?filter=bankbook');
        self::assertResponseIsSuccessful();
        $balance = $crawler->filter('tbody td.journal-balance');
        self::assertCount(1, $balance);
        self::assertStringContainsString('-50,00', $balance->text());
        self::assertStringNotContainsString('text-danger', (string) $balance->attr('class'));
        self::assertCount(0, $crawler->filter('tbody .fa-exclamation-triangle'));
    }

    public function testYearViewIsForbiddenWithoutRole(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUserWithRoles([]));

        $client->request('GET', '/journal/year/2097');

        self::assertResponseStatusCodeSame(403);
    }

    // ── Helpers ─────────────────────────────────────────────────────

    private function getEntityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * Posts the delete the settings page offers for this rate. The token has to
     * come from that page, which is where it is minted.
     */
    private function deleteTaxRate(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client, TaxRate $rate): void
    {
        $url = '/journal/settings/tax-rates/'.$rate->getId().'/delete';
        $crawler = $client->request('GET', '/journal/settings');

        $token = null;
        foreach ($crawler->filter('button[data-popover="delete"]') as $button) {
            // The crawler hands out DOMNode; only an element carries attributes.
            if (!$button instanceof \DOMElement) {
                continue;
            }

            $content = $button->getAttribute('data-bs-content');
            if (str_contains($content, $url) && preg_match('/name="_token" value="([^"]+)"/', $content, $m)) {
                $token = $m[1];
                break;
            }
        }

        self::assertNotNull($token, 'no delete popover for the tax rate on the settings page');

        $client->request('DELETE', $url, ['_token' => $token]);
        $this->getEntityManager()->clear();
    }

    /** An entry of its own month, so the tests do not disturb each other. */
    private function createEntryIn(int $year, int $month, ?callable $adjust = null): BookingEntry
    {
        $em = $this->getEntityManager();

        $batch = new BookingBatch();
        $batch->setYear($year);
        $batch->setMonth($month);
        $batch->setIsClosed(false);
        $batch->setCashStart(0);
        $batch->setCashEnd(0);
        $em->persist($batch);

        $entry = new BookingEntry();
        $entry->setBookingBatch($batch);
        $entry->setDate(new \DateTime(sprintf('%04d-%02d-15', $year, $month)));
        $entry->setDocumentNumber(1);
        $entry->setAmount('42.00');
        $entry->setRemark('Kopier-Testbuchung');

        if (null !== $adjust) {
            $adjust($entry);
        }

        $em->persist($entry);
        $em->flush();

        return $entry;
    }

    private function createCashJournalUser(): User
    {
        return $this->createUserWithRoles(['ROLE_CASHJOURNAL']);
    }

    /** @param list<string> $roleCodes */
    private function createUserWithRoles(array $roleCodes): User
    {
        $container = static::getContainer();
        $em = $container->get(ManagerRegistry::class)->getManager();
        $roleRepository = $em->getRepository(Role::class);
        $passwordHasher = $container->get(UserPasswordHasherInterface::class);

        $user = new User();
        $user->setUsername('test_'.bin2hex(random_bytes(6)));
        $user->setFirstname('Test');
        $user->setLastname('User');
        $user->setEmail(sprintf('test+%s@example.com', bin2hex(random_bytes(4))));
        $user->setActive(true);
        $user->setPassword($passwordHasher->hashPassword($user, 'ChangeMe123!'));

        $roles = [];
        foreach ($roleCodes as $roleCode) {
            $role = $roleRepository->findOneBy(['role' => $roleCode]);
            if (null !== $role) {
                $roles[] = $role;
            }
        }

        $user->setRoleEntities($roles);

        $em->persist($user);
        $em->flush();

        return $user;
    }
}
