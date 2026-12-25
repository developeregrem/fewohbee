<?php

declare(strict_types=1);

namespace App\Service\BookingJournal\BankImport;

use App\Dto\BookingJournal\BankImport\ImportState;
use App\Entity\AccountingAccount;
use App\Repository\BankImportFingerprintRepository;

/**
 * Flags lines seen in a previous import, by what happened to them then:
 *  - a line that was actually booked, or linked to an existing entry, becomes a
 *    hard duplicate (readonly) so it cannot be posted twice;
 *  - a line that was only ignored comes back already ignored, and marked
 *    "previously ignored": a line is usually ignored because its payment is
 *    already booked (from a receipt, by hand, as an internal transfer), so
 *    re-offering it as live would let a rule book it a second time. It returns
 *    ignored so no matcher touches it and nothing posts without the user
 *    deliberately un-ignoring it.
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
                // Comes back already ignored so no matcher fills or books it; the flag lets the
                // preview show it was skipped before. The user un-ignores it to act on it.
                $line['wasIgnoredBefore'] = true;
                $line['isIgnored'] = true;
                $line['status'] = ImportState::LINE_STATUS_IGNORED;
            }
        }
        unset($line);
    }
}
