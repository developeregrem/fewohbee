<?php

declare(strict_types=1);

namespace App\Service\BookingJournal\BankImport;

use App\Dto\BookingJournal\BankImport\ImportState;
use App\Entity\AccountingAccount;
use App\Entity\BookingEntry;
use App\Repository\BookingEntryRepository;

/**
 * Recognises statement lines whose payment is in the journal already although it did not get there
 * through an import: booked by hand, from a receipt, by an automation when an invoice was paid, or as
 * a transfer by the import of the other bank account. Such an entry has no {@see
 * \App\Entity\BankImportFingerprint} for this bank account, so the duplicate check cannot know it and
 * booking the line would put the payment into the journal twice.
 *
 * The user decides: link the line to the entry (the commit then only records the fingerprint, the
 * entry itself stays as it is), or say that it is a different payment. Until then the line stays
 * pending ({@see ImportState::deriveLineStatus()}), even when a rule has filled it.
 *
 * What counts is the payment, not the single entry: entries split from one payment or booked from one
 * invoice (one per VAT rate) are compared by their sum. Entries that only share a document number and
 * the day are compared both ways, see {@see loadPayments()}.
 *
 * Line fields: matchedEntryIds (open question), linkedEntryIds (confirmed), dismissedEntryIds
 * (different payment); each holds all entries of the payment.
 *
 * @phpstan-type PaymentRow array{id: int, date: \DateTimeImmutable, amount: string, debitAccountId: ?int, creditAccountId: ?int, invoiceNumber: ?string, invoiceId: ?int, remark: ?string, splitGroupUuid: ?string, imported: bool}
 * @phpstan-type Payment array{ids: list<int>, cents: int, date: \DateTimeImmutable, number: ?string, invoiceId: ?int, remark: string}
 */
final class BookedPaymentMatcher
{
    /**
     * Entries are dated by receipt, by payment or by the day somebody noticed the payment. Two weeks
     * cover that and stay clear of a month, so last month's rent is not taken for this month's.
     */
    private const WINDOW_DAYS = 14;

    /** With the document number in the statement text, a long term of payment is no obstacle. */
    private const WINDOW_DAYS_WITH_NUMBER = 31;

    private const SCORE_NUMBER = 2;
    private const SCORE_WORD = 1;

    public function __construct(
        private readonly BookingEntryRepository $entryRepo,
    ) {
    }

    /**
     * Whether the line's payment is, or may be, in the journal already.
     *
     * @param array<string, mixed> $line
     */
    public static function hasBookedPayment(array $line): bool
    {
        return [] !== ($line['matchedEntryIds'] ?? []) || [] !== ($line['linkedEntryIds'] ?? []);
    }

    /**
     * Refreshes the open questions of all lines. Can run any number of times: confirmed links stay
     * while their entries still fit, dismissed payments are not offered to the same line again.
     *
     * Every line/payment pair with the same amount and direction is rated and the best pairs win, so
     * a payment goes to the line it fits best; each is used once. Ignored lines take part: a line is
     * often ignored because its payment is booked, and it must not leave that entry to another line
     * of the same amount.
     */
    public function annotate(ImportState $state, AccountingAccount $bankAccount): void
    {
        $payments = $this->loadPayments($state, $bankAccount);
        $bookedInvoiceIds = $this->bookedInvoiceIds($state);

        // The entries that belong to a line already. By entry, as one can be part of two payments.
        // Payments the commit re-dates because their invoice was recognised belong to that line.
        $taken = [];
        foreach ($payments as $payment) {
            if (null !== $payment['invoiceId'] && \in_array($payment['invoiceId'], $bookedInvoiceIds, true)) {
                $taken += array_fill_keys($payment['ids'], true);
            }
        }

        foreach ($state->lines as &$line) {
            $linked = $line['linkedEntryIds'] ?? [];
            if ([] === $linked) {
                continue;
            }
            $key = array_find_key($payments, static fn (array $payment): bool => $payment['ids'] === $linked && $payment['cents'] === self::cents($line['amount'] ?? '0'));
            if (null !== $key) {
                $taken += array_fill_keys($linked, true);
            } else {
                // Deleted, changed or linked elsewhere since: the confirmation no longer holds.
                self::unlink($line);
            }
        }
        unset($line);

        $pairs = [];
        foreach ($state->lines as $idx => $line) {
            if (!self::isMatchable($line) || self::isBookedByInvoice($line, $bookedInvoiceIds)) {
                continue;
            }
            foreach ($payments as $key => $payment) {
                if (self::isTaken($payment, $taken) || null === $score = self::score($line, $payment)) {
                    continue;
                }
                $pairs[] = ['idx' => $idx, 'key' => $key, 'score' => $score, 'days' => self::dayDiff($line, $payment)];
            }
        }
        usort($pairs, static fn (array $a, array $b): int => [$b['score'], $a['days'], $a['idx'], $a['key']]
            <=> [$a['score'], $b['days'], $b['idx'], $b['key']]);

        $matches = [];
        foreach ($pairs as $pair) {
            $payment = $payments[$pair['key']];
            if (!isset($matches[$pair['idx']]) && !self::isTaken($payment, $taken)) {
                $matches[$pair['idx']] = $payment['ids'];
                $taken += array_fill_keys($payment['ids'], true);
            }
        }

        foreach ($state->lines as $idx => &$line) {
            $match = $matches[$idx] ?? [];
            if ($match !== ($line['matchedEntryIds'] ?? [])) {
                $line['matchedEntryIds'] = $match;
                $line['status'] = ImportState::deriveLineStatus($line);
            }
        }
        unset($line);
    }

    /**
     * Looks once more right before the commit, for what changed in the journal while the preview was
     * open: through an automation, a colleague or another tab. Returns whether that concerns a line
     * that was or now is about to be booked: it got a question, lost its link, or its question is gone
     * and nothing holds it back any more. The user then has to look at it first.
     */
    public function recheckBeforeCommit(ImportState $state, AccountingAccount $bankAccount): bool
    {
        $before = $state->lines;
        $this->annotate($state, $bankAccount);

        return array_any($state->lines, static fn (array $line, int|string $idx): bool => \in_array(ImportState::LINE_STATUS_READY, [$before[$idx]['status'] ?? null, $line['status'] ?? null], true)
            && (($line['matchedEntryIds'] ?? []) !== ($before[$idx]['matchedEntryIds'] ?? [])
                || ($line['linkedEntryIds'] ?? []) !== ($before[$idx]['linkedEntryIds'] ?? [])));
    }

    /**
     * The user confirmed that the offered entries are this payment. The values filled in so far stay
     * on the line, unused, so that {@see unlink()} brings them back.
     *
     * @param array<string, mixed> $line
     */
    public static function link(array &$line): void
    {
        $line['linkedEntryIds'] = $line['matchedEntryIds'] ?? [];
        $line['matchedEntryIds'] = [];
        // An ignored line that is linked is settled for good, not merely left out.
        $line['isIgnored'] = false;
        $line['status'] = ImportState::deriveLineStatus($line);
    }

    /**
     * @param array<string, mixed> $line
     */
    public static function unlink(array &$line): void
    {
        $line['linkedEntryIds'] = [];
        $line['status'] = ImportState::deriveLineStatus($line);
    }

    /**
     * The user said that the offered entries are a different payment: the line can be booked.
     *
     * @param array<string, mixed> $line
     */
    public static function dismiss(array &$line): void
    {
        $line['dismissedEntryIds'] = [...($line['dismissedEntryIds'] ?? []), ...($line['matchedEntryIds'] ?? [])];
        $line['matchedEntryIds'] = [];
        $line['status'] = ImportState::deriveLineStatus($line);
    }

    /**
     * The entry the fingerprint of a linked line points to, or null when the link no longer holds:
     * since the preview an entry was deleted, its amount or bank account changed, or it was linked to
     * another statement line.
     *
     * @param array<string, mixed> $line
     */
    public function findLinkedEntry(array $line, AccountingAccount $bankAccount): ?BookingEntry
    {
        $ids = $line['linkedEntryIds'] ?? [];
        $rows = $this->entryRepo->findBankPaymentRowsByIds($bankAccount, $ids);
        if (\count($rows) !== \count($ids)
            || array_any($rows, static fn (array $row): bool => $row['imported'])
            || self::sum($rows, $bankAccount) !== self::cents($line['amount'] ?? '0')
        ) {
            return null;
        }

        return $this->entryRepo->find($ids[0]);
    }

    /**
     * The payments around the lines' dates that no statement line of this account belongs to yet.
     *
     * Entries that share only a document number and the day are usually one receipt booked by hand,
     * one entry per VAT rate. But numbers like 2026-001 are not unique: they can be two payments to
     * different suppliers. Nothing in the entries tells the two apart, so their sum is offered as well
     * as each of them, and the amount of the statement line decides.
     *
     * Known limit: the fingerprint of a line linked to such a sum points to the first entry only. A
     * later import can therefore ask about another part of it, if a line has exactly that amount.
     * That is one needless question in a rare case; recording all entries would take a table of its own.
     *
     * @return array<string, Payment>
     */
    private function loadPayments(ImportState $state, AccountingAccount $bankAccount): array
    {
        $dates = [];
        foreach ($state->lines as $line) {
            if (self::isMatchable($line) || [] !== ($line['linkedEntryIds'] ?? [])) {
                $dates[] = self::date($line);
            }
        }
        if ([] === $dates) {
            return [];
        }

        $rows = $this->entryRepo->findBankPaymentRows(
            $bankAccount,
            min($dates)->modify('-'.self::WINDOW_DAYS_WITH_NUMBER.' days'),
            max($dates)->modify('+'.self::WINDOW_DAYS_WITH_NUMBER.' days'),
        );

        $groups = [];
        foreach ($rows as $row) {
            $key = self::paymentKey($row);
            $groups[$key][] = $row;
            if (str_starts_with($key, 'number|')) {
                $groups['entry|'.$row['id']] = [$row];
            }
        }

        $payments = [];
        foreach ($groups as $key => $group) {
            // The fingerprint of an import points to the first of its entries only.
            if (array_any($group, static fn (array $row): bool => $row['imported'])) {
                continue;
            }
            $ids = array_column($group, 'id');
            sort($ids);
            $payments[$key] = [
                'ids' => $ids,
                'cents' => self::sum($group, $bankAccount),
                'date' => $group[0]['date'],
                'number' => $group[0]['invoiceNumber'],
                'invoiceId' => $group[0]['invoiceId'],
                'remark' => implode(' ', array_column($group, 'remark')),
            ];
        }

        return $payments;
    }

    /**
     * Whether one of the payment's entries belongs to a line already.
     *
     * @param Payment          $payment
     * @param array<int, true> $taken   by entry id
     */
    private static function isTaken(array $payment, array $taken): bool
    {
        return array_any($payment['ids'], static fn (int $id): bool => isset($taken[$id]));
    }

    /**
     * @param PaymentRow $row
     */
    private static function paymentKey(array $row): string
    {
        $day = $row['date']->format('Y-m-d');

        return match (true) {
            null !== $row['splitGroupUuid'] => 'split|'.$row['splitGroupUuid'],
            null !== $row['invoiceId'] => 'invoice|'.$row['invoiceId'].'|'.$day,
            '' !== trim((string) $row['invoiceNumber']) => 'number|'.trim((string) $row['invoiceNumber']).'|'.$day,
            default => 'entry|'.$row['id'],
        };
    }

    /**
     * What the entries change on the bank account, in cents: positive for money coming in.
     *
     * @param list<PaymentRow> $rows
     */
    private static function sum(array $rows, AccountingAccount $bankAccount): int
    {
        $sum = 0;
        foreach ($rows as $row) {
            $cents = self::cents($row['amount']);
            $sum += $row['debitAccountId'] === $bankAccount->getId() ? $cents : 0;
            $sum -= $row['creditAccountId'] === $bankAccount->getId() ? $cents : 0;
        }

        return $sum;
    }

    /**
     * How well the payment fits the line, or null when it is out of the question. 0 means that only
     * amount, direction and date agree - still worth asking.
     *
     * @param array<string, mixed> $line
     * @param Payment              $payment
     */
    private static function score(array $line, array $payment): ?int
    {
        $cents = self::cents($line['amount'] ?? '0');
        if (0 === $cents || $payment['cents'] !== $cents || [] !== array_intersect($payment['ids'], $line['dismissedEntryIds'] ?? [])) {
            return null;
        }

        // The line names one of our invoices and the entry a different document.
        if (true === ($line['matchedInvoiceAmountMatches'] ?? false)
            && !\in_array(trim((string) $payment['number']), ['', $line['matchedInvoiceNumber'] ?? null], true)
        ) {
            return null;
        }

        $mentionsNumber = StatementText::mentionsNumber($line, $payment['number']);
        if (self::dayDiff($line, $payment) > ($mentionsNumber ? self::WINDOW_DAYS_WITH_NUMBER : self::WINDOW_DAYS)) {
            return null;
        }

        return ($mentionsNumber ? self::SCORE_NUMBER : 0)
            + (StatementText::sharesWordWith($line, $payment['remark']) ? self::SCORE_WORD : 0);
    }

    /**
     * Lines without a link that are not duplicates. A duplicate the user forces was decided on already.
     *
     * @param array<string, mixed> $line
     */
    private static function isMatchable(array $line): bool
    {
        return true !== ($line['isDuplicate'] ?? false) && [] === ($line['linkedEntryIds'] ?? []);
    }

    /**
     * The recognised invoices that have journal entries: the commit re-dates those instead of booking
     * again ({@see BankStatementCommitter}), so there is nothing to ask.
     *
     * @return list<int>
     */
    private function bookedInvoiceIds(ImportState $state): array
    {
        $ids = [];
        foreach ($state->lines as $line) {
            if (self::isMatchable($line) && true !== ($line['isIgnored'] ?? false) && ImportState::isPaymentOfMatchedInvoice($line)) {
                $ids[] = (int) $line['matchedInvoiceId'];
            }
        }

        return $this->entryRepo->findBookedInvoiceIds(array_values(array_unique($ids)));
    }

    /**
     * @param array<string, mixed> $line
     * @param list<int>            $bookedInvoiceIds
     */
    private static function isBookedByInvoice(array $line, array $bookedInvoiceIds): bool
    {
        return ImportState::isPaymentOfMatchedInvoice($line) && \in_array((int) $line['matchedInvoiceId'], $bookedInvoiceIds, true);
    }

    /**
     * @param array<string, mixed> $line
     * @param Payment              $payment
     */
    private static function dayDiff(array $line, array $payment): int
    {
        return (int) self::date($line)->diff($payment['date'])->days;
    }

    /**
     * @param array<string, mixed> $line
     */
    private static function date(array $line): \DateTimeImmutable
    {
        return new \DateTimeImmutable((string) ($line['valueDate'] ?? $line['bookDate']));
    }

    private static function cents(string|int|float $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
