<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\PawaPayCallbackEvent;
use App\Entity\PaymentIntent;
use App\Entity\PaymentLog;
use App\Service\MobileMoney\MobileMoneyStatus;
use App\Service\MobileMoney\PawaPayGatewayFactory;
use App\Service\MobileMoney\PawaPayFailureMessageMapper;
use App\Service\XafAmount;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

final class PawaPaySettlementService implements PawaPayCallbackSettlementInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PawaPayGatewayFactory $gatewayFactory,
        private readonly PaymentSettlementService $paymentSettlement,
        private readonly PawaPayRescheduleSettlementService $rescheduleSettlement,
        private readonly PawaPayFailureMessageMapper $failureMessages,
        private readonly AdminNotificationService $adminNotifications,
        private readonly LoggerInterface $logger,
    ) {}

    public function processCallback(PawaPayCallbackEvent $event): string
    {
        $log = $this->em->getRepository(PaymentLog::class)->findOneBy(['reference' => $event->getDepositId()]);
        $intent = $log === null
            ? $this->em->getRepository(PaymentIntent::class)->findOneBy(['reference' => $event->getDepositId()])
            : null;

        if ($log === null && $intent === null) {
            return $this->attention($event, null, null, 'Aucun paiement interne ne correspond au dépôt PawaPay.');
        }
        $targetGateway = $log?->getPaymentGateway() ?? $intent?->getPaymentGateway();
        if ($targetGateway !== 'pawapay') {
            return $this->attention($event, $log, $intent, 'Le dépôt PawaPay ne correspond pas à une tentative PawaPay interne.');
        }

        $operator = $log?->getOperator() ?? $intent?->getOperator();
        $providerStatus = $this->gatewayFactory->get((string) $operator)
            ->getCollectionStatus($event->getDepositId());
        $payloadStatus = strtoupper($event->getFinalStatus());
        if (!in_array($payloadStatus, ['COMPLETED', 'FAILED', 'IN_RECONCILIATION'], true)) {
            return $this->attention($event, $log, $intent, 'Le callback contient un statut PawaPay inconnu.');
        }

        return $this->applyConfirmedStatus($event, $log, $intent, $providerStatus);
    }

    public function reconcilePaymentLog(PaymentLog $log): string
    {
        $status = $this->gatewayFactory->get((string) $log->getOperator())
            ->getCollectionStatus((string) $log->getReference());
        return $this->applyConfirmedStatus(null, $log, null, $status);
    }

    public function reconcilePaymentIntent(PaymentIntent $intent): string
    {
        $status = $this->gatewayFactory->get($intent->getOperator())
            ->getCollectionStatus($intent->getReference());
        return $this->applyConfirmedStatus(null, null, $intent, $status);
    }

    public function markPaymentLogNeedsAttention(PaymentLog $log, string $reason): void
    {
        $this->attention(null, $log, null, $reason);
    }

    public function markPaymentIntentNeedsAttention(PaymentIntent $intent, string $reason): void
    {
        $this->attention(null, null, $intent, $reason);
    }

    public function markCallbackNeedsAttention(PawaPayCallbackEvent $event, string $reason): void
    {
        $this->attention($event, null, null, $reason);
    }

    private function applyConfirmedStatus(
        ?PawaPayCallbackEvent $event,
        ?PaymentLog $log,
        ?PaymentIntent $intent,
        MobileMoneyStatus $status,
    ): string {
        if ($status->status === MobileMoneyStatus::NEEDS_ATTENTION) {
            return $this->attention($event, $log, $intent, 'PawaPay a renvoyé un statut de dépôt inconnu.');
        }
        if ($status->status === MobileMoneyStatus::PENDING) {
            $event?->markProcessed();
            if ($event) {
                $this->em->flush();
            }
            return 'PENDING';
        }

        $amount = $log?->getAmount() ?? $intent?->getAmount();
        if ($amount === null) {
            return $this->attention($event, $log, $intent, 'Le montant attendu du dépôt interne est absent.');
        }
        if ($status->reason !== 'NOT_FOUND') {
            try {
                $data = json_decode($status->rawResponse ?? '', true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return $this->attention($event, $log, $intent, 'La réponse de statut PawaPay est illisible.');
            }
            $deposit = $data['data'] ?? null;
            if (
                !is_array($deposit)
                || ($deposit['depositId'] ?? null) !== ($log?->getReference() ?? $intent?->getReference())
                || !is_string($deposit['amount'] ?? null)
                || !preg_match('/^\d+$/D', $deposit['amount'])
            ) {
                return $this->attention($event, $log, $intent, 'Les identifiants ou le montant du dépôt PawaPay ne correspondent pas.');
            }
            try {
                if (XafAmount::parse($deposit['amount'], 'pawapay.deposit.amount') !== $amount) {
                    return $this->attention($event, $log, $intent, 'Le montant confirmé par PawaPay ne correspond pas au snapshot interne.');
                }
            } catch (\InvalidArgumentException|\OverflowException) {
                return $this->attention($event, $log, $intent, 'Le montant confirmé par PawaPay est invalide.');
            }
        }

        $rawResponse = $status->rawResponse ?? json_encode([
            'status' => 'NOT_FOUND',
            'failureCode' => 'NOT_FOUND',
        ], JSON_THROW_ON_ERROR);
        $paidAt = $this->reportedPaidAt($status) ?? new \DateTimeImmutable();
        if ($log !== null) {
            $this->paymentSettlement->process(
                $log,
                $status->status,
                $status->providerReference,
                $amount,
                $paidAt,
                $rawResponse,
            );
        } elseif ($intent !== null) {
            $this->rescheduleSettlement->process(
                $intent,
                $status->status,
                $status->providerReference,
                $amount,
                $paidAt,
                $rawResponse,
            );
        }

        $event?->markProcessed();
        if ($event) {
            $this->em->flush();
        }
        return $status->status;
    }

    private function attention(
        ?PawaPayCallbackEvent $event,
        ?PaymentLog $log,
        ?PaymentIntent $intent,
        string $reason,
    ): string {
        if ($log) {
            $log->setStatus('NEEDS_ATTENTION')->setProcessedAt(new \DateTime());
            $this->em->persist($log);
        }
        if ($intent) {
            $intent->setStatus('NEEDS_ATTENTION')->setProcessedAt(new \DateTimeImmutable());
            $this->em->persist($intent);
        }
        if ($event) {
            $event->markNeedsAttention($reason);
            $this->em->persist($event);
        }
        $this->em->flush();

        $context = [
            'depositId' => $event?->getDepositId() ?? $log?->getReference() ?? $intent?->getReference(),
            'paymentLogId' => $log?->getId(),
            'paymentIntentId' => $intent?->getId(),
            'reason' => $reason,
        ];
        $this->logger->critical('Un dépôt PawaPay requiert une vérification manuelle.', $context);
        $this->adminNotifications->notifyEvent(
            'Dépôt PawaPay à vérifier',
            'Un dépôt PawaPay ne peut pas être rapproché automatiquement. Une vérification manuelle est requise.',
            'PAWAPAY_NEEDS_ATTENTION',
            array_filter($context, static fn (mixed $value): bool => $value !== null),
        );

        return 'NEEDS_ATTENTION';
    }

    private function reportedPaidAt(MobileMoneyStatus $status): ?\DateTimeImmutable
    {
        $payload = json_decode($status->rawResponse ?? '{}', true);
        if (!is_array($payload) || !is_array($payload['data'] ?? null)) {
            return null;
        }
        foreach (['paidAt', 'paid_at', 'transactionDate', 'transaction_date'] as $key) {
            if (isset($payload['data'][$key]) && is_string($payload['data'][$key])) {
                try {
                    return new \DateTimeImmutable($payload['data'][$key]);
                } catch (\Throwable) {
                    return null;
                }
            }
        }

        return null;
    }
}
