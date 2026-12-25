<?php

declare(strict_types=1);

namespace App\Tests\Unit\BookingJournal\BankImport;

use App\Dto\BookingJournal\BankImport\ImportState;
use PHPUnit\Framework\TestCase;

final class ImportStateTest extends TestCase
{
    public function testTwoAssignedAccountSidesMakeTheLineReady(): void
    {
        $line = ['amount' => '-50.00', 'userDebitAccountId' => 10, 'userCreditAccountId' => 5];

        self::assertSame(ImportState::LINE_STATUS_READY, ImportState::deriveLineStatus($line));
    }

    public function testAMissingAccountSideKeepsTheLinePending(): void
    {
        $line = ['amount' => '-50.00', 'userDebitAccountId' => null, 'userCreditAccountId' => 5];

        self::assertSame(ImportState::LINE_STATUS_PENDING, ImportState::deriveLineStatus($line));
    }

    public function testCompleteSplitsMakeTheLineReady(): void
    {
        $line = [
            'amount' => '-117.00',
            'splits' => [
                ['amount' => '-107.00', 'debitAccountId' => 11, 'creditAccountId' => 5],
                ['amount' => '-10.00', 'debitAccountId' => 10, 'creditAccountId' => 5],
            ],
        ];

        self::assertSame(ImportState::LINE_STATUS_READY, ImportState::deriveLineStatus($line));
    }

    public function testAnIncompleteSplitKeepsTheLinePending(): void
    {
        // One of several split positions has no account side - the booking cannot be posted as is,
        // so the whole line stays pending even though other splits are complete.
        $line = [
            'amount' => '-117.00',
            'splits' => [
                ['amount' => '-107.00', 'debitAccountId' => 11, 'creditAccountId' => 5],
                ['amount' => '-10.00', 'debitAccountId' => null, 'creditAccountId' => 5],
            ],
        ];

        self::assertSame(ImportState::LINE_STATUS_PENDING, ImportState::deriveLineStatus($line));
    }

    public function testALineThatMayBeBookedAlreadyWaitsForTheUser(): void
    {
        $line = ['amount' => '-50.00', 'userDebitAccountId' => 10, 'userCreditAccountId' => 5];

        self::assertSame(ImportState::LINE_STATUS_PENDING, ImportState::deriveLineStatus($line + ['matchedEntryIds' => [1]]));
        self::assertSame(ImportState::LINE_STATUS_IGNORED, ImportState::deriveLineStatus($line + ['matchedEntryIds' => [1], 'isIgnored' => true]));
    }

    public function testALinkedLineIsReadyWithoutAccounts(): void
    {
        self::assertSame(ImportState::LINE_STATUS_READY, ImportState::deriveLineStatus(['amount' => '-50.00', 'linkedEntryIds' => [1]]));
    }

    public function testALineWithoutAnAppliedProposalNeverNeedsInput(): void
    {
        $line = ['appliedProposalId' => null, 'userDebitAccountId' => null, 'userCreditAccountId' => null, 'userRemark' => null];

        self::assertFalse(ImportState::appliedProposalNeedsInput($line));
    }

    public function testAnAppliedSinglePositionNeedsInputWhenAnAccountIsMissing(): void
    {
        $line = ['appliedProposalId' => 7, 'userDebitAccountId' => null, 'userCreditAccountId' => 5, 'userRemark' => 'Bauhaus'];

        self::assertTrue(ImportState::appliedProposalNeedsInput($line));
    }

    public function testAnAppliedSinglePositionNeedsInputWhenTheRemarkIsEmpty(): void
    {
        $line = ['appliedProposalId' => 7, 'userDebitAccountId' => 10, 'userCreditAccountId' => 5, 'userRemark' => '  '];

        self::assertTrue(ImportState::appliedProposalNeedsInput($line));
    }

    public function testACompleteAppliedSinglePositionNeedsNoInput(): void
    {
        $line = ['appliedProposalId' => 7, 'userDebitAccountId' => 10, 'userCreditAccountId' => 5, 'userRemark' => 'Bauhaus'];

        self::assertFalse(ImportState::appliedProposalNeedsInput($line));
    }

    public function testAnAppliedMultiPositionNeedsInputWhenOneSplitHasNoAccount(): void
    {
        $line = [
            'appliedProposalId' => 7,
            'splits' => [
                ['debitAccountId' => 11, 'creditAccountId' => 5, 'remark' => 'Bürobedarf'],
                ['debitAccountId' => null, 'creditAccountId' => 5, 'remark' => 'Kleinteile'],
            ],
        ];

        self::assertTrue(ImportState::appliedProposalNeedsInput($line));
    }

    public function testACompleteAppliedMultiPositionNeedsNoInput(): void
    {
        $line = [
            'appliedProposalId' => 7,
            'splits' => [
                ['debitAccountId' => 11, 'creditAccountId' => 5, 'remark' => 'Bürobedarf'],
                ['debitAccountId' => 10, 'creditAccountId' => 5, 'remark' => 'Kleinteile'],
            ],
        ];

        self::assertFalse(ImportState::appliedProposalNeedsInput($line));
    }

    public function testRemarkMissingOnlyForAnAppliedSinglePositionWithEmptyRemark(): void
    {
        $empty = ['appliedProposalId' => 7, 'userDebitAccountId' => 10, 'userCreditAccountId' => 5, 'userRemark' => ' '];
        $filled = ['appliedProposalId' => 7, 'userDebitAccountId' => 10, 'userCreditAccountId' => 5, 'userRemark' => 'Bauhaus'];
        $notApplied = ['appliedProposalId' => null, 'userRemark' => ''];

        self::assertTrue(ImportState::appliedProposalRemarkMissing($empty));
        self::assertFalse(ImportState::appliedProposalRemarkMissing($filled));
        self::assertFalse(ImportState::appliedProposalRemarkMissing($notApplied));
    }

    public function testRemarkMissingIgnoresSplitLinesWhoseRemarkLivesPerSplit(): void
    {
        // A split line's own remark is expected to be empty; its remarks live per split, so the line
        // remark field must not be flagged.
        $line = [
            'appliedProposalId' => 7,
            'userRemark' => '',
            'splits' => [['debitAccountId' => 11, 'creditAccountId' => 5, 'remark' => 'Bürobedarf']],
        ];

        self::assertFalse(ImportState::appliedProposalRemarkMissing($line));
    }

    public function testSplitsIncompleteOnlyWhenASplitStillMissesSomething(): void
    {
        $incomplete = [
            'appliedProposalId' => 7,
            'splits' => [
                ['debitAccountId' => 11, 'creditAccountId' => 5, 'remark' => 'Bürobedarf'],
                ['debitAccountId' => null, 'creditAccountId' => 5, 'remark' => 'Kleinteile'],
            ],
        ];
        $complete = [
            'appliedProposalId' => 7,
            'splits' => [
                ['debitAccountId' => 11, 'creditAccountId' => 5, 'remark' => 'Bürobedarf'],
                ['debitAccountId' => 10, 'creditAccountId' => 5, 'remark' => 'Kleinteile'],
            ],
        ];
        $singlePosition = ['appliedProposalId' => 7, 'userDebitAccountId' => null, 'userCreditAccountId' => 5];

        self::assertTrue(ImportState::appliedProposalSplitsIncomplete($incomplete));
        self::assertFalse(ImportState::appliedProposalSplitsIncomplete($complete));
        self::assertFalse(ImportState::appliedProposalSplitsIncomplete($singlePosition), 'no splits: not a split problem');
    }

    public function testASplitWithBothAccountsButAnEmptyRemarkIsComplete(): void
    {
        // The per-split remark is optional - only the account pair is required to post the split, so an
        // empty remark must not flag the line (the split modal would then show no open spot either).
        $line = [
            'appliedProposalId' => 7,
            'splits' => [
                ['debitAccountId' => 11, 'creditAccountId' => 5, 'remark' => ''],
                ['debitAccountId' => 10, 'creditAccountId' => 5, 'remark' => null],
            ],
        ];

        self::assertFalse(ImportState::appliedProposalSplitsIncomplete($line));
        self::assertFalse(ImportState::appliedProposalNeedsInput($line));
    }
}
