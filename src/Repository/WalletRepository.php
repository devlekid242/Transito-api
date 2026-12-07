<?php

namespace App\Repository;

use App\Entity\Wallet;
use App\Service\XafAmount;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Wallet>
 */
class WalletRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Wallet::class);
    }

    /**
     * Get total reserved balance across all wallets.
     */
    public function getTotalReservedBalance(): int
    {
        $result = $this->createQueryBuilder('w')
            ->select('SUM(w.reservedBalance) as total')
            ->getQuery()
            ->getSingleScalarResult();

        return XafAmount::parse($result ?? 0, 'wallets.totalReserved');
    }

    /** 
     * Get total balance across all wallets (available + reserved + blocked).
     */
    public function getTotalBalance(): int
    {
        $result = $this->createQueryBuilder('w')
            ->select('SUM(w.reservedBalance + w.availableBalance + w.blockedBalance) as total')
            ->getQuery()
            ->getSingleScalarResult();

        return XafAmount::parse($result ?? 0, 'wallets.total');
    }

    /**
     * Get total available balance across all agency wallets.
     */
    public function getTotalAvailableBalance(): int
    {
        $result = $this->createQueryBuilder('w')
            ->select('SUM(w.availableBalance) as total')
            ->where('w.type = :type')
            ->setParameter('type', Wallet::TYPE_AGENCY)
            ->getQuery()
            ->getSingleScalarResult();

        return XafAmount::parse($result ?? 0, 'wallets.totalAvailable');
    }


    /** Return the platform wallet balance pockets without mixing agency funds. */
    public function getPlatformWalletSummary(): array
    {
        $row = $this->createQueryBuilder('w')
            ->select('w.id AS id, w.availableBalance AS available, w.blockedBalance AS blocked, w.reservedBalance AS reserved, w.totalEarned AS earned, w.totalWithdrawn AS withdrawn')
            ->where('w.type = :type')
            ->setParameter('type', Wallet::TYPE_PLATFORM)
            ->getQuery()
            ->getOneOrNullResult();

        if (!$row) {
            return [
                'id' => null, 'available' => 0, 'blocked' => 0,
                'reserved' => 0, 'earned' => 0, 'withdrawn' => 0,
            ];
        }

        return [
            'id' => $row['id'],
            'available' => XafAmount::parse($row['available'] ?? 0, 'platformWallet.available'),
            'blocked' => XafAmount::parse($row['blocked'] ?? 0, 'platformWallet.blocked'),
            'reserved' => XafAmount::parse($row['reserved'] ?? 0, 'platformWallet.reserved'),
            'earned' => XafAmount::parse($row['earned'] ?? 0, 'platformWallet.earned'),
            'withdrawn' => XafAmount::parse($row['withdrawn'] ?? 0, 'platformWallet.withdrawn'),
        ];
    }

    /**
     * Find agencies with low available balance.
     */
    public function findAgenciesWithLowBalance(int $threshold): array
    {
        return $this->createQueryBuilder('w')
            ->select('w', 'a')
            ->join('w.agency', 'a')
            ->where('w.type = :type')
            ->andWhere('w.availableBalance < :threshold')
            ->setParameter('type', Wallet::TYPE_AGENCY)
            ->setParameter('threshold', $threshold)
            ->getQuery()
            ->getResult();
    }

    /**
     * Get total blocked balance across all agency wallets.
     */
    public function getTotalBlockedBalance(): int
    {
        $result = $this->createQueryBuilder('w')
            ->select('SUM(w.blockedBalance) as total')
            ->where('w.type = :type')
            ->setParameter('type', Wallet::TYPE_AGENCY)
            ->getQuery()
            ->getSingleScalarResult();

        return XafAmount::parse($result ?? 0, 'wallets.totalBlocked');
    }

    /**
     * Get all agency wallets with their balance summaries
     */
    public function findAllAgencyWalletsWithSummary(
        RefundRequestRepository $refundRequestRepository,
        TicketRepository $ticketRepository,
        WithdrawalRequestRepository $withdrawalRequestRepository
    ): array {
        $wallets = $this->createQueryBuilder('w')
            ->select('w', 'a')
            ->join('w.agency', 'a')
            ->where('w.type = :type')
            ->setParameter('type', Wallet::TYPE_AGENCY)
            ->orderBy('a.name', 'ASC')
            ->getQuery()
            ->getResult();

        $result = [];
        foreach ($wallets as $wallet) {
            $agency = $wallet->getAgency();

            if ($agency) {
                $pendingRefunds = $refundRequestRepository->getPendingRefundsAmountForAgency($agency);
                $unvalidatedTickets = $ticketRepository->getUnvalidatedTicketsAmountForAgency($agency);
                $pendingWithdrawalsAmount = $withdrawalRequestRepository->getPendingWithdrawalsAmountForAgency($agency);

                $result[] = [
                    'wallet' => $wallet,
                    'agency' => $agency,
                    'available' => $wallet->getAvailableBalance(),
                    'reserved' => $wallet->getReservedBalance(),
                    'blocked' => $wallet->getBlockedBalance(),
                    'total' => $wallet->getTotalBalance(),
                    'totalEarned' => $wallet->getTotalEarned(),
                    'totalWithdrawn' => $wallet->getTotalWithdrawn(),
                    'frozen' => $wallet->isFrozen(),
                    'pendingWithdrawals' => $pendingWithdrawalsAmount,
                    'pendingRefunds' => $pendingRefunds,
                    'unvalidatedTickets' => $unvalidatedTickets,
                ];
            }
        }

        return $result;
    }
}
