<?php

declare(strict_types=1);

namespace App\Tests;

use App\Controller\Admin\AdminRefundController;
use App\Entity\AuditLog;
use App\Entity\Admin;
use App\Entity\PaymentLog;
use App\Entity\RefundRequest;
use App\Entity\User;
use App\Repository\RefundRequestRepository;
use App\Security\AdminRoleVoter;
use App\Service\AuditLoggerInterface;
use App\Service\DomainStateTransitionService;
use App\Service\LatePaymentRefundService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class LatePaymentRefundAdminTest extends TestCase
{
    public function testLateRefundCompletionIsAuditedIdempotentAndDoesNotPersistWalletEntries(): void
    {
        $refund = $this->createLateRefund();
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())
            ->method('getConnection')
            ->willReturn($connection);
        $entityManager->expects(self::once())
            ->method('find')
            ->with(RefundRequest::class, 42, LockMode::PESSIMISTIC_WRITE)
            ->willReturn($refund);
        $entityManager->expects(self::once())
            ->method('getRepository')
            ->with(RefundRequest::class)
            ->willReturn($this->createRefundRepositoryReturning(null));
        $persisted = [];
        $entityManager->expects(self::exactly(2))
            ->method('persist')
            ->willReturnCallback(static function (object $entity) use (&$persisted): void {
                $persisted[] = $entity;
            });
        $entityManager->expects(self::once())->method('flush');

        $auditLogger = $this->createMock(AuditLoggerInterface::class);
        $auditLogger->expects(self::once())
            ->method('record')
            ->with(
                'LATE_PAYMENT_REFUND_MARKED_REFUNDED',
                'RefundRequest',
                '42',
                self::anything(),
                self::callback(static fn (array $after): bool =>
                    $after['refundProviderReference'] === 'refund-ref-42'
                    && $after['paymentStatus'] === 'REFUNDED'
                    && $after['adminNote'] === 'Remboursement fournisseur confirmé'
                ),
                ['source' => 'admin.refund.mark-late-refunded'],
            )
            ->willReturn(new AuditLog());

        $service = new LatePaymentRefundService(
            $entityManager,
            new DomainStateTransitionService(),
            $auditLogger,
        );
        $result = $service->markAsRefunded(
            42,
            'refund-ref-42',
            new \DateTimeImmutable('2026-10-20T12:00:00+00:00'),
            'Remboursement fournisseur confirmé',
            new User(),
        );

        self::assertFalse($result['idempotent']);
        self::assertSame(RefundRequest::STATUS_COMPLETED, $refund->getStatus());
        self::assertSame('REFUNDED', $refund->getPaymentLog()?->getStatus());
        self::assertSame('refund-ref-42', $refund->getRefundProviderReference());
        self::assertSame('2026-10-20T12:00:00+00:00', $refund->getRefundProviderPaidAt()?->format(\DateTimeInterface::ATOM));
        self::assertSame('2500.00', $refund->getRefundedAmount());
        self::assertCount(2, $persisted);
        self::assertContainsOnlyInstancesOf(RefundRequest::class, [$persisted[0]]);
        self::assertInstanceOf(PaymentLog::class, $persisted[1]);
    }

    public function testReplayOfSameSupplierReferenceIsIdempotentWithoutAnotherAuditOrWrite(): void
    {
        $refund = $this->createLateRefund();
        $refund
            ->setStatus(RefundRequest::STATUS_COMPLETED)
            ->setRefundProviderReference('refund-ref-42')
            ->setProcessedAt(new \DateTimeImmutable('2026-10-20T12:00:00+00:00'));

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('getConnection')->willReturn($connection);
        $entityManager->expects(self::once())->method('find')->willReturn($refund);
        $entityManager->expects(self::never())->method('getRepository');
        $entityManager->expects(self::never())->method('persist');
        $entityManager->expects(self::never())->method('flush');
        $auditLogger = $this->createMock(AuditLoggerInterface::class);
        $auditLogger->expects(self::never())->method('record');

        $service = new LatePaymentRefundService(
            $entityManager,
            new DomainStateTransitionService(),
            $auditLogger,
        );
        $result = $service->markAsRefunded(
            42,
            'refund-ref-42',
            new \DateTimeImmutable('2026-10-20T12:00:00+00:00'),
            'Rejeu',
            new User(),
        );

        self::assertTrue($result['idempotent']);
        self::assertSame(RefundRequest::STATUS_COMPLETED, $refund->getStatus());
    }

    public function testOnlySuperAdminIsGrantedTheLateRefundAction(): void
    {
        $method = new \ReflectionMethod(AdminRefundController::class, 'markLateRefundAsRefunded');
        $attributes = $method->getAttributes(IsGranted::class);
        self::assertCount(1, $attributes);
        self::assertSame(AdminRoleVoter::SUPER, $attributes[0]->getArguments()[0]);

        $voter = new AdminRoleVoter();
        $superUser = (new User())->setAdmin((new Admin())->setAdminRole('SUPER_ADMIN'));
        $financeUser = (new User())->setAdmin((new Admin())->setAdminRole('FINANCE_ADMIN'));
        $superToken = new UsernamePasswordToken($superUser, 'main', []);
        $financeToken = new UsernamePasswordToken($financeUser, 'main', []);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($superToken, null, [AdminRoleVoter::SUPER]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($financeToken, null, [AdminRoleVoter::SUPER]));
    }

    public function testLateRefundCannotUseAgencyDebitOrRejectionEndpoints(): void
    {
        $refund = $this->createLateRefund();
        $repository = $this->getMockBuilder(EntityRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['find'])
            ->getMock();
        $repository->expects(self::exactly(3))->method('find')->with(42)->willReturn($refund);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::exactly(3))
            ->method('getRepository')
            ->with(RefundRequest::class)
            ->willReturn($repository);

        $controller = (new \ReflectionClass(AdminRefundController::class))->newInstanceWithoutConstructor();
        $entityManagerProperty = new \ReflectionProperty(AdminRefundController::class, 'em');
        $entityManagerProperty->setValue($controller, $entityManager);

        $responses = [
            $controller->processStandard(42, Request::create('/')),
            $controller->processForced(42, Request::create('/')),
            $controller->reject(42, Request::create('/')),
        ];

        foreach ($responses as $response) {
            self::assertSame(409, $response->getStatusCode());
        }
    }

    public function testLateAndNormalRefundTypesAreDistinguishedForApiResponses(): void
    {
        $controller = (new \ReflectionClass(AdminRefundController::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(AdminRefundController::class, 'refundType');
        $method->setAccessible(true);
        $detailsMethod = new \ReflectionMethod(AdminRefundController::class, 'latePaymentDetails');
        $detailsMethod->setAccessible(true);

        $normalRefund = new RefundRequest();
        $lateRefund = $this->createLateRefund();

        self::assertSame('normal', $method->invoke($controller, $normalRefund));
        self::assertSame('late', $method->invoke($controller, $lateRefund));
        $details = $detailsMethod->invoke($controller, $lateRefund);
        self::assertSame([
            'providerReference' => 'payment-ref-42',
            'amount' => '2500.00',
            'payerPhone' => 'payer-number',
            'paidAt' => $lateRefund->getPaymentLog()?->getProviderPaidAt()?->format(\DateTimeInterface::ATOM),
            'reservationExpiredAt' => $lateRefund->getPaymentLog()?->getReservationExpiredAt()?->format(\DateTimeInterface::ATOM),
            'refundProviderReference' => null,
            'refundProviderPaidAt' => null,
        ], array_diff_key($details, ['ageHours' => true]));
        self::assertIsFloat($details['ageHours']);
    }

    public function testPendingLateRefundTotalIsReturnedAsExactDecimalString(): void
    {
        $repository = $this->getMockBuilder(RefundRequestRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['createQueryBuilder'])
            ->getMock();
        $queryBuilder = $this->getMockBuilder(QueryBuilder::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['select', 'join', 'where', 'andWhere', 'setParameter', 'getQuery'])
            ->getMock();
        $query = $this->getMockBuilder(Query::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getSingleScalarResult'])
            ->getMock();

        $repository->expects(self::once())->method('createQueryBuilder')->with('rr')->willReturn($queryBuilder);
        $queryBuilder->method('select')->with('COALESCE(SUM(rr.requestedAmount), 0)')->willReturnSelf();
        $queryBuilder->method('join')->with('rr.paymentLog', 'pl')->willReturnSelf();
        $queryBuilder->method('where')->with('rr.status = :status')->willReturnSelf();
        $queryBuilder->method('andWhere')->with('pl.latePaymentRefund = :latePaymentRefund')->willReturnSelf();
        $parameters = [];
        $queryBuilder->expects(self::exactly(2))
            ->method('setParameter')
            ->willReturnCallback(static function (string $name, mixed $value) use (&$parameters, $queryBuilder): QueryBuilder {
                $parameters[$name] = $value;
                return $queryBuilder;
            });
        $queryBuilder->method('getQuery')->willReturn($query);
        $query->expects(self::once())->method('getSingleScalarResult')->willReturn('1750.35');

        self::assertSame('1750.35', $repository->getPendingLateRefundsAmount());
        self::assertSame([
            'status' => RefundRequest::STATUS_PENDING,
            'latePaymentRefund' => true,
        ], $parameters);
    }

    private function createLateRefund(): RefundRequest
    {
        $payer = (new User())->setPhoneNumber('payer-number');
        $paymentLog = (new PaymentLog())
            ->setStatus('REFUND_PENDING')
            ->setLatePaymentRefund(true)
            ->setUser($payer)
            ->setProviderReference('payment-ref-42')
            ->setAmount('2500.00')
            ->setProviderPaidAt(new \DateTimeImmutable('2026-10-20T12:00:00+00:00'))
            ->setReservationExpiredAt(new \DateTimeImmutable('2026-10-20T11:30:00+00:00'));

        $refund = (new RefundRequest())
            ->setPaymentLog($paymentLog)
            ->setRequestedAmount('2500.00');
        $id = new \ReflectionProperty(RefundRequest::class, 'id');
        $id->setValue($refund, 42);

        return $refund;
    }

    private function createRefundRepositoryReturning(?RefundRequest $refund): EntityRepository
    {
        $repository = $this->getMockBuilder(EntityRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findOneBy'])
            ->getMock();
        $repository->expects(self::once())
            ->method('findOneBy')
            ->with(['refundProviderReference' => 'refund-ref-42'])
            ->willReturn($refund);

        return $repository;
    }
}
