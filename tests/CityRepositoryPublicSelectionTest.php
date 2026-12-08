<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\City;
use App\Repository\CityRepository;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;

final class CityRepositoryPublicSelectionTest extends TestCase
{
    public function testOnlyActiveSiteVisibleCitiesAreReturnedInConfiguredOrder(): void
    {
        $configuration = ORMSetup::createAttributeMetadataConfiguration(
            [dirname(__DIR__) . '/src/Entity'],
            true,
        );
        $configuration->setUseSchemaEditorApi(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $entityManager = new EntityManager($connection, $configuration);
        (new SchemaTool($entityManager))->createSchema([$entityManager->getClassMetadata(City::class)]);

        foreach ([
            (new City())->setName('Zeta')->setIsActive(1)->setShowOnSite(true)->setSiteDisplayOrder(2),
            (new City())->setName('Alpha')->setIsActive(1)->setShowOnSite(true)->setSiteDisplayOrder(1),
            (new City())->setName('Zulu')->setIsActive(1)->setShowOnSite(true),
            (new City())->setName('Beta')->setIsActive(1)->setShowOnSite(true),
            (new City())->setName('Hidden')->setIsActive(1)->setShowOnSite(false)->setSiteDisplayOrder(0),
            (new City())->setName('Inactive')->setIsActive(0)->setShowOnSite(true)->setSiteDisplayOrder(0),
        ] as $city) {
            $entityManager->persist($city);
        }
        $entityManager->flush();

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->with(City::class)->willReturn($entityManager);
        $repository = new CityRepository($registry);

        try {
            $cities = $repository->findActivePublicPage(100, 0);

            self::assertSame([2, 1, 3, 4], array_map(
                static fn (City $city): ?int => $city->getId(),
                $cities,
            ));
            self::assertSame(['Alpha', 'Zeta', 'Zulu', 'Beta'], array_map(
                static fn (City $city): ?string => $city->getName(),
                $cities,
            ));
            self::assertSame(4, $repository->countActiveForSite());
        } finally {
            $entityManager->close();
        }
    }
}
