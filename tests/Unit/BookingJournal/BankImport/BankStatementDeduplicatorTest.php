<?php

declare(strict_types=1);

namespace App\Tests\Unit\BookingJournal\BankImport;

use App\Dto\BookingJournal\BankImport\ImportState;
use App\Entity\AccountingAccount;
use App\Repository\BankImportFingerprintRepository;
use App\Service\BookingJournal\BankImport\BankStatementDeduplicator;
use PHPUnit\Framework\TestCase;

final class BankStatementDeduplicatorTest extends TestCase
{
    private const BOOKED_HASH = 'b0000000000000000000000000000000';
    private const IGNORED_HASH = 'i1111111111111111111111111111111';
    private const FRESH_HASH = 'f2222222222222222222222222222222';

    public function testABookedHashBecomesAHardDuplicate(): void
    {
        $state = $this->stateWithHashes([self::BOOKED_HASH]);

        $this->deduplicator([self::BOOKED_HASH], [])->annotate($state, $this->bankAccount());

        self::assertTrue($state->lines[0]['isDuplicate'], 'a line booked before must block as a duplicate');
        self::assertSame(ImportState::LINE_STATUS_DUPLICATE, $state->lines[0]['status']);
        self::assertFalse($state->lines[0]['wasIgnoredBefore'] ?? false);
    }

    public function testAnIgnoredHashIsReOfferedAndOnlyFlagged(): void
    {
        $state = $this->stateWithHashes([self::IGNORED_HASH]);

        $this->deduplicator([], [self::IGNORED_HASH])->annotate($state, $this->bankAccount());

        self::assertFalse($state->lines[0]['isDuplicate'], 'an only-ignored line carries no double-booking risk');
        self::assertTrue($state->lines[0]['wasIgnoredBefore']);
        // Status stays whatever the matchers set — the line is bookable again.
        self::assertSame(ImportState::LINE_STATUS_PENDING, $state->lines[0]['status']);
    }

    public function testAnUnknownHashIsLeftUntouched(): void
    {
        $state = $this->stateWithHashes([self::FRESH_HASH]);

        $this->deduplicator([], [])->annotate($state, $this->bankAccount());

        self::assertFalse($state->lines[0]['isDuplicate']);
        self::assertFalse($state->lines[0]['wasIgnoredBefore'] ?? false);
        self::assertSame(ImportState::LINE_STATUS_PENDING, $state->lines[0]['status']);
    }

    public function testTellsBookedAndIgnoredApartInOneRun(): void
    {
        $state = $this->stateWithHashes([self::BOOKED_HASH, self::IGNORED_HASH, self::FRESH_HASH]);

        $this->deduplicator([self::BOOKED_HASH], [self::IGNORED_HASH])->annotate($state, $this->bankAccount());

        self::assertTrue($state->lines[0]['isDuplicate']);
        self::assertTrue($state->lines[1]['wasIgnoredBefore']);
        self::assertFalse($state->lines[1]['isDuplicate']);
        self::assertFalse($state->lines[2]['isDuplicate']);
        self::assertFalse($state->lines[2]['wasIgnoredBefore'] ?? false);
    }

    /**
     * @param list<string> $bookedHashes
     * @param list<string> $ignoredHashes
     */
    private function deduplicator(array $bookedHashes, array $ignoredHashes): BankStatementDeduplicator
    {
        $repo = $this->createStub(BankImportFingerprintRepository::class);
        $repo->method('findBookedHashes')->willReturn($bookedHashes);
        $repo->method('findIgnoredHashes')->willReturn($ignoredHashes);

        return new BankStatementDeduplicator($repo);
    }

    /**
     * @param list<string> $hashes
     */
    private function stateWithHashes(array $hashes): ImportState
    {
        $lines = [];
        foreach (array_values($hashes) as $idx => $hash) {
            $lines[] = [
                'idx' => $idx,
                'fingerprint' => $hash,
                'status' => ImportState::LINE_STATUS_PENDING,
                'isDuplicate' => false,
                'wasIgnoredBefore' => false,
            ];
        }

        return new ImportState('sid', 5, 'camt', null, 'f.xml', null, null, null, new \DateTimeImmutable(), $lines, []);
    }

    private function bankAccount(): AccountingAccount
    {
        $account = $this->createStub(AccountingAccount::class);
        $account->method('getId')->willReturn(5);

        return $account;
    }
}
