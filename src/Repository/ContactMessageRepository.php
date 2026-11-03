<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ContactMessage;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

final class ContactMessageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ContactMessage::class);
    }

    /**
     * @return array{items: list<ContactMessage>, total: int}
     */
    public function findPage(?string $status, string $search, int $page, int $limit): array
    {
        $queryBuilder = $this->createQueryBuilder('message');
        if ($status !== null) {
            $queryBuilder->andWhere('message.status = :status')->setParameter('status', $status);
        }
        if ($search !== '') {
            $queryBuilder
                ->andWhere('(LOWER(message.name) LIKE :search OR LOWER(message.email) LIKE :search OR LOWER(message.subject) LIKE :search OR LOWER(message.message) LIKE :search)')
                ->setParameter('search', '%' . strtolower($search) . '%');
        }

        $countQueryBuilder = clone $queryBuilder;
        $total = (int) $countQueryBuilder->select('COUNT(message.id)')->getQuery()->getSingleScalarResult();
        $items = $queryBuilder
            ->orderBy('message.createdAt', 'DESC')
            ->setFirstResult(($page - 1) * $limit)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return ['items' => $items, 'total' => $total];
    }
}
