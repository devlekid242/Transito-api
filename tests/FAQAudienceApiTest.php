<?php

declare(strict_types=1);

namespace App\Tests;

use App\Controller\Admin\AdminSupportController;
use App\Controller\FaqController;
use App\Entity\Admin;
use App\Entity\FAQ;
use App\Entity\FAQAudience;
use App\Entity\User;
use App\Repository\AgentRepository;
use App\Repository\FAQRepository;
use App\Repository\SupportResponseRepository;
use App\Repository\SupportTicketRepository;
use App\Repository\UserRepository;
use App\Security\AdminRoleVoter;
use App\Service\AdminNotificationHelper;
use App\Service\NotificationBroadcastService;
use App\Service\SidebarBadgeBroadcastService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\DBAL\DriverManager;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\SerializerInterface;

final class FAQAudienceApiTest extends TestCase
{
    public function testPublicListAddsActiveAndAudiencePredicatesAndReturnsShortCache(): void
    {
        $travelersFaq = (new FAQ())
            ->setQuestion('Voyageur')
            ->setAnswer('Réponse')
            ->setAudience(FAQAudience::TRAVELER);
        $allFaq = (new FAQ())
            ->setQuestion('Tous')
            ->setAnswer('Réponse')
            ->setAudience(FAQAudience::ALL);

        $query = $this->createMock(Query::class);
        $query->expects(self::once())->method('getResult')->willReturn([$travelersFaq, $allFaq]);
        $queryBuilder = $this->createMock(QueryBuilder::class);
        $whereClauses = [];
        $parameters = [];
        $queryBuilder->expects(self::exactly(2))->method('andWhere')
            ->willReturnCallback(static function (string $where) use (&$whereClauses, $queryBuilder): QueryBuilder {
                $whereClauses[] = $where;
                return $queryBuilder;
            });
        $queryBuilder->expects(self::exactly(2))->method('setParameter')
            ->willReturnCallback(static function (string $name, mixed $value) use (&$parameters, $queryBuilder): QueryBuilder {
                $parameters[$name] = $value;
                return $queryBuilder;
            });
        $queryBuilder->method('orderBy')->willReturnSelf();
        $queryBuilder->method('addOrderBy')->willReturnSelf();
        $queryBuilder->method('setFirstResult')->willReturnSelf();
        $queryBuilder->method('setMaxResults')->willReturnSelf();
        $queryBuilder->method('getQuery')->willReturn($query);

        $repository = $this->createMock(FAQRepository::class);
        $repository->expects(self::once())->method('createQueryBuilder')
            ->with('f')->willReturn($queryBuilder);

        $request = Request::create('/api/faqs?audience=TRAVELER');
        $controller = new FaqController($repository);
        $controller->setContainer(new Container());
        $response = $controller->index($request);
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertContains('f.isActive = :active', $whereClauses);
        self::assertSame(true, $parameters['active']);
        self::assertSame(['TRAVELER', 'ALL'], $parameters['audiences']);
        self::assertSame(['TRAVELER', 'ALL'], array_column($payload['data'], 'audience'));
        self::assertSame('max-age=60, public', $response->headers->get('Cache-Control'));
        self::assertNotEmpty($response->getEtag());
    }

    public function testPublicTravelerListExcludesInactiveAndOtherAudienceFaqs(): void
    {
        $configuration = ORMSetup::createAttributeMetadataConfiguration(
            [dirname(__DIR__) . '/src/Entity'],
            true,
        );
        $configuration->setUseSchemaEditorApi(true);
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ], $configuration);
        $entityManager = new EntityManager($connection, $configuration);
        (new SchemaTool($entityManager))->createSchema([
            $entityManager->getClassMetadata(FAQ::class),
        ]);

        foreach ([
            (new FAQ())->setQuestion('Voyageur actif')->setAnswer('Réponse')->setAudience(FAQAudience::TRAVELER),
            (new FAQ())->setQuestion('Tous actif')->setAnswer('Réponse')->setAudience(FAQAudience::ALL),
            (new FAQ())->setQuestion('Agence active')->setAnswer('Réponse')->setAudience(FAQAudience::AGENCY),
            (new FAQ())->setQuestion('Voyageur inactif')->setAnswer('Réponse')
                ->setAudience(FAQAudience::TRAVELER)->setIsActive(false),
        ] as $faq) {
            $entityManager->persist($faq);
        }
        $entityManager->flush();

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->with(FAQ::class)->willReturn($entityManager);
        $controller = new FaqController(new FAQRepository($registry));
        $controller->setContainer(new Container());

        try {
            $response = $controller->index(Request::create('/api/faqs?audience=TRAVELER'));
            $payload = json_decode((string) $response->getContent(), true);

            self::assertSame(
                ['Tous actif', 'Voyageur actif'],
                array_column($payload['data'], 'question'),
            );
            self::assertSame(['ALL', 'TRAVELER'], array_column($payload['data'], 'audience'));
        } finally {
            $entityManager->close();
        }
    }

    public function testPublicListRejectsUnknownAudience(): void
    {
        $repository = $this->createMock(FAQRepository::class);
        $repository->expects(self::never())->method('createQueryBuilder');

        $controller = new FaqController($repository);
        $controller->setContainer(new Container());
        $response = $controller->index(Request::create('/api/faqs?audience=STAFF'));

        self::assertSame(422, $response->getStatusCode());
        self::assertArrayHasKey(
            'audience',
            json_decode((string) $response->getContent(), true)['errors'],
        );
    }

    public function testPublicAudienceFilterIncludesAllForAgencies(): void
    {
        $query = $this->createMock(Query::class);
        $query->method('getResult')->willReturn([]);
        $queryBuilder = $this->createMock(QueryBuilder::class);
        $whereClauses = [];
        $parameters = [];
        $queryBuilder->method('andWhere')->willReturnCallback(
            static function (string $where) use (&$whereClauses, $queryBuilder): QueryBuilder {
                $whereClauses[] = $where;
                return $queryBuilder;
            },
        );
        $queryBuilder->method('setParameter')->willReturnCallback(
            static function (string $name, mixed $value) use (&$parameters, $queryBuilder): QueryBuilder {
                $parameters[$name] = $value;
                return $queryBuilder;
            },
        );
        $queryBuilder->method('orderBy')->willReturnSelf();
        $queryBuilder->method('addOrderBy')->willReturnSelf();
        $queryBuilder->method('setFirstResult')->willReturnSelf();
        $queryBuilder->method('setMaxResults')->willReturnSelf();
        $queryBuilder->method('getQuery')->willReturn($query);

        $repository = $this->createMock(FAQRepository::class);
        $repository->method('createQueryBuilder')->willReturn($queryBuilder);
        $controller = new FaqController($repository);
        $controller->setContainer(new Container());
        $controller->index(Request::create('/api/faqs?audience=AGENCY'));

        self::assertContains('f.audience IN (:audiences)', $whereClauses);
        self::assertSame(['AGENCY', 'ALL'], $parameters['audiences']);
    }

    public function testAdminRejectsInvalidAudienceAndDefaultsNewFaqToAll(): void
    {
        $repository = $this->createMock(FAQRepository::class);
        $repository->expects(self::never())->method('createQueryBuilder');
        $listResponse = $this->adminController(
            $this->createMock(EntityManagerInterface::class),
            $repository,
        )->getAllFAQs(Request::create('/api/admin/support/faqs?audience=STAFF'));
        self::assertSame(422, $listResponse->getStatusCode());

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $repository = $this->createMock(FAQRepository::class);
        $controller = $this->adminController($entityManager, $repository);
        $invalidRequest = Request::create('/api/admin/support/faqs', 'POST', server: [], content: json_encode([
            'question' => 'Question',
            'answer' => 'Réponse',
            'audience' => 'STAFF',
        ]));

        $entityManager->expects(self::never())->method('persist');
        $invalidResponse = $controller->createFAQ($invalidRequest);
        self::assertSame(422, $invalidResponse->getStatusCode());

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('persist')
            ->with(self::callback(static fn (FAQ $faq): bool => $faq->getAudience() === FAQAudience::ALL));
        $entityManager->expects(self::once())->method('flush');
        $controller = $this->adminController($entityManager, $repository);
        $validRequest = Request::create('/api/admin/support/faqs', 'POST', server: [], content: json_encode([
            'question' => 'Question',
            'answer' => 'Réponse',
        ]));

        $response = $controller->createFAQ($validRequest);
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('ALL', $payload['faq']['audience']);
    }

    public function testAdminUpdateRejectsInvalidAudienceAndSupportVoterAllowsOnlySupportOrSuperAdmin(): void
    {
        $faq = (new FAQ())->setQuestion('Question')->setAnswer('Réponse');
        $repository = $this->createMock(FAQRepository::class);
        $repository->method('find')->with(1)->willReturn($faq);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('flush');

        $response = $this->adminController($entityManager, $repository)
            ->updateFAQ(1, Request::create('/api/admin/support/faqs/1', 'PUT', server: [], content: json_encode([
                'audience' => 'STAFF',
            ])));

        self::assertSame(422, $response->getStatusCode());
        $attribute = (new \ReflectionClass(AdminSupportController::class))
            ->getAttributes(IsGranted::class)[0]
            ->newInstance();
        self::assertSame(AdminRoleVoter::SUPPORT, $attribute->attribute);

        foreach ([
            'SUPPORT_ADMIN' => VoterInterface::ACCESS_GRANTED,
            'SUPER_ADMIN' => VoterInterface::ACCESS_GRANTED,
            'FINANCE_ADMIN' => VoterInterface::ACCESS_DENIED,
        ] as $role => $expectedVote) {
            $user = new User();
            $user->setAdmin((new Admin())->setAdminRole($role)->setStatus('active'));
            $token = $this->createMock(TokenInterface::class);
            $token->method('getUser')->willReturn($user);
            self::assertSame(
                $expectedVote,
                (new AdminRoleVoter())->vote($token, null, [AdminRoleVoter::SUPPORT]),
            );
        }
    }

    private function adminController(
        EntityManagerInterface $entityManager,
        FAQRepository $faqRepository,
    ): AdminSupportController {
        $controller = new AdminSupportController(
            $entityManager,
            $this->createMock(SerializerInterface::class),
            $this->createMock(SupportTicketRepository::class),
            $this->createMock(SupportResponseRepository::class),
            $faqRepository,
            $this->createMock(NotificationBroadcastService::class),
            $this->createMock(AdminNotificationHelper::class),
            $this->createMock(UserRepository::class),
            $this->createMock(AgentRepository::class),
            $this->createMock(SidebarBadgeBroadcastService::class),
        );
        $controller->setContainer(new Container());

        return $controller;
    }
}
