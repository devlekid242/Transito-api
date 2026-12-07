<?php

declare(strict_types=1);

namespace App\Tests;

use App\Controller\Partner\PartnerFinanceController;
use App\Entity\Agent;
use App\Entity\Agency;
use App\Entity\PaymentLog;
use App\Entity\Ticket;
use App\Entity\User;
use App\Entity\Wallet;
use App\Entity\WithdrawalRequest;
use App\Repository\AgentRepository;
use App\Repository\PaymentLogRepository;
use App\Repository\TicketRepository;
use App\Service\WalletService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class PartnerWithdrawalIsolationTest extends TestCase
{
    public function testPartnerCannotReadAnotherAgencysWithdrawal(): void
    {
        $user = new User();
        $ownAgency = $this->createMock(Agency::class);
        $ownAgency->method('getId')->willReturn(101);
        $otherAgency = $this->createMock(Agency::class);
        $otherAgency->method('getId')->willReturn(202);

        $agent = $this->createMock(Agent::class);
        $agent->method('getAgency')->willReturn($ownAgency);
        $agentRepository = $this->createMock(EntityRepository::class);
        $agentRepository->method('findOneBy')->with(['user' => $user])->willReturn($agent);

        $withdrawal = $this->createMock(WithdrawalRequest::class);
        $withdrawal->method('getAgency')->willReturn($otherAgency);
        $withdrawalRepository = $this->createMock(EntityRepository::class);
        $withdrawalRepository->method('find')->with(55)->willReturn($withdrawal);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturnCallback(
            static function (string $entityClass) use ($agentRepository, $withdrawalRepository): EntityRepository {
                return match ($entityClass) {
                Agent::class => $agentRepository,
                WithdrawalRequest::class => $withdrawalRepository,
                default => throw new \LogicException('Unexpected repository: ' . $entityClass),
                };
            }
        );

        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage->method('getToken')->willReturn(new UsernamePasswordToken($user, 'api', ['ROLE_PARTNER']));
        $container = new Container();
        $container->set('security.token_storage', $tokenStorage);

        $controller = new PartnerFinanceController(
            $entityManager,
            $this->createMock(PaymentLogRepository::class),
            $this->createMock(AgentRepository::class),
            $this->createMock(WalletService::class),
            $this->createMock(TicketRepository::class),
            $this->createMock(\App\Service\AdminNotificationService::class),
            new \App\Service\MobileMoney\PaymentProviderResolver(),
        );
        $controller->setContainer($container);

        self::assertSame(404, $controller->getWithdrawal(55)->getStatusCode());
    }
}
