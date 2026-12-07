<?php

namespace App\Service;

use App\Entity\PayoutTransaction;
use App\Entity\RefundRequest;
use App\Entity\User;
use App\Entity\WithdrawalRequest;
use App\Repository\PayoutTransactionRepository;
use App\Service\MobileMoney\MobileMoneyException;
use App\Service\MobileMoney\MobileMoneyGatewayFactory;
use App\Service\MobileMoney\MobileMoneyStatus;
use App\Service\MobileMoney\PaymentProviderResolver;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\LockMode;
use Psr\Log\LoggerInterface;
use App\Service\MobileMoney\MobileMoneyTextSanitizer;
use App\Service\AdminNotificationService;

/**
 * Déclenche l'envoi réel d'argent (Disbursement MTN/Airtel) pour un
 * remboursement client ou un retrait partenaire.
 *
 * RÈGLE D'OR (cohérente avec WalletService) : le débit du wallet interne
 * (source de vérité comptable) doit TOUJOURS être commité AVANT l'appel
 * réseau à l'opérateur. Si l'appel réseau échoue ou reste PENDING, le
 * ledger reste correct et un PayoutTransaction FAILED/PENDING est visible
 * par l'admin pour rejeu manuel (voir PollMobileMoneyPayoutsCommand) — on
 * ne rembourse/annule jamais automatiquement le débit wallet déjà commité,
 * exactement comme votre `forcePaid` sur WithdrawalRequest le prévoit déjà
 * pour les paiements traités hors-bande.
 */
class PayoutService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PayoutTransactionRepository $payoutRepository,
        private readonly MobileMoneyGatewayFactory $gatewayFactory,
        private readonly LoggerInterface $logger,
        private readonly WalletService $walletService,
        private readonly MomoFeeService $momoFeeService,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly AdminNotificationService $adminNotificationService,
        private readonly PaymentProviderResolver $providerResolver,
    ) {}

    /**
     * À appeler APRÈS le commit de la transaction qui a débité le wallet
     * (dans AdminRefundController::processRefund / AdminWithdrawalController::doApprove).
     */
    public function payoutForRefund(RefundRequest $refundRequest, string $operator, string $msisdn, string $amount): PayoutTransaction
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();

        try {
            $lockedRefund = $this->em->find(
                RefundRequest::class,
                $refundRequest->getId(),
                LockMode::PESSIMISTIC_WRITE,
            );
            if (!$lockedRefund) {
                throw new \DomainException('Demande de remboursement introuvable.');
            }

            $existing = $this->payoutRepository->findActiveRefundAttempt($lockedRefund);
            if ($existing) {
                $connection->commit();
                return $existing;
            }

            $previous = $this->payoutRepository->findLatestRefundAttempt($lockedRefund);
            if ($previous) {
                throw new \DomainException('Un décaissement existe déjà pour cette demande; seule une relance admin après échec définitif est autorisée.');
            }

            $payout = $this->newRefundAttempt($lockedRefund, $operator, $msisdn, $amount);
            $this->persistAttempt($payout);
            $connection->commit();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }

        return $this->send($payout);
    }

    /**
     * Explicitly create a new refund payout attempt after a definitive failure.
     *
     * @return array{payout: PayoutTransaction, idempotent: bool}
     */
    public function retryFailedRefund(RefundRequest $refundRequest, User $admin): array
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();

        try {
            $lockedRefund = $this->em->find(
                RefundRequest::class,
                $refundRequest->getId(),
                LockMode::PESSIMISTIC_WRITE,
            );
            if (!$lockedRefund) {
                throw new \DomainException('Demande de remboursement introuvable.');
            }
            if ($lockedRefund->isLatePaymentRefund()) {
                throw new \DomainException('Les remboursements tardifs ne peuvent pas utiliser le décaissement agence.');
            }
            if ($lockedRefund->getStatus() !== RefundRequest::STATUS_COMPLETED) {
                throw new \DomainException('La demande doit être remboursée par le wallet agence avant de relancer le décaissement.');
            }

            $previous = $this->payoutRepository->findLatestRefundAttempt($lockedRefund);
            if (!$previous) {
                throw new \DomainException('Aucune tentative précédente à réconcilier pour cette demande.');
            }
            if (!$this->reconcileBeforeRetry($previous)) {
                $connection->commit();
                throw new \DomainException('Le fournisseur indique que le décaissement est en cours ou réussi; aucune relance n’a été envoyée.');
            }

            $payout = $this->newRefundAttempt(
                $lockedRefund,
                $previous->getOperator(),
                $previous->getRecipientMsisdn(),
                $previous->getAmount(),
            );
            $this->persistAttempt($payout, $admin);
            $connection->commit();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }

        return ['payout' => $this->send($payout), 'idempotent' => false];
    }

    /**
     * Verifies a pending refund payout with the provider before an admin may
     * close it as failed. This operation never changes any wallet balance.
     *
     * @return array{payout: PayoutTransaction, providerStatus: string, idempotent: bool}
     */
    public function markRefundPayoutFailedAfterVerification(
        PayoutTransaction $payout,
        User $admin,
        string $justification,
    ): array {
        $justification = trim($justification);
        if ($justification === '') {
            throw new \DomainException('Une justification est obligatoire.');
        }

        $connection = $this->em->getConnection();
        $connection->beginTransaction();

        try {
            $lockedPayout = $this->em->find(
                PayoutTransaction::class,
                $payout->getId(),
                LockMode::PESSIMISTIC_WRITE,
            );
            if (!$lockedPayout || $lockedPayout->getPurpose() !== PayoutTransaction::PURPOSE_REFUND) {
                throw new \DomainException('Tentative de remboursement introuvable.');
            }

            $refundRequest = $lockedPayout->getRefundRequest();
            if (!$refundRequest || $refundRequest->isLatePaymentRefund()) {
                throw new \DomainException('Cette action est réservée aux décaissements de remboursements normaux.');
            }

            if ($lockedPayout->getStatus() === PayoutTransaction::STATUS_FAILED) {
                $connection->commit();
                return [
                    'payout' => $lockedPayout,
                    'providerStatus' => PayoutTransaction::STATUS_FAILED,
                    'idempotent' => true,
                ];
            }
            if ($lockedPayout->getStatus() !== PayoutTransaction::STATUS_PENDING) {
                throw new \DomainException('Seule une tentative PENDING peut être vérifiée et clôturée.');
            }

            try {
                $providerStatus = $this->gatewayFactory
                    ->get($lockedPayout->getOperator())
                    ->getDisbursementStatus($lockedPayout->getReference());
            } catch (MobileMoneyException $exception) {
                throw new \DomainException(
                    'Le statut fournisseur n’a pas pu être vérifié; la tentative reste PENDING.',
                    0,
                    $exception,
                );
            }

            $lockedPayout->incrementAttempts()
                ->setRawResponse($providerStatus->rawResponse)
                ->setProviderReference($providerStatus->providerReference)
                ->setFailureReason($providerStatus->reason);

            if ($providerStatus->status === MobileMoneyStatus::FAILED) {
                $lockedPayout->setStatus(PayoutTransaction::STATUS_FAILED)
                    ->setProcessedAt(new \DateTimeImmutable())
                    ->setActiveRefundRequestId(null);
            }

            $this->auditLogger->record(
                'PAYOUT_FAILURE_VERIFIED_BY_ADMIN',
                'PayoutTransaction',
                $lockedPayout->getReference(),
                ['status' => PayoutTransaction::STATUS_PENDING],
                [
                    'status' => $lockedPayout->getStatus(),
                    'providerStatus' => $providerStatus->status,
                    'providerReference' => $providerStatus->providerReference,
                ],
                [
                    'source' => 'admin.payout.mark-failed-after-verification',
                    'justification' => $justification,
                ],
                'admin',
                $admin->getId(),
            );
            $this->em->flush();
            $connection->commit();

            return [
                'payout' => $lockedPayout,
                'providerStatus' => $providerStatus->status,
                'idempotent' => false,
            ];
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    public function payoutForWithdrawal(WithdrawalRequest $withdrawal, string $operator, string $msisdn, string $amount): PayoutTransaction
    {
        $payout = new PayoutTransaction();
        $payout->setPurpose(PayoutTransaction::PURPOSE_WITHDRAWAL)
            ->setWithdrawalRequest($withdrawal)
            ->setOperator($this->providerResolver->resolve($operator)->value)
            ->setRecipientMsisdn($msisdn)
            ->setAmount($amount);

        $this->persistAttempt($payout);
        return $this->send($payout);
    }

    /**
     * Persist the reference and PENDING row before any external network call.
     */
    private function persistAttempt(PayoutTransaction $payout, ?User $retryAdmin = null): void
    {
        $this->em->persist($payout);
        $this->auditLogger->record(
            'PAYOUT_ATTEMPT_CREATED',
            'PayoutTransaction',
            $payout->getReference(),
            null,
            [
                'refundRequestId' => $payout->getRefundRequest()?->getId(),
                'reference' => $payout->getReference(),
                'status' => $payout->getStatus(),
                'purpose' => $payout->getPurpose(),
            ],
            [
                'source' => 'payout.dispatch',
                'retryAdminId' => $retryAdmin?->getId(),
            ],
            $retryAdmin ? 'admin' : null,
            $retryAdmin?->getId(),
        );
        $this->em->flush();
    }

    private function send(PayoutTransaction $payout): PayoutTransaction
    {
        try {
            $gateway = $this->gatewayFactory->get($payout->getOperator());
            $gateway->transfer(
                referenceId: $payout->getReference(),
                amount: $payout->getAmount(),
                msisdn: $payout->getRecipientMsisdn(),
                externalId: $payout->getReference(),
                payerMessage: MobileMoneyTextSanitizer::sanitize(
                    $payout->getPurpose() === PayoutTransaction::PURPOSE_REFUND ? 'Remboursement Transito' : 'Retrait partenaire Transito'
                ),
                payeeNote: $payout->getPurpose(),
            );
            $this->auditStatus($payout, 'PAYOUT_TRANSFER_SUBMITTED');
        } catch (MobileMoneyException $e) {
            if ($e->getHttpStatusCode() === 400) {
                $payout->setStatus(PayoutTransaction::STATUS_FAILED)
                    ->setFailureReason($e->getMessage())
                    ->setProcessedAt(new \DateTimeImmutable())
                    ->setActiveRefundRequestId(null);
                $this->auditStatus($payout, 'PAYOUT_TRANSFER_REJECTED');
                $this->logger->warning('PayoutService: rejet explicite du fournisseur; tentative classée FAILED.', [
                    'payoutId' => $payout->getId(),
                    'purpose' => $payout->getPurpose(),
                    'providerStatusCode' => 400,
                ]);
                return $payout;
            }

            $this->logger->warning('PayoutService: résultat de transfert ambigu; référence conservée pour réconciliation, aucun renvoi automatique.', [
                'payoutId' => $payout->getId(),
                'purpose' => $payout->getPurpose(),
                'error' => $e->getMessage(),
            ]);
            $payout->setFailureReason($e->getMessage());
            $this->em->flush();
            $this->auditStatus($payout, 'PAYOUT_TRANSFER_AMBIGUOUS');
        }

        return $payout;
    }

    /**
     * Interroge l'opérateur pour un PayoutTransaction encore PENDING et
     * applique le résultat. Utilisée par PollMobileMoneyPayoutsCommand.
     */
    public function refreshStatus(PayoutTransaction $payout): void
    {
        if ($payout->getStatus() !== PayoutTransaction::STATUS_PENDING) {
            return;
        }

        $gateway = $this->gatewayFactory->get($payout->getOperator());

        try {
            $result = $gateway->getDisbursementStatus($payout->getReference());
        } catch (MobileMoneyException $e) {
            $payout->incrementAttempts();
            $this->em->flush();
            $this->logger->warning('PayoutService: échec de vérification de statut', [
                'payoutId' => $payout->getId(),
                'error' => $e->getMessage(),
            ]);
            return;
        }

        $payout->incrementAttempts();
        $payout->setRawResponse($result->rawResponse);

        if (!$result->isFinal()) {
            $this->em->flush();
            return;
        }

        $payout->setStatus($result->status);
        $payout->setProviderReference($result->providerReference);
        $payout->setFailureReason($result->reason);
        $payout->setProcessedAt(new \DateTimeImmutable());
        $payout->setActiveRefundRequestId(
            $result->status === PayoutTransaction::STATUS_FAILED
                ? null
                : $payout->getRefundRequest()?->getId(),
        );
        $this->auditStatus($payout, 'PAYOUT_STATUS_CONFIRMED');
        $this->em->flush();

        if ($result->status === MobileMoneyStatus::FAILED) {
            $this->logger->error('PayoutService: transfert refusé par l\'opérateur — nécessite une action admin (rejeu manuel ou compensation).', [
                'payoutId' => $payout->getId(),
                'purpose' => $payout->getPurpose(),
                'reason' => $result->reason,
            ]);
            // Transfert refusé : aucun frais opérateur n'est prélevé sur un
            // décaissement qui n'a pas eu lieu.
            return;
        }

        $this->recordDisbursementFee($payout);
    }

    public function alertStalePending(PayoutTransaction $payout, int $thresholdMinutes): bool
    {
        if (
            $payout->getStatus() !== PayoutTransaction::STATUS_PENDING
            || $payout->getStaleAlertedAt() !== null
            || $payout->getCreatedAt() > new \DateTimeImmutable(sprintf('-%d minutes', max(1, $thresholdMinutes)))
        ) {
            return false;
        }

        $now = new \DateTimeImmutable();
        $ageMinutes = (int) floor(($now->getTimestamp() - $payout->getCreatedAt()->getTimestamp()) / 60);
        $this->adminNotificationService->notifyAdmins(
            'Décaissement Mobile Money toujours en attente',
            sprintf('Le décaissement #%s est en attente depuis %d minutes. Vérifiez son statut fournisseur; aucun renvoi automatique n’a été effectué.', $payout->getReference(), $ageMinutes),
            'FINANCE',
            [
                'type' => 'PAYOUT_STALE_PENDING',
                'payoutId' => $payout->getId(),
                'reference' => $payout->getReference(),
                'ageMinutes' => $ageMinutes,
            ],
        );
        $payout->setStaleAlertedAt($now);
        $this->em->flush();
        $this->auditLogger->record(
            'PAYOUT_STALE_PENDING_ALERTED',
            'PayoutTransaction',
            $payout->getReference(),
            null,
            ['status' => $payout->getStatus(), 'ageMinutes' => $ageMinutes],
            ['source' => 'payout.poll', 'payoutId' => $payout->getId()],
        );

        return true;
    }

    /**
     * Enregistre le coût réel (en % du montant transféré) que l'opérateur
     * facture à la plateforme pour ce décaissement. Débite le portefeuille
     * plateforme — jamais le montant reçu par le bénéficiaire (règle
     * métier : le client remboursé / l'agence qui retire touche toujours
     * le montant net plein).
     *
     * Appelé uniquement une fois le transfert confirmé par l'opérateur
     * (result final, non FAILED), pour ne jamais facturer un coût sur un
     * décaissement qui a finalement échoué.
     */
    private function recordDisbursementFee(PayoutTransaction $payout): void
    {
        $rescheduleRefund = $payout->getPurpose() === PayoutTransaction::PURPOSE_REFUND
            && $payout->getRefundRequest()?->getReschedule() !== null;
        $fee = $rescheduleRefund
            ? $this->rescheduleRefundDisbursementFee($payout->getAmount())
            : $this->momoFeeService->disbursementFee($payout->getOperator(), $payout->getAmount());
        if (bccomp($fee, '0.00', 2) <= 0) {
            return;
        }

        $label = $payout->getPurpose() === PayoutTransaction::PURPOSE_REFUND
            ? sprintf('Décaissement remboursement (payout #%d)', $payout->getId())
            : sprintf('Décaissement retrait partenaire (payout #%d)', $payout->getId());

        $this->walletService->recordMomoDisbursementFee($payout->getOperator(), $fee, $label);
        $this->em->flush();
    }

    private function rescheduleRefundDisbursementFee(string $amount): string
    {
        if (!preg_match('/^(\d+)(?:\.00)?$/', trim($amount), $matches)) {
            throw new \InvalidArgumentException('Le remboursement de report doit être un montant entier XAF.');
        }
        $digits = ltrim($matches[1], '0');
        $digits = $digits === '' ? '0' : $digits;
        $max = (string) PHP_INT_MAX;
        if (strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
            throw new \OverflowException('Le montant du remboursement dépasse la capacité de calcul XAF.');
        }
        $amountXaf = (int) $digits;
        $feeXaf = intdiv($amountXaf, 100) + ($amountXaf % 100 === 0 ? 0 : 1);

        return $feeXaf . '.00';
    }

    private function newRefundAttempt(
        RefundRequest $refundRequest,
        string $operator,
        string $msisdn,
        string $amount,
    ): PayoutTransaction {
        return (new PayoutTransaction())
            ->setPurpose(PayoutTransaction::PURPOSE_REFUND)
            ->setRefundRequest($refundRequest)
            ->setActiveRefundRequestId($refundRequest->getId())
            ->setOperator($this->providerResolver->resolve($operator)->value)
            ->setRecipientMsisdn($msisdn)
            ->setAmount($amount);
    }

    private function reconcileBeforeRetry(PayoutTransaction $payout): bool
    {
        try {
            $result = $this->gatewayFactory->get($payout->getOperator())->getDisbursementStatus($payout->getReference());
        } catch (MobileMoneyException $exception) {
            $payout->incrementAttempts()
                ->setStatus(PayoutTransaction::STATUS_PENDING)
                ->setProcessedAt(null)
                ->setFailureReason($exception->getMessage())
                ->setActiveRefundRequestId($payout->getRefundRequest()?->getId());
            $this->auditStatus($payout, 'PAYOUT_RETRY_RECONCILIATION_UNAVAILABLE');
            $this->logger->warning('PayoutService: statut fournisseur indisponible avant relance; tentative maintenue PENDING.', [
                'payoutId' => $payout->getId(),
                'error' => $exception->getMessage(),
            ]);
            return false;
        }

        $payout->incrementAttempts()
            ->setRawResponse($result->rawResponse)
            ->setProviderReference($result->providerReference)
            ->setFailureReason($result->reason);

        if ($result->status === MobileMoneyStatus::SUCCESS) {
            $payout->setStatus(PayoutTransaction::STATUS_SUCCESS)
                ->setProcessedAt(new \DateTimeImmutable())
                ->setActiveRefundRequestId($payout->getRefundRequest()?->getId());
            $this->auditStatus($payout, 'PAYOUT_RECONCILED_BEFORE_RETRY');
            $this->recordDisbursementFee($payout);
            return false;
        }

        if ($result->status !== MobileMoneyStatus::FAILED) {
            $payout->setStatus(PayoutTransaction::STATUS_PENDING)
                ->setProcessedAt(null)
                ->setActiveRefundRequestId($payout->getRefundRequest()?->getId());
            $this->auditStatus($payout, 'PAYOUT_RECONCILED_BEFORE_RETRY');
            return false;
        }

        $payout->setStatus(PayoutTransaction::STATUS_FAILED)
            ->setProcessedAt(new \DateTimeImmutable())
            ->setActiveRefundRequestId(null);
        $this->auditStatus($payout, 'PAYOUT_RECONCILED_BEFORE_RETRY');
        return true;
    }

    private function auditStatus(PayoutTransaction $payout, string $action): void
    {
        $this->auditLogger->record(
            $action,
            'PayoutTransaction',
            $payout->getReference(),
            null,
            [
                'refundRequestId' => $payout->getRefundRequest()?->getId(),
                'reference' => $payout->getReference(),
                'status' => $payout->getStatus(),
            ],
            ['purpose' => $payout->getPurpose()],
        );
        $this->em->flush();
    }
}
