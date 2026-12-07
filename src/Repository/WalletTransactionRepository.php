<?php

namespace App\Repository;

use App\Entity\WalletTransaction;
use App\Entity\Wallet;
use App\Service\XafAmount;
use DateTimeInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<WalletTransaction>
 */
class WalletTransactionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WalletTransaction::class);
    }

    /**
     * Revenus de la plateforme issus des frais de service des réservations.
     * Les revenus no-show et les mouvements administratifs sont exclus.
     */
    public function getPlatformEconomicRevenue(DateTimeInterface $startDate, DateTimeInterface $endDate): int
    {
        $result = $this->createQueryBuilder('wt')
            ->select('SUM(wt.amount) as total')
            ->join('wt.wallet', 'w')
            ->where('wt.source = :source')
            ->andWhere('w.type = :walletType')
            ->andWhere('wt.createdAt BETWEEN :start AND :end')
            ->setParameter('source', WalletTransaction::SOURCE_PLATFORM_FEE)
            ->setParameter('walletType', Wallet::TYPE_PLATFORM)
            ->setParameter('start', $startDate)
            ->setParameter('end', $endDate)
            ->getQuery()
            ->getSingleScalarResult();

        return XafAmount::parse($result ?? 0, 'walletTransactions.platformRevenue');
    }

    /**
     * Total des commissions récoltées par la plateforme
     */
    public function getPlatformRevenue(DateTimeInterface $startDate, DateTimeInterface $endDate): int
    {
        $result = $this->createQueryBuilder('wt')
            ->select('SUM(wt.amount) as total')
            ->join('wt.wallet', 'w')
            ->where('wt.source = :source')
            ->andWhere('w.type = :walletType')
            ->andWhere('wt.createdAt BETWEEN :start AND :end')
            ->setParameter('source', WalletTransaction::SOURCE_PLATFORM_FEE)
            ->setParameter('walletType', Wallet::TYPE_PLATFORM)
            ->setParameter('start', $startDate)
            ->setParameter('end', $endDate)
            ->getQuery()
            ->getSingleScalarResult();

        return XafAmount::parse($result ?? 0, 'walletTransactions.platformRevenue');
    }

    /**
     * Données du graphique basées sur l'extraction d'année/mois native DQL
     */
    public function getRevenueChartData(DateTimeInterface $startDate, DateTimeInterface $endDate, string $period = 'monthly'): array
    {
        $qb = $this->createQueryBuilder('wt')
            ->where('wt.source = :source')
            ->andWhere('wt.createdAt BETWEEN :start AND :end')
            ->setParameter('source', WalletTransaction::SOURCE_PLATFORM_FEE)
            ->setParameter('start', $startDate)
            ->setParameter('end', $endDate);

        if ($period === 'daily') {
            $qb->select("SUBSTRING(wt.createdAt, 1, 10) as period, SUM(wt.amount) as revenue");
        } else {
            $qb->select("SUBSTRING(wt.createdAt, 1, 7) as period, SUM(wt.amount) as revenue");
        }

        $results = $qb->groupBy('period')
            ->orderBy('period', 'ASC')
            ->getQuery()
            ->getResult();

        $labels = [];
        $revenueSeries = [];

        foreach ($results as $row) {
            $labels[] = (string) $row['period'];
            $revenueSeries[] = XafAmount::parse($row['revenue'] ?? 0, 'walletTransactions.revenueSeries');
        }

        return [
            'labels' => $labels,
            'revenueSeries' => $revenueSeries,
        ];
    }


    public function getGroupByExpression(string $period, string $alias = 'wt'): string
    {
        return match ($period) {
            'daily' => sprintf('SUBSTRING(%s.createdAt, 1, 10)', $alias),
            'weekly' => sprintf('SUBSTRING(%s.createdAt, 1, 7)', $alias),
            'monthly' => sprintf('SUBSTRING(%s.createdAt, 1, 7)', $alias),
            default => sprintf('SUBSTRING(%s.createdAt, 1, 7)', $alias),
        };
    }

    /**
     * Get the date format based on period.
     */
    private function getDateFormat(string $period): string
    {
        switch ($period) {
            case 'daily':
                return 'Y-m-d';
            case 'weekly':
                return 'Y-W';
            case 'monthly':
            default:
                return 'Y-m';
        }
    }

    /**
     * Totaux et nombre de lignes par (source, type) pour un wallet.
     *
     * @return array<int, array{source: string, type: string, cnt: string|int, total: string|null}>
     */
    public function getSourceBreakdown(Wallet $wallet): array
    {
        return $this->createQueryBuilder('wt')
            ->select('wt.source AS source, wt.type AS type, COUNT(wt.id) AS cnt, SUM(wt.amount) AS total')
            ->where('wt.wallet = :wallet')
            ->setParameter('wallet', $wallet)
            ->groupBy('wt.source, wt.type')
            ->getQuery()
            ->getArrayResult();
    }
 
    /**
     * Ledger paginé d'un wallet avec filtres optionnels.
     *
     * @return array{items: WalletTransaction[], total: int}
     */
    public function findLedgerPage(
        Wallet $wallet,
        int $page,
        int $perPage,
        ?string $source = null,
        ?string $type = null,
        ?DateTimeInterface $from = null,
        ?DateTimeInterface $to = null
    ): array {
        $apply = function ($qb) use ($wallet, $source, $type, $from, $to) {
            $qb->where('wt.wallet = :wallet')->setParameter('wallet', $wallet);
            if ($source) {
                $qb->andWhere('wt.source = :source')->setParameter('source', $source);
            }
            if ($type) {
                $qb->andWhere('wt.type = :type')->setParameter('type', $type);
            }
            if ($from) {
                $qb->andWhere('wt.createdAt >= :from')->setParameter('from', $from);
            }
            if ($to) {
                $qb->andWhere('wt.createdAt <= :to')->setParameter('to', $to);
            }
            return $qb;
        };
 
        $total = (int) $apply($this->createQueryBuilder('wt')->select('COUNT(wt.id)'))
            ->getQuery()
            ->getSingleScalarResult();
 
        $items = $apply($this->createQueryBuilder('wt')
                ->leftJoin('wt.admin', 'a')->addSelect('a'))
            ->orderBy('wt.createdAt', 'DESC')
            ->addOrderBy('wt.id', 'DESC')
            ->setFirstResult(($page - 1) * $perPage)
            ->setMaxResults($perPage)
            ->getQuery()
            ->getResult();
 
        return ['items' => $items, 'total' => $total];
    }
}
