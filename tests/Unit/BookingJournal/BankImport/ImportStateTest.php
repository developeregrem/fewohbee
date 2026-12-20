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
}
