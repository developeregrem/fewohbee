<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Dto\BookingJournal\BankImport\ImportState;
use App\Entity\AccountingAccount;
use App\Entity\BankCsvProfile;
use App\Entity\BankImportDraft;
use App\Entity\BankImportRule;
use App\Entity\BookingEntry;
use App\Entity\Enum\ReceiptProposalStatus;
use App\Entity\Invoice;
use App\Entity\InvoiceAppartment;
use App\Entity\InvoicePosition;
use App\Entity\ReceiptProposal;
use App\Entity\Role;
use App\Entity\User;
use App\Repository\BankImportDraftRepository;
use App\Service\AppSettingsService;
use App\Service\BookingJournal\BookingJournalService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class BankImportControllerTest extends WebTestCase
{
    private const FIXTURE_DIR = __DIR__.'/../Fixtures/BankImport';

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();
        self::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        // These tests commit real imports and submit receipt proposals; without cleanup the rows leak
        // into the shared test database and break other suites run after this one: a committed import
        // blocks their blanket accounting-account cleanup on its foreign key, and a leftover proposal
        // and its booking inflate the receipt-proposal suite's counts. The bank-import tables are
        // populated only by these tests, so clearing them wholesale is safe.
        $connection = static::getContainer()->get(ManagerRegistry::class)->getManager()->getConnection();
        $connection->executeStatement('DELETE FROM bank_import_fingerprints');
        $connection->executeStatement('DELETE FROM bank_statement_imports');
        $connection->executeStatement('DELETE FROM bank_import_drafts');
        $connection->executeStatement("DELETE FROM booking_entries WHERE remark IN ('Musterhandel', 'Von Hand gebucht')");
        $connection->executeStatement("DELETE FROM receipt_proposals WHERE supplier = 'Musterhandel'");

        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('bankExportCases')]
    public function testUploadBuildsPreviewFromRealisticCsvExport(string $profileType, string $fixtureName, array $expected): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        $this->configureInvoiceNumberMatching();
        $invoice = $this->createInvoice('2026-0101', 585.00);
        $bankAccount = $this->createBankAccount((string) $expected['sourceIban']);
        $profile = $this->createCsvProfile($profileType);

        $crawler = $client->request('GET', '/journal/bank-import');
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form')->form();
        $this->getChoiceField($form, 'bank_statement_upload[bankAccount]')->select((string) $bankAccount->getId());
        $this->getChoiceField($form, 'bank_statement_upload[format]')->select('csv:'.$profile->getId());
        $this->uploadStatementFile($form, self::FIXTURE_DIR.'/'.$fixtureName);

        $client->submit($form);

        self::assertResponseRedirects();
        $location = (string) $client->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#/journal/bank-import/([0-9a-f-]{36})$#', $location);
        preg_match('#/journal/bank-import/([0-9a-f-]{36})$#', $location, $matches);
        $sessionImportId = $matches[1];

        $state = $this->loadDraft($sessionImportId);

        self::assertSame((int) $bankAccount->getId(), $state->bankAccountId);
        self::assertSame((int) $profile->getId(), $state->bankCsvProfileId);
        self::assertSame($fixtureName, $state->originalFilename);
        self::assertSame($expected['sourceIban'], $state->sourceIban);
        self::assertSame($expected['periodFrom'], $state->periodFrom);
        self::assertSame($expected['periodTo'], $state->periodTo);
        self::assertSame([], $state->warnings);
        self::assertCount($expected['lineCount'], $state->lines);

        $firstLine = $state->lines[0];
        self::assertSame($expected['firstLine']['bookDate'], $firstLine['bookDate']);
        self::assertSame($expected['firstLine']['amount'], $firstLine['amount']);
        self::assertSame($expected['firstLine']['counterpartyName'], $firstLine['counterpartyName']);
        self::assertSame($expected['firstLine']['counterpartyIban'], $firstLine['counterpartyIban']);
        self::assertStringContainsString($expected['firstLine']['purposeContains'], $firstLine['purpose']);

        $invoiceLine = $this->findLineByPurpose($state, '2026-0101');
        self::assertNotNull($invoiceLine);
        self::assertSame($invoice->getId(), $invoiceLine['matchedInvoiceId']);
        self::assertSame('2026-0101', $invoiceLine['matchedInvoiceNumber']);
        self::assertNull($invoiceLine['userInvoiceNumber']);
        self::assertTrue($invoiceLine['matchedInvoiceAmountMatches']);
        self::assertSame(ImportState::LINE_STATUS_READY, $invoiceLine['status']);
        self::assertSame((int) $bankAccount->getId(), $invoiceLine['userDebitAccountId']);

        $preview = $client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.page-title', $fixtureName);
        self::assertStringContainsString('2026-0101', (string) $client->getResponse()->getContent());
        self::assertCount(1, $preview->filter('input[data-field="invoiceNumber"][value="2026-0101"][data-last-sent="2026-0101"]'));
        self::assertCount(8, $preview->filter('th[data-bank-import-preview-target~="sortHeader"]'));
        self::assertCount(8, $preview->filter('th[data-bank-import-preview-target~="sortHeader"] button[data-action="click->bank-import-preview#sortTable"]'));
        foreach ([
            'status' => 'status',
            'date' => 'date',
            // purpose and remark share the counterparty's column (no sideways scrolling), sorted by it
            'counterparty' => 'text',
            'amount' => 'number',
            'invoice' => 'text',
            'debit' => 'text',
            'credit' => 'text',
            'tax' => 'text',
        ] as $key => $type) {
            self::assertCount(1, $preview->filter(sprintf(
                'th[data-bank-import-preview-target~="sortHeader"][data-sort-key="%s"][data-sort-type="%s"][aria-sort="none"]',
                $key,
                $type,
            )));
        }
    }

    public function testSavedSplitRuleUsesPurposeMarkersForRecurringLines(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());
        $this->removeBankImportRules(['Postbank Entgeltabrechnung dynamisch']);

        $bankAccount = $this->createBankAccount('DE00POSTBANKTEST0001');
        $profile = $this->createCsvProfile('postbank');
        $interestAccount = $this->createExpenseAccount('Split Zinsen');
        $commissionAccount = $this->createExpenseAccount('Split Provision');
        $feeAccount = $this->createExpenseAccount('Split Entgelte');

        $crawler = $client->request('GET', '/journal/bank-import');
        $form = $crawler->filter('form')->form();
        $this->getChoiceField($form, 'bank_statement_upload[bankAccount]')->select((string) $bankAccount->getId());
        $this->getChoiceField($form, 'bank_statement_upload[format]')->select('csv:'.$profile->getId());
        $this->uploadStatementFile($form, self::FIXTURE_DIR.'/postbank-girokonto-anonymized.csv');
        $client->submit($form);

        preg_match('#/journal/bank-import/([0-9a-f-]{36})$#', (string) $client->getResponse()->headers->get('Location'), $matches);
        $sessionImportId = $matches[1];
        $preview = $client->followRedirect();
        $token = (string) $preview->filter('[data-bank-import-preview-csrf-value]')->attr('data-bank-import-preview-csrf-value');
        $state = $this->loadDraft($sessionImportId);
        $sourceIdx = $this->findLineIndexByPurpose($state, 'Zinsen fuer Kredit 12,30-');
        self::assertNotNull($sourceIdx);

        $client->request('POST', sprintf('/journal/bank-import/%s/line/%d/split', $sessionImportId, $sourceIdx), [
            '_token' => $token,
            'splits' => [
                ['amount' => '12.30', 'debitAccountId' => $interestAccount->getId(), 'creditAccountId' => $bankAccount->getId(), 'remark' => 'Zinsen'],
                ['amount' => '4.20', 'debitAccountId' => $commissionAccount->getId(), 'creditAccountId' => $bankAccount->getId(), 'remark' => 'Provision'],
                ['amount' => '25.00', 'debitAccountId' => $feeAccount->getId(), 'creditAccountId' => $bankAccount->getId(), 'remark' => 'Entgelte'],
            ],
        ], [], ['HTTP_X-Requested-With' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();

        $client->request('POST', sprintf('/journal/bank-import/%s/line/%d/rule', $sessionImportId, $sourceIdx), [
            '_token' => $token,
            'name' => 'Postbank Entgeltabrechnung dynamisch',
            'conditionFields' => ['purpose'],
            'purposeContains' => 'Information zur Abrechnung',
            'actionMode' => 'split',
            'priority' => '80',
            'scopeToBankAccount' => '1',
            'splits' => [
                ['amountSource' => 'purpose_marker', 'marker' => 'Zinsen', 'debitAccountId' => $interestAccount->getId(), 'creditAccountId' => $bankAccount->getId(), 'remark' => 'Zinsen'],
                ['amountSource' => 'purpose_regex', 'pattern' => 'Kreditprovision\\s+([\\d,]+)-', 'debitAccountId' => $commissionAccount->getId(), 'creditAccountId' => $bankAccount->getId(), 'remark' => 'Provision'],
                ['remainder' => '1', 'debitAccountId' => $feeAccount->getId(), 'creditAccountId' => $bankAccount->getId(), 'remark' => 'Entgelte'],
            ],
        ], [], ['HTTP_X-Requested-With' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();
        $ruleResponse = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertIsArray($ruleResponse);
        self::assertArrayHasKey('ruleId', $ruleResponse);

        $state = $this->loadDraft($sessionImportId);
        $recurringLine = $state->lines[$this->findLineIndexByPurpose($state, 'Zinsen fuer Kredit 15,00-') ?? -1] ?? null;
        self::assertNotNull($recurringLine);
        self::assertSame(ImportState::LINE_STATUS_READY, $recurringLine['status']);
        self::assertNotNull($recurringLine['appliedRuleId']);
        self::assertSame('-15.00', $recurringLine['splits'][0]['amount']);
        self::assertSame('-5.00', $recurringLine['splits'][1]['amount']);
        self::assertSame('-30.00', $recurringLine['splits'][2]['amount']);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $rule = $em->find(BankImportRule::class, (int) $ruleResponse['ruleId']);
        self::assertNotNull($rule);
        $em->remove($rule);
        $em->flush();

        $client->request('POST', sprintf('/journal/bank-import/%s/rules/reapply', $sessionImportId), [
            '_token' => $token,
        ]);
        self::assertResponseRedirects(sprintf('/journal/bank-import/%s', $sessionImportId));

        $state = $this->loadDraft($sessionImportId);
        $recurringLine = $state->lines[$this->findLineIndexByPurpose($state, 'Zinsen fuer Kredit 15,00-') ?? -1] ?? null;
        self::assertNotNull($recurringLine);
        self::assertNull($recurringLine['appliedRuleId']);
        self::assertSame([], $recurringLine['splits']);
        self::assertSame(ImportState::LINE_STATUS_PENDING, $recurringLine['status']);
    }

    public function testManualInvoiceNumberCanBeEditedInPreviewDraft(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        $bankAccount = $this->createBankAccount('DE00DKBTESTKONTO0001');
        $profile = $this->createCsvProfile('dkb');

        $crawler = $client->request('GET', '/journal/bank-import');
        $form = $crawler->filter('form')->form();
        $this->getChoiceField($form, 'bank_statement_upload[bankAccount]')->select((string) $bankAccount->getId());
        $this->getChoiceField($form, 'bank_statement_upload[format]')->select('csv:'.$profile->getId());
        $this->uploadStatementFile($form, self::FIXTURE_DIR.'/dkb-girokonto-anonymized.csv');
        $client->submit($form);

        preg_match('#/journal/bank-import/([0-9a-f-]{36})$#', (string) $client->getResponse()->headers->get('Location'), $matches);
        $sessionImportId = $matches[1];
        $preview = $client->followRedirect();
        $token = (string) $preview->filter('[data-bank-import-preview-csrf-value]')->attr('data-bank-import-preview-csrf-value');

        $client->request('POST', sprintf('/journal/bank-import/%s/line/0', $sessionImportId), [
            '_token' => $token,
            'field' => 'invoiceNumber',
            'value' => 'RE-2024-047',
        ], [], ['HTTP_X-Requested-With' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();

        $state = $this->loadDraft($sessionImportId);
        self::assertSame('RE-2024-047', $state->lines[0]['userInvoiceNumber']);
    }

    /** @param array<string, mixed> $parameters */
    #[DataProvider('nonArrayPreviewParameters')]
    public function testNonArrayPreviewParametersLeaveDraftAndRulesUnchanged(string $endpoint, array $parameters): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());
        $bankAccount = $this->createBankAccount('DE00ARRAYBOUNDARY0001');
        $profile = $this->createCsvProfile('dkb');
        $form = $client->request('GET', '/journal/bank-import')->filter('form')->form();
        $this->uploadStatementFile($form, self::FIXTURE_DIR.'/dkb-girokonto-anonymized.csv');
        $client->submit($form, [
            'bank_statement_upload[bankAccount]' => (string) $bankAccount->getId(),
            'bank_statement_upload[format]' => 'csv:'.$profile->getId(),
        ]);
        self::assertResponseRedirects();
        preg_match('#/journal/bank-import/([0-9a-f-]{36})$#', (string) $client->getResponse()->headers->get('Location'), $matches);
        $draftId = $matches[1];
        $preview = $client->followRedirect();
        $token = (string) $preview->filter('[data-bank-import-preview-csrf-value]')->attr('data-bank-import-preview-csrf-value');
        $before = $this->loadDraft($draftId)->toArray();
        $ruleCount = $this->getEntityManager()->getRepository(BankImportRule::class)->count([]);

        $client->request('POST', sprintf('/journal/bank-import/%s/%s', $draftId, $endpoint), [
            '_token' => $token,
        ] + $parameters, [], ['HTTP_X-Requested-With' => 'XMLHttpRequest']);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertSame($before, $this->loadDraft($draftId)->toArray());
        self::assertSame($ruleCount, $this->getEntityManager()->getRepository(BankImportRule::class)->count([]));
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function nonArrayPreviewParameters(): iterable
    {
        yield 'manual splits' => ['line/0/split', ['splits' => 'not-an-array']];
        yield 'bulk indices' => ['bulk', ['action' => 'ignore', 'indices' => 'not-an-array']];
        yield 'rule conditions' => ['line/0/rule', [
            'name' => 'Invalid condition shape',
            'conditionFields' => 'not-an-array',
        ]];
        yield 'rule splits' => ['line/0/rule', [
            'name' => 'Invalid split shape',
            'conditionFields' => ['direction'],
            'actionMode' => 'split',
            'splits' => 'not-an-array',
        ]];
    }

    public function testDraftIsPrivateToItsUserAndExpiresWithoutChanges(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());
        $bankAccount = $this->createBankAccount('DE00DKBTESTKONTO0002');
        $profile = $this->createCsvProfile('dkb');

        $form = $client->request('GET', '/journal/bank-import')->filter('form')->form();
        $this->uploadStatementFile($form, self::FIXTURE_DIR.'/dkb-girokonto-anonymized.csv');
        $client->submit($form, [
            'bank_statement_upload[bankAccount]' => (string) $bankAccount->getId(),
            'bank_statement_upload[format]' => 'csv:'.$profile->getId(),
        ]);
        preg_match('#/journal/bank-import/([0-9a-f-]{36})$#', (string) $client->getResponse()->headers->get('Location'), $matches);
        $draftId = $matches[1];

        // A colleague neither sees nor opens the draft.
        $client->loginUser($this->createCashJournalUser());
        $client->request('GET', '/journal/bank-import');
        self::assertStringNotContainsString($draftId, (string) $client->getResponse()->getContent());
        $client->request('GET', '/journal/bank-import/'.$draftId);
        self::assertResponseRedirects('/journal/bank-import');

        // Two days without a change remove it.
        $em = $this->getEntityManager();
        $em->getConnection()->executeStatement('UPDATE bank_import_drafts SET updated_at = :old WHERE id = :id', [
            'old' => (new \DateTimeImmutable('-'.BankImportDraft::RETENTION_DAYS.' days -1 hour'))->format('Y-m-d H:i:s'),
            'id' => $draftId,
        ]);
        self::assertGreaterThanOrEqual(1, static::getContainer()->get(BankImportDraftRepository::class)->purgeNotUpdatedSince(new \DateTimeImmutable('-'.BankImportDraft::RETENTION_DAYS.' days')));
        $em->clear();
        self::assertNull($em->find(BankImportDraft::class, $draftId));
    }

    public function testDuplicateLineCanBeForcedInPreviewDraft(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        $bankAccount = $this->createBankAccount('DE00DKBTESTKONTO0001');
        $profile = $this->createCsvProfile('dkb');

        $crawler = $client->request('GET', '/journal/bank-import');
        $form = $crawler->filter('form')->form();
        $this->getChoiceField($form, 'bank_statement_upload[bankAccount]')->select((string) $bankAccount->getId());
        $this->getChoiceField($form, 'bank_statement_upload[format]')->select('csv:'.$profile->getId());
        $this->uploadStatementFile($form, self::FIXTURE_DIR.'/dkb-girokonto-anonymized.csv');
        $client->submit($form);

        preg_match('#/journal/bank-import/([0-9a-f-]{36})$#', (string) $client->getResponse()->headers->get('Location'), $matches);
        $sessionImportId = $matches[1];
        $preview = $client->followRedirect();
        $token = (string) $preview->filter('[data-bank-import-preview-csrf-value]')->attr('data-bank-import-preview-csrf-value');
        $expenseAccount = $this->createExpenseAccount('Force Duplicate Rule Aufwand');
        $em = $this->getEntityManager();
        $bankAccount = $em->find(AccountingAccount::class, $bankAccount->getId());
        self::assertInstanceOf(AccountingAccount::class, $bankAccount);
        $rule = (new BankImportRule())
            ->setName('Force Duplicate Rule')
            ->setPriority(90)
            ->setIsEnabled(true)
            ->setBankAccount($bankAccount)
            ->setConditions([
                [
                    'field' => BankImportRule::CONDITION_FIELD_COUNTERPARTY_NAME,
                    'operator' => BankImportRule::CONDITION_OP_CONTAINS,
                    'value' => 'FORCE-DUPLICATE-TEST',
                ],
            ])
            ->setAction([
                'mode' => BankImportRule::ACTION_MODE_ASSIGN,
                'debitAccountId' => $expenseAccount->getId(),
            ]);
        $em->persist($rule);
        $em->flush();

        $state = $this->loadDraft($sessionImportId);
        $state->lines[0]['isDuplicate'] = true;
        $state->lines[0]['forceImportDuplicate'] = false;
        $state->lines[0]['status'] = ImportState::LINE_STATUS_DUPLICATE;
        $state->lines[0]['counterpartyName'] = 'FORCE-DUPLICATE-TEST';
        $this->saveDraft($sessionImportId, $state);

        $client->request('POST', sprintf('/journal/bank-import/%s/line/0/force-duplicate', $sessionImportId), [
            '_token' => $token,
        ], [], ['HTTP_X-Requested-With' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();

        $response = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertIsArray($response);
        self::assertSame(ImportState::LINE_STATUS_READY, $response['status']);

        $state = $this->loadDraft($sessionImportId);
        self::assertTrue($state->lines[0]['forceImportDuplicate']);
        self::assertSame(ImportState::LINE_STATUS_READY, $state->lines[0]['status']);
        self::assertSame($rule->getId(), $state->lines[0]['appliedRuleId']);
        self::assertSame($expenseAccount->getId(), $state->lines[0]['userDebitAccountId']);
    }

    public function testUploadBuildsPreviewFromMultipleCamtXmlFiles(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        $bankAccount = $this->createBankAccount('DE00SPARKASSETEST0001');

        $crawler = $client->request('GET', '/journal/bank-import');
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form')->form();
        $this->getChoiceField($form, 'bank_statement_upload[bankAccount]')->select((string) $bankAccount->getId());
        $this->getChoiceField($form, 'bank_statement_upload[format]')->select('iso20022_camt');

        $client->request('POST', '/journal/bank-import/upload', $form->getPhpValues(), [
            'bank_statement_upload' => [
                'file' => [
                    new UploadedFile(self::FIXTURE_DIR.'/camt052-booked-day1.xml', 'camt052-booked-day1.xml', 'text/xml', null, true),
                    new UploadedFile(self::FIXTURE_DIR.'/camt052-booked-day2.xml', 'camt052-booked-day2.xml', 'text/xml', null, true),
                ],
            ],
        ]);

        self::assertResponseRedirects();
        $location = (string) $client->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#/journal/bank-import/([0-9a-f-]{36})$#', $location);
        preg_match('#/journal/bank-import/([0-9a-f-]{36})$#', $location, $matches);
        $sessionImportId = $matches[1];

        $state = $this->loadDraft($sessionImportId);
        self::assertSame((int) $bankAccount->getId(), $state->bankAccountId);
        self::assertSame('iso20022_camt', $state->fileFormat);
        self::assertNull($state->bankCsvProfileId);
        self::assertSame('DE00SPARKASSETEST0001', $state->sourceIban);
        self::assertSame('2026-04-09', $state->periodFrom);
        self::assertSame('2026-04-10', $state->periodTo);
        self::assertCount(3, $state->lines);

        $income = $this->findLineByPurpose($state, 'Invoice 2026-0101');
        self::assertNotNull($income);
        self::assertSame('518.00', $income['amount']);
        self::assertSame('Example Guest GmbH', $income['counterpartyName']);

        $outgoing = $this->findLineByPurpose($state, 'Monthly subscription');
        self::assertNotNull($outgoing);
        self::assertSame('-25.00', $outgoing['amount']);
        self::assertSame('Example Subscription AG', $outgoing['counterpartyName']);
    }
    public function testInvalidUploadTypeIsShownOnTheFileField(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        $bankAccount = $this->createBankAccount("DE00INVALIDUPLOADTEST");
        $crawler = $client->request("GET", "/journal/bank-import");
        $form = $crawler->filter("form")->form();
        $this->getChoiceField($form, 'bank_statement_upload[bankAccount]')->select((string) $bankAccount->getId());
        $this->getChoiceField($form, 'bank_statement_upload[format]')->select('iso20022_camt');

        $client->request("POST", "/journal/bank-import/upload", $form->getPhpValues(), [
            "bank_statement_upload" => [
                "file" => [new UploadedFile(__FILE__, "invalid.php", "application/x-php", null, true)],
            ],
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains("#bank_statement_upload_file_error1", "Bitte eine gültige Datei");
    }

    public function testAcceptedProposalIsBookedOnceWhenTheImportIsCommitted(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());

        $bankAccount = $this->createBankAccount('DE00DKBTESTKONTO0001');
        $expense = $this->createExpenseAccount('Belegvorschlag Aufwand');
        $profile = $this->createCsvProfile('dkb');

        // The statement's first line is an outgoing -41.98; an open bank receipt matches it.
        $proposalId = $this->persistBankProposal('Musterhandel', '2026-03-20', '41.98', 'RE-TEST-7', [
            [(string) $expense->getAccountNumber(), '41.98', '19'],
        ]);

        $crawler = $client->request('GET', '/journal/bank-import');
        $form = $crawler->filter('form')->form();
        $this->getChoiceField($form, 'bank_statement_upload[bankAccount]')->select((string) $bankAccount->getId());
        $this->getChoiceField($form, 'bank_statement_upload[format]')->select('csv:'.$profile->getId());
        $this->uploadStatementFile($form, self::FIXTURE_DIR.'/dkb-girokonto-anonymized.csv');
        $client->submit($form);

        preg_match('#/journal/bank-import/([0-9a-f-]{36})$#', (string) $client->getResponse()->headers->get('Location'), $matches);
        $sessionImportId = $matches[1];
        $preview = $client->followRedirect();
        $token = (string) $preview->filter('[data-bank-import-preview-csrf-value]')->attr('data-bank-import-preview-csrf-value');

        // The matcher offered the proposal on the outgoing line.
        $uploaded = $this->loadDraft($sessionImportId);
        self::assertSame($proposalId, $uploaded->lines[0]['matchedProposalId']);

        // The user accepts it on the line.
        $client->request('POST', sprintf('/journal/bank-import/%s/line/0/apply-proposal', $sessionImportId), [
            '_token' => $token,
            'proposalId' => $proposalId,
        ]);
        self::assertResponseRedirects();

        $applied = $this->loadDraft($sessionImportId);
        self::assertSame($proposalId, $applied->lines[0]['appliedProposalId']);
        self::assertSame(ImportState::LINE_STATUS_READY, $applied->lines[0]['status']);
        self::assertSame($expense->getId(), $applied->lines[0]['userDebitAccountId'], 'outgoing: the expense is debited');
        self::assertSame((int) $bankAccount->getId(), $applied->lines[0]['userCreditAccountId'], 'the bank is credited');
        self::assertSame('RE-TEST-7', $applied->lines[0]['userInvoiceNumber']);

        // Committing the import books the line and consumes the proposal.
        $client->request('POST', sprintf('/journal/bank-import/%s/commit', $sessionImportId), ['_token' => $token]);
        self::assertResponseRedirects();

        $em = $this->getEntityManager();
        $em->clear();
        $proposal = $em->find(ReceiptProposal::class, $proposalId);
        self::assertInstanceOf(ReceiptProposal::class, $proposal);
        self::assertSame(ReceiptProposalStatus::BOOKED, $proposal->getStatus(), 'the proposal is no longer open, so it cannot be booked a second time');
        self::assertCount(1, $proposal->getBookedEntryIds());

        $entry = $em->find(BookingEntry::class, $proposal->getBookedEntryIds()[0]);
        self::assertInstanceOf(BookingEntry::class, $entry);
        self::assertSame($expense->getId(), $entry->getDebitAccount()?->getId());
        self::assertSame((int) $bankAccount->getId(), $entry->getCreditAccount()?->getId());
        self::assertSame('41.98', $entry->getAmount());
        self::assertSame('Musterhandel', $entry->getRemark());

        // The payment became that single booking; it is not also booked a second time.
        $booked = (int) $em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM booking_entries WHERE remark = 'Musterhandel'",
        );
        self::assertSame(1, $booked);
    }

    public function testAPaymentBookedByHandIsLinkedInsteadOfBookedAgain(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());
        $bankAccount = $this->createBankAccount('DE00DKBTESTKONTO0001');
        $expense = $this->createExpenseAccount('Von Hand gebucht Aufwand');
        $profile = $this->createCsvProfile('dkb');

        // The statement's first line is an outgoing -41.98. It is in the journal already, and an open
        // receipt fits it as well: applying that would book the payment a second time.
        $entryId = $this->bookByHand($expense, $bankAccount, '41.98', '2026-03-18');
        $this->persistBankProposal('Musterhandel', '2026-03-20', '41.98', 'RE-TEST-7', [
            [(string) $expense->getAccountNumber(), '41.98', '19'],
        ]);

        $draftId = $this->uploadDkbStatement($client, $bankAccount, $profile);
        $preview = $client->request('GET', '/journal/bank-import/'.$draftId);
        $line = $this->loadDraft($draftId)->lines[0];
        self::assertSame([$entryId], $line['matchedEntryIds']);
        self::assertSame(ImportState::LINE_STATUS_PENDING, $line['status']);
        self::assertNull($line['matchedProposalId']);

        $client->submit($preview->filter('form[action$="/line/0/booked-payment/link"]')->form());
        self::assertResponseRedirects('/journal/bank-import/'.$draftId);
        $preview = $client->followRedirect();
        self::assertSame([$entryId], $this->loadDraft($draftId)->lines[0]['linkedEntryIds']);
        self::assertCount(0, $preview->filter('tr[data-idx="0"] select'), 'a linked line has nothing to fill in');

        $token = (string) $preview->filter('[data-bank-import-preview-csrf-value]')->attr('data-bank-import-preview-csrf-value');
        $client->request('POST', sprintf('/journal/bank-import/%s/commit', $draftId), ['_token' => $token]);
        self::assertResponseRedirects();

        $connection = $this->getEntityManager()->getConnection();
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM booking_entries WHERE amount = 41.98 AND credit_account_id = ?', [$bankAccount->getId()]));
        self::assertSame('2026-03-18', $connection->fetchOne('SELECT date FROM booking_entries WHERE id = ?', [$entryId]));

        // The next overlapping statement recognises the line, and the entry is not offered to another one.
        $again = $this->loadDraft($this->uploadDkbStatement($client, $bankAccount, $profile));
        self::assertSame(ImportState::LINE_STATUS_DUPLICATE, $again->lines[0]['status']);
        self::assertSame([], array_merge(...array_column($again->lines, 'matchedEntryIds')));
    }

    public function testADifferentPaymentOfTheSameAmountIsBookedAsUsual(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());
        $bankAccount = $this->createBankAccount('DE00DKBTESTKONTO0001');
        $expense = $this->createExpenseAccount('Von Hand gebucht Aufwand');
        $entryId = $this->bookByHand($expense, $bankAccount, '41.98', '2026-03-18');

        $draftId = $this->uploadDkbStatement($client, $bankAccount, $this->createCsvProfile('dkb'));
        $preview = $client->request('GET', '/journal/bank-import/'.$draftId);

        $client->request('POST', sprintf('/journal/bank-import/%s/line/0/booked-payment/dismiss', $draftId), ['entryId' => $entryId]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, 'the token is required');
        self::assertSame([$entryId], $this->loadDraft($draftId)->lines[0]['matchedEntryIds']);

        $client->submit($preview->filter('form[action$="/line/0/booked-payment/dismiss"]')->form());
        $client->followRedirect();

        // Showing the preview looks for booked payments again; the answer has to hold.
        $line = $this->loadDraft($draftId)->lines[0];
        self::assertSame([], $line['matchedEntryIds']);
        self::assertSame([$entryId], $line['dismissedEntryIds']);
    }

    public function testAPaymentBookedWhileThePreviewWasOpenIsNotBookedAgain(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());
        $bankAccount = $this->createBankAccount('DE00DKBTESTKONTO0001');
        $expense = $this->createExpenseAccount('Von Hand gebucht Aufwand');
        $draftId = $this->uploadDkbStatement($client, $bankAccount, $this->createCsvProfile('dkb'));

        // The line is filled in and ready, then the payment is booked elsewhere.
        $token = (string) $client->request('GET', '/journal/bank-import/'.$draftId)->filter('[data-bank-import-preview-csrf-value]')->attr('data-bank-import-preview-csrf-value');
        $client->request('POST', sprintf('/journal/bank-import/%s/line/0', $draftId), ['_token' => $token, 'field' => 'debitAccountId', 'value' => $expense->getId()]);
        self::assertResponseIsSuccessful();
        self::assertSame(ImportState::LINE_STATUS_READY, $this->loadDraft($draftId)->lines[0]['status']);
        $entryId = $this->bookByHand($expense, $bankAccount, '41.98', '2026-03-18');

        $commitUrl = sprintf('/journal/bank-import/%s/commit', $draftId);
        $client->request('POST', $commitUrl, ['_token' => $token]);
        self::assertResponseRedirects('/journal/bank-import/'.$draftId);
        $preview = $client->followRedirect();
        self::assertSelectorTextContains('[data-flash="warning"]', 'Schon gebucht?');
        self::assertCount(0, $preview->filter('meta[name="turbo-refresh-scroll"]'), 'the page scrolls up to the warning');

        $line = $this->loadDraft($draftId)->lines[0];
        self::assertSame([$entryId], $line['matchedEntryIds']);
        self::assertSame(ImportState::LINE_STATUS_PENDING, $line['status']);

        // Once answered, the import goes through and the payment stays in the journal once.
        $client->submit($preview->filter('form[action$="/line/0/booked-payment/link"]')->form());
        $client->request('POST', $commitUrl, ['_token' => $token]);
        self::assertResponseRedirects('/journal');
        self::assertSame(1, (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM booking_entries WHERE amount = 41.98 AND credit_account_id = ?', [$bankAccount->getId()]));
    }

    public function testLinkingASumLeavesItsEntriesUnchangedInAClosedMonth(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createCashJournalUser());
        $bankAccount = $this->createBankAccount('DE00DKBTESTKONTO0001');
        $expense = $this->createExpenseAccount('Von Hand gebucht Aufwand');
        $profile = $this->createCsvProfile('dkb');

        // One receipt booked by hand per VAT rate. Together it is the statement's first line.
        $entryIds = [
            $this->bookByHand($expense, $bankAccount, '36.59', '2026-03-31', 'BON-0815'),
            $this->bookByHand($expense, $bankAccount, '5.39', '2026-03-31', 'BON-0815'),
        ];
        $draftId = $this->uploadDkbStatement($client, $bankAccount, $profile);
        $preview = $client->request('GET', '/journal/bank-import/'.$draftId);
        self::assertSame($entryIds, $this->loadDraft($draftId)->lines[0]['matchedEntryIds']);

        $client->submit($preview->filter('form[action$="/line/0/booked-payment/link"]')->form());
        $token = (string) $client->followRedirect()->filter('[data-bank-import-preview-csrf-value]')->attr('data-bank-import-preview-csrf-value');

        // The month is closed by now: linking must not write to its entries.
        $entriesBefore = $this->fetchEntryRows($entryIds);
        $this->setMonthClosed(2026, 3, true);
        try {
            $client->request('POST', sprintf('/journal/bank-import/%s/commit', $draftId), ['_token' => $token]);
        } finally {
            $this->setMonthClosed(2026, 3, false);
        }
        self::assertResponseRedirects('/journal');
        self::assertSame($entriesBefore, $this->fetchEntryRows($entryIds));

        $again = $this->loadDraft($this->uploadDkbStatement($client, $bankAccount, $profile));
        self::assertSame(ImportState::LINE_STATUS_DUPLICATE, $again->lines[0]['status']);
    }

    /**
     * @return iterable<string, array{profileType: string, fixtureName: string, expected: array<string, mixed>}>
     */
    public static function bankExportCases(): iterable
    {
        yield 'DKB giro export' => [
            'profileType' => 'dkb',
            'fixtureName' => 'dkb-girokonto-anonymized.csv',
            'expected' => [
                'sourceIban' => 'DE00DKBTESTKONTO0001',
                'periodFrom' => '2026-03-01',
                'periodTo' => '2026-03-31',
                'lineCount' => 7,
                'firstLine' => [
                    'bookDate' => '2026-03-31',
                    'amount' => '-41.98',
                    'counterpartyName' => 'MUSTERHANDEL XYZ',
                    'counterpartyIban' => 'DKB-CP-001',
                    'purposeContains' => 'VISA Debitkartenumsatz',
                ],
            ],
        ];

        yield 'Postbank giro export' => [
            'profileType' => 'postbank',
            'fixtureName' => 'postbank-girokonto-anonymized.csv',
            'expected' => [
                'sourceIban' => 'DE00POSTBANKTEST0001',
                'periodFrom' => '2025-04-01',
                'periodTo' => '2026-04-26',
                'lineCount' => 8,
                'firstLine' => [
                    'bookDate' => '2026-04-19',
                    'amount' => '-5.50',
                    'counterpartyName' => 'MUSTERHANDEL XYZ',
                    'counterpartyIban' => 'PB-CP-001',
                    'purposeContains' => 'MUSTERHANDEL XYZ KARTENZAHLUNG',
                ],
            ],
        ];
    }

    private function configureInvoiceNumberMatching(): void
    {
        $this->removeInvoices(['2026-0101']);

        // The fixture number 2026-0101 is exactly what this range issues.
        $settingsService = static::getContainer()->get(AppSettingsService::class);
        $settings = $settingsService->getSettings();
        $settings->setInvoiceNumberPattern('<year>-<number:4>');
        $settingsService->saveSettings($settings);
    }

    private function createBankAccount(string $iban): AccountingAccount
    {
        $account = new AccountingAccount();
        $account->setAccountNumber((string) random_int(900000, 999999));
        $account->setName('Bankimport Testkonto');
        $account->setType(AccountingAccount::TYPE_ASSET);
        $account->setIsBankAccount(true);
        $account->setIban($iban);

        $em = $this->getEntityManager();
        $em->persist($account);
        $em->flush();

        return $account;
    }

    private function createExpenseAccount(string $name): AccountingAccount
    {
        $account = new AccountingAccount();
        $account->setAccountNumber((string) random_int(700000, 799999));
        $account->setName($name);
        $account->setType(AccountingAccount::TYPE_EXPENSE);

        $em = $this->getEntityManager();
        $em->persist($account);
        $em->flush();

        return $account;
    }

    private function bookByHand(AccountingAccount $debit, AccountingAccount $credit, string $amount, string $date, ?string $number = null): int
    {
        // The kernel restarts between requests: take the entity manager the journal service uses now,
        // not the one this test started with, and the accounts from it.
        $em = static::getContainer()->get(ManagerRegistry::class)->getManager();
        $entry = static::getContainer()->get(BookingJournalService::class)->createEntryFromStatement(
            new \DateTimeImmutable($date),
            $amount,
            $em->getReference(AccountingAccount::class, $debit->getId()),
            $em->getReference(AccountingAccount::class, $credit->getId()),
            'Von Hand gebucht',
            $number,
        );
        $em->flush();
        self::assertNotNull($entry->getId());

        return $entry->getId();
    }

    /**
     * @param list<int> $ids
     *
     * @return list<array<string, mixed>>
     */
    private function fetchEntryRows(array $ids): array
    {
        return $this->getEntityManager()->getConnection()->fetchAllAssociative('SELECT * FROM booking_entries WHERE id IN (?, ?) ORDER BY id', $ids);
    }

    private function setMonthClosed(int $year, int $month, bool $closed): void
    {
        $updated = $this->getEntityManager()->getConnection()->executeStatement('UPDATE booking_batches SET is_closed = ? WHERE year = ? AND month = ?', [(int) $closed, $year, $month]);
        self::assertSame(1, $updated);
    }

    private function uploadDkbStatement(KernelBrowser $client, AccountingAccount $bankAccount, BankCsvProfile $profile): string
    {
        $form = $client->request('GET', '/journal/bank-import')->filter('form')->form();
        $this->getChoiceField($form, 'bank_statement_upload[bankAccount]')->select((string) $bankAccount->getId());
        $this->getChoiceField($form, 'bank_statement_upload[format]')->select('csv:'.$profile->getId());
        $this->uploadStatementFile($form, self::FIXTURE_DIR.'/dkb-girokonto-anonymized.csv');
        $client->submit($form);

        self::assertSame(1, preg_match('#/journal/bank-import/([0-9a-f-]{36})$#', (string) $client->getResponse()->headers->get('Location'), $matches));

        return $matches[1];
    }

    /**
     * @param list<array{0: string, 1: string, 2: string}> $lines account number, gross amount, VAT rate
     */
    private function persistBankProposal(string $supplier, string $date, string $total, string $receiptNumber, array $lines): int
    {
        $proposal = new ReceiptProposal(
            $supplier,
            new \DateTimeImmutable($date),
            $receiptNumber,
            $total,
            ReceiptProposal::PAYMENT_BANK,
            array_map(static fn (array $line): array => ['text' => null, 'amount' => $line[1], 'taxRate' => $line[2], 'accountNumber' => $line[0]], $lines),
            null,
            null,
            null,
        );

        $em = $this->getEntityManager();
        $em->persist($proposal);
        $em->flush();

        return (int) $proposal->getId();
    }

    private function createCsvProfile(string $profileType): BankCsvProfile
    {
        $profile = match ($profileType) {
            'dkb' => (new BankCsvProfile())
                ->setName('DKB Girokonto Functional Test')
                ->setDelimiter(';')
                ->setEnclosure('"')
                ->setEncoding('UTF-8')
                ->setHeaderSkip(4)
                ->setHasHeaderRow(true)
                ->setColumnMap([
                    'bookDate' => 0,
                    'valueDate' => 1,
                    'counterpartyName' => 4,
                    'purpose' => 5,
                    'counterpartyIban' => 7,
                    'amount' => 8,
                    'creditorId' => 9,
                    'mandateReference' => 10,
                    'endToEndId' => 11,
                ])
                ->setDateFormat('d.m.y')
                ->setAmountDecimalSeparator(',')
                ->setAmountThousandsSeparator('.')
                ->setDirectionMode(BankCsvProfile::DIRECTION_SIGNED)
                ->setIbanSourceLine(0)
                ->setPeriodSourceLine(1),
            'postbank' => (new BankCsvProfile())
                ->setName('Postbank Giro plus Functional Test')
                ->setDelimiter(';')
                ->setEnclosure('"')
                ->setEncoding('UTF-8')
                ->setHeaderSkip(7)
                ->setHasHeaderRow(true)
                ->setColumnMap([
                    'bookDate' => 0,
                    'valueDate' => 1,
                    'counterpartyName' => 3,
                    'purpose' => 4,
                    'counterpartyIban' => 5,
                    'endToEndId' => 7,
                    'mandateReference' => 8,
                    'creditorId' => 9,
                    'amount' => 11,
                ])
                ->setDateFormat('d.m.Y')
                ->setAmountDecimalSeparator(',')
                ->setAmountThousandsSeparator('.')
                ->setDirectionMode(BankCsvProfile::DIRECTION_SIGNED)
                ->setIbanSourceLine(2)
                ->setPeriodSourceLine(4),
            default => throw new \InvalidArgumentException(sprintf('Unknown profile type "%s".', $profileType)),
        };

        $em = $this->getEntityManager();
        $em->persist($profile);
        $em->flush();

        return $profile;
    }

    private function createInvoice(string $number, float $amount): Invoice
    {
        $invoice = new Invoice();
        $invoice->setNumber($number);
        $invoice->setDate(new \DateTime('2026-04-15'));
        $invoice->setStatus(1);
        $invoice->setFirstname('Max');
        $invoice->setLastname('Mustermann');

        $appartment = new InvoiceAppartment();
        $appartment->setNumber('A1');
        $appartment->setDescription('Aufenthalt');
        $appartment->setBeds(2);
        $appartment->setPersons(2);
        $appartment->setStartDate(new \DateTime('2026-04-01'));
        $appartment->setEndDate(new \DateTime('2026-04-03'));
        $appartment->setIsFlatPrice(true);
        $appartment->setIncludesVat(true);
        $appartment->setPrice($amount);
        $appartment->setVat(0.0);
        $appartment->setInvoice($invoice);
        $invoice->addAppartment($appartment);

        $em = $this->getEntityManager();
        $em->persist($invoice);
        $em->persist($appartment);
        $em->flush();

        return $invoice;
    }

    /**
     * @param list<string> $numbers
     */
    private function removeInvoices(array $numbers): void
    {
        $em = $this->getEntityManager();
        $invoices = $em->getRepository(Invoice::class)->findBy(['number' => $numbers]);

        foreach ($invoices as $invoice) {
            foreach ($em->getRepository(InvoiceAppartment::class)->findBy(['invoice' => $invoice]) as $appartment) {
                $em->remove($appartment);
            }
            foreach ($em->getRepository(InvoicePosition::class)->findBy(['invoice' => $invoice]) as $position) {
                $em->remove($position);
            }
            $em->remove($invoice);
        }

        $em->flush();
    }

    /**
     * @param list<string> $names
     */
    private function removeBankImportRules(array $names): void
    {
        $em = $this->getEntityManager();
        foreach ($em->getRepository(BankImportRule::class)->findBy(['name' => $names]) as $rule) {
            $em->remove($rule);
        }

        $em->flush();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findLineByPurpose(ImportState $state, string $needle): ?array
    {
        foreach ($state->lines as $line) {
            if (str_contains((string) ($line['purpose'] ?? ''), $needle)) {
                return $line;
            }
        }

        return null;
    }

    private function findLineIndexByPurpose(ImportState $state, string $needle): ?int
    {
        foreach ($state->lines as $idx => $line) {
            if (str_contains((string) ($line['purpose'] ?? ''), $needle)) {
                return $idx;
            }
        }

        return null;
    }

    private function loadDraft(string $draftId): ImportState
    {
        $em = $this->getEntityManager();
        // Requests run in their own kernel; drop stale copies before reading.
        $em->clear();
        $draft = $em->find(BankImportDraft::class, $draftId);
        self::assertInstanceOf(BankImportDraft::class, $draft);

        return ImportState::fromArray($draft->getState());
    }

    private function saveDraft(string $draftId, ImportState $state): void
    {
        $em = $this->getEntityManager();
        $draft = $em->find(BankImportDraft::class, $draftId);
        self::assertInstanceOf(BankImportDraft::class, $draft);
        $draft->setState($state->toArray());
        $em->flush();
    }

    private function getChoiceField(Form $form, string $name): ChoiceFormField
    {
        $field = $form[$name];
        self::assertInstanceOf(ChoiceFormField::class, $field, $name);

        return $field;
    }

    private function uploadStatementFile(Form $form, string $path): void
    {
        $field = $form['bank_statement_upload[file]'];
        if (is_array($field)) {
            $field = reset($field);
        }

        self::assertInstanceOf(FileFormField::class, $field);
        $field->upload($path);
    }

    private function getEntityManager(): EntityManagerInterface
    {
        if (!isset($this->em)) {
            $this->em = static::getContainer()->get(ManagerRegistry::class)->getManager();
        }

        return $this->em;
    }

    private function createCashJournalUser(): User
    {
        $container = static::getContainer();
        $em = $container->get(ManagerRegistry::class)->getManager();
        $roleRepository = $em->getRepository(Role::class);
        $passwordHasher = $container->get(UserPasswordHasherInterface::class);

        $role = $roleRepository->findOneBy(['role' => 'ROLE_CASHJOURNAL']);
        self::assertNotNull($role, 'Role ROLE_CASHJOURNAL must exist in database.');

        $user = new User();
        $user->setUsername('test_'.bin2hex(random_bytes(6)));
        $user->setFirstname('Test');
        $user->setLastname('User');
        $user->setEmail(sprintf('test+%s@example.com', bin2hex(random_bytes(4))));
        $user->setActive(true);
        $user->setPassword($passwordHasher->hashPassword($user, 'ChangeMe123!'));
        $user->setRoleEntities([$role]);

        $em->persist($user);
        $em->flush();

        return $user;
    }
}
