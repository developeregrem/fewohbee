<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AccountingAccount;
use App\Entity\BankImportFingerprint;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BankImportFingerprint>
 */
class BankImportFingerprintRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BankImportFingerprint::class);
    }

    /**
     * Returns the subset of the given hashes whose fingerprint is linked to a
     * booking entry, i.e. the line was actually posted in an earlier import.
     * These must block a re-import to prevent a double booking.
     *
     * @param string[] $hashes
     *
     * @return string[]
     */
    public function findBookedHashes(AccountingAccount $bankAccount, array $hashes): array
    {
        return $this->findHashesByBookingState($bankAccount, $hashes, true);
    }

    /**
     * Returns the subset of the given hashes whose fingerprint has no booking
     * entry, i.e. the line was deliberately ignored in an earlier import. These
     * carry no double-booking risk and are re-offered, only marked as such.
     *
     * @param string[] $hashes
     *
     * @return string[]
     */
    public function findIgnoredHashes(AccountingAccount $bankAccount, array $hashes): array
    {
        return $this->findHashesByBookingState($bankAccount, $hashes, false);
    }

    /**
     * @param string[] $hashes
     *
     * @return string[]
     */
    private function findHashesByBookingState(AccountingAccount $bankAccount, array $hashes, bool $booked): array
    {
        if ([] === $hashes) {
            return [];
        }

        $qb = $this->createQueryBuilder('f')
            ->select('f.rawHash')
            ->andWhere('f.bankAccount = :account')
            ->andWhere('f.rawHash IN (:hashes)')
            ->setParameter('account', $bankAccount)
            ->setParameter('hashes', $hashes);

        $qb->andWhere($booked ? 'f.bookingEntry IS NOT NULL' : 'f.bookingEntry IS NULL');

        $rows = $qb->getQuery()->getScalarResult();

        return array_column($rows, 'rawHash');
    }

    public function findByHash(AccountingAccount $bankAccount, string $hash): ?BankImportFingerprint
    {
        return $this->findOneBy([
            'bankAccount' => $bankAccount,
            'rawHash' => $hash,
        ]);
    }
}
