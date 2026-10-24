<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\PaymentLog;
use App\Entity\RefundRequest;
use App\Entity\User;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final class LatePaymentRefundService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DomainStateTransitionService $stateTransitions,
        private readonly AuditLoggerInterface $auditLogger,
    ) {
    }

    /**
     * @return array{refundId: int|null, status: string, processedAt: string, idempotent: bool}
     */
    public function markAsRefunded(
        int $refundId,
        string $providerReference,
        \DateTimeImmutable $providerRefundedAt,
        string $adminNote,
        User $admin,
    ): array {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();

        try {
            /** @var RefundRequest|null $refundRequest */
            $refundRequest = $this->em->find(RefundRequest::class, $refundId, LockMode::PESSIMISTIC_WRITE);
            if (!$refundRequest) {
                throw new \DomainException('Demande de remboursement introuvable.');
            }
            if (!$refundRequest->isLatePaymentRefund()) {
                throw new \DomainException('Cette action est réservée aux paiements tardifs.');
            }

            if ($refundRequest->getStatus() !== RefundRequest::STATUS_PENDING) {
                if (
                    $refundRequest->getStatus() === RefundRequest::STATUS_COMPLETED
                    && $refundRequest->getRefundProviderReference() === $providerReference
                ) {
                    $connection->commit();

                    return [
                        'refundId' => $refundRequest->getId(),
                        'status' => $refundRequest->getStatus(),
                        'processedAt' => $refundRequest->getProcessedAt()?->format(\DateTimeInterface::ATOM) ?? '',
                        'idempotent' => true,
                    ];
                }

                throw new \DomainException('Cette demande de remboursement a déjà été traitée.');
            }

            $paymentLog = $refundRequest->getPaymentLog();
            if (!$paymentLog || $paymentLog->getStatus() !== 'REFUND_PENDING') {
                throw new \DomainException('Le paiement tardif associé n’est pas en attente de remboursement.');
            }

            $existingReference = $this->em->getRepository(RefundRequest::class)->findOneBy([
                'refundProviderReference' => $providerReference,
            ]);
            if ($existingReference && $existingReference->getId() !== $refundRequest->getId()) {
                throw new \DomainException('Cette référence de remboursement fournisseur est déjà utilisée.');
            }

            $processedAt = new \DateTimeImmutable();
            $before = [
                'refundStatus' => $refundRequest->getStatus(),
                'paymentStatus' => $paymentLog->getStatus(),
            ];

            $this->stateTransitions->transitionRefund($refundRequest, RefundRequest::STATUS_COMPLETED);
            $refundRequest
                ->setRefundProviderReference($providerReference)
                ->setRefundProviderPaidAt($providerRefundedAt)
                ->setRefundedAmount((string) $refundRequest->getRequestedAmount())
                ->setProcessedAt($processedAt)
                ->setProcessedByAdmin($admin)
                ->setAdminNote($adminNote);
            $paymentLog->setStatus('REFUNDED')->setProcessedAt($processedAt);

            $this->em->persist($refundRequest);
            $this->em->persist($paymentLog);
            $this->auditLogger->record(
                'LATE_PAYMENT_REFUND_MARKED_REFUNDED',
                'RefundRequest',
                (string) $refundRequest->getId(),
                $before,
                [
                    'refundStatus' => $refundRequest->getStatus(),
                    'paymentStatus' => $paymentLog->getStatus(),
                    'refundProviderReference' => $providerReference,
                    'refundProviderPaidAt' => $providerRefundedAt->format(\DateTimeInterface::ATOM),
                    'adminNote' => $adminNote,
                ],
                ['source' => 'admin.refund.mark-late-refunded'],
            );
            $this->em->flush();
            $connection->commit();

            return [
                'refundId' => $refundRequest->getId(),
                'status' => $refundRequest->getStatus(),
                'processedAt' => $processedAt->format(\DateTimeInterface::ATOM),
                'idempotent' => false,
            ];
        } catch (UniqueConstraintViolationException $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw new \DomainException('Cette référence de remboursement fournisseur est déjà utilisée.', 0, $exception);
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $exception;
        }
    }
}
