<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Notification;
use App\Entity\PaymentLog;
use App\Entity\RefundRequest;
use App\Entity\Reservation;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final class PaymentSettlementService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DomainStateTransitionService $stateTransitions,
        private readonly WalletService $walletService,
        private readonly NotificationBroadcastService $notificationBroadcaster,
        private readonly AdminNotificationService $adminNotificationService,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @return array{status: string, idempotent?: bool}
     */
    public function process(
        PaymentLog $paymentLog,
        string $status,
        ?string $providerReference,
        int|string $amount,
        \DateTimeImmutable $paidAt,
        string $rawResponse,
        bool $preExpirationCheck = false,
    ): array {
        $amount = XafAmount::parse($amount, 'paymentSettlement.amount');
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        $notification = null;
        $lateRefundCreated = false;
        $notifyLateRefund = false;

        try {
            $log = $this->em->createQueryBuilder()
                ->select('p')
                ->from(PaymentLog::class, 'p')
                ->where('p.id = :id')
                ->setParameter('id', $paymentLog->getId())
                ->getQuery()
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->getSingleResult();

            $reservation = $log->getReservation();
            if (!$reservation) {
                throw new \RuntimeException('Payment is not linked to a reservation.');
            }
            $reservation = $this->em->getRepository(Reservation::class)->find(
                $reservation->getId(),
                LockMode::PESSIMISTIC_WRITE,
            );
            if (!$reservation) {
                throw new \RuntimeException('Reservation not found.');
            }

            if ($log->getAmount() !== $amount) {
                throw new \RuntimeException('Payment amount mismatch.');
            }
            if (!in_array($status, ['PENDING', 'SUCCESS', 'FAILED'], true)) {
                throw new \RuntimeException('Unsupported provider payment status.');
            }
            if ($status === 'SUCCESS' && (!$providerReference || trim($providerReference) === '')) {
                throw new \RuntimeException('Successful payment is missing the provider reference.');
            }
            if ($status === 'SUCCESS') {
                $reservation->assertPricingSnapshotInvariant();
            }

            if ($providerReference !== null && trim($providerReference) !== '') {
                $sameProviderLog = $this->em->getRepository(PaymentLog::class)->findOneBy([
                    'providerReference' => $providerReference,
                ]);
                if ($sameProviderLog && $sameProviderLog->getId() !== $log->getId()) {
                    throw new \RuntimeException('Provider reference already belongs to another payment.');
                }
            }

            if (in_array($log->getStatus(), ['SUCCESS', 'DUPLICATE'], true)) {
                $connection->commit();
                return ['status' => (string) $log->getStatus(), 'idempotent' => true];
            }

            $reservationCreatedAt = $reservation->getCreatedAt();
            if ($status === 'SUCCESS' && $reservationCreatedAt
                && $paidAt < \DateTimeImmutable::createFromInterface($reservationCreatedAt)->modify('-5 minutes')) {
                throw new \RuntimeException('Payment timestamp predates the reservation.');
            }

            $log->setProviderReference($providerReference)
                ->setProcessedAt(new \DateTime())
                ->setRawResponse($rawResponse);

            if ($status === 'PENDING') {
                $log->setStatus('PENDING');
                $this->em->persist($log);
                $this->em->flush();
                $connection->commit();

                return ['status' => 'PENDING'];
            }

            if ($status === 'FAILED') {
                $log->setStatus('FAILED')->setExpirationStatusUnknown(false);
                if ($reservation->getPaymentStatus() === 'en_attente') {
                    $this->stateTransitions->transitionReservationPayment($reservation, 'echoue');
                }
                $reservation->setPaymentStatusUnknown(false);
                $this->em->persist($reservation);
                $this->em->persist($log);
                $this->em->flush();
                $connection->commit();
                return ['status' => 'FAILED'];
            }

            if ($reservation->getPaymentStatus() === 'paye') {
                $log->setStatus('DUPLICATE');
                $this->em->persist($log);
                $this->em->flush();
                $connection->commit();
                $this->adminNotificationService->notifyEvent(
                    'Paiement concurrent détecté',
                    sprintf('Un paiement concurrent a été reçu pour la réservation #%d.', $reservation->getId()),
                    'PAYMENT_DUPLICATE',
                    ['reservationId' => $reservation->getId(), 'paymentLogId' => $log->getId()],
                );
                return ['status' => 'DUPLICATE'];
            }

            $isLate = $log->getReservationExpiredAt() !== null
                || in_array($reservation->getPaymentStatus(), ['echoue', 'annule', 'rembourse'], true)
                || (!$preExpirationCheck && $reservation->getPaymentExpiresAt() !== null
                    && $paidAt > \DateTimeImmutable::createFromInterface($reservation->getPaymentExpiresAt()));

            if ($isLate) {
                $refundRequest = $this->em->getRepository(RefundRequest::class)->findOneBy([
                    'paymentLog' => $log,
                ]);
                if (!$refundRequest) {
                    $refundRequest = $this->em->getRepository(RefundRequest::class)->findOneBy([
                        'providerReference' => $providerReference,
                    ]);
                    if ($refundRequest && $refundRequest->getPaymentLog()?->getId() !== $log->getId()) {
                        throw new \RuntimeException('Provider reference is already linked to another refund request.');
                    }
                }
                if ($refundRequest && $refundRequest->getStatus() !== RefundRequest::STATUS_PENDING) {
                    $log->setProviderPaidAt(\DateTime::createFromImmutable($paidAt))->setLatePaymentRefund(true);
                    $reservation->setPaymentStatusUnknown(false);
                    $this->em->persist($log);
                    $this->em->persist($reservation);
                    $this->em->flush();
                    $connection->commit();

                    return ['status' => (string) $log->getStatus(), 'idempotent' => true];
                }

                if (!$refundRequest) {
                    $agency = $reservation->getTrip()?->getAgency();
                    $user = $reservation->getUser();
                    if (!$agency || !$user) {
                        throw new \RuntimeException('Late payment refund is missing its agency or customer.');
                    }

                    $refundRequest = (new RefundRequest())
                        ->setAgency($agency)
                        ->setReservation($reservation)
                        ->setRequestedBy($user)
                        ->setRequestedAmount($amount)
                        ->setReason('Paiement reçu après expiration ou annulation; remboursement à traiter.')
                        ->setPaymentLog($log)
                        ->setProviderReference($providerReference);
                    $this->em->persist($refundRequest);
                    $lateRefundCreated = true;
                }
                if ($refundRequest->getPaymentLog() === null) {
                    $refundRequest->setPaymentLog($log)->setProviderReference($providerReference);
                    $this->em->persist($refundRequest);
                }
                $notifyLateRefund = $log->getLateRefundNotifiedAt() === null;

                $log->setStatus('REFUND_PENDING')
                    ->setProviderPaidAt(\DateTime::createFromImmutable($paidAt))
                    ->setExpirationStatusUnknown(false)
                    ->setLatePaymentRefund(true);
                $reservation->setPaymentStatusUnknown(false);
                $this->em->persist($reservation);
                $this->em->persist($log);
                $this->em->flush();
                if ($lateRefundCreated) {
                    $this->auditLogger->record(
                        'LATE_PAYMENT_REFUND_REQUESTED',
                        'PaymentLog',
                        (string) $log->getId(),
                        ['status' => 'PENDING'],
                        ['status' => 'REFUND_PENDING'],
                        [
                            'reservationId' => $reservation->getId(),
                            'providerReference' => $providerReference,
                            'amount' => $amount,
                            'paidAt' => $paidAt->format(\DateTimeInterface::ATOM),
                        ],
                    );
                }
                $this->em->flush();
                $connection->commit();

                if ($notifyLateRefund) {
                    $this->adminNotificationService->notifyEvent(
                        'Paiement tardif à rembourser',
                        sprintf(
                            'Un paiement de %s a été reçu après expiration ou annulation de la réservation #%d. Une demande de remboursement est en attente.',
                            $amount,
                            $reservation->getId(),
                        ),
                        'PAYMENT_LATE',
                        ['reservationId' => $reservation->getId(), 'paymentLogId' => $log->getId()],
                    );
                    $this->markLateRefundNotificationSent($log);
                }

                return ['status' => 'REFUND_PENDING'];
            }

            if ($reservation->getPaymentStatus() !== 'en_attente') {
                throw new \RuntimeException('Reservation is not eligible for payment confirmation.');
            }

            $providerPaidAt = \DateTime::createFromImmutable($paidAt);
            $this->stateTransitions->transitionReservationPayment($reservation, 'paye');
            $reservation->setPaymentStatusUnknown(false);
            $log->setStatus('SUCCESS')->setProviderPaidAt($providerPaidAt);
            $this->em->persist($reservation);
            $this->em->persist($log);
            $this->walletService->creditForReservationPayment($reservation);

            $notification = new Notification();
            $notification->setRecipientType('user')
                ->setRecipientId($reservation->getUser()?->getId())
                ->setTitle('Paiement confirmé')
                ->setContent(sprintf('Votre paiement pour la réservation #%d a été confirmé.', $reservation->getId()))
                ->setCategory('PAYMENT');
            $this->em->persist($notification);
            $this->em->flush();
            $this->auditLogger->record(
                'PAYMENT_SUCCEEDED',
                'PaymentLog',
                (string) $log->getId(),
                ['status' => 'PENDING', 'reservationPaymentStatus' => 'en_attente'],
                ['status' => 'SUCCESS', 'reservationPaymentStatus' => $reservation->getPaymentStatus()],
                [
                    'source' => 'payment.provider_result',
                    'reservationId' => $reservation->getId(),
                    'providerReference' => $providerReference,
                    'amount' => $amount,
                ],
            );
            $this->em->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $e;
        }

        if ($notification) {
            $this->notificationBroadcaster->broadcast($notification);
        }
        $this->adminNotificationService->notifyEvent(
            'Paiement confirmé',
            sprintf('Le paiement de la réservation #%d a été confirmé par le prestataire.', $reservation->getId()),
            'PAYMENT',
            ['reservationId' => $reservation->getId(), 'paymentLogId' => $log->getId()],
        );

        return ['status' => 'SUCCESS'];
    }

    private function markLateRefundNotificationSent(PaymentLog $paymentLog): void
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $log = $this->em->getRepository(PaymentLog::class)->find(
                $paymentLog->getId(),
                LockMode::PESSIMISTIC_WRITE,
            );
            if (!$log) {
                throw new \RuntimeException('Journal de paiement introuvable pendant la notification du remboursement tardif.');
            }
            $log->setLateRefundNotifiedAt(new \DateTime());
            $this->em->persist($log);
            $this->em->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $e;
        }
    }
}
