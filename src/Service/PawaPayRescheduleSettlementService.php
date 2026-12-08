<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\PaymentIntent;
use App\Entity\PaymentLog;
use App\Entity\RefundRequest;
use App\Entity\ReservationReschedule;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final class PawaPayRescheduleSettlementService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RescheduleService $rescheduleService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function process(
        PaymentIntent $paymentIntent,
        string $status,
        ?string $providerReference,
        int $amount,
        \DateTimeImmutable $paidAt,
        string $rawResponse,
    ): string {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $intent = $this->em->getRepository(PaymentIntent::class)->find(
                $paymentIntent->getId(),
                LockMode::PESSIMISTIC_WRITE,
            );
            if (!$intent) {
                throw new \RuntimeException('Intention de paiement PawaPay introuvable.');
            }
            if ($intent->getAmount() !== $amount) {
                throw new \RuntimeException('Le montant confirmé par PawaPay ne correspond pas au devis.');
            }
            if (in_array($intent->getStatus(), [
                PaymentIntent::STATUS_SUCCESS,
                PaymentIntent::STATUS_FAILED,
                PaymentIntent::STATUS_REFUND_PENDING,
            ], true)) {
                $connection->commit();
                return $intent->getStatus();
            }

            $adjustment = $intent->getReschedule();
            $reservation = $intent->getReservation();
            if (!$adjustment || !$reservation || $adjustment->getStatus() !== ReservationReschedule::STATUS_PAYMENT_PENDING) {
                throw new \RuntimeException('Le report associé à l’intention PawaPay n’est plus payable.');
            }
            $intent->setProviderReference($providerReference)
                ->setRawResponse($rawResponse)
                ->setProcessedAt(new \DateTimeImmutable())
                ->setStatus($status);

            if ($status === 'FAILED') {
                $adjustment->setStatus(ReservationReschedule::STATUS_FAILED);
                $this->em->persist($intent);
                $this->em->persist($adjustment);
                $this->em->flush();
                $connection->commit();
                return PaymentIntent::STATUS_FAILED;
            }
            if ($status !== 'SUCCESS' || $providerReference === null || trim($providerReference) === '') {
                throw new \RuntimeException('Résultat de paiement PawaPay invalide pour le report.');
            }

            if ($adjustment->getQuoteExpiresAt() && $adjustment->getQuoteExpiresAt() < $paidAt) {
                $user = $intent->getUser();
                $agency = $reservation->getTrip()?->getAgency();
                if (!$user || !$agency) {
                    throw new \RuntimeException('Le remboursement du paiement tardif ne peut pas être tracé.');
                }

                $latePayment = (new PaymentLog())
                    ->setReservation($reservation)
                    ->setUser($user)
                    ->setOperator($intent->getOperator())
                    ->setPaymentGateway('pawapay')
                    ->setReference(\App\Service\MobileMoney\Uuid4Generator::generate())
                    ->setProviderReference($providerReference)
                    ->setAmount($amount)
                    ->setStatus('REFUND_PENDING')
                    ->setRawResponse($rawResponse)
                    ->setProcessedAt(new \DateTime())
                    ->setProviderPaidAt($paidAt)
                    ->setLatePaymentRefund(true);
                $refundRequest = (new RefundRequest())
                    ->setAgency($agency)
                    ->setReservation($reservation)
                    ->setReschedule($adjustment)
                    ->setPaymentLog($latePayment)
                    ->setRequestedBy($user)
                    ->setRequestedAmount($amount)
                    ->setReason('Paiement PawaPay reçu après expiration du devis; remboursement intégral requis.');

                $intent->setStatus(PaymentIntent::STATUS_REFUND_PENDING);
                $adjustment->setStatus(ReservationReschedule::STATUS_LATE_REFUND_REQUIRED);
                $this->em->persist($latePayment);
                $this->em->persist($refundRequest);
                $this->em->persist($intent);
                $this->em->persist($adjustment);
                $this->em->flush();
                $this->auditLogger->record(
                    'RESCHEDULE_PAYMENT_LATE_REFUND_REQUIRED',
                    'PaymentIntent',
                    (string) $intent->getId(),
                    ['status' => PaymentIntent::STATUS_PENDING],
                    ['status' => PaymentIntent::STATUS_REFUND_PENDING],
                    ['reservationId' => $reservation->getId(), 'refundRequestId' => $refundRequest->getId(), 'amount' => $amount],
                );
                $this->em->flush();
                $connection->commit();
                return PaymentIntent::STATUS_REFUND_PENDING;
            }

            $intent->setStatus(PaymentIntent::STATUS_SUCCESS);
            $adjustment->setStatus(ReservationReschedule::STATUS_READY);
            $this->em->persist($intent);
            $this->em->persist($adjustment);
            $this->em->flush();
            $this->rescheduleService->finalize($adjustment);
            $this->auditLogger->record(
                'RESCHEDULE_PAYMENT_SUCCEEDED',
                'PaymentIntent',
                (string) $intent->getId(),
                ['status' => PaymentIntent::STATUS_PENDING],
                ['status' => PaymentIntent::STATUS_SUCCESS],
                ['reservationId' => $reservation->getId(), 'rescheduleId' => $adjustment->getId(), 'amount' => $amount],
            );
            $this->em->flush();
            $connection->commit();
            return PaymentIntent::STATUS_SUCCESS;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }
}
