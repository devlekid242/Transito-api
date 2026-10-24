<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PayoutTransaction;
use App\Entity\RefundRequest;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PayoutTransaction>
 */
class PayoutTransactionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PayoutTransaction::class);
    }

    public function findActiveRefundAttempt(RefundRequest $refundRequest): ?PayoutTransaction
    {
        $attempts = $this->createQueryBuilder('p')
            ->where('p.refundRequest = :refundRequest')
            ->andWhere('p.purpose = :purpose')
            ->andWhere('p.status IN (:statuses)')
            ->setParameter('refundRequest', $refundRequest)
            ->setParameter('purpose', PayoutTransaction::PURPOSE_REFUND)
            ->setParameter('statuses', [PayoutTransaction::STATUS_PENDING, PayoutTransaction::STATUS_SUCCESS])
            ->orderBy('p.createdAt', 'DESC')
            ->setMaxResults(2)
            ->getQuery()
            ->getResult();

        if (count($attempts) > 1) {
            throw new \DomainException(sprintf(
                'Plusieurs décaissements actifs existent déjà pour la demande de remboursement #%d; aucune nouvelle tentative ne sera envoyée.',
                $refundRequest->getId(),
            ));
        }

        return $attempts[0] ?? null;
    }

    public function findLatestRefundAttempt(RefundRequest $refundRequest): ?PayoutTransaction
    {
        return $this->createQueryBuilder('p')
            ->where('p.refundRequest = :refundRequest')
            ->andWhere('p.purpose = :purpose')
            ->setParameter('refundRequest', $refundRequest)
            ->setParameter('purpose', PayoutTransaction::PURPOSE_REFUND)
            ->orderBy('p.createdAt', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** @return PayoutTransaction[] */
    public function findPendingPayouts(): array
    {
        return $this->findBy(['status' => PayoutTransaction::STATUS_PENDING], ['createdAt' => 'ASC']);
    }
}
