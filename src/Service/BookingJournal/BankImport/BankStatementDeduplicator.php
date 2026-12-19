<?php

declare(strict_types=1);

namespace App\Service\BookingJournal\BankImport;

use App\Dto\BookingJournal\BankImport\ImportState;
use App\Entity\AccountingAccount;
use App\Repository\BankImportFingerprintRepository;

/**
 * Flags lines seen in a previous import, by what happened to them then:
 *  - a line that was actually booked becomes a hard duplicate (readonly) so it
 *    cannot be posted twice;
 *  - a line that was only ignored carries no double-booking risk, so it is
 *    re-offered as a normal line and merely marked "previously ignored".
 * The two are told apart by the fingerprint's booking entry (null = ignored).
 */
final class BankStatementDeduplicator
{
    public function __construct(
        private readonly BankImportFingerprintRepository $fingerprintRepo,
    ) {
    }

    public function annotate(ImportState $state, AccountingAccount $bankAccount): void
    {
        if ([] === $state->lines) {
            return;
        }

        $hashes = array_map(static fn (array $line): string => (string) $line['fingerprint'], $state->lines);
        $booked = array_flip($this->fingerprintRepo->findBookedHashes($bankAccount, $hashes));
        $ignored = array_flip($this->fingerprintRepo->findIgnoredHashes($bankAccount, $hashes));

        foreach ($state->lines as &$line) {
            $hash = (string) $line['fingerprint'];
            if (isset($booked[$hash])) {
                $line['isDuplicate'] = true;
                $line['status'] = ImportState::LINE_STATUS_DUPLICATE;
            } elseif (isset($ignored[$hash])) {
                // Re-offered as a normal line; only flagged so the user sees
                // they skipped it before. Status stays whatever the matchers set.
                $line['wasIgnoredBefore'] = true;
            }
        }
        unset($line);
    }
}
