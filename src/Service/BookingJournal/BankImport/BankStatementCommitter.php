<?php

declare(strict_types=1);

namespace App\Service\BookingJournal\BankImport;

use App\Dto\BookingJournal\BankImport\ImportState;
use App\Entity\AccountingAccount;
use App\Entity\BankImportFingerprint;
use App\Entity\BankStatementImport;
use App\Entity\BookingEntry;
use App\Entity\User;
use App\Repository\AccountingAccountRepository;
use App\Repository\BankImportFingerprintRepository;
use App\Repository\BookingEntryRepository;
use App\Repository\InvoiceRepository;
use App\Repository\TaxRateRepository;
use App\Service\BookingJournal\BookingJournalService;
use App\Service\BookingJournal\Receipt\ReceiptProposalService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Turns the in-progress {@see ImportState} into actual journal entries.
 *
 * For each non-duplicate, non-ignored line the committer either
 *  (a) creates one or more new {@see BookingEntry}s (one per split, sharing a
 *      splitGroupUuid; or one entry if the line is not split),
 *  (b) re-dates existing entries that were already posted by a workflow when
 *      the matching invoice's status changed, or
 *  (c) books nothing because the user linked the line to the entries that booked
 *      its payment already ({@see BookedPaymentMatcher}).
 *
 * Every committed line — including ignored ones — is recorded as a
 * {@see BankImportFingerprint}. A fingerprint linked to a booking entry marks
 * the line as booked (a re-import blocks it to avoid a double booking); a
 * fingerprint without one marks it as ignored (a re-import only flags it). A
 * line that was only ignored before reuses its fingerprint when booked now; a
 * line whose fingerprint is already booked (e.g. a second still-open preview of
 * the same statement) is skipped as a duplicate at commit unless the user forced
 * it, so it is never booked twice.
 *
 * The whole flow runs in a single DB transaction, which also deletes the
 * draft; a {@see BankStatementImport} audit row remains.
 */
final class BankStatementCommitter
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly BookingJournalService $journal,
        private readonly BookingEntryRepository $entryRepo,
        private readonly AccountingAccountRepository $accountRepo,
        private readonly BankImportFingerprintRepository $fingerprintRepo,
        private readonly InvoiceRepository $invoiceRepo,
        private readonly TaxRateRepository $taxRateRepo,
        private readonly BankImportDraftStore $drafts,
        private readonly ReceiptProposalService $receiptProposals,
        private readonly BookedPaymentMatcher $bookedPayments,
    ) {
    }

    /**
     * @return array{importId: int, committed: int, ignored: int, duplicates: int, redated: int, linked: int, proposalConflicts: int, linkConflicts: int}
     */
    public function commit(ImportState $state, AccountingAccount $bankAccount, ?User $user = null): array
    {
        $accounts = $this->loadAccountsById();
        $taxRates = $this->loadTaxRatesById();
        $this->em->beginTransaction();

        try {
            $audit = new BankStatementImport($bankAccount);
            $audit->setCreatedBy($user);
            $audit->setFileFormat($state->fileFormat);
            $audit->setStatus(BankStatementImport::STATUS_COMMITTED);
            $audit->setCommittedAt(new \DateTimeImmutable());
            $audit->setPeriodFrom($this->parseDate($state->periodFrom));
            $audit->setPeriodTo($this->parseDate($state->periodTo));
            $this->em->persist($audit);

            $committed = 0;
            $ignored = 0;
            $duplicates = 0;
            $redated = 0;
            $linked = 0;
            $proposalConflicts = 0;
            $linkConflicts = 0;
            $statementEntryYears = [];
            /** @var list<array{proposalId: int, entries: list<BookingEntry>}> $proposalConsumptions */
            $proposalConsumptions = [];

            foreach ($state->lines as $line) {
                $isForcedDuplicate = true === ($line['isDuplicate'] ?? false)
                    && true === ($line['forceImportDuplicate'] ?? false);
                if (true === ($line['isDuplicate'] ?? false) && !$isForcedDuplicate) {
                    ++$duplicates;
                    continue;
                }

                // A line the user matched to an AI receipt proposal may only be booked while that
                // proposal is still open. If it was booked or discarded since the preview was
                // prepared, booking the line would duplicate the receipt or act on a withdrawn one,
                // so skip it (no entries, no fingerprint) and report it. The lock is held until
                // this transaction commits, which also blocks a concurrent decision on the proposal.
                // Checked before the fingerprint below so a skipped line leaves no trace.
                $appliedProposalId = $line['appliedProposalId'] ?? null;
                if (null !== $appliedProposalId
                    && ImportState::LINE_STATUS_READY === ($line['status'] ?? '')
                    && true !== ($line['isIgnored'] ?? false)
                    && !$this->receiptProposals->lockOpenForImport((int) $appliedProposalId)) {
                    ++$proposalConflicts;
                    continue;
                }

                // Look up an existing fingerprint for this hash. The unique (account, hash) constraint
                // allows only one, so a re-import upgrades it in place rather than inserting a second.
                $hash = (string) ($line['fingerprint'] ?? '');
                $existingFingerprint = $this->fingerprintRepo->findByHash($bankAccount, $hash);

                // Guard against a double booking from two open previews of the same statement: the
                // second preview was annotated before the first was committed, so its shared lines are
                // not flagged as duplicates. If such a line has meanwhile been booked (its fingerprint
                // now carries a booking entry), booking it again would duplicate it - skip it as a
                // duplicate, unless the user deliberately forced the import. A fingerprint left from an
                // earlier ignore carries no booking entry and is reused and booked onto below.
                if (true !== ($line['isIgnored'] ?? false)
                    && null !== $existingFingerprint
                    && null !== $existingFingerprint->getBookingEntry()
                    && true !== ($line['forceImportDuplicate'] ?? false)) {
                    ++$duplicates;
                    continue;
                }

                // The entries the user linked the line to have to be there still, unchanged and without
                // another statement line. Otherwise the line is left for the next import, like above.
                $linkedEntries = [];
                if ([] !== ($line['linkedEntryIds'] ?? []) && true !== ($line['isIgnored'] ?? false)) {
                    $linkedEntries = $this->bookedPayments->findLinkedEntries($line, $bankAccount);
                    if ([] === $linkedEntries) {
                        ++$linkConflicts;
                        continue;
                    }
                }

                $fingerprint = $existingFingerprint ?? new BankImportFingerprint($bankAccount, $hash);
                $fingerprint->setStatementImport($audit);

                if (true === ($line['isIgnored'] ?? false)) {
                    $this->em->persist($fingerprint);
                    ++$ignored;
                    continue;
                }

                if (ImportState::LINE_STATUS_READY !== ($line['status'] ?? '')) {
                    // Skip pending lines silently — caller is expected to gate
                    // on this; we just avoid bad data sneaking in.
                    continue;
                }

                // The payment is booked already: only remember which entries it is. They keep their date,
                // so they may sit in a closed month.
                if ([] !== $linkedEntries) {
                    $this->groupAsOnePayment($linkedEntries);
                    $fingerprint->setBookingEntry($linkedEntries[0]);
                    $this->em->persist($fingerprint);
                    ++$linked;
                    continue;
                }

                $valueDate = new \DateTimeImmutable((string) ($line['valueDate'] ?? $line['bookDate']));

                // Re-date existing workflow entries when this line maps to a
                // known invoice that has already been booked.
                if (ImportState::isPaymentOfMatchedInvoice($line)) {
                    $existing = $this->entryRepo->findBy(['invoiceId' => (int) $line['matchedInvoiceId']]);
                    if ([] !== $existing) {
                        $this->updateExistingInvoiceEntries($existing, $line, $valueDate, $bankAccount);
                        $fingerprint->setBookingEntry($existing[0]);
                        $this->em->persist($fingerprint);
                        $redated += count($existing);
                        ++$committed;
                        continue;
                    }

                    $invoice = $this->invoiceRepo->find((int) $line['matchedInvoiceId']);
                    if (null !== $invoice) {
                        $newEntries = $this->journal->createEntriesFromInvoice(
                            $invoice,
                            $bankAccount,
                            null,
                            null,
                            $valueDate,
                            BookingEntry::SOURCE_MANUAL,
                        );
                        if ([] === $newEntries) {
                            continue;
                        }

                        $fingerprint->setBookingEntry($newEntries[0]);
                        $this->em->persist($fingerprint);
                        ++$committed;
                        continue;
                    }
                }

                // Otherwise create fresh entries.
                $newEntries = $this->createEntries($line, $valueDate, $accounts, $taxRates);
                if ([] === $newEntries) {
                    continue;
                }
                $statementEntryYears[] = (int) $valueDate->format('Y');
                // Link the fingerprint to the first new entry — that's what
                // appears on the journal page anyway.
                $fingerprint->setBookingEntry($newEntries[0]);
                $this->em->persist($fingerprint);
                // A receipt proposal the user accepted on this line is marked
                // booked once the entries have ids (after the flush below). It
                // was confirmed open under lock above, so it still is here.
                if (null !== $appliedProposalId) {
                    $proposalConsumptions[] = ['proposalId' => (int) $appliedProposalId, 'entries' => $newEntries];
                }
                ++$committed;
            }

            $audit->setLineCountTotal(count($state->lines));
            $audit->setLineCountCommitted($committed + $linked);
            $audit->setLineCountIgnored($ignored);
            $audit->setLineCountDuplicate($duplicates);

            $this->em->flush();
            if ([] !== $statementEntryYears) {
                $this->journal->recalculateDocumentNumbersForYears(...array_values(array_unique($statementEntryYears)));
            }
            // The entries now have ids; mark the accepted receipt proposals booked.
            foreach ($proposalConsumptions as $consumption) {
                $this->receiptProposals->markBookedFromImport($consumption['proposalId'], $consumption['entries'], $user);
            }
            if ([] !== $proposalConsumptions) {
                $this->em->flush();
            }
            $this->drafts->discard($state->sessionImportId);
            $this->em->commit();
        } catch (\Throwable $e) {
            $this->em->rollback();
            throw $e;
        }

        return [
            'importId' => (int) $audit->getId(),
            'committed' => $committed,
            'ignored' => $ignored,
            'duplicates' => $duplicates,
            'redated' => $redated,
            'linked' => $linked,
            'proposalConflicts' => $proposalConflicts,
            'linkConflicts' => $linkConflicts,
        ];
    }

    /**
     * @param list<BookingEntry>   $entries
     * @param array<string, mixed> $line
     */
    private function updateExistingInvoiceEntries(array $entries, array $line, \DateTimeImmutable $valueDate, AccountingAccount $bankAccount): void
    {
        $isIncoming = ((float) ($line['amount'] ?? 0)) >= 0.0;

        foreach ($entries as $entry) {
            if ($isIncoming) {
                $entry->setDebitAccount($bankAccount);
            } else {
                $entry->setCreditAccount($bankAccount);
            }

            $this->journal->updateEntryDate($entry, $valueDate);
        }
    }

    /**
     * @param array<string, mixed>            $line
     * @param array<int, AccountingAccount>   $accounts
     * @param array<int, \App\Entity\TaxRate> $taxRates
     *
     * @return list<BookingEntry>
     */
    private function createEntries(array $line, \DateTimeImmutable $valueDate, array $accounts, array $taxRates): array
    {
        $manualInvoiceNumber = $this->manualInvoiceNumber($line);
        $invoiceId = null !== $manualInvoiceNumber ? null : ($line['matchedInvoiceId'] ?? null);
        $invoiceNumber = $manualInvoiceNumber ?? ($line['matchedInvoiceNumber'] ?? null);

        $splits = $line['splits'] ?? [];
        if (!is_array($splits) || [] === $splits) {
            $entry = $this->journal->createEntryFromStatement(
                $valueDate,
                $this->journalAmount($line['amount'] ?? '0.00'),
                $accounts[(int) ($line['userDebitAccountId'] ?? 0)] ?? null,
                $accounts[(int) ($line['userCreditAccountId'] ?? 0)] ?? null,
                $line['userRemark'] ?? null,
                $invoiceNumber,
                null !== $invoiceId ? (int) $invoiceId : null,
                null,
                $taxRates[(int) ($line['userTaxRateId'] ?? 0)] ?? null,
            );

            return [$entry];
        }

        $groupUuid = Uuid::v4()->toRfc4122();
        $created = [];
        foreach ($splits as $split) {
            $created[] = $this->journal->createEntryFromStatement(
                $valueDate,
                $this->journalAmount($split['amount'] ?? '0.00'),
                $accounts[(int) ($split['debitAccountId'] ?? 0)] ?? null,
                $accounts[(int) ($split['creditAccountId'] ?? 0)] ?? null,
                $split['remark'] ?? null,
                $invoiceNumber,
                null !== $invoiceId ? (int) $invoiceId : null,
                $groupUuid,
                $taxRates[(int) ($split['taxRateId'] ?? 0)] ?? null,
            );
        }

        return $created;
    }

    /**
     * The fingerprint points to the first entry only. Entries booked from one invoice or split from one
     * payment are recognised as belonging together anyway; those that merely share a document number
     * become a split group now that the user has confirmed it. Otherwise the next import would offer
     * the other entries to another line.
     *
     * @param list<BookingEntry> $entries
     */
    private function groupAsOnePayment(array $entries): void
    {
        if (\count($entries) < 2 || array_any($entries, static fn (BookingEntry $entry): bool => null !== $entry->getSplitGroupUuid() || null !== $entry->getInvoiceId())) {
            return;
        }

        $groupUuid = Uuid::v4()->toRfc4122();
        foreach ($entries as $entry) {
            $entry->setSplitGroupUuid($groupUuid);
        }
    }

    /**
     * @param array<string, mixed> $line
     */
    private function manualInvoiceNumber(array $line): ?string
    {
        $value = trim((string) ($line['userInvoiceNumber'] ?? ''));

        return '' === $value ? null : mb_substr($value, 0, 50);
    }

    private function journalAmount(mixed $amount): string
    {
        return number_format(abs((float) $amount), 2, '.', '');
    }

    /**
     * @return array<int, AccountingAccount>
     */
    private function loadAccountsById(): array
    {
        $accounts = [];
        foreach ($this->accountRepo->findAll() as $account) {
            $accounts[(int) $account->getId()] = $account;
        }

        return $accounts;
    }

    /**
     * @return array<int, \App\Entity\TaxRate>
     */
    private function loadTaxRatesById(): array
    {
        $taxRates = [];
        foreach ($this->taxRateRepo->findAll() as $taxRate) {
            $taxRates[(int) $taxRate->getId()] = $taxRate;
        }

        return $taxRates;
    }

    private function parseDate(?string $value): ?\DateTime
    {
        if (null === $value || '' === $value) {
            return null;
        }
        try {
            return new \DateTime($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
