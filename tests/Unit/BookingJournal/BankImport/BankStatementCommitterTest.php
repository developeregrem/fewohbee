<?php

declare(strict_types=1);

namespace App\Tests\Unit\BookingJournal\BankImport;

use App\Dto\BookingJournal\BankImport\ImportState;
use App\Entity\AccountingAccount;
use App\Entity\BankImportFingerprint;
use App\Entity\BookingEntry;
use App\Entity\Invoice;
use App\Entity\TaxRate;
use App\Repository\AccountingAccountRepository;
use App\Repository\BankImportFingerprintRepository;
use App\Repository\BookingEntryRepository;
use App\Repository\InvoiceRepository;
use App\Repository\TaxRateRepository;
use App\Repository\BankImportDraftRepository;
use App\Service\BookingJournal\BankImport\BankImportDraftStore;
use App\Service\BookingJournal\BankImport\BankStatementCommitter;
use App\Service\BookingJournal\BankImport\BookedPaymentMatcher;
use App\Service\BookingJournal\Receipt\ReceiptProposalService;
use App\Service\BookingJournal\BookingJournalService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

#[AllowMockObjectsWithoutExpectations]
final class BankStatementCommitterTest extends TestCase
{
    public function testMatchedInvoiceWithoutExistingEntriesCreatesVatSplitEntriesFromInvoice(): void
    {
        $bankAccount = $this->makeAccount(1200, '1200', 'Bank');
        $invoice = $this->makeInvoice(42, 'RE-42');
        $created = [new BookingEntry(), new BookingEntry()];
        $state = $this->createState([
            'amount' => '585.00',
            'valueDate' => '2026-04-25',
            'matchedInvoiceId' => 42,
            'matchedInvoiceNumber' => 'RE-42',
            'matchedInvoiceAmountMatches' => true,
            'status' => ImportState::LINE_STATUS_READY,
            'userDebitAccountId' => 1200,
            'userRemark' => 'Wird bei interner Rechnung ignoriert',
        ]);

        $journal = $this->createMock(BookingJournalService::class);
        $journal->expects(self::once())
            ->method('createEntriesFromInvoice')
            ->with(
                $invoice,
                $bankAccount,
                null,
                null,
                self::callback(static fn (\DateTimeInterface $date): bool => '2026-04-25' === $date->format('Y-m-d')),
                BookingEntry::SOURCE_MANUAL,
            )
            ->willReturn($created);
        $journal->expects(self::never())->method('createEntryFromStatement');

        $committer = $this->createCommitter(
            journal: $journal,
            entryRepo: $this->entryRepo([]),
            invoiceRepo: $this->invoiceRepo($invoice),
            accountRepo: $this->accountRepo([$bankAccount]),
        );

        $result = $committer->commit($state, $bankAccount);

        self::assertSame(1, $result['committed']);
        self::assertSame(0, $result['redated']);
    }

    public function testMatchedInvoiceWithExistingEntriesUpdatesDateAndBankDebitAccount(): void
    {
        $oldAccount = $this->makeAccount(1000, '1000', 'Kasse');
        $bankAccount = $this->makeAccount(1200, '1200', 'Bank');
        $existing = (new BookingEntry())
            ->setAmount('585.00')
            ->setDebitAccount($oldAccount)
            ->setInvoiceId(42);
        $state = $this->createState([
            'amount' => '585.00',
            'valueDate' => '2026-04-25',
            'matchedInvoiceId' => 42,
            'matchedInvoiceNumber' => 'RE-42',
            'matchedInvoiceAmountMatches' => true,
            'status' => ImportState::LINE_STATUS_READY,
            'userDebitAccountId' => 1200,
        ]);

        $journal = $this->createMock(BookingJournalService::class);
        $journal->expects(self::once())
            ->method('updateEntryDate')
            ->with($existing, self::callback(static fn (\DateTimeInterface $date): bool => '2026-04-25' === $date->format('Y-m-d')));
        $journal->expects(self::never())->method('createEntriesFromInvoice');
        $journal->expects(self::never())->method('createEntryFromStatement');

        $committer = $this->createCommitter(
            journal: $journal,
            entryRepo: $this->entryRepo([$existing]),
            invoiceRepo: $this->invoiceRepo(null),
            accountRepo: $this->accountRepo([$bankAccount]),
        );

        $result = $committer->commit($state, $bankAccount);

        self::assertSame($bankAccount, $existing->getDebitAccount());
        self::assertSame(1, $result['committed']);
        self::assertSame(1, $result['redated']);
    }

    public function testMatchedInvoiceAmountMismatchDoesNotRewriteExistingInvoiceEntries(): void
    {
        $oldAccount = $this->makeAccount(1000, '1000', 'Kasse');
        $bankAccount = $this->makeAccount(1200, '1200', 'Bank');
        $fallbackCredit = $this->makeAccount(8400, '8400', 'Erlöse');
        $taxRate = $this->makeTaxRate(19, '19%', '19.00');
        $existing = (new BookingEntry())
            ->setAmount('585.00')
            ->setDebitAccount($oldAccount)
            ->setInvoiceId(42);
        $manualEntry = new BookingEntry();
        $state = $this->createState([
            'amount' => '200.00',
            'valueDate' => '2026-04-25',
            'matchedInvoiceId' => 42,
            'matchedInvoiceNumber' => 'RE-42',
            'matchedInvoiceAmountMatches' => false,
            'status' => ImportState::LINE_STATUS_READY,
            'userDebitAccountId' => 1200,
            'userCreditAccountId' => 8400,
            'userTaxRateId' => 19,
        ]);

        $journal = $this->createMock(BookingJournalService::class);
        $journal->expects(self::never())->method('updateEntryDate');
        $journal->expects(self::once())->method('recalculateDocumentNumbersForYears')->with(2026);
        $journal->expects(self::once())
            ->method('createEntryFromStatement')
            ->with(
                self::callback(static fn (\DateTimeInterface $date): bool => '2026-04-25' === $date->format('Y-m-d')),
                '200.00',
                $bankAccount,
                $fallbackCredit,
                null,
                'RE-42',
                42,
                null,
                $taxRate,
            )
            ->willReturn($manualEntry);

        $committer = $this->createCommitter(
            journal: $journal,
            entryRepo: $this->entryRepo([$existing]),
            invoiceRepo: $this->invoiceRepo(null),
            accountRepo: $this->accountRepo([$bankAccount, $fallbackCredit]),
            taxRateRepo: $this->taxRateRepo([$taxRate]),
        );

        $result = $committer->commit($state, $bankAccount);

        self::assertSame($oldAccount, $existing->getDebitAccount());
        self::assertSame(1, $result['committed']);
        self::assertSame(0, $result['redated']);
    }

    public function testManualInvoiceNumberSuppressesInternalInvoiceSpecialHandling(): void
    {
        $bankAccount = $this->makeAccount(1200, '1200', 'Bank');
        $revenue = $this->makeAccount(8400, '8400', 'Erlöse');
        $existing = (new BookingEntry())
            ->setAmount('585.00')
            ->setInvoiceId(42);
        $manualEntry = new BookingEntry();
        $state = $this->createState([
            'amount' => '585.00',
            'valueDate' => '2026-04-25',
            'matchedInvoiceId' => 42,
            'matchedInvoiceNumber' => 'APP-42',
            'matchedInvoiceAmountMatches' => true,
            'userInvoiceNumber' => 'SUP-2024-047',
            'status' => ImportState::LINE_STATUS_READY,
            'userDebitAccountId' => 1200,
            'userCreditAccountId' => 8400,
        ]);

        $journal = $this->createMock(BookingJournalService::class);
        $journal->expects(self::never())->method('updateEntryDate');
        $journal->expects(self::never())->method('createEntriesFromInvoice');
        $journal->expects(self::once())->method('recalculateDocumentNumbersForYears')->with(2026);
        $journal->expects(self::once())
            ->method('createEntryFromStatement')
            ->with(
                self::callback(static fn (\DateTimeInterface $date): bool => '2026-04-25' === $date->format('Y-m-d')),
                '585.00',
                $bankAccount,
                $revenue,
                null,
                'SUP-2024-047',
                null,
                null,
                null,
            )
            ->willReturn($manualEntry);

        $committer = $this->createCommitter(
            journal: $journal,
            entryRepo: $this->entryRepo([$existing]),
            invoiceRepo: $this->invoiceRepo(null),
            accountRepo: $this->accountRepo([$bankAccount, $revenue]),
        );

        $result = $committer->commit($state, $bankAccount);

        self::assertSame(1, $result['committed']);
        self::assertSame(0, $result['redated']);
    }

    public function testOutgoingStatementLineCreatesPositiveJournalAmount(): void
    {
        $bankAccount = $this->makeAccount(1200, '1200', 'Bank');
        $expense = $this->makeAccount(6000, '6000', 'Aufwand');
        $manualEntry = new BookingEntry();
        $state = $this->createState([
            'amount' => '-500.00',
            'valueDate' => '2026-04-25',
            'status' => ImportState::LINE_STATUS_READY,
            'userDebitAccountId' => 6000,
            'userCreditAccountId' => 1200,
        ]);

        $journal = $this->createMock(BookingJournalService::class);
        $journal->expects(self::once())->method('recalculateDocumentNumbersForYears')->with(2026);
        $journal->expects(self::once())
            ->method('createEntryFromStatement')
            ->with(
                self::callback(static fn (\DateTimeInterface $date): bool => '2026-04-25' === $date->format('Y-m-d')),
                '500.00',
                $expense,
                $bankAccount,
                null,
                null,
                null,
                null,
                null,
            )
            ->willReturn($manualEntry);

        $committer = $this->createCommitter(
            journal: $journal,
            entryRepo: $this->entryRepo([]),
            invoiceRepo: $this->invoiceRepo(null),
            accountRepo: $this->accountRepo([$bankAccount, $expense]),
        );

        $result = $committer->commit($state, $bankAccount);

        self::assertSame(1, $result['committed']);
    }

    public function testOutgoingSplitStatementLineCreatesPositiveJournalAmounts(): void
    {
        $bankAccount = $this->makeAccount(1200, '1200', 'Bank');
        $expense = $this->makeAccount(6000, '6000', 'Aufwand');
        $state = $this->createState([
            'amount' => '-100.00',
            'valueDate' => '2026-04-25',
            'status' => ImportState::LINE_STATUS_READY,
            'splits' => [
                ['amount' => '-30.00', 'debitAccountId' => 6000, 'creditAccountId' => 1200],
                ['amount' => '-70.00', 'debitAccountId' => 6000, 'creditAccountId' => 1200],
            ],
        ]);

        $seenAmounts = [];
        $journal = $this->createMock(BookingJournalService::class);
        $journal->expects(self::once())->method('recalculateDocumentNumbersForYears')->with(2026);
        $journal->expects(self::exactly(2))
            ->method('createEntryFromStatement')
            ->willReturnCallback(function (
                \DateTimeInterface $date,
                string $amount,
                ?AccountingAccount $debitAccount,
                ?AccountingAccount $creditAccount,
            ) use (&$seenAmounts, $expense, $bankAccount): BookingEntry {
                self::assertSame('2026-04-25', $date->format('Y-m-d'));
                self::assertSame($expense, $debitAccount);
                self::assertSame($bankAccount, $creditAccount);
                $seenAmounts[] = $amount;

                return new BookingEntry();
            });

        $committer = $this->createCommitter(
            journal: $journal,
            entryRepo: $this->entryRepo([]),
            invoiceRepo: $this->invoiceRepo(null),
            accountRepo: $this->accountRepo([$bankAccount, $expense]),
        );

        $result = $committer->commit($state, $bankAccount);

        self::assertSame(1, $result['committed']);
        self::assertSame(['30.00', '70.00'], $seenAmounts);
    }

    public function testManualInvoiceNumberIsCopiedToEverySplitEntry(): void
    {
        $bankAccount = $this->makeAccount(1200, '1200', 'Bank');
        $expense = $this->makeAccount(6000, '6000', 'Aufwand');
        $state = $this->createState([
            'amount' => '-100.00',
            'valueDate' => '2026-04-25',
            'userInvoiceNumber' => 'RE-2024-047',
            'status' => ImportState::LINE_STATUS_READY,
            'splits' => [
                ['amount' => '-30.00', 'debitAccountId' => 6000, 'creditAccountId' => 1200],
                ['amount' => '-70.00', 'debitAccountId' => 6000, 'creditAccountId' => 1200],
            ],
        ]);

        $seenInvoiceNumbers = [];
        $seenInvoiceIds = [];
        $journal = $this->createMock(BookingJournalService::class);
        $journal->expects(self::once())->method('recalculateDocumentNumbersForYears')->with(2026);
        $journal->expects(self::exactly(2))
            ->method('createEntryFromStatement')
            ->willReturnCallback(function (
                \DateTimeInterface $date,
                string $amount,
                ?AccountingAccount $debitAccount,
                ?AccountingAccount $creditAccount,
                ?string $remark,
                ?string $invoiceNumber,
                ?int $invoiceId,
            ) use (&$seenInvoiceNumbers, &$seenInvoiceIds, $expense, $bankAccount): BookingEntry {
                self::assertSame('2026-04-25', $date->format('Y-m-d'));
                self::assertSame($expense, $debitAccount);
                self::assertSame($bankAccount, $creditAccount);
                $seenInvoiceNumbers[] = $invoiceNumber;
                $seenInvoiceIds[] = $invoiceId;

                return new BookingEntry();
            });

        $committer = $this->createCommitter(
            journal: $journal,
            entryRepo: $this->entryRepo([]),
            invoiceRepo: $this->invoiceRepo(null),
            accountRepo: $this->accountRepo([$bankAccount, $expense]),
        );

        $result = $committer->commit($state, $bankAccount);

        self::assertSame(1, $result['committed']);
        self::assertSame(['RE-2024-047', 'RE-2024-047'], $seenInvoiceNumbers);
        self::assertSame([null, null], $seenInvoiceIds);
    }

    public function testDuplicateLineIsSkippedUnlessUserForcesImport(): void
    {
        $bankAccount = $this->makeAccount(1200, '1200', 'Bank');
        $expense = $this->makeAccount(6000, '6000', 'Aufwand');
        $state = $this->createState([
            'amount' => '-50.00',
            'status' => ImportState::LINE_STATUS_DUPLICATE,
            'isDuplicate' => true,
            'userDebitAccountId' => 6000,
            'userCreditAccountId' => 1200,
        ]);

        $journal = $this->createMock(BookingJournalService::class);
        $journal->expects(self::never())->method('createEntryFromStatement');
        $journal->expects(self::never())->method('recalculateDocumentNumbersForYears');

        $committer = $this->createCommitter(
            journal: $journal,
            entryRepo: $this->entryRepo([]),
            invoiceRepo: $this->invoiceRepo(null),
            accountRepo: $this->accountRepo([$bankAccount, $expense]),
        );

        $result = $committer->commit($state, $bankAccount);

        self::assertSame(0, $result['committed']);
        self::assertSame(1, $result['duplicates']);
    }

    public function testForcedDuplicateLineReusesExistingFingerprintAndCreatesEntry(): void
    {
        $bankAccount = $this->makeAccount(1200, '1200', 'Bank');
        $expense = $this->makeAccount(6000, '6000', 'Aufwand');
        $fingerprint = new BankImportFingerprint($bankAccount, str_repeat('a', 64));
        $manualEntry = new BookingEntry();
        $state = $this->createState([
            'amount' => '-50.00',
            'valueDate' => '2026-04-25',
            'status' => ImportState::LINE_STATUS_READY,
            'isDuplicate' => true,
            'forceImportDuplicate' => true,
            'userDebitAccountId' => 6000,
            'userCreditAccountId' => 1200,
        ]);

        $journal = $this->createMock(BookingJournalService::class);
        $journal->expects(self::once())->method('recalculateDocumentNumbersForYears')->with(2026);
        $journal->expects(self::once())
            ->method('createEntryFromStatement')
            ->with(
                self::callback(static fn (\DateTimeInterface $date): bool => '2026-04-25' === $date->format('Y-m-d')),
                '50.00',
                $expense,
                $bankAccount,
                null,
                null,
                null,
                null,
                null,
            )
            ->willReturn($manualEntry);

        $committer = $this->createCommitter(
            journal: $journal,
            entryRepo: $this->entryRepo([]),
            invoiceRepo: $this->invoiceRepo(null),
            accountRepo: $this->accountRepo([$bankAccount, $expense]),
            fingerprintRepo: $this->fingerprintRepo($fingerprint),
        );

        $result = $committer->commit($state, $bankAccount);

        self::assertSame(1, $result['committed']);
        self::assertSame(0, $result['duplicates']);
        self::assertSame($manualEntry, $fingerprint->getBookingEntry());
    }

    public function testLineWhoseFingerprintIsAlreadyBookedIsSkippedAsDuplicate(): void
    {
        $bankAccount = $this->makeAccount(1200, '1200', 'Bank');
        $expense = $this->makeAccount(6000, '6000', 'Aufwand');
        // Two still-open previews of the same statement: the first was committed, so this line's hash
        // now carries a booking entry. This second preview was annotated before that commit, so the
        // line is not flagged a duplicate - booking it again would double it.
        $bookedFingerprint = new BankImportFingerprint($bankAccount, str_repeat('a', 64));
        $bookedFingerprint->setBookingEntry(new BookingEntry());
        $state = $this->createState([
            'amount' => '-50.00',
            'valueDate' => '2026-04-25',
            'status' => ImportState::LINE_STATUS_READY,
            'isDuplicate' => false,
            'userDebitAccountId' => 6000,
            'userCreditAccountId' => 1200,
        ]);

        $journal = $this->createMock(BookingJournalService::class);
        $journal->expects(self::never())->method('createEntryFromStatement');
        $journal->expects(self::never())->method('recalculateDocumentNumbersForYears');

        $committer = $this->createCommitter(
            journal: $journal,
            entryRepo: $this->entryRepo([]),
            invoiceRepo: $this->invoiceRepo(null),
            accountRepo: $this->accountRepo([$bankAccount, $expense]),
            fingerprintRepo: $this->fingerprintRepo($bookedFingerprint),
        );

        $result = $committer->commit($state, $bankAccount);

        self::assertSame(0, $result['committed'], 'an already booked line is not booked a second time');
        self::assertSame(1, $result['duplicates']);
    }

    public function testForcedImportBooksEvenWhenTheFingerprintIsAlreadyBooked(): void
    {
        $bankAccount = $this->makeAccount(1200, '1200', 'Bank');
        $expense = $this->makeAccount(6000, '6000', 'Aufwand');
        $bookedFingerprint = new BankImportFingerprint($bankAccount, str_repeat('a', 64));
        $bookedFingerprint->setBookingEntry(new BookingEntry());
        // The user saw the duplicate flag and deliberately chose "import anyway".
        $state = $this->createState([
            'amount' => '-50.00',
            'valueDate' => '2026-04-25',
            'status' => ImportState::LINE_STATUS_READY,
            'isDuplicate' => true,
            'forceImportDuplicate' => true,
            'userDebitAccountId' => 6000,
            'userCreditAccountId' => 1200,
        ]);

        $journal = $this->createMock(BookingJournalService::class);
        $journal->method('recalculateDocumentNumbersForYears');
        $journal->expects(self::once())->method('createEntryFromStatement')->willReturn(new BookingEntry());

        $committer = $this->createCommitter(
            journal: $journal,
            entryRepo: $this->entryRepo([]),
            invoiceRepo: $this->invoiceRepo(null),
            accountRepo: $this->accountRepo([$bankAccount, $expense]),
            fingerprintRepo: $this->fingerprintRepo($bookedFingerprint),
        );

        $result = $committer->commit($state, $bankAccount);

        self::assertSame(1, $result['committed'], 'a forced import books despite an existing booking');
        self::assertSame(0, $result['duplicates']);
    }

    public function testPreviouslyIgnoredLineReusesItsFingerprintWhenBookedAgain(): void
    {
        $bankAccount = $this->makeAccount(1200, '1200', 'Bank');
        $expense = $this->makeAccount(6000, '6000', 'Aufwand');
        // A fingerprint left over from an earlier import where the line was only
        // ignored: it exists for the hash but has no booking entry yet.
        $ignoredFingerprint = new BankImportFingerprint($bankAccount, str_repeat('a', 64));
        self::assertNull($ignoredFingerprint->getBookingEntry());
        $manualEntry = new BookingEntry();
        // Re-offered as a normal, non-duplicate line that the user now books.
        $state = $this->createState([
            'amount' => '-50.00',
            'valueDate' => '2026-04-25',
            'status' => ImportState::LINE_STATUS_READY,
            'isDuplicate' => false,
            'wasIgnoredBefore' => true,
            'userDebitAccountId' => 6000,
            'userCreditAccountId' => 1200,
        ]);

        $journal = $this->createMock(BookingJournalService::class);
        $journal->method('recalculateDocumentNumbersForYears');
        $journal->method('createEntryFromStatement')->willReturn($manualEntry);

        $committer = $this->createCommitter(
            journal: $journal,
            entryRepo: $this->entryRepo([]),
            invoiceRepo: $this->invoiceRepo(null),
            accountRepo: $this->accountRepo([$bankAccount, $expense]),
            fingerprintRepo: $this->fingerprintRepo($ignoredFingerprint),
        );

        $result = $committer->commit($state, $bankAccount);

        self::assertSame(1, $result['committed']);
        // The existing fingerprint is upgraded in place rather than a second row
        // being inserted for the same (account, hash).
        self::assertSame($manualEntry, $ignoredFingerprint->getBookingEntry());
    }

    public function testALinkedLineOnlyRecordsItsFingerprint(): void
    {
        $bankAccount = $this->makeAccount(1200, '1200', 'Bank');
        $expense = $this->makeAccount(6000, '6000', 'Aufwand');
        $booked = new BookingEntry()->setDate(new \DateTimeImmutable('2026-04-20'));
        // Ignored in an earlier import, as a workaround for the missing link.
        $fingerprint = new BankImportFingerprint($bankAccount, str_repeat('a', 64));

        $result = $this->commitLinkedLine($bankAccount, $expense, [77 => $booked], [$this->paymentRow(77, '50.00')], $fingerprint);

        self::assertSame(1, $result['linked']);
        self::assertSame(0, $result['committed']);
        self::assertSame($booked, $fingerprint->getBookingEntry(), 'the next import recognises the line as booked');
        self::assertSame('2026-04-20', $booked->getDate()->format('Y-m-d'), 'the entry itself stays as it is');
        self::assertNull($booked->getSplitGroupUuid());
    }

    public function testEntriesConfirmedAsOnePaymentBecomeASplitGroup(): void
    {
        $bankAccount = $this->makeAccount(1200, '1200', 'Bank');
        $expense = $this->makeAccount(6000, '6000', 'Aufwand');
        $rows = [$this->paymentRow(77, '30.00'), $this->paymentRow(78, '20.00')];
        $fingerprint = new BankImportFingerprint($bankAccount, str_repeat('a', 64));

        $entries = [77 => new BookingEntry()->setInvoiceNumber('BON-1'), 78 => new BookingEntry()->setInvoiceNumber('BON-1')];
        $result = $this->commitLinkedLine($bankAccount, $expense, $entries, $rows, $fingerprint);

        self::assertSame(1, $result['linked']);
        self::assertSame($entries[77], $fingerprint->getBookingEntry());
        self::assertNotNull($entries[77]->getSplitGroupUuid());
        self::assertSame($entries[77]->getSplitGroupUuid(), $entries[78]->getSplitGroupUuid());

        // Entries of an invoice are known to belong together already.
        $entries = [77 => new BookingEntry()->setInvoiceId(42), 78 => new BookingEntry()->setInvoiceId(42)];
        $this->commitLinkedLine($bankAccount, $expense, $entries, $rows, $fingerprint);
        self::assertNull($entries[77]->getSplitGroupUuid());
    }

    public function testALineWhoseLinkedEntryIsGoneIsLeftForTheNextImport(): void
    {
        $bankAccount = $this->makeAccount(1200, '1200', 'Bank');
        $expense = $this->makeAccount(6000, '6000', 'Aufwand');
        $fingerprint = new BankImportFingerprint($bankAccount, str_repeat('a', 64));

        $result = $this->commitLinkedLine($bankAccount, $expense, [77 => new BookingEntry()], [], $fingerprint);

        self::assertSame(0, $result['linked']);
        self::assertSame(1, $result['linkConflicts']);
        self::assertNull($fingerprint->getBookingEntry());
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentRow(int $id, string $amount): array
    {
        return ['id' => $id, 'debitAccountId' => 6000, 'creditAccountId' => 1200, 'amount' => $amount, 'imported' => false];
    }

    /**
     * @param array<int, BookingEntry>   $booked by id
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, int>
     */
    private function commitLinkedLine(AccountingAccount $bankAccount, AccountingAccount $expense, array $booked, array $rows, BankImportFingerprint $fingerprint): array
    {
        $entryRepo = $this->createStub(BookingEntryRepository::class);
        $entryRepo->method('findBankPaymentRowsByIds')->willReturn($rows);
        $entryRepo->method('findBy')->willReturn(array_values($booked));

        $journal = $this->createMock(BookingJournalService::class);
        $journal->expects(self::never())->method('createEntryFromStatement');
        $journal->expects(self::never())->method('updateEntryDate');

        // A rule had filled the accounts before the user linked the line; they must not be booked.
        return $this->createCommitter(
            journal: $journal,
            entryRepo: $entryRepo,
            invoiceRepo: $this->invoiceRepo(null),
            accountRepo: $this->accountRepo([$bankAccount, $expense]),
            fingerprintRepo: $this->fingerprintRepo($fingerprint),
        )->commit($this->createState([
            'amount' => '-50.00',
            'status' => ImportState::LINE_STATUS_READY,
            'linkedEntryIds' => array_keys($booked),
            'userDebitAccountId' => 6000,
            'userCreditAccountId' => 1200,
        ]), $bankAccount);
    }

    public function testLineWithAppliedProposalThatIsNoLongerOpenIsSkippedNotBooked(): void
    {
        $bankAccount = $this->makeAccount(1200, '1200', 'Bank');
        $expense = $this->makeAccount(6000, '6000', 'Aufwand');
        $state = $this->createState([
            'amount' => '-50.00',
            'valueDate' => '2026-04-25',
            'status' => ImportState::LINE_STATUS_READY,
            'appliedProposalId' => 7,
            'userDebitAccountId' => 6000,
            'userCreditAccountId' => 1200,
        ]);

        // The receipt was booked or discarded between preview and commit.
        $receiptProposals = $this->createMock(ReceiptProposalService::class);
        $receiptProposals->expects(self::once())->method('lockOpenForImport')->with(7)->willReturn(false);
        $receiptProposals->expects(self::never())->method('markBookedFromImport');

        $journal = $this->createMock(BookingJournalService::class);
        $journal->expects(self::never())->method('createEntryFromStatement');
        $journal->expects(self::never())->method('recalculateDocumentNumbersForYears');

        $committer = $this->createCommitter(
            journal: $journal,
            entryRepo: $this->entryRepo([]),
            invoiceRepo: $this->invoiceRepo(null),
            accountRepo: $this->accountRepo([$bankAccount, $expense]),
            receiptProposals: $receiptProposals,
        );

        $result = $committer->commit($state, $bankAccount);

        self::assertSame(0, $result['committed']);
        self::assertSame(1, $result['proposalConflicts']);
    }

    public function testLineWithAppliedProposalStillOpenIsBookedAndMarked(): void
    {
        $bankAccount = $this->makeAccount(1200, '1200', 'Bank');
        $expense = $this->makeAccount(6000, '6000', 'Aufwand');
        $entry = new BookingEntry();
        $state = $this->createState([
            'amount' => '-50.00',
            'valueDate' => '2026-04-25',
            'status' => ImportState::LINE_STATUS_READY,
            'appliedProposalId' => 7,
            'userDebitAccountId' => 6000,
            'userCreditAccountId' => 1200,
        ]);

        $receiptProposals = $this->createMock(ReceiptProposalService::class);
        $receiptProposals->expects(self::once())->method('lockOpenForImport')->with(7)->willReturn(true);
        $receiptProposals->expects(self::once())->method('markBookedFromImport')->with(7, [$entry], null);

        $journal = $this->createMock(BookingJournalService::class);
        $journal->method('recalculateDocumentNumbersForYears');
        $journal->expects(self::once())->method('createEntryFromStatement')->willReturn($entry);

        $committer = $this->createCommitter(
            journal: $journal,
            entryRepo: $this->entryRepo([]),
            invoiceRepo: $this->invoiceRepo(null),
            accountRepo: $this->accountRepo([$bankAccount, $expense]),
            receiptProposals: $receiptProposals,
        );

        $result = $committer->commit($state, $bankAccount);

        self::assertSame(1, $result['committed']);
        self::assertSame(0, $result['proposalConflicts']);
    }

    /**
     * @param list<BookingEntry> $existing
     */
    private function entryRepo(array $existing): BookingEntryRepository
    {
        $repo = $this->createMock(BookingEntryRepository::class);
        $repo->method('findBy')->willReturn($existing);

        return $repo;
    }

    private function invoiceRepo(?Invoice $invoice): InvoiceRepository
    {
        $repo = $this->createMock(InvoiceRepository::class);
        $repo->method('find')->willReturn($invoice);

        return $repo;
    }

    /**
     * @param list<AccountingAccount> $accounts
     */
    private function accountRepo(array $accounts): AccountingAccountRepository
    {
        $repo = $this->createMock(AccountingAccountRepository::class);
        $repo->method('findAll')->willReturn($accounts);

        return $repo;
    }

    private function createCommitter(
        BookingJournalService $journal,
        BookingEntryRepository $entryRepo,
        InvoiceRepository $invoiceRepo,
        AccountingAccountRepository $accountRepo,
        ?TaxRateRepository $taxRateRepo = null,
        ?BankImportFingerprintRepository $fingerprintRepo = null,
        ?ReceiptProposalService $receiptProposals = null,
    ): BankStatementCommitter {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('beginTransaction');
        $em->method('flush');
        $em->expects(self::once())->method('commit');

        return new BankStatementCommitter(
            $em,
            $journal,
            $entryRepo,
            $accountRepo,
            $fingerprintRepo ?? $this->fingerprintRepo(null),
            $invoiceRepo,
            $taxRateRepo ?? $this->taxRateRepo([]),
            // No draft stored: discarding after the commit is a no-op.
            new BankImportDraftStore($em, $this->createStub(BankImportDraftRepository::class), $this->createStub(Security::class)),
            // Unless a test injects one, no line carries an accepted proposal.
            $receiptProposals ?? $this->createStub(ReceiptProposalService::class),
            new BookedPaymentMatcher($entryRepo),
        );
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function createState(array $overrides): ImportState
    {
        $state = new ImportState(
            sessionImportId: '00000000-0000-0000-0000-000000000001',
            bankAccountId: 1200,
            fileFormat: 'csv_generic',
            bankCsvProfileId: 1,
            originalFilename: 'test.csv',
            sourceIban: null,
            periodFrom: null,
            periodTo: null,
            createdAt: new \DateTimeImmutable(),
        );
        $state->lines[] = array_merge([
            'idx' => 0,
            'bookDate' => '2026-04-24',
            'valueDate' => '2026-04-24',
            'amount' => '0.00',
            'counterpartyName' => '',
            'counterpartyIban' => null,
            'purpose' => '',
            'endToEndId' => null,
            'mandateReference' => null,
            'creditorId' => null,
            'fingerprint' => str_repeat('a', 64),
            'status' => ImportState::LINE_STATUS_PENDING,
            'isIgnored' => false,
            'isDuplicate' => false,
            'forceImportDuplicate' => false,
            'userDebitAccountId' => null,
            'userCreditAccountId' => null,
            'userTaxRateId' => null,
            'userRemark' => null,
            'userInvoiceNumber' => null,
            'appliedRuleId' => null,
            'matchedInvoiceId' => null,
            'matchedInvoiceNumber' => null,
            'matchedInvoiceAmountMatches' => false,
            'splits' => [],
        ], $overrides);

        return $state;
    }

    private function makeAccount(int $id, string $number, string $name): AccountingAccount
    {
        $account = new AccountingAccount();
        (new \ReflectionProperty(AccountingAccount::class, 'id'))->setValue($account, $id);
        $account->setAccountNumber($number);
        $account->setName($name);

        return $account;
    }

    private function makeInvoice(int $id, string $number): Invoice
    {
        $invoice = new Invoice();
        (new \ReflectionProperty(Invoice::class, 'id'))->setValue($invoice, $id);
        $invoice->setNumber($number);

        return $invoice;
    }

    private function makeTaxRate(int $id, string $name, string $rate): TaxRate
    {
        $taxRate = new TaxRate();
        (new \ReflectionProperty(TaxRate::class, 'id'))->setValue($taxRate, $id);
        $taxRate->setName($name);
        $taxRate->setRate($rate);

        return $taxRate;
    }

    /**
     * @param list<TaxRate> $taxRates
     */
    private function taxRateRepo(array $taxRates): TaxRateRepository
    {
        $repo = $this->createMock(TaxRateRepository::class);
        $repo->method('findAll')->willReturn($taxRates);

        return $repo;
    }

    private function fingerprintRepo(?BankImportFingerprint $fingerprint): BankImportFingerprintRepository
    {
        $repo = $this->createMock(BankImportFingerprintRepository::class);
        $repo->method('findByHash')->willReturn($fingerprint);

        return $repo;
    }

}
