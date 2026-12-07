<?php

declare(strict_types=1);

namespace App\Tests;

use App\Controller\Admin\AdminRefundController;
use App\Entity\Admin;
use App\Entity\AuditLog;
use App\Entity\PayoutTransaction;
use App\Entity\RefundRequest;
use App\Entity\User;
use App\Repository\PayoutTransactionRepository;
use App\Security\AdminRoleVoter;
use App\Service\AuditLoggerInterface;
use App\Service\AdminNotificationService;
use App\Service\MobileMoney\MobileMoneyException;
use App\Service\MobileMoney\MobileMoneyGatewayFactory;
use App\Service\MobileMoney\MobileMoneyGatewayInterface;
use App\Service\MobileMoney\MobileMoneyStatus;
use App\Service\PayoutService;
use App\Service\WalletService;
use App\Service\MomoFeeService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class PayoutServiceTest extends TestCase
{
    public function testRepeatedPayoutInvocationMakesOnlyOneProviderCall(): void
    {
        $refund = $this->refund();
        $gateway = $this->gateway();
        $gateway->expects(self::once())->method('transfer');
        [$service, $entityManager, $repository, $connection] = $this->service($gateway);

        $persisted = [];
        $searchCount = 0;
        $repository->expects(self::exactly(2))
            ->method('findActiveRefundAttempt')
            ->willReturnCallback(static function () use (&$persisted, &$searchCount): ?PayoutTransaction {
                return ++$searchCount === 1 ? null : $persisted[0];
            });
        $repository->expects(self::once())->method('findLatestRefundAttempt')->willReturn(null);
        $entityManager->expects(self::exactly(2))
            ->method('find')
            ->with(RefundRequest::class, 42, LockMode::PESSIMISTIC_WRITE)
            ->willReturn($refund);
        $entityManager->expects(self::once())
            ->method('persist')
            ->willReturnCallback(static function (PayoutTransaction $payout) use (&$persisted): void {
                $persisted[] = $payout;
            });
        $connection->expects(self::exactly(2))->method('beginTransaction');
        $connection->expects(self::exactly(2))->method('commit');

        $first = $service->payoutForRefund($refund, 'MTN_MOMO', 'payer-number', '120.00');
        $second = $service->payoutForRefund($refund, 'MTN_MOMO', 'payer-number', '120.00');

        self::assertSame($first, $second);
        self::assertSame(PayoutTransaction::STATUS_PENDING, $second->getStatus());
        self::assertSame($refund->getId(), $second->getActiveRefundRequestId());
    }

    public function testAmbiguousTransferTimeoutRemainsPendingAndIsNotAutomaticallyRetried(): void
    {
        $refund = $this->refund();
        $gateway = $this->gateway();
        $gateway->expects(self::once())
            ->method('transfer')
            ->willThrowException(new MobileMoneyException('Ambiguous transport result'));
        [$service, $entityManager, $repository, $connection] = $this->service($gateway);

        $persisted = [];
        $searchCount = 0;
        $repository->expects(self::exactly(2))
            ->method('findActiveRefundAttempt')
            ->willReturnCallback(static function () use (&$persisted, &$searchCount): ?PayoutTransaction {
                return ++$searchCount === 1 ? null : $persisted[0];
            });
        $repository->expects(self::once())->method('findLatestRefundAttempt')->willReturn(null);
        $entityManager->expects(self::exactly(2))->method('find')->willReturn($refund);
        $entityManager->expects(self::once())
            ->method('persist')
            ->willReturnCallback(static function (PayoutTransaction $payout) use (&$persisted): void {
                $persisted[] = $payout;
            });
        $connection->expects(self::exactly(2))->method('beginTransaction');
        $connection->expects(self::exactly(2))->method('commit');

        $first = $service->payoutForRefund($refund, 'MTN_MOMO', 'payer-number', '120.00');
        $second = $service->payoutForRefund($refund, 'MTN_MOMO', 'payer-number', '120.00');

        self::assertSame(PayoutTransaction::STATUS_PENDING, $first->getStatus());
        self::assertNotNull($first->getFailureReason());
        self::assertSame($first, $second);
    }

    public function testExplicitProviderBadRequestIsDefinitiveFailureAndReleasesSlot(): void
    {
        $refund = $this->refund();
        $gateway = $this->gateway();
        $gateway->expects(self::once())
            ->method('transfer')
            ->willThrowException(new MobileMoneyException('Recipient rejected', 0, null, 400));
        [$service, $entityManager, $repository, $connection] = $this->service($gateway);

        $persisted = [];
        $repository->expects(self::once())->method('findActiveRefundAttempt')->willReturn(null);
        $repository->expects(self::once())->method('findLatestRefundAttempt')->willReturn(null);
        $entityManager->expects(self::once())->method('find')->willReturn($refund);
        $entityManager->expects(self::once())
            ->method('persist')
            ->willReturnCallback(static function (PayoutTransaction $payout) use (&$persisted): void {
                $persisted[] = $payout;
            });
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');

        $payout = $service->payoutForRefund($refund, 'MTN_MOMO', 'payer-number', '120.00');

        self::assertSame(PayoutTransaction::STATUS_FAILED, $payout->getStatus());
        self::assertSame('Recipient rejected', $payout->getFailureReason());
        self::assertNull($payout->getActiveRefundRequestId());
        self::assertNotNull($payout->getProcessedAt());
        self::assertCount(1, $persisted);
    }

    public function testTimeoutAndConflictInitiationResponsesRemainPending(): void
    {
        foreach ([
            'timeout' => new MobileMoneyException('Transport timeout'),
            'conflict' => new MobileMoneyException('Reference already exists', 0, null, 409),
        ] as $exception) {
            $refund = $this->refund();
            $gateway = $this->gateway();
            $gateway->expects(self::once())->method('transfer')->willThrowException($exception);
            [$service, $entityManager, $repository, $connection] = $this->service($gateway);

            $persisted = [];
            $repository->expects(self::once())->method('findActiveRefundAttempt')->willReturn(null);
            $repository->expects(self::once())->method('findLatestRefundAttempt')->willReturn(null);
            $entityManager->expects(self::once())->method('find')->willReturn($refund);
            $entityManager->expects(self::once())
                ->method('persist')
                ->willReturnCallback(static function (PayoutTransaction $payout) use (&$persisted): void {
                    $persisted[] = $payout;
                });
            $connection->expects(self::once())->method('beginTransaction');
            $connection->expects(self::once())->method('commit');

            $payout = $service->payoutForRefund($refund, 'MTN_MOMO', 'payer-number', '120.00');

            self::assertSame(PayoutTransaction::STATUS_PENDING, $payout->getStatus());
            self::assertSame($refund->getId(), $payout->getActiveRefundRequestId());
            self::assertCount(1, $persisted);
        }
    }

    public function testNormalDispatchDoesNotAutomaticallyRetryAfterDefinitiveFailure(): void
    {
        $refund = $this->refund();
        $failed = (new PayoutTransaction())
            ->setPurpose(PayoutTransaction::PURPOSE_REFUND)
            ->setRefundRequest($refund)
            ->setOperator('MTN_MOMO')
            ->setRecipientMsisdn('payer-number')
            ->setAmount('120.00')
            ->setStatus(PayoutTransaction::STATUS_FAILED);
        $gateway = $this->gateway();
        $gateway->expects(self::never())->method('transfer');
        [$service, $entityManager, $repository, $connection] = $this->service($gateway);

        $entityManager->expects(self::once())->method('find')->willReturn($refund);
        $repository->expects(self::once())->method('findActiveRefundAttempt')->willReturn(null);
        $repository->expects(self::once())->method('findLatestRefundAttempt')->willReturn($failed);
        $entityManager->expects(self::never())->method('persist');
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('isTransactionActive')->willReturn(true);
        $connection->expects(self::once())->method('rollBack');

        try {
            $service->payoutForRefund($refund, 'MTN_MOMO', 'payer-number', '120.00');
            self::fail('A failed attempt must only be replayed through the explicit admin action.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('relance admin', $exception->getMessage());
        }
    }

    public function testSuccessfulPayoutIsReturnedWithoutAnotherProviderCall(): void
    {
        $refund = $this->refund();
        $successful = (new PayoutTransaction())
            ->setPurpose(PayoutTransaction::PURPOSE_REFUND)
            ->setRefundRequest($refund)
            ->setActiveRefundRequestId($refund->getId())
            ->setStatus(PayoutTransaction::STATUS_SUCCESS);
        $gateway = $this->gateway();
        $gateway->expects(self::never())->method('transfer');
        [$service, $entityManager, $repository, $connection] = $this->service($gateway);

        $entityManager->expects(self::once())->method('find')->willReturn($refund);
        $repository->expects(self::once())->method('findActiveRefundAttempt')->willReturn($successful);
        $repository->expects(self::never())->method('findLatestRefundAttempt');
        $entityManager->expects(self::never())->method('persist');
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');

        self::assertSame(
            $successful,
            $service->payoutForRefund($refund, 'MTN_MOMO', 'payer-number', '120.00'),
        );
    }

    public function testDefinitiveFailureCanBeExplicitlyRetriedWithoutAnotherAgencyDebit(): void
    {
        $refund = $this->refund();
        $previous = (new PayoutTransaction())
            ->setPurpose(PayoutTransaction::PURPOSE_REFUND)
            ->setRefundRequest($refund)
            ->setActiveRefundRequestId($refund->getId())
            ->setOperator('MTN_MOMO')
            ->setRecipientMsisdn('payer-number')
            ->setAmount('120.00')
            ->setStatus(PayoutTransaction::STATUS_FAILED);
        $gateway = $this->gateway();
        $persisted = [];
        $flushCount = 0;
        $committed = false;
        $gateway->expects(self::once())
            ->method('transfer')
            ->willReturnCallback(static function (string $referenceId) use (&$persisted, &$flushCount, &$committed): void {
                self::assertNotEmpty($persisted);
                self::assertSame($referenceId, $persisted[0]->getReference());
                self::assertGreaterThan(0, $flushCount);
                self::assertTrue($committed);
            });
        [$service, $entityManager, $repository, $connection, $walletService, $auditLogger] = $this->service($gateway);

        $repository->expects(self::once())->method('findLatestRefundAttempt')->willReturn($previous);
        $gateway->expects(self::once())
            ->method('getDisbursementStatus')
            ->with($previous->getReference())
            ->willReturn(new MobileMoneyStatus(MobileMoneyStatus::FAILED, 'supplier-ref', 'declined'));
        $entityManager->expects(self::once())
            ->method('find')
            ->with(RefundRequest::class, 42, LockMode::PESSIMISTIC_WRITE)
            ->willReturn($refund);
        $entityManager->expects(self::once())
            ->method('persist')
            ->willReturnCallback(static function (PayoutTransaction $payout) use (&$persisted): void {
                $persisted[] = $payout;
            });
        $entityManager->expects(self::atLeastOnce())
            ->method('flush')
            ->willReturnCallback(static function () use (&$flushCount): void {
                $flushCount++;
            });
        $walletService->expects(self::never())->method('debitForRefund');
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())
            ->method('commit')
            ->willReturnCallback(static function () use (&$committed): void {
                $committed = true;
            });
        $auditLogger->expects(self::exactly(3))
            ->method('record')
            ->willReturnCallback(static function (...$arguments): AuditLog {
                if ($arguments[0] === 'PAYOUT_ATTEMPT_CREATED') {
                    self::assertSame('admin', $arguments[6]);
                    self::assertSame(77, $arguments[7]);
                }
                return new AuditLog();
            });

        $admin = new User();
        $this->setId($admin, User::class, 77);
        $result = $service->retryFailedRefund($refund, $admin);

        self::assertFalse($result['idempotent']);
        self::assertNotSame($previous->getReference(), $result['payout']->getReference());
        self::assertSame(PayoutTransaction::STATUS_PENDING, $result['payout']->getStatus());
        self::assertSame($refund->getId(), $result['payout']->getActiveRefundRequestId());
    }

    public function testRetryReconcilesProviderSuccessAndPendingBeforeRefusing(): void
    {
        foreach ([MobileMoneyStatus::SUCCESS, MobileMoneyStatus::PENDING] as $providerStatus) {
            $refund = $this->refund();
            $previous = $this->previousFailedAttempt($refund);
            $gateway = $this->gateway();
            $gateway->expects(self::never())->method('transfer');
            $gateway->expects(self::once())
                ->method('getDisbursementStatus')
                ->with($previous->getReference())
                ->willReturn(new MobileMoneyStatus($providerStatus, 'supplier-ref', 'provider reason', '{"status":"result"}'));
            [$service, $entityManager, $repository, $connection, , $auditLogger, , $momoFeeService] = $this->service($gateway);

            $entityManager->expects(self::once())->method('find')->willReturn($refund);
            $repository->expects(self::once())->method('findLatestRefundAttempt')->willReturn($previous);
            $repository->expects(self::never())->method('findActiveRefundAttempt');
            $entityManager->expects(self::never())->method('persist');
            $auditLogger->expects(self::once())->method('record')->willReturn(new AuditLog());
            if ($providerStatus === MobileMoneyStatus::SUCCESS) {
                $momoFeeService->expects(self::once())->method('disbursementFee')->willReturn('0.00');
            }
            $connection->expects(self::once())->method('beginTransaction');
            $connection->expects(self::once())->method('commit');

            try {
                $service->retryFailedRefund($refund, new User());
                self::fail('A provider PENDING or SUCCESS result must block retry.');
            } catch (\DomainException $exception) {
                self::assertStringContainsString('fournisseur indique', $exception->getMessage());
            }

            self::assertSame($providerStatus, $previous->getStatus());
            self::assertSame('supplier-ref', $previous->getProviderReference());
            self::assertSame($refund->getId(), $previous->getActiveRefundRequestId());
        }
    }

    public function testRetryDoesNotProceedWhenProviderStatusCannotBeReconciled(): void
    {
        $refund = $this->refund();
        $previous = $this->previousFailedAttempt($refund);
        $gateway = $this->gateway();
        $gateway->expects(self::never())->method('transfer');
        $gateway->expects(self::once())
            ->method('getDisbursementStatus')
            ->willThrowException(new MobileMoneyException('provider unavailable'));
        [$service, $entityManager, $repository, $connection] = $this->service($gateway);

        $entityManager->expects(self::once())->method('find')->willReturn($refund);
        $repository->expects(self::once())->method('findLatestRefundAttempt')->willReturn($previous);
        $entityManager->expects(self::never())->method('persist');
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');

        try {
            $service->retryFailedRefund($refund, new User());
            self::fail('Retry must stop when provider reconciliation fails.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('fournisseur indique', $exception->getMessage());
        }

        self::assertSame(PayoutTransaction::STATUS_PENDING, $previous->getStatus());
        self::assertSame($refund->getId(), $previous->getActiveRefundRequestId());
    }

    public function testStalePendingPayoutTriggersOneAdminAlertWithoutResending(): void
    {
        $payout = (new PayoutTransaction())
            ->setPurpose(PayoutTransaction::PURPOSE_REFUND)
            ->setStatus(PayoutTransaction::STATUS_PENDING);
        $createdAt = new \ReflectionProperty(PayoutTransaction::class, 'createdAt');
        $createdAt->setValue($payout, new \DateTimeImmutable('-45 minutes'));
        [$service, $entityManager, , , , $auditLogger, $notificationService] = $this->service($this->gateway());

        $entityManager->expects(self::once())->method('flush');
        $auditLogger->expects(self::once())
            ->method('record')
            ->with(
                'PAYOUT_STALE_PENDING_ALERTED',
                'PayoutTransaction',
                $payout->getReference(),
                null,
                self::callback(static fn (array $after): bool => $after['status'] === PayoutTransaction::STATUS_PENDING && $after['ageMinutes'] >= 45),
                self::anything(),
            )
            ->willReturn(new AuditLog());
        $notificationService->expects(self::once())
            ->method('notifyAdmins')
            ->with(
                'Décaissement Mobile Money toujours en attente',
                self::stringContains('aucun renvoi automatique'),
                'FINANCE',
                self::callback(static fn (array $payload): bool =>
                    $payload['type'] === 'PAYOUT_STALE_PENDING'
                    && $payload['reference'] === $payout->getReference()
                    && $payload['ageMinutes'] >= 45
                ),
            );

        self::assertTrue($service->alertStalePending($payout, 30));
        self::assertFalse($service->alertStalePending($payout, 30));
        self::assertNotNull($payout->getStaleAlertedAt());
        self::assertSame(PayoutTransaction::STATUS_PENDING, $payout->getStatus());
    }

    public function testRetryActionIsRestrictedToSuperAdmin(): void
    {
        $method = new \ReflectionMethod(AdminRefundController::class, 'retryRefundPayout');
        $grants = $method->getAttributes(IsGranted::class);
        $routes = $method->getAttributes(Route::class);

        self::assertCount(1, $grants);
        self::assertSame(AdminRoleVoter::SUPER, $grants[0]->getArguments()[0]);
        self::assertCount(1, $routes);
        self::assertSame('/{id}/retry-payout', $routes[0]->newInstance()->getPath());

        $voter = new AdminRoleVoter();
        $super = (new User())->setAdmin((new Admin())->setAdminRole('SUPER_ADMIN'));
        $finance = (new User())->setAdmin((new Admin())->setAdminRole('FINANCE_ADMIN'));
        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote(new UsernamePasswordToken($super, 'main', []), null, [AdminRoleVoter::SUPER]),
        );
        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote(new UsernamePasswordToken($finance, 'main', []), null, [AdminRoleVoter::SUPER]),
        );
    }

    public function testMarkFailedActionReturnsProviderStatusAndNeverTouchesWallet(): void
    {
        foreach ([MobileMoneyStatus::SUCCESS, MobileMoneyStatus::PENDING] as $providerStatus) {
            $refund = $this->refund();
            $payout = $this->pendingPayout($refund);
            $gateway = $this->gateway();
            $gateway->expects(self::once())
                ->method('getDisbursementStatus')
                ->with($payout->getReference())
                ->willReturn(new MobileMoneyStatus($providerStatus, 'provider-reference', null, '{"status":"provider"}'));
            [$service, $entityManager, , $connection, $walletService, $auditLogger] = $this->service($gateway);

            $entityManager->expects(self::once())
                ->method('find')
                ->with(PayoutTransaction::class, 77, LockMode::PESSIMISTIC_WRITE)
                ->willReturn($payout);
            $entityManager->expects(self::once())->method('flush');
            $connection->expects(self::once())->method('beginTransaction');
            $connection->expects(self::once())->method('commit');
            $walletService->expects(self::never())->method('debitForRefund');
            $walletService->expects(self::never())->method('recordMomoDisbursementFee');
            $auditLogger->expects(self::once())
                ->method('record')
                ->with(
                    'PAYOUT_FAILURE_VERIFIED_BY_ADMIN',
                    'PayoutTransaction',
                    $payout->getReference(),
                    ['status' => PayoutTransaction::STATUS_PENDING],
                    self::callback(static fn (array $after): bool => $after['providerStatus'] === $providerStatus),
                    self::callback(static fn (array $metadata): bool =>
                        $metadata['justification'] === 'Contrôle du fournisseur effectué'
                    ),
                    'admin',
                    77,
                )
                ->willReturn(new AuditLog());

            $admin = new User();
            $this->setId($admin, User::class, 77);
            $result = $service->markRefundPayoutFailedAfterVerification(
                $payout,
                $admin,
                'Contrôle du fournisseur effectué',
            );

            self::assertSame($providerStatus, $result['providerStatus']);
            self::assertSame(PayoutTransaction::STATUS_PENDING, $payout->getStatus());
            self::assertSame($refund->getId(), $payout->getActiveRefundRequestId());
        }
    }

    public function testMarkFailedActionClosesOnlySupplierConfirmedFailureAndIsIdempotent(): void
    {
        $refund = $this->refund();
        $payout = $this->pendingPayout($refund);
        $gateway = $this->gateway();
        $gateway->expects(self::once())
            ->method('getDisbursementStatus')
            ->with($payout->getReference())
            ->willReturn(new MobileMoneyStatus(MobileMoneyStatus::FAILED, 'provider-reference', 'invalid recipient'));
        [$service, $entityManager, , $connection, $walletService, $auditLogger] = $this->service($gateway);

        $entityManager->expects(self::once())
            ->method('find')
            ->with(PayoutTransaction::class, 77, LockMode::PESSIMISTIC_WRITE)
            ->willReturn($payout);
        $entityManager->expects(self::once())->method('flush');
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');
        $walletService->expects(self::never())->method('debitForRefund');
        $walletService->expects(self::never())->method('recordMomoDisbursementFee');
        $auditLogger->expects(self::once())
            ->method('record')
            ->with(
                'PAYOUT_FAILURE_VERIFIED_BY_ADMIN',
                'PayoutTransaction',
                $payout->getReference(),
                ['status' => PayoutTransaction::STATUS_PENDING],
                self::callback(static fn (array $after): bool => $after['status'] === PayoutTransaction::STATUS_FAILED),
                self::callback(static fn (array $metadata): bool =>
                    $metadata['justification'] === 'Fournisseur confirme le rejet'
                ),
                'admin',
                77,
            )
            ->willReturn(new AuditLog());

        $admin = new User();
        $this->setId($admin, User::class, 77);
        $result = $service->markRefundPayoutFailedAfterVerification(
            $payout,
            $admin,
            'Fournisseur confirme le rejet',
        );

        self::assertSame(PayoutTransaction::STATUS_FAILED, $result['providerStatus']);
        self::assertFalse($result['idempotent']);
        self::assertSame(PayoutTransaction::STATUS_FAILED, $payout->getStatus());
        self::assertNull($payout->getActiveRefundRequestId());
        self::assertNotNull($payout->getProcessedAt());
    }

    public function testMarkFailedActionRequiresJustificationAndFailedReplayIsIdempotent(): void
    {
        $refund = $this->refund();
        $payout = $this->pendingPayout($refund);
        $gateway = $this->gateway();
        $gateway->expects(self::never())->method('getDisbursementStatus');
        [$service, $entityManager, , $connection, , $auditLogger] = $this->service($gateway);
        $admin = new User();

        try {
            $service->markRefundPayoutFailedAfterVerification($payout, $admin, '  ');
            self::fail('Empty justification must be rejected.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('justification', $exception->getMessage());
        }

        $payout->setStatus(PayoutTransaction::STATUS_FAILED);
        $entityManager->expects(self::once())
            ->method('find')
            ->with(PayoutTransaction::class, 77, LockMode::PESSIMISTIC_WRITE)
            ->willReturn($payout);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');
        $auditLogger->expects(self::never())->method('record');

        $result = $service->markRefundPayoutFailedAfterVerification($payout, $admin, 'Already closed');
        self::assertTrue($result['idempotent']);
        self::assertSame(PayoutTransaction::STATUS_FAILED, $result['providerStatus']);
    }

    public function testMarkFailedActionIsReservedToSuperAdmin(): void
    {
        $method = new \ReflectionMethod(AdminRefundController::class, 'markPayoutFailedAfterVerification');
        $grants = $method->getAttributes(IsGranted::class);
        $routes = $method->getAttributes(Route::class);

        self::assertCount(1, $grants);
        self::assertSame(AdminRoleVoter::SUPER, $grants[0]->getArguments()[0]);
        self::assertCount(1, $routes);
        self::assertSame(
            '/payout-transactions/{id}/mark-failed-after-verification',
            $routes[0]->newInstance()->getPath(),
        );

        $voter = new AdminRoleVoter();
        $super = (new User())->setAdmin((new Admin())->setAdminRole('SUPER_ADMIN'));
        $finance = (new User())->setAdmin((new Admin())->setAdminRole('FINANCE_ADMIN'));
        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote(new UsernamePasswordToken($super, 'main', []), null, [AdminRoleVoter::SUPER]),
        );
        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote(new UsernamePasswordToken($finance, 'main', []), null, [AdminRoleVoter::SUPER]),
        );
    }

    public function testControllerRefusesMarkFailedActionWhenProviderReportsSuccessOrPending(): void
    {
        foreach ([MobileMoneyStatus::SUCCESS, MobileMoneyStatus::PENDING] as $providerStatus) {
            $admin = (new User())->setAdmin((new Admin())->setAdminRole('SUPER_ADMIN'));
            $payout = $this->pendingPayout($this->refund());
            $repository = $this->getMockBuilder(EntityRepository::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['find'])
                ->getMock();
            $repository->expects(self::once())->method('find')->with(77)->willReturn($payout);
            $entityManager = $this->createMock(EntityManagerInterface::class);
            $entityManager->expects(self::once())
                ->method('getRepository')
                ->with(PayoutTransaction::class)
                ->willReturn($repository);
            $payoutService = $this->getMockBuilder(PayoutService::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['markRefundPayoutFailedAfterVerification'])
                ->getMock();
            $payoutService->expects(self::once())
                ->method('markRefundPayoutFailedAfterVerification')
                ->with($payout, $admin, 'manual verification')
                ->willReturn([
                    'payout' => $payout,
                    'providerStatus' => $providerStatus,
                    'idempotent' => false,
                ]);

            $controller = (new \ReflectionClass(AdminRefundController::class))->newInstanceWithoutConstructor();
            (new \ReflectionProperty(AdminRefundController::class, 'em'))->setValue($controller, $entityManager);
            (new \ReflectionProperty(AdminRefundController::class, 'payoutService'))->setValue($controller, $payoutService);

            $tokenStorage = $this->createMock(TokenStorageInterface::class);
            $tokenStorage->method('getToken')->willReturn(new UsernamePasswordToken($admin, 'main', []));
            $container = new ContainerBuilder();
            $container->set('security.token_storage', $tokenStorage);
            $controller->setContainer($container);

            $response = $controller->markPayoutFailedAfterVerification(
                77,
                Request::create(
                    '/api/admin/refunds/payout-transactions/77/mark-failed-after-verification',
                    'POST',
                    [],
                    [],
                    [],
                    ['CONTENT_TYPE' => 'application/json'],
                    '{"justification":"manual verification"}',
                ),
            );

            self::assertSame(409, $response->getStatusCode());
            self::assertStringContainsString($providerStatus, $response->getContent());
        }
    }

    private function service(
        MobileMoneyGatewayInterface $gateway,
    ): array {
        $connection = $this->createMock(Connection::class);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->method('flush');

        $repository = $this->getMockBuilder(PayoutTransactionRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findActiveRefundAttempt', 'findLatestRefundAttempt'])
            ->getMock();
        $auditLogger = $this->createMock(AuditLoggerInterface::class);
        $auditLogger->method('record')->willReturn(new AuditLog());
        $notificationService = $this->createMock(AdminNotificationService::class);
        $walletService = $this->createMock(WalletService::class);
        $momoFeeService = $this->createMock(MomoFeeService::class);
        $factory = new MobileMoneyGatewayFactory(
            [$gateway],
            new \App\Service\MobileMoney\PaymentProviderResolver(),
            'dev',
            'https://sandbox.invalid',
            'sandbox',
            'EUR',
            new NullLogger(),
        );

        return [
            new PayoutService(
                $entityManager,
                $repository,
                $factory,
                new NullLogger(),
                $walletService,
                $momoFeeService,
                $auditLogger,
                $notificationService,
                new \App\Service\MobileMoney\PaymentProviderResolver(),
            ),
            $entityManager,
            $repository,
            $connection,
            $walletService,
            $auditLogger,
            $notificationService,
            $momoFeeService,
        ];
    }

    private function gateway(): MobileMoneyGatewayInterface
    {
        $gateway = $this->createMock(MobileMoneyGatewayInterface::class);
        $gateway->method('getOperatorCode')->willReturn('MTN_MOMO');
        return $gateway;
    }

    private function refund(): RefundRequest
    {
        $refund = (new RefundRequest())
            ->setStatus(RefundRequest::STATUS_COMPLETED)
            ->setRequestedAmount('120.00');
        $this->setId($refund, RefundRequest::class, 42);
        return $refund;
    }

    private function previousFailedAttempt(RefundRequest $refund): PayoutTransaction
    {
        return (new PayoutTransaction())
            ->setPurpose(PayoutTransaction::PURPOSE_REFUND)
            ->setRefundRequest($refund)
            ->setActiveRefundRequestId($refund->getId())
            ->setOperator('MTN_MOMO')
            ->setRecipientMsisdn('payer-number')
            ->setAmount('120.00')
            ->setStatus(PayoutTransaction::STATUS_FAILED);
    }

    private function pendingPayout(RefundRequest $refund): PayoutTransaction
    {
        $payout = (new PayoutTransaction())
            ->setPurpose(PayoutTransaction::PURPOSE_REFUND)
            ->setRefundRequest($refund)
            ->setActiveRefundRequestId($refund->getId())
            ->setOperator('MTN_MOMO')
            ->setRecipientMsisdn('payer-number')
            ->setAmount('120.00')
            ->setStatus(PayoutTransaction::STATUS_PENDING);
        $this->setId($payout, PayoutTransaction::class, 77);
        return $payout;
    }

    private function setId(object $entity, string $class, int $id): void
    {
        $property = new \ReflectionProperty($class, 'id');
        $property->setValue($entity, $id);
    }
}
