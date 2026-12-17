<?php

declare(strict_types=1);

namespace App\Tests\Unit\BookingJournal\BankImport;

use App\Dto\BookingJournal\BankImport\ImportState;
use App\Entity\AccountingAccount;
use App\Entity\ReceiptProposal;
use App\Entity\TaxRate;
use App\Repository\AccountingAccountRepository;
use App\Repository\ReceiptProposalRepository;
use App\Repository\TaxRateRepository;
use App\Service\BookingJournal\BankImport\ReceiptProposalMatcher;
use PHPUnit\Framework\TestCase;

final class ReceiptProposalMatcherTest extends TestCase
{
    private const BANK_ID = 5;
    private const EXPENSE_ID = 10;
    private const EXPENSE_7_ID = 11;
    private const REVENUE_ID = 12;
    private const TAX_19_ID = 2;
    private const TAX_7_ID = 3;

    public function testAnnotatesAMatchingBankProposalOntoAnOutgoingLine(): void
    {
        $proposal = $this->proposal(77, '303.92', ReceiptProposal::PAYMENT_BANK, '2026-12-01', [
            $this->part('303.92', '19', '4930'),
        ]);
        $state = $this->stateWithLine(['amount' => '-303.92', 'valueDate' => '2026-12-03']);

        $this->matcher([$proposal])->annotate($state, $this->bankAccount());

        self::assertSame(77, $state->lines[0]['matchedProposalId']);
        self::assertSame('Bauhaus', $state->lines[0]['matchedProposalSupplier']);
        self::assertSame(1, $state->lines[0]['matchedProposalLineCount']);
    }

    public function testDoesNotMatchACashProposal(): void
    {
        $proposal = $this->proposal(77, '303.92', ReceiptProposal::PAYMENT_CASH, '2026-12-01', [
            $this->part('303.92', '19', '4930'),
        ]);
        $state = $this->stateWithLine(['amount' => '-303.92', 'valueDate' => '2026-12-03']);

        $this->matcher([$proposal])->annotate($state, $this->bankAccount());

        self::assertNull($state->lines[0]['matchedProposalId']);
    }

    public function testDoesNotMatchOnDifferentAmountOrFarDate(): void
    {
        $wrongAmount = $this->proposal(1, '99.00', ReceiptProposal::PAYMENT_BANK, '2026-12-01', [$this->part('99.00', '19', '4930')]);
        $tooFar = $this->proposal(2, '303.92', ReceiptProposal::PAYMENT_BANK, '2026-06-01', [$this->part('303.92', '19', '4930')]);
        $state = $this->stateWithLine(['amount' => '-303.92', 'valueDate' => '2026-12-03']);

        $this->matcher([$wrongAmount, $tooFar])->annotate($state, $this->bankAccount());

        self::assertNull($state->lines[0]['matchedProposalId']);
    }

    public function testDoesNotMatchAnExpenseProposalToAnIncomingLine(): void
    {
        $proposal = $this->proposal(77, '303.92', ReceiptProposal::PAYMENT_BANK, '2026-12-01', [
            $this->part('303.92', '19', '4930'),
        ]);
        $state = $this->stateWithLine(['amount' => '303.92', 'valueDate' => '2026-12-03']);

        $this->matcher([$proposal])->annotate($state, $this->bankAccount());

        self::assertNull($state->lines[0]['matchedProposalId'], 'an expense does not belong to money coming in');
    }

    public function testMatchesARevenueProposalToAnIncomingLine(): void
    {
        $proposal = $this->proposal(77, '303.92', ReceiptProposal::PAYMENT_BANK, '2026-12-01', [
            $this->part('303.92', '19', '8400'),
        ]);
        $state = $this->stateWithLine(['amount' => '303.92', 'valueDate' => '2026-12-03']);

        $this->matcher([$proposal])->annotate($state, $this->bankAccount());

        self::assertSame(77, $state->lines[0]['matchedProposalId'], 'a refund/credit comes in as an incoming payment');
    }

    public function testPrefersTheProposalWhoseReceiptNumberAppearsInThePurpose(): void
    {
        $withNumber = $this->proposal(1, '303.92', ReceiptProposal::PAYMENT_BANK, '2026-12-01', [$this->part('303.92', '19', '4930')], 'RE-2026-5');
        $plain = $this->proposal(2, '303.92', ReceiptProposal::PAYMENT_BANK, '2026-12-02', [$this->part('303.92', '19', '4930')]);
        $state = $this->stateWithLine([
            'amount' => '-303.92',
            'valueDate' => '2026-12-03',
            'purpose' => 'Rechnung RE 2026 5 Zahlung',
        ]);

        $this->matcher([$plain, $withNumber])->annotate($state, $this->bankAccount());

        self::assertSame(1, $state->lines[0]['matchedProposalId'], 'the receipt number in the purpose outranks the nearer date');
    }

    public function testAutoAssignsWhenTheReceiptNumberIsInThePurpose(): void
    {
        $proposal = $this->proposal(77, '303.92', ReceiptProposal::PAYMENT_BANK, '2026-12-01', [$this->part('303.92', '19', '4930')], 'RE-2026-5');
        $state = $this->stateWithLine([
            'amount' => '-303.92',
            'valueDate' => '2026-12-03',
            'purpose' => 'Ueberweisung RE-2026-5',
        ]);

        $matcher = $this->matcher([$proposal]);
        $matcher->annotate($state, $this->bankAccount());
        $matcher->autoAssignUnambiguous($state, $this->bankAccount());

        self::assertSame(77, $state->lines[0]['appliedProposalId']);
        self::assertTrue($state->lines[0]['appliedProposalAuto'], 'an auto-assigned line is flagged so the preview can mark it');
        self::assertSame(self::EXPENSE_ID, $state->lines[0]['userDebitAccountId']);
    }

    public function testAutoAssignsASoleCandidateWhenTheSupplierMatches(): void
    {
        $proposal = $this->proposal(77, '303.92', ReceiptProposal::PAYMENT_BANK, '2026-12-01', [$this->part('303.92', '19', '4930')]);
        $state = $this->stateWithLine([
            'amount' => '-303.92',
            'valueDate' => '2026-12-03',
            'counterpartyName' => 'Bauhaus GmbH',
        ]);

        $matcher = $this->matcher([$proposal]);
        $matcher->annotate($state, $this->bankAccount());
        $matcher->autoAssignUnambiguous($state, $this->bankAccount());

        self::assertSame(77, $state->lines[0]['appliedProposalId']);
    }

    public function testDoesNotAutoAssignOnAmountAlone(): void
    {
        $proposal = $this->proposal(77, '303.92', ReceiptProposal::PAYMENT_BANK, '2026-12-01', [$this->part('303.92', '19', '4930')]);
        $state = $this->stateWithLine(['amount' => '-303.92', 'valueDate' => '2026-12-03']);

        $matcher = $this->matcher([$proposal]);
        $matcher->annotate($state, $this->bankAccount());
        $matcher->autoAssignUnambiguous($state, $this->bankAccount());

        self::assertSame(77, $state->lines[0]['matchedProposalId'], 'still offered as a hint');
        self::assertNull($state->lines[0]['appliedProposalId'], 'but never booked on a bare amount coincidence');
    }

    public function testDoesNotAutoAssignWhenTwoProposalsShareAmountAndSupplier(): void
    {
        $first = $this->proposal(1, '303.92', ReceiptProposal::PAYMENT_BANK, '2026-12-02', [$this->part('303.92', '19', '4930')]);
        $second = $this->proposal(2, '303.92', ReceiptProposal::PAYMENT_BANK, '2026-12-01', [$this->part('303.92', '19', '4930')]);
        $state = $this->stateWithLine([
            'amount' => '-303.92',
            'valueDate' => '2026-12-03',
            'counterpartyName' => 'Bauhaus GmbH',
        ]);

        $matcher = $this->matcher([$first, $second]);
        $matcher->annotate($state, $this->bankAccount());
        $matcher->autoAssignUnambiguous($state, $this->bankAccount());

        self::assertNotNull($state->lines[0]['matchedProposalId']);
        self::assertNull($state->lines[0]['appliedProposalId'], 'a supplier match is not unique when two receipts share the amount');
    }

    public function testAppliesASinglePositionReceiptToTheLineFields(): void
    {
        $proposal = $this->proposal(77, '303.92', ReceiptProposal::PAYMENT_BANK, '2026-12-01', [
            $this->part('303.92', '19', '4930'),
        ], 'RE-2026-5');
        $line = $this->stateWithLine(['amount' => '-303.92', 'valueDate' => '2026-12-03'])->lines[0];

        $this->matcher([$proposal])->applyToLine($line, $proposal, $this->bankAccount());

        self::assertSame(self::EXPENSE_ID, $line['userDebitAccountId'], 'outgoing: expense is debited');
        self::assertSame(self::BANK_ID, $line['userCreditAccountId'], 'outgoing: bank is credited');
        self::assertSame(self::TAX_19_ID, $line['userTaxRateId']);
        self::assertSame('Bauhaus', $line['userRemark']);
        self::assertSame('RE-2026-5', $line['userInvoiceNumber']);
        self::assertSame([], $line['splits']);
        self::assertSame(77, $line['appliedProposalId']);
        self::assertFalse($line['appliedProposalAuto'], 'a manual apply is not flagged as auto-assigned');
        self::assertSame(ImportState::LINE_STATUS_READY, $line['status']);
    }

    public function testAppliesAMultiPositionReceiptAsSplits(): void
    {
        $proposal = $this->proposal(78, '117.00', ReceiptProposal::PAYMENT_BANK, '2026-12-01', [
            $this->part('107.00', '7', '4200'),
            $this->part('10.00', '19', '4930'),
        ]);
        $line = $this->stateWithLine(['amount' => '-117.00', 'valueDate' => '2026-12-02'])->lines[0];

        $this->matcher([$proposal])->applyToLine($line, $proposal, $this->bankAccount());

        self::assertCount(2, $line['splits']);
        self::assertSame('-107.00', $line['splits'][0]['amount']);
        self::assertSame(self::EXPENSE_7_ID, $line['splits'][0]['debitAccountId']);
        self::assertSame(self::BANK_ID, $line['splits'][0]['creditAccountId']);
        self::assertSame(self::TAX_7_ID, $line['splits'][0]['taxRateId']);
        self::assertSame(self::EXPENSE_ID, $line['splits'][1]['debitAccountId']);
        self::assertSame(78, $line['appliedProposalId']);
        self::assertSame(ImportState::LINE_STATUS_READY, $line['status']);
    }

    public function testLeavesAnUnknownAccountEmptyAndTheLinePending(): void
    {
        $proposal = $this->proposal(79, '50.00', ReceiptProposal::PAYMENT_BANK, '2026-12-01', [
            $this->part('50.00', '19', null),
        ]);
        $line = $this->stateWithLine(['amount' => '-50.00', 'valueDate' => '2026-12-02'])->lines[0];

        $this->matcher([$proposal])->applyToLine($line, $proposal, $this->bankAccount());

        self::assertNull($line['userDebitAccountId'], 'the expense side stays open for the user');
        self::assertSame(self::BANK_ID, $line['userCreditAccountId']);
        self::assertSame(ImportState::LINE_STATUS_PENDING, $line['status']);
    }

    public function testDetachClearsEverythingApplyFilled(): void
    {
        $proposal = $this->proposal(77, '303.92', ReceiptProposal::PAYMENT_BANK, '2026-12-01', [
            $this->part('303.92', '19', '4930'),
        ]);
        $line = $this->stateWithLine(['amount' => '-303.92', 'valueDate' => '2026-12-03'])->lines[0];
        $this->matcher([$proposal])->applyToLine($line, $proposal, $this->bankAccount());

        ReceiptProposalMatcher::detach($line);

        self::assertNull($line['appliedProposalId']);
        self::assertFalse($line['appliedProposalAuto']);
        self::assertNull($line['matchedProposalId']);
        self::assertNull($line['userDebitAccountId']);
        self::assertNull($line['userCreditAccountId']);
        self::assertSame([], $line['splits']);
        self::assertSame(ImportState::LINE_STATUS_PENDING, $line['status']);
    }

    /**
     * @param list<ReceiptProposal> $openProposals
     */
    private function matcher(array $openProposals): ReceiptProposalMatcher
    {
        $proposalRepo = $this->createStub(ReceiptProposalRepository::class);
        $proposalRepo->method('findOpen')->willReturn($openProposals);

        $accountRepo = $this->createStub(AccountingAccountRepository::class);
        $accountRepo->method('findByNumber')->willReturnCallback(fn (string $number): ?AccountingAccount => match ($number) {
            '4930' => $this->account(self::EXPENSE_ID),
            '4200' => $this->account(self::EXPENSE_7_ID),
            '8400' => $this->account(self::REVENUE_ID, AccountingAccount::TYPE_REVENUE),
            default => null,
        });

        $taxRepo = $this->createStub(TaxRateRepository::class);
        $taxRepo->method('findByRate')->willReturnCallback(function (float $rate): ?TaxRate {
            if (19.0 === $rate) {
                return $this->taxRate(self::TAX_19_ID);
            }
            if (7.0 === $rate) {
                return $this->taxRate(self::TAX_7_ID);
            }

            return null;
        });

        return new ReceiptProposalMatcher($proposalRepo, $accountRepo, $taxRepo);
    }

    private function bankAccount(): AccountingAccount
    {
        return $this->account(self::BANK_ID);
    }

    private function account(int $id, string $type = AccountingAccount::TYPE_EXPENSE): AccountingAccount
    {
        $account = $this->createStub(AccountingAccount::class);
        $account->method('getId')->willReturn($id);
        $account->method('getChartPreset')->willReturn(null);
        $account->method('getType')->willReturn($type);

        return $account;
    }

    private function taxRate(int $id): TaxRate
    {
        $taxRate = $this->createStub(TaxRate::class);
        $taxRate->method('getId')->willReturn($id);

        return $taxRate;
    }

    /**
     * @param list<array{text: ?string, amount: string, taxRate: ?string, accountNumber: ?string}> $lines
     */
    private function proposal(int $id, string $total, string $payment, string $date, array $lines, ?string $receiptNumber = null): ReceiptProposal
    {
        $proposal = new ReceiptProposal(
            'Bauhaus',
            new \DateTimeImmutable($date),
            $receiptNumber,
            $total,
            $payment,
            $lines,
            null,
            null,
            null,
        );
        $ref = new \ReflectionProperty(ReceiptProposal::class, 'id');
        $ref->setValue($proposal, $id);

        return $proposal;
    }

    /**
     * @return array{text: ?string, amount: string, taxRate: ?string, accountNumber: ?string}
     */
    private function part(string $amount, ?string $taxRate, ?string $accountNumber): array
    {
        return ['text' => null, 'amount' => $amount, 'taxRate' => $taxRate, 'accountNumber' => $accountNumber];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function stateWithLine(array $overrides): ImportState
    {
        $line = array_merge([
            'idx' => 0,
            'bookDate' => '2026-12-03',
            'valueDate' => '2026-12-03',
            'amount' => '-10.00',
            'isIgnored' => false,
            'isDuplicate' => false,
            'forceImportDuplicate' => false,
            'userDebitAccountId' => null,
            'userCreditAccountId' => null,
            'userTaxRateId' => null,
            'userRemark' => null,
            'userInvoiceNumber' => null,
            'matchedInvoiceId' => null,
            'matchedInvoiceAmountMatches' => false,
            'matchedProposalId' => null,
            'matchedProposalSupplier' => null,
            'matchedProposalLineCount' => 0,
            'appliedProposalId' => null,
            'splits' => [],
            'status' => ImportState::LINE_STATUS_PENDING,
        ], $overrides);

        return new ImportState('sid', self::BANK_ID, 'camt', null, 'f.xml', null, null, null, new \DateTimeImmutable(), [$line], []);
    }
}
