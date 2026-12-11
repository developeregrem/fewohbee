<?php

declare(strict_types=1);

namespace App\Service\BookingJournal\BankImport;

use App\Dto\BookingJournal\BankImport\ImportState;
use App\Entity\AccountingAccount;
use App\Entity\ReceiptProposal;
use App\Repository\AccountingAccountRepository;
use App\Repository\ReceiptProposalRepository;
use App\Repository\TaxRateRepository;

/**
 * Matches open receipt proposals (handed in by an AI assistant) to the lines of a bank-statement
 * import draft, and - when the user accepts one - fills the line from the proposal.
 *
 * Why here and not only in the receipt-proposal screen: a receipt paid by card or transfer reaches
 * the bank account as a statement line. Booking it from the receipt screen as a *new* bank entry
 * would create a booking the import cannot recognise later (no import fingerprint), so the same
 * payment gets booked twice. The clean way is to let the import consume the proposal on the
 * statement line itself - that line keeps its fingerprint and becomes the (possibly split) booking.
 *
 * The matcher only annotates and fills the draft; nothing is booked until the import is committed,
 * and only then is the proposal marked booked ({@see \App\Service\BookingJournal\Receipt\ReceiptProposalService::markBookedFromImport()}).
 */
final class ReceiptProposalMatcher
{
    /** Receipts may be dated a little before the bank debit (card payments) or just after. */
    private const WINDOW_DAYS = 31;

    public function __construct(
        private readonly ReceiptProposalRepository $proposalRepo,
        private readonly AccountingAccountRepository $accountRepo,
        private readonly TaxRateRepository $taxRateRepo,
    ) {
    }

    /**
     * Sets, for every editable line without an already accepted proposal, the matched proposal (or
     * clears it). Safe to run repeatedly: an accepted line ({@see $line['appliedProposalId']}) is
     * left untouched, so a re-run on the preview only refreshes the hints.
     *
     * Only bank/unknown proposals are matched - a cash receipt belongs to the cash book, not the
     * bank import. Each open proposal is matched to at most one line.
     */
    public function annotate(ImportState $state, AccountingAccount $bankAccount): void
    {
        $open = $this->proposalRepo->findOpen();
        if ([] === $open) {
            foreach ($state->lines as &$line) {
                if (null === ($line['appliedProposalId'] ?? null)) {
                    self::clearMatch($line);
                }
            }
            unset($line);

            return;
        }

        $used = [];
        foreach ($state->lines as $line) {
            if (null !== ($line['appliedProposalId'] ?? null)) {
                $used[(int) $line['appliedProposalId']] = true;
            }
        }

        foreach ($state->lines as &$line) {
            if (null !== ($line['appliedProposalId'] ?? null)) {
                continue;
            }
            self::clearMatch($line);

            if (!self::isMatchable($line)) {
                continue;
            }

            $lineCents = self::cents($line['amount'] ?? '0');
            if (0 === $lineCents) {
                continue;
            }
            $lineDate = self::lineDate($line);

            $best = null;
            $bestDiff = null;
            foreach ($open as $proposal) {
                $pid = (int) $proposal->getId();
                if (isset($used[$pid])) {
                    continue;
                }
                if (!\in_array($proposal->getPayment(), [ReceiptProposal::PAYMENT_BANK, ReceiptProposal::PAYMENT_UNKNOWN], true)) {
                    continue;
                }
                if (self::cents($proposal->getTotal()) !== $lineCents) {
                    continue;
                }
                $diff = (int) floor(abs($lineDate->getTimestamp() - $proposal->getReceiptDate()->getTimestamp()) / 86400);
                if ($diff > self::WINDOW_DAYS) {
                    continue;
                }
                if (null === $bestDiff || $diff < $bestDiff) {
                    $best = $proposal;
                    $bestDiff = $diff;
                }
            }

            if ($best instanceof ReceiptProposal) {
                $line['matchedProposalId'] = (int) $best->getId();
                $line['matchedProposalSupplier'] = $best->getSupplier();
                $line['matchedProposalLineCount'] = \count($best->getLines());
                $used[(int) $best->getId()] = true;
            }
        }
        unset($line);
    }

    /**
     * Fills the line from the proposal and marks it accepted. A single-position receipt fills the
     * line's own accounts/tax; a multi-position receipt fills the line's splits. In both cases the
     * bank account is the payment side and the receipt's accounts are the counter side, with the
     * direction taken from the line (an outgoing payment debits the expense, credits the bank).
     *
     * An account the assistant left open stays empty so the user picks it; the line then stays
     * pending for a single-position receipt.
     *
     * @param array<string, mixed> $line
     */
    public function applyToLine(array &$line, ReceiptProposal $proposal, AccountingAccount $bankAccount): void
    {
        $preset = $bankAccount->getChartPreset();
        $bankId = (int) $bankAccount->getId();
        $isOutgoing = ((float) ($line['amount'] ?? 0)) < 0.0;
        $date = $proposal->getReceiptDate();

        $resolved = [];
        foreach ($proposal->getLines() as $part) {
            $accountId = null;
            if (null !== $part['accountNumber']) {
                $account = $this->accountRepo->findByNumber($part['accountNumber'], $preset);
                $accountId = $account instanceof AccountingAccount ? (int) $account->getId() : null;
            }
            $taxRateId = null;
            if (null !== $part['taxRate']) {
                $taxRate = $this->taxRateRepo->findByRate((float) $part['taxRate'], $date, $preset);
                $taxRateId = null !== $taxRate ? (int) $taxRate->getId() : null;
            }
            $resolved[] = ['amount' => $part['amount'], 'accountId' => $accountId, 'taxRateId' => $taxRateId, 'text' => $part['text']];
        }

        $line['userInvoiceNumber'] = $proposal->getReceiptNumber();

        if (1 === \count($resolved)) {
            $part = $resolved[0];
            $line['userDebitAccountId'] = $isOutgoing ? $part['accountId'] : $bankId;
            $line['userCreditAccountId'] = $isOutgoing ? $bankId : $part['accountId'];
            $line['userTaxRateId'] = $part['taxRateId'];
            $line['userRemark'] = $proposal->getSupplier();
            $line['splits'] = [];
        } else {
            $splits = [];
            foreach ($resolved as $part) {
                $amount = (float) $part['amount'];
                $splits[] = [
                    'amount' => number_format($isOutgoing ? -$amount : $amount, 2, '.', ''),
                    'debitAccountId' => $isOutgoing ? $part['accountId'] : $bankId,
                    'creditAccountId' => $isOutgoing ? $bankId : $part['accountId'],
                    'taxRateId' => $part['taxRateId'],
                    'remark' => (null !== $part['text'] && '' !== trim($part['text'])) ? $part['text'] : $proposal->getSupplier(),
                ];
            }
            $line['splits'] = $splits;
        }

        $line['appliedProposalId'] = (int) $proposal->getId();
        $line['matchedProposalId'] = (int) $proposal->getId();
        $line['matchedProposalSupplier'] = $proposal->getSupplier();
        $line['matchedProposalLineCount'] = \count($resolved);
        $line['status'] = ImportState::deriveLineStatus($line);
    }

    /**
     * Undoes {@see applyToLine()}: the accepted proposal is released and everything it filled is
     * cleared, so the line is back to pending and the next annotate() re-offers the match.
     *
     * @param array<string, mixed> $line
     */
    public static function detach(array &$line): void
    {
        $line['appliedProposalId'] = null;
        $line['splits'] = [];
        $line['userDebitAccountId'] = null;
        $line['userCreditAccountId'] = null;
        $line['userTaxRateId'] = null;
        $line['userRemark'] = null;
        $line['userInvoiceNumber'] = null;
        self::clearMatch($line);
        $line['status'] = ImportState::deriveLineStatus($line);
    }

    /**
     * @param array<string, mixed> $line
     */
    private static function isMatchable(array $line): bool
    {
        if (true === ($line['isDuplicate'] ?? false) && true !== ($line['forceImportDuplicate'] ?? false)) {
            return false;
        }

        return true !== ($line['isIgnored'] ?? false);
    }

    /**
     * @param array<string, mixed> $line
     */
    private static function clearMatch(array &$line): void
    {
        $line['matchedProposalId'] = null;
        $line['matchedProposalSupplier'] = null;
        $line['matchedProposalLineCount'] = 0;
    }

    /**
     * @param array<string, mixed> $line
     */
    private static function lineDate(array $line): \DateTimeImmutable
    {
        try {
            return new \DateTimeImmutable((string) ($line['valueDate'] ?? $line['bookDate'] ?? 'now'));
        } catch (\Throwable) {
            return new \DateTimeImmutable();
        }
    }

    private static function cents(string|int|float $amount): int
    {
        return (int) round(abs((float) $amount) * 100);
    }
}
