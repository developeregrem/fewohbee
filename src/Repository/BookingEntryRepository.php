<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AccountingAccount;
use App\Entity\BankImportFingerprint;
use App\Entity\BookingBatch;
use App\Entity\BookingEntry;
use App\Entity\TaxRate;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\OffsetPaginator;
use Doctrine\ORM\Tools\Pagination\Window;
use Doctrine\ORM\Tools\Pagination\WindowPage;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BookingEntry>
 */
class BookingEntryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BookingEntry::class);
    }

    /** @return WindowPage<BookingEntry> */
    public function findByBatch(BookingBatch $batch, string $search = '', int $page = 1, int $limit = 20, string $mode = 'all'): WindowPage
    {
        return (new OffsetPaginator(fetchJoinCollection: false))
            ->paginate($this->queryForBatch($batch, $search, $mode), Window::fromPageNumberAndSize(max(1, $page), $limit));
    }

    public function countByBatch(BookingBatch $batch, string $mode = 'all'): int
    {
        return (new OffsetPaginator(fetchJoinCollection: false))->getTotalCount($this->queryForBatch($batch, '', $mode));
    }

    private function queryForBatch(BookingBatch $batch, string $search, string $mode): QueryBuilder
    {
        $qb = $this->createQueryBuilder('e')
            ->where('e.bookingBatch = :batch')
            ->setParameter('batch', $batch)
            ->orderBy('e.date', \SortDirection::Ascending)
            ->addOrderBy('e.documentNumber', \SortDirection::Ascending)
            ->addOrderBy('e.id', \SortDirection::Ascending);

        if ('cashbook' === $mode) {
            $qb->leftJoin('e.debitAccount', 'da')
                ->leftJoin('e.creditAccount', 'ca')
                ->andWhere('da.isCashAccount = true OR ca.isCashAccount = true')
                ->andWhere('e.sourceType IS NULL OR e.sourceType != :opening')
                ->setParameter('opening', BookingEntry::SOURCE_OPENING_BALANCE);
        } elseif ('bankbook' === $mode) {
            $qb->leftJoin('e.debitAccount', 'da')
                ->leftJoin('e.creditAccount', 'ca')
                ->andWhere('da.isBankAccount = true OR ca.isBankAccount = true')
                ->andWhere('e.sourceType IS NULL OR e.sourceType != :opening')
                ->setParameter('opening', BookingEntry::SOURCE_OPENING_BALANCE);
        }

        if ('' !== $search) {
            $qb->andWhere('e.remark LIKE :search OR e.invoiceNumber LIKE :search')
                ->setParameter('search', '%'.$search.'%');
        }

        return $qb;
    }

    /**
     * All entries of a year for the read-only yearly overview, ordered by date
     * and document number. Eager-loads the accounts, tax rate and batch so the
     * table renders without a query per row - the whole year is shown at once.
     *
     * @return BookingEntry[]
     */
    public function findAllByYear(int $year): array
    {
        return $this->createQueryBuilder('e')
            ->addSelect('da', 'ca', 't', 'b')
            ->join('e.bookingBatch', 'b')
            ->leftJoin('e.debitAccount', 'da')
            ->leftJoin('e.creditAccount', 'ca')
            ->leftJoin('e.taxRate', 't')
            ->where('b.year = :year')
            ->setParameter('year', $year)
            ->orderBy('e.date', \SortDirection::Ascending)
            ->addOrderBy('e.documentNumber', \SortDirection::Ascending)
            ->addOrderBy('e.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    public function countByTaxRate(TaxRate $taxRate): int
    {
        return (int) $this->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->where('e.taxRate = :taxRate')
            ->setParameter('taxRate', $taxRate)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Entries in this batch that were flagged as expecting a document
     * reference and still have none. Many entries carry no reference at all
     * and are perfectly complete without one, so the flag - not the empty
     * field - is what makes an entry count as unfinished here.
     */
    public function countMissingDocumentNumber(BookingBatch $batch): int
    {
        return (int) $this->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->where('e.bookingBatch = :batch')
            ->andWhere('e.requiresDocumentNumber = true')
            ->andWhere("e.invoiceNumber IS NULL OR e.invoiceNumber = ''")
            ->setParameter('batch', $batch)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countByAccount(AccountingAccount $account): int
    {
        return (int) $this->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->where('e.debitAccount = :account OR e.creditAccount = :account')
            ->setParameter('account', $account)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Returns entries involving the cash account for a given batch.
     *
     * @return BookingEntry[]
     */
    public function findCashEntriesByBatch(BookingBatch $batch): array
    {
        return $this->createQueryBuilder('e')
            ->join('e.bookingBatch', 'b')
            ->leftJoin('e.debitAccount', 'da')
            ->leftJoin('e.creditAccount', 'ca')
            ->where('e.bookingBatch = :batch')
            ->andWhere('da.isCashAccount = true OR ca.isCashAccount = true')
            ->setParameter('batch', $batch)
            ->orderBy('e.date', \SortDirection::Ascending)
            ->addOrderBy('e.documentNumber', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Net balance of bank-account movements in batches earlier than the given one.
     * Used as the opening balance for the bank view.
     */
    /**
     * Net bank balance at the start of the given batch, computed from the current year only.
     *
     * Convention: every year must be anchored by an opening-balance booking, so looking further
     * back than the current year is never needed. Returns: sum of bank movements in this year's
     * batches before the given one + the opening-balance bank entry of this year (even if it sits
     * in the given batch — January).
     */
    public function getBankOpeningBalance(BookingBatch $batch): float
    {
        $result = $this->createQueryBuilder('e')
            ->select('
                SUM(CASE WHEN da.isBankAccount = true THEN ABS(e.amount) ELSE 0 END)
                - SUM(CASE WHEN ca.isBankAccount = true THEN ABS(e.amount) ELSE 0 END) AS balance
            ')
            ->join('e.bookingBatch', 'b')
            ->leftJoin('e.debitAccount', 'da')
            ->leftJoin('e.creditAccount', 'ca')
            ->where('b.year = :year AND (b.month < :month OR e.sourceType = :opening)')
            ->setParameter('year', $batch->getYear())
            ->setParameter('month', $batch->getMonth())
            ->setParameter('opening', BookingEntry::SOURCE_OPENING_BALANCE)
            ->getQuery()
            ->getSingleScalarResult();

        return (float) ($result ?? 0);
    }

    /**
     * Net bank-account delta within the given batch (incomes minus expenses).
     */
    public function getBankBatchDelta(BookingBatch $batch): float
    {
        $result = $this->createQueryBuilder('e')
            ->select('
                SUM(CASE WHEN da.isBankAccount = true THEN ABS(e.amount) ELSE 0 END)
                - SUM(CASE WHEN ca.isBankAccount = true THEN ABS(e.amount) ELSE 0 END) AS balance
            ')
            ->leftJoin('e.debitAccount', 'da')
            ->leftJoin('e.creditAccount', 'ca')
            ->where('e.bookingBatch = :batch')
            ->andWhere('e.sourceType IS NULL OR e.sourceType != :opening')
            ->setParameter('batch', $batch)
            ->setParameter('opening', BookingEntry::SOURCE_OPENING_BALANCE)
            ->getQuery()
            ->getSingleScalarResult();

        return (float) ($result ?? 0);
    }

    /**
     * What each entry of the month changes in the cash or the bank account, in the order
     * findByBatch() lists them; opening-balance entries are left out, as they are part of the
     * opening balance. A transfer between two accounts of the same book nets to 0.
     *
     * @param 'cashbook'|'bankbook' $book
     *
     * @return array<int, float> entry id => delta
     */
    public function getBookDeltasByEntry(BookingBatch $batch, string $book): array
    {
        $flag = 'cashbook' === $book ? 'isCashAccount' : 'isBankAccount';

        $rows = $this->createQueryBuilder('e')
            ->select('e.id AS id, '
                ."(CASE WHEN da.$flag = true THEN ABS(e.amount) ELSE 0 END) "
                ."- (CASE WHEN ca.$flag = true THEN ABS(e.amount) ELSE 0 END) AS delta")
            ->leftJoin('e.debitAccount', 'da')
            ->leftJoin('e.creditAccount', 'ca')
            ->where('e.bookingBatch = :batch')
            ->andWhere("da.$flag = true OR ca.$flag = true")
            ->andWhere('e.sourceType IS NULL OR e.sourceType != :opening')
            ->setParameter('batch', $batch)
            ->setParameter('opening', BookingEntry::SOURCE_OPENING_BALANCE)
            ->orderBy('e.date', \SortDirection::Ascending)
            ->addOrderBy('e.documentNumber', \SortDirection::Ascending)
            ->addOrderBy('e.id', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        $deltas = [];
        foreach ($rows as $row) {
            $deltas[(int) $row['id']] = (float) $row['delta'];
        }

        return $deltas;
    }

    /**
     * Net cash balance at the start of the given batch (this year's opening + prior months' deltas).
     */
    public function getCashOpeningBalance(BookingBatch $batch): float
    {
        $result = $this->createQueryBuilder('e')
            ->select('
                SUM(CASE WHEN da.isCashAccount = true THEN ABS(e.amount) ELSE 0 END)
                - SUM(CASE WHEN ca.isCashAccount = true THEN ABS(e.amount) ELSE 0 END) AS balance
            ')
            ->join('e.bookingBatch', 'b')
            ->leftJoin('e.debitAccount', 'da')
            ->leftJoin('e.creditAccount', 'ca')
            ->where('b.year = :year AND (b.month < :month OR e.sourceType = :opening)')
            ->setParameter('year', $batch->getYear())
            ->setParameter('month', $batch->getMonth())
            ->setParameter('opening', BookingEntry::SOURCE_OPENING_BALANCE)
            ->getQuery()
            ->getSingleScalarResult();

        return (float) ($result ?? 0);
    }

    /**
     * Net cash delta within the given batch, excluding opening-balance entries.
     */
    public function getCashBatchDelta(BookingBatch $batch): float
    {
        $result = $this->createQueryBuilder('e')
            ->select('
                SUM(CASE WHEN da.isCashAccount = true THEN ABS(e.amount) ELSE 0 END)
                - SUM(CASE WHEN ca.isCashAccount = true THEN ABS(e.amount) ELSE 0 END) AS balance
            ')
            ->leftJoin('e.debitAccount', 'da')
            ->leftJoin('e.creditAccount', 'ca')
            ->where('e.bookingBatch = :batch')
            ->andWhere('e.sourceType IS NULL OR e.sourceType != :opening')
            ->setParameter('batch', $batch)
            ->setParameter('opening', BookingEntry::SOURCE_OPENING_BALANCE)
            ->getQuery()
            ->getSingleScalarResult();

        return (float) ($result ?? 0);
    }

    /**
     * Per-month cash deltas (opening-balance entries excluded) for the given year.
     *
     * @return array<int, float> month => delta
     */
    public function getCashDeltasByMonth(int $year): array
    {
        $rows = $this->createQueryBuilder('e')
            ->select('b.month AS month, '
                .'SUM(CASE WHEN da.isCashAccount = true THEN ABS(e.amount) ELSE 0 END) '
                .'- SUM(CASE WHEN ca.isCashAccount = true THEN ABS(e.amount) ELSE 0 END) AS delta')
            ->join('e.bookingBatch', 'b')
            ->leftJoin('e.debitAccount', 'da')
            ->leftJoin('e.creditAccount', 'ca')
            ->where('b.year = :year')
            ->andWhere('e.sourceType IS NULL OR e.sourceType != :opening')
            ->setParameter('year', $year)
            ->setParameter('opening', BookingEntry::SOURCE_OPENING_BALANCE)
            ->groupBy('b.month')
            ->getQuery()
            ->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['month']] = (float) ($row['delta'] ?? 0);
        }

        return $out;
    }

    /**
     * Cash opening-balance entry amount for the given year (0 if none).
     */
    public function getCashOpeningForYear(int $year): float
    {
        $result = $this->createQueryBuilder('e')
            ->select('SUM(ABS(e.amount)) AS balance')
            ->join('e.bookingBatch', 'b')
            ->leftJoin('e.debitAccount', 'da')
            ->where('b.year = :year')
            ->andWhere('e.sourceType = :opening')
            ->andWhere('da.isCashAccount = true')
            ->setParameter('year', $year)
            ->setParameter('opening', BookingEntry::SOURCE_OPENING_BALANCE)
            ->getQuery()
            ->getSingleScalarResult();

        return (float) ($result ?? 0);
    }

    /**
     * Entries dated within a range, optionally narrowed to an exact amount and to entries that
     * touch one account on either side. Ordered by date, capped at $limit.
     *
     * @return BookingEntry[]
     */
    public function findInPeriod(
        \DateTimeInterface $from,
        \DateTimeInterface $to,
        ?string $amount = null,
        ?AccountingAccount $account = null,
        int $limit = 100,
    ): array {
        $qb = $this->createQueryBuilder('e')
            ->addSelect('b', 'd', 'c', 't')
            ->join('e.bookingBatch', 'b')
            ->leftJoin('e.debitAccount', 'd')
            ->leftJoin('e.creditAccount', 'c')
            ->leftJoin('e.taxRate', 't')
            ->where('e.date BETWEEN :from AND :to')
            ->setParameter('from', $from->format('Y-m-d'))
            ->setParameter('to', $to->format('Y-m-d'))
            ->orderBy('e.date', \SortDirection::Ascending)
            ->addOrderBy('e.documentNumber', \SortDirection::Ascending)
            ->setMaxResults($limit);

        if (null !== $amount) {
            $qb->andWhere('e.amount = :amount')->setParameter('amount', $amount);
        }
        if (null !== $account) {
            $qb->andWhere('e.debitAccount = :account OR e.creditAccount = :account')->setParameter('account', $account);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * What the bank statement import needs to recognise payments on a bank account that are in the
     * journal already: entries dated within the range that debit or credit the account, without
     * opening balances. Plain rows, because the import preview reads them on every request.
     *
     * @return list<array{id: int, date: \DateTimeImmutable, amount: string, debitAccountId: ?int, creditAccountId: ?int, invoiceNumber: ?string, invoiceId: ?int, remark: ?string, splitGroupUuid: ?string, imported: bool}>
     *               "imported" tells whether a statement line of this account belongs to the entry
     */
    public function findBankPaymentRows(AccountingAccount $bankAccount, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        return $this->fetchBankPaymentRows($this->bankPaymentRowsQuery($bankAccount)
            ->andWhere('e.date BETWEEN :from AND :to')
            ->setParameter('from', $from->format('Y-m-d'))
            ->setParameter('to', $to->format('Y-m-d')));
    }

    /**
     * The same rows for known entries; an entry that is gone or no longer touches the account is missing.
     *
     * @param list<int> $ids
     *
     * @return list<array{id: int, date: \DateTimeImmutable, amount: string, debitAccountId: ?int, creditAccountId: ?int, invoiceNumber: ?string, invoiceId: ?int, remark: ?string, splitGroupUuid: ?string, imported: bool}>
     */
    public function findBankPaymentRowsByIds(AccountingAccount $bankAccount, array $ids): array
    {
        return $this->fetchBankPaymentRows($this->bankPaymentRowsQuery($bankAccount)
            ->andWhere('e.id IN (:ids)')
            ->setParameter('ids', $ids));
    }

    private function bankPaymentRowsQuery(AccountingAccount $bankAccount): QueryBuilder
    {
        $imported = $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(f.id)')
            ->from(BankImportFingerprint::class, 'f')
            ->where('f.bookingEntry = e')
            ->andWhere('f.bankAccount = :bankAccount')
            ->getDQL();

        return $this->createQueryBuilder('e')
            ->select('e.id, e.date, e.amount, e.invoiceNumber, e.invoiceId, e.remark, e.splitGroupUuid')
            ->addSelect('IDENTITY(e.debitAccount) AS debitAccountId', 'IDENTITY(e.creditAccount) AS creditAccountId')
            ->addSelect('('.$imported.') AS importedLines')
            ->where('e.debitAccount = :bankAccount OR e.creditAccount = :bankAccount')
            ->andWhere('e.sourceType IS NULL OR e.sourceType != :opening')
            ->setParameter('bankAccount', $bankAccount)
            ->setParameter('opening', BookingEntry::SOURCE_OPENING_BALANCE)
            ->orderBy('e.date', \SortDirection::Ascending)
            ->addOrderBy('e.id', \SortDirection::Ascending);
    }

    /**
     * @return list<array{id: int, date: \DateTimeImmutable, amount: string, debitAccountId: ?int, creditAccountId: ?int, invoiceNumber: ?string, invoiceId: ?int, remark: ?string, splitGroupUuid: ?string, imported: bool}>
     */
    private function fetchBankPaymentRows(QueryBuilder $query): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'date' => $row['date'],
            'amount' => (string) $row['amount'],
            'debitAccountId' => null !== $row['debitAccountId'] ? (int) $row['debitAccountId'] : null,
            'creditAccountId' => null !== $row['creditAccountId'] ? (int) $row['creditAccountId'] : null,
            'invoiceNumber' => $row['invoiceNumber'],
            'invoiceId' => null !== $row['invoiceId'] ? (int) $row['invoiceId'] : null,
            'remark' => $row['remark'],
            'splitGroupUuid' => $row['splitGroupUuid'],
            'imported' => (int) $row['importedLines'] > 0,
        ], array_values($query->getQuery()->getArrayResult()));
    }

    /**
     * The invoices among the given ones that have journal entries.
     *
     * @param list<int> $invoiceIds
     *
     * @return list<int>
     */
    public function findBookedInvoiceIds(array $invoiceIds): array
    {
        if ([] === $invoiceIds) {
            return [];
        }

        return array_map(intval(...), $this->createQueryBuilder('e')
            ->select('DISTINCT e.invoiceId')
            ->where('e.invoiceId IN (:ids)')
            ->setParameter('ids', $invoiceIds)
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * Returns the highest document number used in the given batch's year, or 0 if no entries exist.
     */
    public function getLastDocumentNumber(BookingBatch $batch): int
    {
        $result = $this->createQueryBuilder('e')
            ->select('MAX(e.documentNumber)')
            ->join('e.bookingBatch', 'b')
            ->where('b.year = :year')
            ->setParameter('year', $batch->getYear())
            ->getQuery()
            ->getSingleScalarResult();

        return (int) ($result ?? 0);
    }

    /**
     * Returns normal journal entries of a year in the order used for gapless document numbering.
     *
     * Opening-balance entries keep their technical document number 0 and are intentionally excluded.
     *
     * @return BookingEntry[]
     */
    public function findEntriesForDocumentNumbering(int $year): array
    {
        return $this->createQueryBuilder('e')
            ->join('e.bookingBatch', 'b')
            ->where('b.year = :year')
            ->andWhere('e.sourceType IS NULL OR e.sourceType != :opening')
            ->setParameter('year', $year)
            ->setParameter('opening', BookingEntry::SOURCE_OPENING_BALANCE)
            ->orderBy('e.date', \SortDirection::Ascending)
            ->addOrderBy('e.documentNumber', \SortDirection::Ascending)
            ->addOrderBy('e.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Returns the opening balance entry for the given year and asset account (cash or bank),
     * or null if none exists.
     */
    public function findOpeningBalanceEntry(int $year, \App\Entity\AccountingAccount $assetAccount): ?BookingEntry
    {
        return $this->createQueryBuilder('e')
            ->join('e.bookingBatch', 'b')
            ->where('b.year = :year')
            ->andWhere('e.sourceType = :source')
            ->andWhere('e.debitAccount = :asset')
            ->setParameter('year', $year)
            ->setParameter('source', BookingEntry::SOURCE_OPENING_BALANCE)
            ->setParameter('asset', $assetAccount)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Returns the lowest document number used in the given batch's year, or 1 if no entries exist.
     */
    public function getMinDocumentNumber(BookingBatch $batch): int
    {
        $result = $this->createQueryBuilder('e')
            ->select('MIN(e.documentNumber)')
            ->where('e.bookingBatch = :batch')
            ->setParameter('batch', $batch)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) ($result ?? 1);
    }
}
