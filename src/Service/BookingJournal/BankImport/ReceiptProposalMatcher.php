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
 * creates a booking without an import fingerprint; the import can then only ask whether it is the
 * same payment ({@see BookedPaymentMatcher}). The clean way is to let the import consume the proposal
 * on the statement line itself - that line keeps its fingerprint and becomes the (possibly split) booking.
 *
 * The matcher only annotates and fills the draft; nothing is booked until the import is committed,
 * and only then is the proposal marked booked ({@see \App\Service\BookingJournal\Receipt\ReceiptProposalService::markBookedFromImport()}).
 */
final class ReceiptProposalMatcher
{
    /** Receipts may be dated a little before the bank debit (card payments) or just after. */
    private const WINDOW_DAYS = 31;

    /** A receipt number found in the statement text is unique enough to assign on its own. */
    private const SCORE_RECEIPT_NUMBER = 2;

    /** The supplier found in the counterparty or purpose confirms a match but is not unique. */
    private const SCORE_SUPPLIER = 1;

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
     * bank import. The payment direction has to fit too: an expense receipt matches an outgoing line,
     * a pure revenue receipt (e.g. a refund) an incoming one. The receipt number and supplier found in
     * the statement text rank a match ahead of a mere same-amount coincidence, the date breaking a tie.
     * Matching is global, not line-by-line: every candidate line/proposal pair is scored and the best
     * pairs win first, so a proposal goes to the line it fits best across the whole statement rather
     * than to the first line of the right amount. Each line and each open proposal is used at most once.
     *
     * A line whose payment may be in the journal already ({@see BookedPaymentMatcher}, which runs
     * first) gets no proposal until the user has decided about that: filling it would book it again.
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

        $preset = $bankAccount->getChartPreset();
        $outgoing = $this->directionMap($open, $preset);

        $used = [];
        foreach ($state->lines as $line) {
            if (null !== ($line['appliedProposalId'] ?? null)) {
                $used[(int) $line['appliedProposalId']] = true;
            }
        }

        // Collect every line/proposal pair that could match, then hand each proposal to the line it
        // fits best across the whole statement - not to the first line of the right amount. Two lines
        // may share an amount while only one carries the receipt number and the matching date; the hint
        // has to land on that one.
        $pairs = [];
        foreach ($state->lines as $idx => $line) {
            if (null !== ($line['appliedProposalId'] ?? null)) {
                continue;
            }
            self::clearMatch($state->lines[$idx]);

            if (!self::isMatchable($line) || BookedPaymentMatcher::hasBookedPayment($line)) {
                continue;
            }

            $lineCents = self::cents($line['amount'] ?? '0');
            if (0 === $lineCents) {
                continue;
            }
            $lineOutgoing = self::isOutgoing($line);
            $lineDate = self::lineDate($line);

            foreach ($open as $proposal) {
                $pid = (int) $proposal->getId();
                if (isset($used[$pid])) {
                    continue;
                }
                if (!$this->isCandidate($line, $proposal, $lineCents, $lineOutgoing, $lineDate, $outgoing[$pid] ?? true)) {
                    continue;
                }
                $pairs[] = [
                    'idx' => $idx,
                    'proposal' => $proposal,
                    'score' => self::textualScore($line, $proposal),
                    'diff' => self::dayDiff($lineDate, $proposal),
                ];
            }
        }

        // Best match first: a higher textual score wins, the closer date breaks a tie; line order and
        // proposal id keep the result deterministic. Each line and each proposal is taken at most once.
        usort($pairs, static fn (array $a, array $b): int => [$b['score'], $a['diff'], $a['idx'], (int) $a['proposal']->getId()]
            <=> [$a['score'], $b['diff'], $b['idx'], (int) $b['proposal']->getId()]);

        $lineTaken = [];
        foreach ($pairs as $pair) {
            $idx = $pair['idx'];
            $proposal = $pair['proposal'];
            $pid = (int) $proposal->getId();
            if (isset($lineTaken[$idx]) || isset($used[$pid])) {
                continue;
            }

            $state->lines[$idx]['matchedProposalId'] = $pid;
            $state->lines[$idx]['matchedProposalSupplier'] = $proposal->getSupplier();
            $state->lines[$idx]['matchedProposalLineCount'] = \count($proposal->getLines());
            $lineTaken[$idx] = true;
            $used[$pid] = true;
        }
    }

    /**
     * Books a line straight from its matched proposal only when the receipt fits this one line and no
     * other (the line is the proposal's single candidate for that amount, direction and date window).
     * Given that, a receipt number found as a whole in the statement text assigns on its own; the
     * supplier's full name found there assigns when the proposal is in turn the line's single
     * candidate. A mere same-amount coincidence, a partial supplier name, or a receipt that fits
     * several lines is never assigned automatically - it stays a hint for the user to accept.
     *
     * Runs once, right after the upload. It is deliberately not called when the preview re-annotates,
     * so a proposal the user detached is offered again as a hint but never re-applied behind their back.
     * The import is still only booked when the user commits it, and the link can be detached any time.
     */
    public function autoAssignUnambiguous(ImportState $state, AccountingAccount $bankAccount): void
    {
        $open = $this->proposalRepo->findOpen();
        if ([] === $open) {
            return;
        }

        $preset = $bankAccount->getChartPreset();
        $outgoing = $this->directionMap($open, $preset);

        $byId = [];
        foreach ($open as $proposal) {
            $byId[(int) $proposal->getId()] = $proposal;
        }

        $consumed = [];
        foreach ($state->lines as $line) {
            if (null !== ($line['appliedProposalId'] ?? null)) {
                $consumed[(int) $line['appliedProposalId']] = true;
            }
        }

        foreach ($state->lines as &$line) {
            if (null !== ($line['appliedProposalId'] ?? null)
                || !self::isMatchable($line)
                || BookedPaymentMatcher::hasBookedPayment($line)
            ) {
                continue;
            }

            $pid = null !== ($line['matchedProposalId'] ?? null) ? (int) $line['matchedProposalId'] : null;
            if (null === $pid || isset($consumed[$pid]) || !isset($byId[$pid])) {
                continue;
            }
            $proposal = $byId[$pid];
            if (!$proposal->isOpen()) {
                continue;
            }

            $lineCents = self::cents($line['amount'] ?? '0');
            if (0 === $lineCents) {
                continue;
            }
            $lineOutgoing = self::isOutgoing($line);
            $lineDate = self::lineDate($line);

            $candidateCount = 0;
            foreach ($open as $other) {
                $oid = (int) $other->getId();
                if (isset($consumed[$oid])) {
                    continue;
                }
                if ($this->isCandidate($line, $other, $lineCents, $lineOutgoing, $lineDate, $outgoing[$oid] ?? true)) {
                    ++$candidateCount;
                }
            }

            // Uniqueness in both directions: as well as this line having a single candidate proposal
            // above, the proposal must have this line as its single candidate. Two statement lines of
            // the same amount, direction and date window are both possible payments, so the receipt is
            // not clearly either one and stays a hint - even when one line's date is the exact match.
            $lineCandidates = $this->candidateLineCount($state, $proposal, $outgoing[$pid] ?? true);

            $score = self::textualScore($line, $proposal);
            $unambiguous = 1 === $lineCandidates
                && ($score >= self::SCORE_RECEIPT_NUMBER
                    || ($score >= self::SCORE_SUPPLIER && 1 === $candidateCount));
            if (!$unambiguous) {
                continue;
            }

            $this->applyToLine($line, $proposal, $bankAccount);
            $line['appliedProposalAuto'] = true;
            $consumed[$pid] = true;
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
        // A line driven by a receipt is no longer a rule line: drop any rule that filled it at upload
        // so "reapply rules" and a later rule re-run leave the receipt's values alone.
        $line['appliedRuleId'] = null;
        unset($line['ruleWarning']);
        // Applying it here is a user action; autoAssignUnambiguous() flips this
        // flag afterwards for the lines it fills on its own.
        $line['appliedProposalAuto'] = false;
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
        $line['appliedProposalAuto'] = false;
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

    /**
     * @param array<string, mixed> $line
     */
    private static function isOutgoing(array $line): bool
    {
        return ((float) ($line['amount'] ?? 0)) < 0.0;
    }

    private static function dayDiff(\DateTimeImmutable $lineDate, ReceiptProposal $proposal): int
    {
        return (int) floor(abs($lineDate->getTimestamp() - $proposal->getReceiptDate()->getTimestamp()) / 86400);
    }

    /**
     * Payment side, amount, direction and date window - everything but the textual quality that only
     * ranks already-valid candidates.
     *
     * @param array<string, mixed> $line
     */
    private function isCandidate(
        array $line,
        ReceiptProposal $proposal,
        int $lineCents,
        bool $lineOutgoing,
        \DateTimeImmutable $lineDate,
        bool $proposalOutgoing,
    ): bool {
        if (!\in_array($proposal->getPayment(), [ReceiptProposal::PAYMENT_BANK, ReceiptProposal::PAYMENT_UNKNOWN], true)) {
            return false;
        }
        if (self::cents($proposal->getTotal()) !== $lineCents) {
            return false;
        }
        if ($proposalOutgoing !== $lineOutgoing) {
            return false;
        }

        return self::dayDiff($lineDate, $proposal) <= self::WINDOW_DAYS;
    }

    /**
     * How many of the draft's still-free lines could be the payment of this proposal - the candidate
     * test from the proposal's side. Lines already applied to a proposal, ignored or unforced
     * duplicates do not count. Used to refuse an automatic assignment when the receipt fits more than
     * one line.
     */
    private function candidateLineCount(ImportState $state, ReceiptProposal $proposal, bool $proposalOutgoing): int
    {
        $count = 0;
        foreach ($state->lines as $line) {
            if (null !== ($line['appliedProposalId'] ?? null) || !self::isMatchable($line)) {
                continue;
            }
            $lineCents = self::cents($line['amount'] ?? '0');
            if (0 === $lineCents) {
                continue;
            }
            if ($this->isCandidate($line, $proposal, $lineCents, self::isOutgoing($line), self::lineDate($line), $proposalOutgoing)) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * Whether a receipt is expected to leave the bank account (an expense) rather than reach it. A
     * receipt whose only accounts are revenue - a refund or credit note - comes in as an incoming
     * payment; an expense receipt, a mix, or accounts the assistant left open leave as outgoing.
     *
     * @param list<ReceiptProposal> $open
     *
     * @return array<int, bool> proposal id => expects an outgoing payment
     */
    private function directionMap(array $open, ?string $preset): array
    {
        $map = [];
        foreach ($open as $proposal) {
            $map[(int) $proposal->getId()] = $this->expectsOutgoing($proposal, $preset);
        }

        return $map;
    }

    private function expectsOutgoing(ReceiptProposal $proposal, ?string $preset): bool
    {
        $sawRevenue = false;
        $sawExpense = false;
        foreach ($proposal->getLines() as $part) {
            $number = $part['accountNumber'] ?? null;
            if (null === $number) {
                continue;
            }
            $account = $this->accountRepo->findByNumber($number, $preset);
            if (!$account instanceof AccountingAccount) {
                continue;
            }
            if (AccountingAccount::TYPE_REVENUE === $account->getType()) {
                $sawRevenue = true;
            } elseif (AccountingAccount::TYPE_EXPENSE === $account->getType()) {
                $sawExpense = true;
            }
        }

        return !($sawRevenue && !$sawExpense);
    }

    /**
     * Textual confidence that a statement line and a proposal describe the same payment: the receipt
     * number found in the statement references outweighs the supplier found in the counterparty or
     * purpose. Zero means nothing but the amount lines them up.
     *
     * @param array<string, mixed> $line
     */
    private static function textualScore(array $line, ReceiptProposal $proposal): int
    {
        $score = 0;
        if (StatementText::mentionsNumber($line, $proposal->getReceiptNumber())) {
            $score += self::SCORE_RECEIPT_NUMBER;
        }
        if (StatementText::mentionsName($line, $proposal->getSupplier())) {
            $score += self::SCORE_SUPPLIER;
        }

        return $score;
    }
}
