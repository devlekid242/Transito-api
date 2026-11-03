<?php

namespace App\Repository;

use App\Entity\City;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<City>
 */
class CityRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, City::class);
    }

    public function findActiveByName(string $name): ?City
    {
        return $this->createQueryBuilder('city')
            ->andWhere('LOWER(city.name) = :name')
            ->andWhere('city.isActive = 1')
            ->setParameter('name', strtolower(trim($name)))
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return list<City>
     */
    public function findActivePublicPage(int $limit, int $offset): array
    {
        return $this->createQueryBuilder('city')
            ->andWhere('city.isActive = 1')
            ->andWhere('city.showOnSite = 1')
            ->addSelect('CASE WHEN city.siteDisplayOrder IS NULL THEN 1 ELSE 0 END AS HIDDEN orderIsNull')
            ->orderBy('orderIsNull', 'ASC')
            ->addOrderBy('city.siteDisplayOrder', 'ASC')
            ->addOrderBy('city.id', 'ASC')
            ->setMaxResults($limit)
            ->setFirstResult($offset)
            ->getQuery()
            ->getResult();
    }

    public function countActiveForSite(): int
    {
        return (int) $this->createQueryBuilder('city')
            ->select('COUNT(city.id)')
            ->andWhere('city.isActive = 1')
            ->andWhere('city.showOnSite = 1')
            ->getQuery()
            ->getSingleScalarResult();
    }

//    /**
//     * @return City[] Returns an array of City objects
//     */
//    public function findByExampleField($value): array
//    {
//        return $this->createQueryBuilder('c')
//            ->andWhere('c.exampleField = :val')
//            ->setParameter('val', $value)
//            ->orderBy('c.id', 'ASC')
//            ->setMaxResults(10)
//            ->getQuery()
//            ->getResult()
//        ;
//    }

//    public function findOneBySomeField($value): ?City
//    {
//        return $this->createQueryBuilder('c')
//            ->andWhere('c.exampleField = :val')
//            ->setParameter('val', $value)
//            ->getQuery()
//            ->getOneOrNullResult()
//        ;
//    }
}
