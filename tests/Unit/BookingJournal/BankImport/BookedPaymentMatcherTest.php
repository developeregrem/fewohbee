<?php

declare(strict_types=1);

namespace App\Tests\Unit\BookingJournal\BankImport;

use App\Dto\BookingJournal\BankImport\ImportState;
use App\Entity\AccountingAccount;
use App\Entity\BookingEntry;
use App\Repository\BookingEntryRepository;
use App\Service\BookingJournal\BankImport\BookedPaymentMatcher;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-import-type PaymentRow from BookedPaymentMatcher
 */
final class BookedPaymentMatcherTest extends TestCase
{
    private const BANK_ID = 5;
    private const EXPENSE_ID = 10;
    private const OTHER_BANK_ID = 6;

    public function testAPaymentBookedByHandIsOfferedAndHoldsTheLineBack(): void
    {
        // A rule has filled the line already; without the question it would be booked a second time.
        $state = $this->state([['amount' => '-59.90', 'userDebitAccountId' => self::EXPENSE_ID, 'userCreditAccountId' => self::BANK_ID, 'status' => ImportState::LINE_STATUS_READY]]);

        $this->annotate($state, [$this->outgoing(1, '59.90', '2026-12-03')]);

        self::assertSame([1], $state->lines[0]['matchedEntryIds']);
        self::assertSame(ImportState::LINE_STATUS_PENDING, $state->lines[0]['status']);
    }

    public function testAmountDirectionAndDateHaveToFit(): void
    {
        $rows = [
            $this->outgoing(1, '59.91', '2026-12-05'),
            $this->incoming(2, '59.90', '2026-12-05'),
            $this->outgoing(3, '59.90', '2026-11-20'),
            $this->outgoing(4, '59.90', '2026-12-20'),
        ];
        $state = $this->state([['amount' => '-59.90', 'valueDate' => '2026-12-05']]);

        $this->annotate($state, $rows);

        self::assertSame([], $state->lines[0]['matchedEntryIds']);
    }

    public function testTheDocumentNumberBridgesALongTermOfPayment(): void
    {
        $rows = [$this->outgoing(1, '59.90', '2026-11-06', ['invoiceNumber' => 'RE-4711'])];
        $withNumber = $this->state([['amount' => '-59.90', 'valueDate' => '2026-12-05', 'purpose' => 'Rechnung RE 4711']]);
        $without = $this->state([['amount' => '-59.90', 'valueDate' => '2026-12-05', 'purpose' => 'Rechnung RE 47110']]);

        $this->annotate($withNumber, $rows);
        $this->annotate($without, $rows);

        self::assertSame([1], $withNumber->lines[0]['matchedEntryIds']);
        self::assertSame([], $without->lines[0]['matchedEntryIds'], 'a longer number is a different document');
    }

    public function testAPaymentThatCameFromAnImportIsNotOffered(): void
    {
        $state = $this->state([['amount' => '-59.90']]);

        $this->annotate($state, [$this->outgoing(1, '59.90', '2026-12-05', ['imported' => true])]);

        self::assertSame([], $state->lines[0]['matchedEntryIds']);
    }

    public function testEntriesOfOnePaymentAreComparedByTheirSum(): void
    {
        $split = ['splitGroupUuid' => 'uuid-1'];
        $invoice = ['invoiceId' => 42, 'invoiceNumber' => 'RE-42'];
        $receipt = ['invoiceNumber' => 'BON-9'];
        $rows = [
            $this->outgoing(1, '40.00', '2026-12-05', $split),
            $this->outgoing(2, '10.00', '2026-12-05', $split),
            // One entry per VAT rate, booked by an automation when the invoice was paid.
            $this->incoming(3, '180.00', '2026-12-05', $invoice),
            $this->incoming(4, '32.30', '2026-12-05', $invoice),
            $this->outgoing(5, '7.00', '2026-12-05', $receipt),
            $this->outgoing(6, '3.00', '2026-12-05', $receipt),
            // Same day and account, but nothing says that they belong together.
            $this->outgoing(7, '15.00', '2026-12-05'),
            $this->outgoing(8, '5.00', '2026-12-05'),
        ];
        $state = $this->state([['amount' => '-50.00'], ['amount' => '212.30'], ['amount' => '-10.00'], ['amount' => '-20.00']]);

        $this->annotate($state, $rows);

        self::assertSame([[1, 2], [3, 4], [5, 6], []], array_column($state->lines, 'matchedEntryIds'));
    }

    public function testOneDocumentNumberOnOneDayCanBeTwoPayments(): void
    {
        $number = ['invoiceNumber' => '2026-001'];
        $rows = [
            $this->outgoing(1, '41.98', '2026-12-05', $number),
            $this->outgoing(2, '5.39', '2026-12-05', $number),
        ];

        // Two suppliers that happen to use the same number ...
        $state = $this->state([['amount' => '-41.98'], ['amount' => '-5.39']]);
        $this->annotate($state, $rows);
        self::assertSame([[1], [2]], array_column($state->lines, 'matchedEntryIds'));

        // ... of which one was imported already, ...
        $state = $this->state([['amount' => '-41.98'], ['amount' => '-5.39']]);
        $this->annotate($state, [['imported' => true] + $rows[0], $rows[1]]);
        self::assertSame([[], [2]], array_column($state->lines, 'matchedEntryIds'));

        // ... or one receipt with two VAT rates. An entry is never offered twice: the line that names
        // the number gets both, and nothing is left for the other one.
        $state = $this->state([['amount' => '-5.39'], ['amount' => '-47.37', 'purpose' => 'Rechnung 2026-001']]);
        $this->annotate($state, $rows);
        self::assertSame([[], [1, 2]], array_column($state->lines, 'matchedEntryIds'));

        // The same holds once the user has confirmed it.
        BookedPaymentMatcher::link($state->lines[1]);
        $this->annotate($state, $rows);
        self::assertSame([[], [1, 2]], array_column($state->lines, 'linkedEntryIds'));
        self::assertSame([[], []], array_column($state->lines, 'matchedEntryIds'));
    }

    public function testTheRecheckBeforeTheCommitReportsOnlyLinesAboutToBeBooked(): void
    {
        $filled = ['amount' => '-59.90', 'userDebitAccountId' => self::EXPENSE_ID, 'userCreditAccountId' => self::BANK_ID, 'status' => ImportState::LINE_STATUS_READY];
        $rows = [$this->outgoing(1, '59.90', '2026-12-05')];

        $state = $this->state([$filled]);
        self::assertFalse($this->recheck($state, []), 'nothing was booked meanwhile');
        self::assertTrue($this->recheck($state, $rows), 'the payment was booked meanwhile');
        self::assertSame([1], $state->lines[0]['matchedEntryIds']);

        // The question is on the page now: the line is not booked, so the other lines may be.
        self::assertFalse($this->recheck($state, $rows));

        BookedPaymentMatcher::link($state->lines[0]);
        self::assertFalse($this->recheck($state, $rows));
        self::assertTrue($this->recheck($state, []), 'the linked entry was deleted: the line would be booked after all');

        // A line that is not going to be booked does not hold up the others.
        $state = $this->state([['amount' => '-59.90', 'status' => ImportState::LINE_STATUS_PENDING]]);
        self::assertFalse($this->recheck($state, $rows));

        // A question that is gone lets a filled line be booked, which the user has not seen yet.
        $state = $this->state([$filled]);
        $this->annotate($state, $rows);
        self::assertSame(ImportState::LINE_STATUS_PENDING, $state->lines[0]['status']);
        self::assertTrue($this->recheck($state, []), 'the entry in question was deleted');
        self::assertSame(ImportState::LINE_STATUS_READY, $state->lines[0]['status']);
        self::assertFalse($this->recheck($state, []));
    }

    public function testNothingOfAPaymentIsOfferedWhenOneOfItsEntriesCameFromAnImport(): void
    {
        // The fingerprint of an import points to the first entry of a split only.
        $rows = [
            $this->outgoing(1, '40.00', '2026-12-05', ['splitGroupUuid' => 'uuid-1', 'imported' => true]),
            $this->outgoing(2, '10.00', '2026-12-05', ['splitGroupUuid' => 'uuid-1']),
        ];
        $state = $this->state([['amount' => '-10.00'], ['amount' => '-50.00']]);

        $this->annotate($state, $rows);

        self::assertSame([[], []], array_column($state->lines, 'matchedEntryIds'));
    }

    public function testATransferBookedByTheOtherAccountsImportIsOffered(): void
    {
        $row = ['debitAccountId' => self::BANK_ID, 'creditAccountId' => self::OTHER_BANK_ID] + $this->incoming(1, '500.00', '2026-12-04');
        $state = $this->state([['amount' => '500.00']]);

        $this->annotate($state, [$row]);

        self::assertSame([1], $state->lines[0]['matchedEntryIds']);
    }

    public function testEachPaymentGoesToTheLineItFitsBest(): void
    {
        $rows = [
            $this->incoming(1, '85.00', '2026-12-05', ['remark' => 'Anzahlung Schneider']),
            $this->incoming(2, '85.00', '2026-12-04'),
        ];
        $state = $this->state([
            ['amount' => '85.00', 'valueDate' => '2026-12-05', 'counterpartyName' => 'Jana Vogel'],
            ['amount' => '85.00', 'valueDate' => '2026-12-08', 'counterpartyName' => 'Peter Schneider'],
            ['amount' => '85.00', 'valueDate' => '2026-12-09', 'counterpartyName' => 'Olga Weiss'],
        ]);

        $this->annotate($state, $rows);

        self::assertSame([[2], [1], []], array_column($state->lines, 'matchedEntryIds'));
    }

    public function testAnIgnoredLineKeepsItsPaymentFromAnotherLineAndStaysIgnored(): void
    {
        $rows = [$this->incoming(1, '85.00', '2026-12-05')];
        $state = $this->state([
            ['amount' => '85.00', 'valueDate' => '2026-12-05', 'isIgnored' => true, 'status' => ImportState::LINE_STATUS_IGNORED],
            ['amount' => '85.00', 'valueDate' => '2026-12-07'],
        ]);

        $this->annotate($state, $rows);

        self::assertSame([1], $state->lines[0]['matchedEntryIds']);
        self::assertSame(ImportState::LINE_STATUS_IGNORED, $state->lines[0]['status']);
        self::assertSame([], $state->lines[1]['matchedEntryIds']);
    }

    public function testDuplicatesAreLeftAlone(): void
    {
        $state = $this->state([
            ['amount' => '-59.90', 'isDuplicate' => true],
            ['amount' => '-59.90', 'isDuplicate' => true, 'forceImportDuplicate' => true],
        ]);

        $this->annotate($state, [$this->outgoing(1, '59.90', '2026-12-05')]);

        self::assertSame([[], []], array_column($state->lines, 'matchedEntryIds'));
    }

    public function testNoQuestionWhenTheCommitRedatesTheInvoiceEntries(): void
    {
        $rows = [$this->incoming(1, '212.30', '2026-12-05', ['invoiceId' => 42, 'invoiceNumber' => 'RE-42'])];
        $state = $this->state([
            $this->invoiceLine(),
            // Same amount without a reference: the entry already belongs to the line above.
            ['amount' => '212.30', 'valueDate' => '2026-12-05'],
        ]);

        $this->annotate($state, $rows, bookedInvoiceIds: [42]);

        self::assertSame([[], []], array_column($state->lines, 'matchedEntryIds'));
    }

    public function testAnInvoicePaymentBookedByHandIsOfferedUnlessTheEntryNamesAnotherDocument(): void
    {
        $unnumbered = $this->state([$this->invoiceLine()]);
        $otherDocument = $this->state([$this->invoiceLine()]);

        $this->annotate($unnumbered, [$this->incoming(1, '212.30', '2026-12-05')]);
        $this->annotate($otherDocument, [$this->incoming(1, '212.30', '2026-12-05', ['invoiceNumber' => 'RE-41'])]);

        self::assertSame([1], $unnumbered->lines[0]['matchedEntryIds']);
        self::assertSame([], $otherDocument->lines[0]['matchedEntryIds']);
    }

    public function testADismissedPaymentIsNotOfferedAgainButTheNextOneIs(): void
    {
        $rows = [$this->outgoing(1, '59.90', '2026-12-05'), $this->outgoing(2, '59.90', '2026-12-02')];
        $state = $this->state([['amount' => '-59.90', 'userDebitAccountId' => self::EXPENSE_ID, 'userCreditAccountId' => self::BANK_ID]]);
        $this->annotate($state, $rows);

        BookedPaymentMatcher::dismiss($state->lines[0]);
        self::assertSame(ImportState::LINE_STATUS_READY, $state->lines[0]['status'], 'what a rule filled in applies again');
        $this->annotate($state, $rows);

        self::assertSame([2], $state->lines[0]['matchedEntryIds']);
        self::assertSame([1], $state->lines[0]['dismissedEntryIds']);
    }

    public function testALinkedLineIsReadyAndGetsItsValuesBackWhenUnlinked(): void
    {
        $rows = [$this->outgoing(1, '59.90', '2026-12-05')];
        $state = $this->state([['amount' => '-59.90', 'isIgnored' => true, 'userRemark' => 'Strom']]);
        $this->annotate($state, $rows);

        BookedPaymentMatcher::link($state->lines[0]);
        $this->annotate($state, $rows);

        self::assertSame([1], $state->lines[0]['linkedEntryIds']);
        self::assertSame([], $state->lines[0]['matchedEntryIds']);
        self::assertFalse($state->lines[0]['isIgnored']);
        self::assertSame(ImportState::LINE_STATUS_READY, $state->lines[0]['status']);

        BookedPaymentMatcher::unlink($state->lines[0]);
        self::assertSame('Strom', $state->lines[0]['userRemark']);
        self::assertSame(ImportState::LINE_STATUS_PENDING, $state->lines[0]['status']);
    }

    public function testALinkIsDroppedWhenItsEntryNoLongerFits(): void
    {
        $state = $this->state([['amount' => '-59.90', 'linkedEntryIds' => [1], 'status' => ImportState::LINE_STATUS_READY]]);

        $this->annotate($state, [$this->outgoing(1, '69.90', '2026-12-05')]);

        self::assertSame([], $state->lines[0]['linkedEntryIds']);
        self::assertSame(ImportState::LINE_STATUS_PENDING, $state->lines[0]['status']);
    }

    public function testFindLinkedEntriesRefusesAnEntryThatIsGoneChangedOrImportedMeanwhile(): void
    {
        $entry = new BookingEntry();
        $line = ['amount' => '-59.90', 'linkedEntryIds' => [1]];

        self::assertSame([$entry], $this->findLinkedEntries($line, [$this->outgoing(1, '59.90', '2026-12-05')], $entry));
        self::assertSame([], $this->findLinkedEntries($line, [], $entry));
        self::assertSame([], $this->findLinkedEntries($line, [$this->outgoing(1, '58.90', '2026-12-05')], $entry));
        self::assertSame([], $this->findLinkedEntries($line, [$this->outgoing(1, '59.90', '2026-12-05', ['imported' => true])], $entry));
    }

    /**
     * @param array<string, mixed> $line
     * @param list<PaymentRow>     $rows
     *
     * @return list<BookingEntry>
     */
    private function findLinkedEntries(array $line, array $rows, BookingEntry $entry): array
    {
        $repo = $this->createStub(BookingEntryRepository::class);
        $repo->method('findBankPaymentRowsByIds')->willReturn($rows);
        $repo->method('findBy')->willReturn([$entry]);

        return new BookedPaymentMatcher($repo)->findLinkedEntries($line, $this->bankAccount());
    }

    /**
     * @param list<PaymentRow> $rows
     * @param list<int>        $bookedInvoiceIds
     */
    private function annotate(ImportState $state, array $rows, array $bookedInvoiceIds = []): void
    {
        $repo = $this->createStub(BookingEntryRepository::class);
        $repo->method('findBankPaymentRows')->willReturn($rows);
        $repo->method('findBookedInvoiceIds')->willReturn($bookedInvoiceIds);

        new BookedPaymentMatcher($repo)->annotate($state, $this->bankAccount());
    }

    /**
     * @param list<PaymentRow> $rows
     */
    private function recheck(ImportState $state, array $rows): bool
    {
        $repo = $this->createStub(BookingEntryRepository::class);
        $repo->method('findBankPaymentRows')->willReturn($rows);
        $repo->method('findBookedInvoiceIds')->willReturn([]);

        return new BookedPaymentMatcher($repo)->recheckBeforeCommit($state, $this->bankAccount());
    }

    private function bankAccount(): AccountingAccount
    {
        $account = new AccountingAccount();
        new \ReflectionProperty(AccountingAccount::class, 'id')->setValue($account, self::BANK_ID);

        return $account;
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return PaymentRow
     */
    private function outgoing(int $id, string $amount, string $date, array $overrides = []): array
    {
        return $this->row($id, $amount, $date, ['debitAccountId' => self::EXPENSE_ID, 'creditAccountId' => self::BANK_ID] + $overrides);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return PaymentRow
     */
    private function incoming(int $id, string $amount, string $date, array $overrides = []): array
    {
        return $this->row($id, $amount, $date, ['debitAccountId' => self::BANK_ID, 'creditAccountId' => self::EXPENSE_ID] + $overrides);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return PaymentRow
     */
    private function row(int $id, string $amount, string $date, array $overrides): array
    {
        return array_merge([
            'id' => $id,
            'date' => new \DateTimeImmutable($date),
            'amount' => $amount,
            'debitAccountId' => null,
            'creditAccountId' => null,
            'invoiceNumber' => null,
            'invoiceId' => null,
            'remark' => null,
            'splitGroupUuid' => null,
            'imported' => false,
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceLine(): array
    {
        return [
            'amount' => '212.30',
            'matchedInvoiceId' => 42,
            'matchedInvoiceNumber' => 'RE-42',
            'matchedInvoiceAmountMatches' => true,
            'userDebitAccountId' => self::BANK_ID,
        ];
    }

    /**
     * @param list<array<string, mixed>> $lines
     */
    private function state(array $lines): ImportState
    {
        $state = new ImportState('id', self::BANK_ID, 'csv_generic', null, 'test.csv', null, null, null, new \DateTimeImmutable());
        foreach ($lines as $idx => $line) {
            $state->lines[] = array_merge([
                'idx' => $idx,
                'bookDate' => '2026-12-05',
                'valueDate' => '2026-12-05',
                'counterpartyName' => '',
                'purpose' => '',
                'status' => ImportState::LINE_STATUS_PENDING,
                'matchedEntryIds' => [],
                'linkedEntryIds' => [],
                'dismissedEntryIds' => [],
            ], $line);
        }

        return $state;
    }
}
