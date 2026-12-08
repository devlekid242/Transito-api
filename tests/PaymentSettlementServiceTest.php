<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Agency;
use App\Entity\AuditLog;
use App\Entity\Bus;
use App\Entity\PaymentLog;
use App\Entity\PaymentIntent;
use App\Entity\RefundRequest;
use App\Entity\Reservation;
use App\Entity\ReservationPriceSnapshot;
use App\Entity\Ticket;
use App\Entity\Trip;
use App\Entity\User;
use App\Command\ExpirePendingReservationsCommand;
use App\Command\PollMobileMoneyPaymentsCommand;
use App\Controller\Admin\AdminReservationController;
use App\Repository\AuditLogRepository;
use App\Repository\AgencyRepository;
use App\Repository\PaymentLogRepository;
use App\Repository\ReservationRepository;
use App\Repository\TicketRepository;
use App\Repository\TripRepository;
use App\Repository\UserRepository;
use App\Service\AdminNotificationService;
use App\Service\AuditLoggerInterface;
use App\Service\AuditLogger;
use App\Service\DomainStateTransitionService;
use App\Service\JobReportRecorder;
use App\Service\MobileMoney\MobileMoneyException;
use App\Service\MobileMoney\MobileMoneyGatewayFactory;
use App\Service\MobileMoney\MobileMoneyGatewayInterface;
use App\Service\MobileMoney\MobileMoneyStatus;
use App\Service\NotificationBroadcastService;
use App\Service\PaymentSettlementService;
use App\Service\PricingService;
use App\Service\PricingSettingsService;
use App\Service\RescheduleService;
use App\Service\WalletService;
use App\Controller\PaymentController;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;

final class PaymentSettlementServiceTest extends TestCase
{
    private ?string $lastProviderStatusReference = null;

    public function testAdminReservationUpdateRejectsPaidStatus(): void
    {
        foreach ([
            ['en_attente', 'PAID'],
            ['en_attente', 'FAILED'],
            ['en_attente', 'CANCELLED'],
            ['paye', 'CANCELLED'],
            ['paye', 'REFUNDED'],
            ['paye', 'NO_SHOW'],
            ['echoue', 'CANCELLED'],
            ['annule', 'REFUNDED'],
        ] as [$currentStatus, $status]) {
            $harness = $this->createHarness($currentStatus);
            $repository = $this->createMock(ReservationRepository::class);
            $repository->method('find')->with(1)->willReturn($harness['reservation']);
            $controller = $this->createAdminReservationController($harness, new MobileMoneyStatus(MobileMoneyStatus::PENDING), $repository);

            $response = $controller->update(1, new Request(content: json_encode(['paymentStatus' => $status], JSON_THROW_ON_ERROR)));

            self::assertSame(409, $response->getStatusCode(), 'Expected a status change to be rejected: ' . $status);
            self::assertSame($currentStatus, $harness['reservation']->getPaymentStatus());
        }
    }

    public function testAdminReservationUpdateRejectsReservationStatusAndFinancialFields(): void
    {
        foreach ([
            ['status' => 'CANCELLED'],
            ['reservationStatus' => 'FAILED'],
            ['payment_status' => 'PAID'],
            ['tickets' => [['id' => 1, 'status' => 'CANCELLED']]],
            ['paymentMethod' => 'CASH'],
            ['totalAmount' => 1],
            ['tripId' => 2],
        ] as $payload) {
            $harness = $this->createHarness('en_attente');
            $harness['reservation']->getTickets()->add($harness['ticket']);
            $repository = $this->createMock(ReservationRepository::class);
            $repository->method('find')->with(1)->willReturn($harness['reservation']);
            $controller = $this->createAdminReservationController($harness, new MobileMoneyStatus(MobileMoneyStatus::PENDING), $repository);

            $response = $controller->update(1, new Request(content: json_encode($payload, JSON_THROW_ON_ERROR)));

            self::assertSame(409, $response->getStatusCode());
            self::assertSame('en_attente', $harness['reservation']->getPaymentStatus());
            self::assertSame(1250, $harness['reservation']->getTotalAmount());
        }
    }

    public function testAdminReservationUpdateAllowsSameStatusAndPassengerDetails(): void
    {
        $harness = $this->createHarness('en_attente');
        $harness['reservation']->getTickets()->add($harness['ticket']);
        $repository = $this->createMock(ReservationRepository::class);
        $repository->method('find')->with(1)->willReturn($harness['reservation']);
        $controller = $this->createAdminReservationController($harness, new MobileMoneyStatus(MobileMoneyStatus::PENDING), $repository);

        $response = $controller->update(1, new Request(content: json_encode([
            'paymentStatus' => 'PENDING',
            'passengerName' => 'Updated Passenger',
            'passengerPhone' => '+242060000001',
            'passengerCni' => 'CNI-001',
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('en_attente', $harness['reservation']->getPaymentStatus());
        self::assertSame('Updated Passenger', $harness['ticket']->getPassengerName());
        self::assertSame('+242060000001', $harness['ticket']->getPassengerPhone());
        self::assertSame('CNI-001', $harness['ticket']->getPassengerCni());
    }

    public function testAdminReservationUpdateRejectsNotesWithoutAReservationNotesField(): void
    {
        $harness = $this->createHarness('en_attente');
        $repository = $this->createMock(ReservationRepository::class);
        $repository->method('find')->with(1)->willReturn($harness['reservation']);
        $controller = $this->createAdminReservationController($harness, new MobileMoneyStatus(MobileMoneyStatus::PENDING), $repository);

        $response = $controller->update(1, new Request(content: '{"notes":"Support note"}'));

        self::assertSame(400, $response->getStatusCode());
    }

    public function testAdminCancellationOfPaidReservationCreatesPendingRefundAndReleasesSeats(): void
    {
        $harness = $this->createHarness('paye');
        $harness['ticket']->setQrCodeToken('qr-token');
        $harness['reservation']->getTickets()->add($harness['ticket']);
        $harness['wallet']->expects(self::never())->method('creditForReservationPayment');
        $harness['wallet']->expects(self::never())->method('debitForRefund');
        $tripRepository = $this->createMock(TripRepository::class);
        $tripRepository->method('find')->with(1, LockMode::PESSIMISTIC_WRITE)->willReturn($harness['trip']);
        $controller = $this->createAdminReservationController(
            $harness,
            new MobileMoneyStatus(MobileMoneyStatus::PENDING),
            null,
            null,
            $tripRepository,
        );

        $response = $controller->cancel(1, new Request(content: '{"reason":"Support cancellation","refund":false}'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('annule', $harness['reservation']->getPaymentStatus());
        self::assertSame('annule', $harness['ticket']->getStatus());
        self::assertNull($harness['ticket']->getQrCodeToken());
        self::assertSame(0, $harness['trip']->getSeatsReserved());
        self::assertCount(1, $harness['refundRequests']);
        self::assertSame(RefundRequest::STATUS_PENDING, $harness['refundRequests'][0]->getStatus());
        self::assertSame('REFUND_PENDING', $harness['refundRequests'][0]->getPaymentLog()->getStatus());
        self::assertSame(750, $harness['refundRequests'][0]->getRequestedAmount());
    }

    public function testAdminCancellationOfUnpaidReservationDoesNotCreateRefund(): void
    {
        $harness = $this->createHarness('en_attente');
        $harness['reservation']->getTickets()->add($harness['ticket']);
        $harness['wallet']->expects(self::never())->method('creditForReservationPayment');
        $harness['wallet']->expects(self::never())->method('debitForRefund');
        $tripRepository = $this->createMock(TripRepository::class);
        $tripRepository->method('find')->with(1, LockMode::PESSIMISTIC_WRITE)->willReturn($harness['trip']);
        $controller = $this->createAdminReservationController(
            $harness,
            new MobileMoneyStatus(MobileMoneyStatus::PENDING),
            null,
            null,
            $tripRepository,
        );

        $response = $controller->cancel(1, new Request(content: '{}'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('annule', $harness['reservation']->getPaymentStatus());
        self::assertSame('annule', $harness['ticket']->getStatus());
        self::assertNull($harness['ticket']->getQrCodeToken());
        self::assertSame(0, $harness['trip']->getSeatsReserved());
        self::assertSame([], $harness['refundRequests']);
    }

    public function testAdminCreatedReservationIgnoresLegacyPaymentLogLinkAndRemainsPending(): void
    {
        $harness = $this->createHarness('en_attente');
        $user = (new User())->setFullName('Test User')->setPhoneNumber('0000000000');
        $trip = new Trip();
        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->method('find')->with(7)->willReturn($user);
        $tripRepository = $this->createMock(TripRepository::class);
        $trip->setPrice(700)->setBus((new Bus())->setCapacity(20));
        $tripRepository->method('find')->with(9)->willReturn($trip);
        $paymentLogRepository = $this->createMock(PaymentLogRepository::class);
        $paymentLogRepository->expects(self::never())->method('find');
        $paymentLogRepository->method('findBy')->willReturn([]);
        $createdReservation = null;
        $harness['entityManager']->expects(self::any())
            ->method('persist')
            ->willReturnCallback(static function (object $entity) use (&$createdReservation): void {
                if ($entity instanceof Reservation) {
                    $createdReservation = $entity;
                }
            });
        $harness['entityManager']->expects(self::any())
            ->method('flush')
            ->willReturnCallback(static function () use (&$createdReservation): void {
                if ($createdReservation && $createdReservation->getId() === null) {
                    (new \ReflectionProperty(Reservation::class, 'id'))->setValue($createdReservation, 1);
                }
            });
        $controller = $this->createAdminReservationController(
            $harness,
            new MobileMoneyStatus(MobileMoneyStatus::PENDING),
            null,
            $userRepository,
            $tripRepository,
            $paymentLogRepository,
        );

        $response = $controller->create(new Request(content: json_encode([
            'userId' => 7,
            'tripId' => 9,
            'totalAmount' => 1250,
            'paymentMethod' => 'MTN_MOMO',
            'seatNumbers' => [1],
            'existingPaymentLogId' => 42,
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(201, $response->getStatusCode());
        self::assertInstanceOf(Reservation::class, $createdReservation);
        self::assertSame('en_attente', $createdReservation->getPaymentStatus());
    }

    public function testAdminVerificationUsesProviderProofAndCentralSuccessTransition(): void
    {
        $harness = $this->createHarness('en_attente');
        $harness['wallet']->expects(self::once())->method('creditForReservationPayment')->with($harness['reservation']);
        $gateway = $this->createMock(MobileMoneyGatewayInterface::class);
        $gateway->method('getOperatorCode')->willReturn('MTN_MOMO');
        $gateway->expects(self::once())
            ->method('getCollectionStatus')
            ->with('internal-reference')
            ->willReturn(new MobileMoneyStatus(MobileMoneyStatus::SUCCESS, 'provider-ref'));
        $audit = $this->createMock(AuditLoggerInterface::class);
        $audit->expects(self::exactly(2))->method('record')->willReturn(new AuditLog());
        $controller = $this->createAdminReservationController(
            $harness,
            new MobileMoneyStatus(MobileMoneyStatus::PENDING),
            null,
            null,
            null,
            null,
            $gateway,
            $audit,
        );

        $response = $controller->verifyPayment(1);
        $replayResponse = $controller->verifyPayment(1);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(200, $replayResponse->getStatusCode());
        self::assertSame('paye', $harness['reservation']->getPaymentStatus());
        self::assertSame('SUCCESS', $harness['log']->getStatus());
        self::assertTrue(json_decode($replayResponse->getContent(), true)['data']['idempotent']);
    }

    public function testAdminVerificationAppliesProviderFailureAndPendingWithoutWalletCredit(): void
    {
        foreach ([
            [new MobileMoneyStatus(MobileMoneyStatus::FAILED, reason: 'operator_rejected'), 'echoue', 'FAILED'],
            [new MobileMoneyStatus(MobileMoneyStatus::PENDING), 'en_attente', 'PENDING'],
        ] as [$providerStatus, $expectedReservationStatus, $expectedLogStatus]) {
            $harness = $this->createHarness('en_attente');
            $harness['wallet']->expects(self::never())->method('creditForReservationPayment');
            $gateway = $this->createGateway($providerStatus);
            $controller = $this->createAdminReservationController($harness, $providerStatus, null, null, null, null, $gateway);

            $response = $controller->verifyPayment(1);

            self::assertSame(200, $response->getStatusCode());
            self::assertSame($expectedReservationStatus, $harness['reservation']->getPaymentStatus());
            self::assertSame($expectedLogStatus, $harness['log']->getStatus());
        }
    }

    public function testAdminVerificationRoutesLateSuccessToRefundWithoutAgencyCredit(): void
    {
        $harness = $this->createHarness('annule');
        $harness['log']->setStatus('FAILED')->setReservationExpiredAt(new \DateTime('-5 minutes'));
        $harness['wallet']->expects(self::never())->method('creditForReservationPayment');
        $gateway = $this->createGateway(new MobileMoneyStatus(MobileMoneyStatus::SUCCESS, 'provider-ref'));
        $controller = $this->createAdminReservationController(
            $harness,
            new MobileMoneyStatus(MobileMoneyStatus::PENDING),
            null,
            null,
            null,
            null,
            $gateway,
        );

        $response = $controller->verifyPayment(1);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('annule', $harness['reservation']->getPaymentStatus());
        self::assertSame('REFUND_PENDING', $harness['log']->getStatus());
        self::assertCount(1, $harness['refundRequests']);
    }

    public function testAdminPaymentVerificationIsSuperAdminOnly(): void
    {
        $attributes = (new \ReflectionMethod(AdminReservationController::class, 'verifyPayment'))
            ->getAttributes(IsGranted::class);

        self::assertCount(1, $attributes);
        self::assertSame(\App\Security\AdminRoleVoter::SUPER, $attributes[0]->newInstance()->attribute);

        $voter = new \App\Security\AdminRoleVoter();
        $moderationUser = (new User())->setAdmin(
            (new \App\Entity\Admin())->setStatus('active')->setAdminRole('MODERATION_ADMIN')
        );
        $superAdminUser = (new User())->setAdmin(
            (new \App\Entity\Admin())->setStatus('active')->setAdminRole('SUPER_ADMIN')
        );
        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote(new UsernamePasswordToken($moderationUser, 'main', ['ROLE_ADMIN']), null, [\App\Security\AdminRoleVoter::SUPER]),
        );
        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $voter->vote(new UsernamePasswordToken($superAdminUser, 'main', ['ROLE_ADMIN']), null, [\App\Security\AdminRoleVoter::SUPER]),
        );
    }

    private function createAdminReservationController(
        array $harness,
        MobileMoneyStatus $defaultStatus,
        ?ReservationRepository $reservationRepository = null,
        ?UserRepository $userRepository = null,
        ?TripRepository $tripRepository = null,
        ?PaymentLogRepository $paymentLogRepository = null,
        ?MobileMoneyGatewayInterface $gateway = null,
        ?AuditLoggerInterface $auditLogger = null,
    ): AdminReservationController {
        if ($reservationRepository === null) {
            $reservationRepository = $this->createMock(ReservationRepository::class);
            $reservationRepository->method('find')->willReturn($harness['reservation']);
        }
        $userRepository ??= $this->createMock(UserRepository::class);
        if ($tripRepository === null) {
            $tripRepository = $this->createMock(TripRepository::class);
            $tripRepository->method('find')->willReturn($harness['trip']);
        }
        if ($paymentLogRepository === null) {
            $paymentLogRepository = $this->createMock(PaymentLogRepository::class);
            $paymentLogRepository->method('findBy')->willReturn([$harness['log']]);
        }
        if ($auditLogger === null) {
            $auditLogger = $this->createMock(AuditLoggerInterface::class);
            $auditLogger->method('record')->willReturn(new AuditLog());
        }

        $serializer = $this->createMock(SerializerInterface::class);
        $serializer->method('serialize')->willReturnCallback(
            static fn (mixed $data): string => json_encode($data, JSON_THROW_ON_ERROR),
        );
        $controller = new AdminReservationController(
            $harness['entityManager'],
            $serializer,
            $reservationRepository,
            $paymentLogRepository,
            $userRepository,
            $this->createMock(AgencyRepository::class),
            $tripRepository,
            $this->createMock(TicketRepository::class),
            new DomainStateTransitionService(),
            $this->createMock(AdminNotificationService::class),
            $this->createMock(\App\Service\SidebarBadgeBroadcastService::class),
            $this->createFactory($gateway ?? $this->createGateway($defaultStatus)),
            new \App\Service\MobileMoney\PaymentProviderResolver(),
            $harness['service'],
            $auditLogger,
            new PricingService(),
            $this->createPricingSettingsService(),
        );
        $container = new ContainerBuilder();
        $container->set('serializer', $serializer);
        $adminUser = (new User())->setRoles(['ROLE_ADMIN']);
        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage->method('getToken')->willReturn(new UsernamePasswordToken($adminUser, 'main', ['ROLE_ADMIN']));
        $container->set('security.token_storage', $tokenStorage);
        $controller->setContainer($container);

        return $controller;
    }

    private function createPricingSettingsService(): PricingSettingsService
    {
        $systemSettingRepository = $this->createMock(\App\Repository\SystemSettingRepository::class);
        $systemSettingRepository->method('findOrCreateSystemSetting')->willReturn(
            (new \App\Entity\SystemSetting())->setData([
                'serviceFee' => 500,
                'gatewayRateBps' => 400,
            ]),
        );

        return new PricingSettingsService(
            $systemSettingRepository,
            $this->createMock(\Psr\Log\LoggerInterface::class),
        );
    }

    public function testOnTimeSuccessUsesCentralTransitionAndCreditsAgency(): void
    {
        $harness = $this->createHarness('en_attente');
        $harness['wallet']->expects(self::once())
            ->method('creditForReservationPayment')
            ->with($harness['reservation']);

        $result = $harness['service']->process(
            $harness['log'],
            'SUCCESS',
            'provider-ref',
            '1250.00',
            new \DateTimeImmutable(),
            '{"status":"SUCCESS"}',
        );

        self::assertSame(['status' => 'SUCCESS'], $result);
        self::assertSame('paye', $harness['reservation']->getPaymentStatus());
        self::assertSame('SUCCESS', $harness['log']->getStatus());
        self::assertNotNull($harness['log']->getProviderPaidAt());
    }

    public function testProviderFailureDoesNotCreateRefundRequest(): void
    {
        $harness = $this->createHarness('en_attente');
        $harness['wallet']->expects(self::never())->method('creditForReservationPayment');

        $result = $harness['service']->process(
            $harness['log'],
            'FAILED',
            null,
            '1250.00',
            new \DateTimeImmutable(),
            '{"status":"FAILED"}',
        );

        self::assertSame(['status' => 'FAILED'], $result);
        self::assertSame('echoue', $harness['reservation']->getPaymentStatus());
        self::assertSame('FAILED', $harness['log']->getStatus());
        self::assertSame([], $harness['refundRequests']);
    }

    public function testConfirmedPawaPayCompletedCallbackSettlesFromStoredSnapshot(): void
    {
        $harness = $this->createHarness('en_attente');
        $statusCheck = null;
        $harness['wallet']->expects(self::once())
            ->method('creditForReservationPayment')
            ->willReturnCallback(static function () use (&$statusCheck): array {
                self::assertTrue($statusCheck->called, 'The provider status must be checked before wallet credit.');
                return [];
            });
        $service = $this->createPawaPaySettlementService($harness, 'COMPLETED', 1250, 'XAF', 'MTN_MOMO_COG', $statusCheck);
        $event = new \App\Entity\PawaPayCallbackEvent($harness['log']->getReference(), 'COMPLETED', '{}');

        self::assertSame('SUCCESS', $service->processCallback($event));
        self::assertSame('paye', $harness['reservation']->getPaymentStatus());
        self::assertSame('SUCCESS', $harness['log']->getStatus());
        self::assertSame('processed', $event->getProcessingStatus());
    }

    public function testConfirmedPawaPayFailedCallbackDoesNotCreditAgency(): void
    {
        $harness = $this->createHarness('en_attente');
        $harness['wallet']->expects(self::never())->method('creditForReservationPayment');
        $service = $this->createPawaPaySettlementService($harness, 'FAILED');
        $event = new \App\Entity\PawaPayCallbackEvent($harness['log']->getReference(), 'FAILED', '{}');

        self::assertSame('FAILED', $service->processCallback($event));
        self::assertSame('echoue', $harness['reservation']->getPaymentStatus());
        self::assertSame('FAILED', $harness['log']->getStatus());
        self::assertSame([], $harness['refundRequests']);
    }

    public function testPawaPayCallbackAmountMismatchRequiresAttentionWithoutCredit(): void
    {
        $this->assertPawaPayMismatchRequiresAttention(1249, 'XAF', 'MTN_MOMO_COG');
    }

    public function testPawaPayCallbackCurrencyMismatchRequiresAttentionWithoutCredit(): void
    {
        $this->assertPawaPayMismatchRequiresAttention(1250, 'ZMW', 'MTN_MOMO_COG');
    }

    public function testPawaPayCallbackProviderMismatchRequiresAttentionWithoutCredit(): void
    {
        $this->assertPawaPayMismatchRequiresAttention(1250, 'XAF', 'AIRTEL_COG');
    }

    public function testReconciliationSettlesOnlyProviderConfirmedCompletion(): void
    {
        $harness = $this->createHarness('en_attente');
        $service = $this->createPawaPaySettlementService($harness, 'COMPLETED');

        self::assertSame('SUCCESS', $service->reconcilePaymentLog($harness['log']));
        self::assertSame('paye', $harness['reservation']->getPaymentStatus());
        self::assertSame('SUCCESS', $harness['log']->getStatus());
    }

    public function testLateSuccessCreatesOneRefundRequestWithoutCreditingOrReopeningReservation(): void
    {
        $harness = $this->createHarness('annule');
        $harness['reservation']->setPaymentExpiresAt(new \DateTime('-10 minutes'));
        $harness['wallet']->expects(self::never())->method('creditForReservationPayment');
        $harness['adminNotifications']->expects(self::once())->method('notifyEvent');

        $first = $harness['service']->process(
            $harness['log'],
            'SUCCESS',
            'provider-ref',
            '1250.00',
            new \DateTimeImmutable(),
            '{"status":"SUCCESS","amount":"1250.00"}',
        );
        $second = $harness['service']->process(
            $harness['log'],
            'SUCCESS',
            'provider-ref',
            '1250.00',
            new \DateTimeImmutable(),
            '{"status":"SUCCESS","amount":"1250.00"}',
        );

        self::assertSame('REFUND_PENDING', $first['status']);
        self::assertSame('REFUND_PENDING', $second['status']);
        self::assertSame('annule', $harness['reservation']->getPaymentStatus());
        self::assertSame('REFUND_PENDING', $harness['log']->getStatus());
        self::assertSame('provider-ref', $harness['log']->getProviderReference());
        self::assertNotNull($harness['log']->getProviderPaidAt());
        self::assertNotNull($harness['log']->getLateRefundNotifiedAt());
        self::assertCount(1, $harness['refundRequests']);
        self::assertSame($harness['log'], $harness['refundRequests'][0]->getPaymentLog());
        self::assertSame('provider-ref', $harness['refundRequests'][0]->getProviderReference());
        self::assertSame(1250, $harness['refundRequests'][0]->getRequestedAmount());
        self::assertSame(2, $harness['lockState']->paymentLogLocks);
    }

    public function testLateSuccessWebhookAcknowledgesOnlyAfterCreatingRefundRequest(): void
    {
        $harness = $this->createHarness('annule');
        $harness['wallet']->expects(self::never())->method('creditForReservationPayment');
        $harness['adminNotifications']->expects(self::once())
            ->method('notifyEvent')
            ->willReturnCallback(function () use ($harness): void {
                self::assertTrue($harness['commitState']->committed);
            });
        $controller = new PaymentController(
            $harness['entityManager'],
            $this->createMock(NotificationBroadcastService::class),
            $harness['wallet'],
            new DomainStateTransitionService(),
            $harness['auditLogger'],
            new RescheduleService($harness['entityManager'], $harness['wallet'], $harness['auditLogger'], new PricingService()),
            $this->createFactory($this->createGateway(new MobileMoneyStatus(MobileMoneyStatus::PENDING))),
            $this->createPawaPayFactory(),
            new \App\Service\MobileMoney\PawaPayFailureMessageMapper(),
            new \App\Service\MobileMoney\PaymentProviderResolver(),
            $this->createMock(\App\Service\MomoFeeService::class),
            $harness['service'],
            $this->createMock(RateLimiterFactoryInterface::class),
            new NullLogger(),
            4,
        );

        $secretName = 'TRANSITO_PAYMENT_WEBHOOK_SECRET';
        $previousSecret = $_ENV[$secretName] ?? null;
        $hadPreviousSecret = array_key_exists($secretName, $_ENV);
        $testKey = bin2hex(random_bytes(32));
        $_ENV[$secretName] = $testKey;
        $timestamp = (string) time();
        $body = json_encode([
            'reference' => 'internal-reference',
            'providerReference' => 'provider-ref',
            'status' => 'SUCCESS',
            'amount' => '1250.00',
            'paidAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
        ], JSON_THROW_ON_ERROR);
        $request = Request::create('/api/payments/webhook', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TRANSITO_SIGNATURE' => hash_hmac('sha256', $timestamp . '.' . $body, $testKey),
            'HTTP_X_TRANSITO_TIMESTAMP' => $timestamp,
        ], $body);

        try {
            $response = $controller->webhook($request);
        } finally {
            if ($hadPreviousSecret) {
                $_ENV[$secretName] = $previousSecret;
            } else {
                unset($_ENV[$secretName]);
            }
        }

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('REFUND_PENDING', json_decode((string) $response->getContent(), true)['status']);
        self::assertSame('annule', $harness['reservation']->getPaymentStatus());
        self::assertCount(1, $harness['refundRequests']);
    }

    public function testFinalProviderSuccessConfirmsReservationInsteadOfExpiringIt(): void
    {
        $harness = $this->createHarness('en_attente');
        $createdAt = new \DateTime('-30 minutes');
        $createdAtProperty = new \ReflectionProperty(Reservation::class, 'createdAt');
        $createdAtProperty->setValue($harness['reservation'], $createdAt);
        $harness['reservation']->setPaymentExpiresAt(new \DateTime('-1 minute'));
        $gateway = $this->createGateway(new MobileMoneyStatus(
            MobileMoneyStatus::SUCCESS,
            'provider-ref',
        ));

        $command = new ExpirePendingReservationsCommand(
            $harness['entityManager'],
            $this->createMock(NotificationBroadcastService::class),
            new JobReportRecorder($harness['entityManager']),
            $this->createFactory($gateway),
            $this->createPawaPayFactory(),
            $this->createPawaPaySettlementStub(),
            $harness['service'],
            new NullLogger(),
            3,
        );
        $tester = new CommandTester($command);
        $tester->execute([]);

        self::assertSame('paye', $harness['reservation']->getPaymentStatus());
        self::assertSame('SUCCESS', $harness['log']->getStatus());
        self::assertNull($harness['log']->getReservationExpiredAt());
        self::assertSame('en_attente', $harness['ticket']->getStatus());
        self::assertSame(1, $harness['trip']->getSeatsReserved());
        self::assertStringContainsString('0 réservation(s) expirée(s)', $tester->getDisplay());
    }

    public function testProviderFailureExpiresReservationWithKnownStatus(): void
    {
        $harness = $this->createHarness('en_attente');
        $harness['reservation']->setPaymentExpiresAt(new \DateTime('-1 minute'));
        $gateway = $this->createGateway(new MobileMoneyStatus(MobileMoneyStatus::FAILED));
        $command = new ExpirePendingReservationsCommand(
            $harness['entityManager'],
            $this->createMock(NotificationBroadcastService::class),
            new JobReportRecorder($harness['entityManager']),
            $this->createFactory($gateway),
            $this->createPawaPayFactory(),
            $this->createPawaPaySettlementStub(),
            $harness['service'],
            new NullLogger(),
            3,
        );

        $tester = new CommandTester($command);
        $tester->execute([]);

        self::assertSame('echoue', $harness['reservation']->getPaymentStatus(), $tester->getDisplay());
        self::assertSame('FAILED', $harness['log']->getStatus());
        self::assertFalse($harness['reservation']->isPaymentStatusUnknown());
        self::assertFalse($harness['log']->isExpirationStatusUnknown());
        self::assertNotNull($harness['log']->getReservationExpiredAt());
        self::assertSame('annule', $harness['ticket']->getStatus());
        self::assertSame(0, $harness['trip']->getSeatsReserved());
    }

    public function testStatusLookupErrorsAreDeferredThenExpireWithUnknownMarker(): void
    {
        $harness = $this->createHarness('en_attente');
        $harness['reservation']->setPaymentExpiresAt(new \DateTime('-1 minute'));
        $gateway = $this->createMock(MobileMoneyGatewayInterface::class);
        $gateway->method('getOperatorCode')->willReturn('MTN_MOMO');
        $gateway->expects(self::exactly(2))
            ->method('getCollectionStatus')
            ->willThrowException(new MobileMoneyException('Provider status is unavailable.'));
        $factory = $this->createFactory($gateway);

        $firstCommand = new ExpirePendingReservationsCommand(
            $harness['entityManager'],
            $this->createMock(NotificationBroadcastService::class),
            new JobReportRecorder($harness['entityManager']),
            $factory,
            $this->createPawaPayFactory(),
            $this->createPawaPaySettlementStub(),
            $harness['service'],
            new NullLogger(),
            2,
        );
        $firstRun = new CommandTester($firstCommand);
        $firstRun->execute(['--max-checks' => 2]);
        self::assertSame('en_attente', $harness['reservation']->getPaymentStatus());
        self::assertSame(1, $harness['log']->getExpirationCheckAttempts());
        self::assertStringContainsString('0 réservation(s) expirée(s), 1 reportée(s)', $firstRun->getDisplay());

        $secondCommand = new ExpirePendingReservationsCommand(
            $harness['entityManager'],
            $this->createMock(NotificationBroadcastService::class),
            new JobReportRecorder($harness['entityManager']),
            $factory,
            $this->createPawaPayFactory(),
            $this->createPawaPaySettlementStub(),
            $harness['service'],
            new NullLogger(),
            2,
        );
        (new CommandTester($secondCommand))->execute(['--max-checks' => 2]);

        self::assertSame('echoue', $harness['reservation']->getPaymentStatus());
        self::assertTrue($harness['reservation']->isPaymentStatusUnknown());
        self::assertSame(2, $harness['log']->getExpirationCheckAttempts());
        self::assertSame('FAILED', $harness['log']->getStatus());
        self::assertTrue($harness['log']->isExpirationStatusUnknown());
        self::assertNotNull($harness['log']->getReservationExpiredAt());
        self::assertSame('annule', $harness['ticket']->getStatus());
        self::assertSame(0, $harness['trip']->getSeatsReserved());
    }

    public function testPollingLateSuccessCreatesRefundRequestWithoutAgencyCredit(): void
    {
        $harness = $this->createHarness('echoue');
        $harness['log']->setReservationExpiredAt(new \DateTime('-5 minutes'));
        $harness['log']->setStatus('FAILED');
        $harness['wallet']->expects(self::never())->method('creditForReservationPayment');
        $gateway = $this->createGateway(new MobileMoneyStatus(MobileMoneyStatus::SUCCESS, 'provider-ref'));
        $command = new PollMobileMoneyPaymentsCommand(
            $harness['entityManager'],
            $this->createFactory($gateway),
            $harness['service'],
            new JobReportRecorder($harness['entityManager']),
            1440,
        );

        (new CommandTester($command))->execute([]);

        self::assertSame('REFUND_PENDING', $harness['log']->getStatus());
        self::assertSame('echoue', $harness['reservation']->getPaymentStatus());
        self::assertCount(1, $harness['refundRequests']);
    }

    public function testConfirmConsultsTheStoredReferenceAndSettlesProviderStatuses(): void
    {
        foreach ([
            [MobileMoneyStatus::SUCCESS, 'en_attente', 'confirmed'],
            [MobileMoneyStatus::PENDING, 'en_attente', 'pending'],
            [MobileMoneyStatus::FAILED, 'en_attente', 'failure'],
            [MobileMoneyStatus::SUCCESS, 'echoue', 'refund_pending'],
        ] as [$providerCode, $reservationStatus, $expectedStatus]) {
            $harness = $this->createHarness($reservationStatus);
            $owner = $harness['reservation']->getUser();
            (new \ReflectionProperty(User::class, 'id'))->setValue($owner, 42);
            $harness['reservation']->setPaymentExpiresAt(new \DateTime('+15 minutes'));
            if ($reservationStatus === 'echoue') {
                $harness['log']->setReservationExpiredAt(new \DateTime('-1 minute'));
            }

            $gateway = $this->createGateway(new MobileMoneyStatus(
                $providerCode,
                'provider-reference',
                null,
                '{"private":"provider response"}',
            ));
            $this->lastProviderStatusReference = null;
            $controller = $this->createPaymentConfirmController($harness, $gateway);

            $response = $controller->confirm(new Request(
                content: '{"transaction_id":"internal-reference"}',
            ));
            $payload = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);

            self::assertSame(200, $response->getStatusCode());
            self::assertSame($expectedStatus, $payload['status']);
            self::assertSame('internal-reference', $this->lastProviderStatusReference);
            self::assertArrayNotHasKey('providerResponse', $payload);
            self::assertGreaterThanOrEqual(899, $payload['secondsUntilExpiration']);
            self::assertLessThanOrEqual(900, $payload['secondsUntilExpiration']);
            if ($expectedStatus === 'refund_pending') {
                self::assertSame('REFUND_PENDING', $harness['log']->getStatus());
                self::assertCount(1, $harness['refundRequests']);
            }
        }
    }

    public function testConfirmHidesAnotherUsersPaymentBeforeCallingProvider(): void
    {
        $harness = $this->createHarness('en_attente');
        (new \ReflectionProperty(User::class, 'id'))->setValue($harness['reservation']->getUser(), 88);
        $gateway = $this->createGateway(new MobileMoneyStatus(MobileMoneyStatus::PENDING));
        $gateway->expects(self::never())->method('getCollectionStatus');
        $controller = $this->createPaymentConfirmController($harness, $gateway, 42);

        $response = $controller->confirm(new Request(
            content: '{"transaction_id":"internal-reference"}',
        ));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(
            'Paiement introuvable.',
            json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['error'],
        );
    }

    public function testConfirmReturnsSameNotFoundResponseForUnknownReference(): void
    {
        $harness = $this->createHarness('en_attente');
        (new \ReflectionProperty(User::class, 'id'))->setValue($harness['reservation']->getUser(), 42);
        $gateway = $this->createGateway(new MobileMoneyStatus(MobileMoneyStatus::PENDING));
        $gateway->expects(self::never())->method('getCollectionStatus');
        $controller = $this->createPaymentConfirmController($harness, $gateway);

        $response = $controller->confirm(new Request(
            content: '{"transaction_id":"unknown-reference"}',
        ));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(
            'Paiement introuvable.',
            json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['error'],
        );
    }

    public function testExpiredPendingProviderResultIsReportedExpiredAfterFinalCheck(): void
    {
        $harness = $this->createHarness('en_attente');
        (new \ReflectionProperty(User::class, 'id'))->setValue($harness['reservation']->getUser(), 42);
        $harness['reservation']->setPaymentExpiresAt(new \DateTime('-1 second'));
        $gateway = $this->createGateway(new MobileMoneyStatus(MobileMoneyStatus::PENDING));
        $controller = $this->createPaymentConfirmController($harness, $gateway);

        $payload = json_decode((string) $controller
            ->confirm(new Request(content: '{"transaction_id":"internal-reference"}'))
            ->getContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('expired', $payload['status']);
        self::assertSame(0, $payload['secondsUntilExpiration']);
        self::assertSame('PENDING', $harness['log']->getStatus());
    }

    public function testInitiateRetryAfterDefinitiveFailureCreatesOneNewAttempt(): void
    {
        $harness = $this->createHarness('echoue');
        $owner = $harness['reservation']->getUser();
        (new \ReflectionProperty(User::class, 'id'))->setValue($owner, 42);
        $harness['reservation']
            ->setPaymentPhone('+242060000001')
            ->setPaymentExpiresAt(new \DateTime('+15 minutes'));
        $harness['log']->setStatus('FAILED');
        $gateway = $this->createGateway(new MobileMoneyStatus(MobileMoneyStatus::FAILED));
        $gateway->expects(self::once())->method('requestToPay');
        $controller = $this->createPaymentConfirmController($harness, $gateway);

        $response = $controller->initiate(new Request(content: json_encode([
            'reservationId' => 1,
            'paymentMethod' => 'MTN_MOMO',
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('en_attente', $harness['reservation']->getPaymentStatus());
    }

    public function testInitiateRetryReusesPendingAttemptWithoutSecondProviderCharge(): void
    {
        $harness = $this->createHarness('en_attente');
        (new \ReflectionProperty(User::class, 'id'))->setValue($harness['reservation']->getUser(), 42);
        $harness['reservation']
            ->setPaymentPhone('+242060000001')
            ->setPaymentExpiresAt(new \DateTime('+15 minutes'));
        $gateway = $this->createGateway(new MobileMoneyStatus(MobileMoneyStatus::PENDING));
        $gateway->expects(self::never())->method('requestToPay');
        $controller = $this->createPaymentConfirmController($harness, $gateway);

        $response = $controller->initiate(new Request(content: json_encode([
            'reservationId' => 1,
            'paymentMethod' => 'MTN_MOMO',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('internal-reference', $payload['transactionId']);
        self::assertTrue($payload['idempotent']);
    }

    public function testUncertainInitiationIsReturnedAsPendingForConfirmation(): void
    {
        $harness = $this->createHarness('en_attente');
        (new \ReflectionProperty(User::class, 'id'))->setValue($harness['reservation']->getUser(), 42);
        $harness['reservation']
            ->setPaymentPhone('+242060000001')
            ->setPaymentExpiresAt(new \DateTime('+15 minutes'));
        $harness['log']->setStatus('FAILED');
        $gateway = $this->createGateway(new MobileMoneyStatus(MobileMoneyStatus::PENDING));
        $gateway->expects(self::once())
            ->method('requestToPay')
            ->willThrowException(new MobileMoneyException('temporary provider error'));
        $controller = $this->createPaymentConfirmController($harness, $gateway);

        $response = $controller->initiate(new Request(content: json_encode([
            'reservationId' => 1,
            'paymentMethod' => 'MTN_MOMO',
        ], JSON_THROW_ON_ERROR)));
        $payload = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(202, $response->getStatusCode());
        self::assertSame('PENDING', $payload['status']);
        self::assertNotEmpty($payload['transactionId']);
    }

    public function testConfirmCooldownDoesNotCallProviderAndReturnsCurrentPendingStatus(): void
    {
        $harness = $this->createHarness('en_attente');
        $owner = $harness['reservation']->getUser();
        (new \ReflectionProperty(User::class, 'id'))->setValue($owner, 42);
        $harness['log']->setProcessedAt(new \DateTime('-1 second'));
        $gateway = $this->createGateway(new MobileMoneyStatus(MobileMoneyStatus::PENDING));
        $gateway->expects(self::never())->method('getCollectionStatus');
        $controller = $this->createPaymentConfirmController($harness, $gateway);

        $payload = json_decode((string) $controller
            ->confirm(new Request(content: '{"transaction_id":"internal-reference"}'))
            ->getContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('pending', $payload['status']);
        self::assertGreaterThan(0, $payload['nextCheckInSeconds']);
    }

    public function testConfirmPerUserLimitReturnsPendingWithoutCallingProvider(): void
    {
        $harness = $this->createHarness('en_attente');
        $owner = $harness['reservation']->getUser();
        (new \ReflectionProperty(User::class, 'id'))->setValue($owner, 42);
        $gateway = $this->createGateway(new MobileMoneyStatus(MobileMoneyStatus::PENDING));
        $gateway->expects(self::never())->method('getCollectionStatus');
        $controller = $this->createPaymentConfirmController($harness, $gateway, 42, false);

        $payload = json_decode((string) $controller
            ->confirm(new Request(content: '{"transaction_id":"internal-reference"}'))
            ->getContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('pending', $payload['status']);
        self::assertGreaterThan(0, $payload['nextCheckInSeconds']);
    }

    public function testConfirmProviderFailureRemainsPendingForTechnicalErrors(): void
    {
        $harness = $this->createHarness('en_attente');
        (new \ReflectionProperty(User::class, 'id'))->setValue($harness['reservation']->getUser(), 42);
        $gateway = $this->createGateway(new MobileMoneyStatus(MobileMoneyStatus::PENDING));
        $gateway->expects(self::once())
            ->method('getCollectionStatus')
            ->with('internal-reference')
            ->willThrowException(new MobileMoneyException('temporary provider error'));
        $controller = $this->createPaymentConfirmController($harness, $gateway);

        $payload = json_decode((string) $controller
            ->confirm(new Request(content: '{"transaction_id":"internal-reference"}'))
            ->getContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('pending', $payload['status']);
        self::assertSame(
            'Vérification momentanément indisponible. Le paiement reste en attente.',
            $payload['message'],
        );
        self::assertSame('PENDING', $harness['log']->getStatus());
    }

    /**
     * @return array{
     *   service: PaymentSettlementService,
     *   reservation: Reservation,
     *   log: PaymentLog,
     *   ticket: Ticket,
     *   trip: Trip,
     *   wallet: WalletService&\PHPUnit\Framework\MockObject\MockObject,
     *   adminNotifications: AdminNotificationService&\PHPUnit\Framework\MockObject\MockObject,
     *   auditLogger: AuditLogger,
     *   entityManager: EntityManagerInterface&\PHPUnit\Framework\MockObject\MockObject,
     *   commitState: \stdClass,
     *   refundRequests: array<int, RefundRequest>,
     *   persistedEntities: array<int, object>
     * }
     */
    private function createHarness(string $reservationStatus): array
    {
        $agency = new Agency();
        $trip = new Trip();
        $trip->setAgency($agency);
        $trip->setSeatsReserved(1);
        (new \ReflectionProperty(Trip::class, 'id'))->setValue($trip, 1);
        $reservation = (new Reservation())
            ->setUser(new User())
            ->setTrip($trip)
            ->setPricingSnapshot(750, 500, 0, 1250, 400)
            ->setPaymentStatus($reservationStatus);
        $priceSnapshot = new ReservationPriceSnapshot(
            reservation: $reservation,
            trip: $trip,
            version: 1,
            reason: 'booking',
            ticketAmount: 750,
            serviceFeeAmount: 500,
            gatewayFeeAmount: 0,
            totalPaid: 1250,
            gatewayRateBps: 400,
            pricingVersion: PricingService::PRICING_VERSION,
        );
        $reservation->assignPriceSnapshot($priceSnapshot);
        $ticket = (new Ticket())
            ->setReservation($reservation)
            ->setTicketAmount(750)
            ->setServiceFeeAmount(500)
            ->setStatus('en_attente');
        (new \ReflectionProperty(Ticket::class, 'id'))->setValue($ticket, 1);

        $log = (new PaymentLog())
            ->setReservation($reservation)
            ->setAmount('1250.00')
            ->setOperator('MTN_MOMO')
            ->setReference('internal-reference')
            ->setStatus('PENDING');
        (new \ReflectionProperty(Reservation::class, 'id'))->setValue($reservation, 1);
        (new \ReflectionProperty(PaymentLog::class, 'id'))->setValue($log, 1);

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::any())->method('beginTransaction');
        $commitState = (object) ['committed' => false];
        $connection->expects(self::any())->method('commit')->willReturnCallback(
            static function () use ($commitState): void {
                $commitState->committed = true;
            }
        );

        $lockState = (object) ['paymentLogLocks' => 0];
        $query = $this->createMock(Query::class);
        $query->expects(self::any())
            ->method('setLockMode')
            ->with(LockMode::PESSIMISTIC_WRITE)
            ->willReturnCallback(static function () use ($query, $lockState): Query {
                ++$lockState->paymentLogLocks;
                return $query;
            });
        $query->method('getSingleResult')->willReturn($log);
        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('setParameter')->willReturnSelf();
        $queryBuilder->method('getQuery')->willReturn($query);

        $paymentLogRepository = $this->createMock(EntityRepository::class);
        $paymentLogRepository->method('findOneBy')->willReturnCallback(
            static function (array $criteria) use ($log, $reservation): ?PaymentLog {
                if (isset($criteria['status']) && $criteria['status'] !== $log->getStatus()) {
                    return null;
                }
                if (isset($criteria['providerReference']) && $criteria['providerReference'] === $log->getProviderReference()) {
                    return $log;
                }
                if (isset($criteria['reference']) && $criteria['reference'] === $log->getReference()) {
                    return $log;
                }
                return isset($criteria['reservation']) && $criteria['reservation'] === $reservation ? $log : null;
            }
        );
        $paymentLogRepository->method('find')->willReturn($log);
        $paymentLogQuery = $this->resultQueryBuilder([$log]);
        $paymentLogRepository->method('createQueryBuilder')->willReturn($paymentLogQuery);
        $reservationRepository = $this->createMock(EntityRepository::class);
        $reservationRepository->method('find')->willReturn($reservation);
        $reservationRepository->method('createQueryBuilder')->willReturn($this->resultQueryBuilder([$reservation]));
        $ticketRepository = $this->createMock(EntityRepository::class);
        $ticketRepository->method('findBy')->willReturn([$ticket]);
        $tripRepository = $this->createMock(EntityRepository::class);
        $tripRepository->method('find')->willReturn($trip);
        $paymentIntentRepository = $this->createMock(EntityRepository::class);
        $paymentIntentRepository->method('findOneBy')->willReturn(null);

        $refundRequests = [];
        $persistedEntities = [];
        $refundRequestRepository = $this->createMock(EntityRepository::class);
        $refundRequestRepository->method('findOneBy')->willReturnCallback(
            static function (array $criteria) use (&$refundRequests): ?RefundRequest {
                foreach ($refundRequests as $refundRequest) {
                    if (
                        (isset($criteria['paymentLog']) && $criteria['paymentLog'] === $refundRequest->getPaymentLog())
                        || (isset($criteria['providerReference']) && $criteria['providerReference'] === $refundRequest->getProviderReference())
                    ) {
                        return $refundRequest;
                    }
                }
                return null;
            }
        );

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->method('createQueryBuilder')->willReturn($queryBuilder);
        $entityManager->method('getRepository')->willReturnCallback(
            static function (string $class) use (
                $paymentLogRepository,
                $reservationRepository,
                $refundRequestRepository,
                $paymentIntentRepository,
                $ticketRepository,
                $tripRepository,
            ): EntityRepository {
                return match ($class) {
                PaymentLog::class => $paymentLogRepository,
                Reservation::class => $reservationRepository,
                RefundRequest::class => $refundRequestRepository,
                PaymentIntent::class => $paymentIntentRepository,
                \App\Entity\Ticket::class => $ticketRepository,
                Trip::class => $tripRepository,
                default => throw new \LogicException('Unexpected repository: ' . $class),
                };
            }
        );
        $entityManager->method('persist')->willReturnCallback(
            static function (object $entity) use (&$refundRequests, &$persistedEntities): void {
                $persistedEntities[] = $entity;
                if ($entity instanceof RefundRequest && !in_array($entity, $refundRequests, true)) {
                    $refundRequests[] = $entity;
                }
            }
        );
        $entityManager->method('getClassMetadata')->with(AuditLog::class)->willReturn(new ClassMetadata(AuditLog::class));

        $wallet = $this->createMock(WalletService::class);
        $adminNotifications = $this->createMock(AdminNotificationService::class);
        $managerRegistry = $this->createMock(ManagerRegistry::class);
        $managerRegistry->method('getManagerForClass')->with(AuditLog::class)->willReturn($entityManager);
        $auditRepository = new AuditLogRepository($managerRegistry);
        $auditLogger = new AuditLogger(
            $auditRepository,
            $this->createMock(TokenStorageInterface::class),
            new RequestStack(),
        );

        return [
            'service' => new PaymentSettlementService(
                $entityManager,
                new DomainStateTransitionService(),
                $wallet,
                $this->createMock(NotificationBroadcastService::class),
                $adminNotifications,
                $auditLogger,
            ),
            'reservation' => $reservation,
            'log' => $log,
            'ticket' => $ticket,
            'trip' => $trip,
            'wallet' => $wallet,
            'adminNotifications' => $adminNotifications,
            'auditLogger' => $auditLogger,
            'entityManager' => $entityManager,
            'commitState' => $commitState,
            'lockState' => $lockState,
            'refundRequests' => &$refundRequests,
            'persistedEntities' => &$persistedEntities,
        ];
    }

    private function createFactory(MobileMoneyGatewayInterface $gateway): MobileMoneyGatewayFactory
    {
        return new MobileMoneyGatewayFactory(
            [$gateway],
            new \App\Service\MobileMoney\PaymentProviderResolver(),
            'dev',
            'https://sandbox.example.invalid',
            'sandbox',
            'EUR',
            new NullLogger(),
        );
    }

    private function createPawaPayFactory(): \App\Service\MobileMoney\PawaPayGatewayFactory
    {
        return new \App\Service\MobileMoney\PawaPayGatewayFactory(
            [],
            new \App\Service\MobileMoney\PaymentProviderResolver(),
        );
    }

    private function createPawaPaySettlementStub(): \App\Service\PawaPaySettlementService
    {
        return (new \ReflectionClass(\App\Service\PawaPaySettlementService::class))
            ->newInstanceWithoutConstructor();
    }

    private function createPawaPaySettlementService(
        array $harness,
        string $providerStatus,
        int $providerAmount = 1250,
        string $providerCurrency = 'XAF',
        string $providerCode = 'MTN_MOMO_COG',
        ?\stdClass &$statusCheck = null,
    ): \App\Service\PawaPaySettlementService {
        $statusCheck ??= (object) ['called' => false];
        $provider = \App\Enum\PaymentProvider::MTN_MOMO_COG;
        $reference = \App\Service\MobileMoney\Uuid4Generator::generate();
        $harness['log']->setOperator($provider->value)->setPaymentGateway('pawapay')->setReference($reference);
        $data = [
            'depositId' => $reference,
            'status' => $providerStatus,
            'amount' => (string) $providerAmount,
            'currency' => $providerCurrency,
            'country' => 'COG',
            'payer' => [
                'type' => 'MMO',
                'accountDetails' => [
                    'phoneNumber' => '242063456789',
                    'provider' => $providerCode,
                ],
            ],
        ];
        if ($providerStatus === 'COMPLETED') {
            $data['providerTransactionId'] = 'pawapay-provider-reference';
        } else {
            $data['failureReason'] = ['failureCode' => 'PAYMENT_NOT_APPROVED'];
        }
        $gateway = new \App\Service\MobileMoney\PawaPayGateway(
            new \Symfony\Component\HttpClient\MockHttpClient(function () use ($data, $statusCheck): \Symfony\Component\HttpClient\Response\MockResponse {
                $statusCheck->called = true;
                return new \Symfony\Component\HttpClient\Response\MockResponse(json_encode([
                    'status' => 'FOUND',
                    'data' => $data,
                ], JSON_THROW_ON_ERROR));
            }),
            new \App\Service\MobileMoney\PaymentProviderResolver(),
            new \App\Service\MobileMoney\PawaPayFailureMessageMapper(),
            $provider->value,
            'https://api.sandbox.pawapay.io',
            'sandbox-token',
            '',
            '',
        );
        $providerResolver = new \App\Service\MobileMoney\PaymentProviderResolver();

        return new \App\Service\PawaPaySettlementService(
            $harness['entityManager'],
            new \App\Service\MobileMoney\PawaPayGatewayFactory([$gateway], $providerResolver),
            $harness['service'],
            new \App\Service\PawaPayRescheduleSettlementService(
                $harness['entityManager'],
                new RescheduleService(
                    $harness['entityManager'],
                    $harness['wallet'],
                    $harness['auditLogger'],
                    new PricingService(),
                ),
                $harness['auditLogger'],
            ),
            new \App\Service\MobileMoney\PawaPayFailureMessageMapper(),
            $harness['adminNotifications'],
            new NullLogger(),
        );
    }

    private function assertPawaPayMismatchRequiresAttention(int $amount, string $currency, string $provider): void
    {
        $harness = $this->createHarness('en_attente');
        $harness['wallet']->expects(self::never())->method('creditForReservationPayment');
        $harness['adminNotifications']->expects(self::once())
            ->method('notifyEvent')
            ->with('Dépôt PawaPay à vérifier', self::anything(), 'PAWAPAY_NEEDS_ATTENTION', self::anything());
        $service = $this->createPawaPaySettlementService($harness, 'COMPLETED', $amount, $currency, $provider);
        $event = new \App\Entity\PawaPayCallbackEvent($harness['log']->getReference(), 'COMPLETED', '{}');

        self::assertSame('NEEDS_ATTENTION', $service->processCallback($event));
        self::assertSame('NEEDS_ATTENTION', $harness['log']->getStatus());
        self::assertSame('en_attente', $harness['reservation']->getPaymentStatus());
        self::assertSame('needs_attention', $event->getProcessingStatus());
        self::assertSame(
            [],
            array_values(array_filter(
                $harness['persistedEntities'],
                static fn (object $entity): bool => $entity instanceof \App\Entity\WalletTransaction,
            )),
            'A provider mismatch must not write a wallet ledger entry.',
        );
    }

    private function createPaymentConfirmController(
        array $harness,
        MobileMoneyGatewayInterface $gateway,
        int $currentUserId = 42,
        bool $userLimitAccepted = true,
    ): PaymentController {
        $limiter = $this->createMock(LimiterInterface::class);
        $limiter->method('consume')->willReturn(new RateLimit(
            $userLimitAccepted ? 19 : 0,
            new \DateTimeImmutable('+20 seconds'),
            $userLimitAccepted,
            20,
        ));
        $limiterFactory = $this->createMock(RateLimiterFactoryInterface::class);
        $limiterFactory->method('create')->with((string) $currentUserId)->willReturn($limiter);
        $momoFeeService = $this->createMock(\App\Service\MomoFeeService::class);
        $momoFeeService->method('isOperatorEnabled')->willReturn(true);
        $controller = new PaymentController(
            $harness['entityManager'],
            $this->createMock(NotificationBroadcastService::class),
            $harness['wallet'],
            new DomainStateTransitionService(),
            $harness['auditLogger'],
            new RescheduleService($harness['entityManager'], $harness['wallet'], $harness['auditLogger'], new PricingService()),
            $this->createFactory($gateway),
            $this->createPawaPayFactory(),
            new \App\Service\MobileMoney\PawaPayFailureMessageMapper(),
            new \App\Service\MobileMoney\PaymentProviderResolver(),
            $momoFeeService,
            $harness['service'],
            $limiterFactory,
            new NullLogger(),
            4,
        );
        $currentUser = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($currentUser, $currentUserId);
        $container = new ContainerBuilder();
        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage->method('getToken')->willReturn(
            new UsernamePasswordToken($currentUser, 'main', ['ROLE_USER']),
        );
        $container->set('security.token_storage', $tokenStorage);
        $controller->setContainer($container);

        return $controller;
    }

    /**
     * @param array<int, object> $results
     */
    private function resultQueryBuilder(array $results): QueryBuilder
    {
        $query = $this->createMock(Query::class);
        $query->method('getResult')->willReturn($results);
        $builder = $this->createMock(QueryBuilder::class);
        foreach (['where', 'orWhere', 'andWhere', 'leftJoin', 'setParameter', 'orderBy'] as $method) {
            $builder->method($method)->willReturnSelf();
        }
        $builder->method('getQuery')->willReturn($query);

        return $builder;
    }

    private function createGateway(MobileMoneyStatus $status): MobileMoneyGatewayInterface
    {
        $gateway = $this->createMock(MobileMoneyGatewayInterface::class);
        $gateway->method('getOperatorCode')->willReturn('MTN_MOMO');
        $gateway->method('getCollectionStatus')->willReturnCallback(
            function (string $reference) use ($status): MobileMoneyStatus {
                $this->lastProviderStatusReference = $reference;
                return $status;
            },
        );

        return $gateway;
    }
}
