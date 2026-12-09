<?php

namespace App\Controller;

use App\Entity\Notification;
use App\Entity\PaymentLog;
use App\Entity\PaymentIntent;
use App\Entity\ReservationReschedule;
use App\Entity\Reservation;
use App\Entity\RefundRequest;
use App\Entity\Ticket;
use App\Entity\User;
use App\Service\DomainStateTransitionService;
use App\Service\AuditLogger;
use App\Service\NotificationBroadcastService;
use App\Service\WalletService;
use App\Service\PaymentSettlementService;
use App\Service\XafAmount;
use App\Service\MomoFeeService;
use App\Service\RescheduleService;
use App\Service\MobileMoney\MobileMoneyGatewayFactory;
use App\Service\MobileMoney\MobileMoneyGatewayInterface;
use App\Service\MobileMoney\MobileMoneyException;
use App\Service\MobileMoney\PawaPayFailureMessageMapper;
use App\Service\MobileMoney\PawaPayGatewayFactory;
use App\Service\MobileMoney\PawaPayRejectedException;
use App\Service\MobileMoney\PaymentProviderResolver;
use App\Enum\PaymentProvider;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use App\Service\MobileMoney\Uuid4Generator;
use App\Service\MobileMoney\MobileMoneyTextSanitizer;
use Doctrine\DBAL\LockMode;
use Psr\Log\LoggerInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

class PaymentController extends AbstractController
{

    public function __construct(
        private EntityManagerInterface $em,
        private NotificationBroadcastService $notificationBroadcaster,
        private WalletService $walletService,
        private DomainStateTransitionService $stateTransitions,
        private AuditLogger $auditLogger,
        private RescheduleService $rescheduleService,
        private MobileMoneyGatewayFactory $mobileMoneyGatewayFactory,
        private PawaPayGatewayFactory $pawaPayGatewayFactory,
        private PawaPayFailureMessageMapper $pawaPayFailureMessages,
        private PaymentProviderResolver $providerResolver,
        private MomoFeeService $momoFeeService,
        private PaymentSettlementService $paymentSettlementService,
        private RateLimiterFactoryInterface $paymentConfirmUserLimiter,
        private LoggerInterface $logger,
        private int $confirmCooldownSeconds = 4,
        private string $paymentGateway = 'legacy',
    ) {
        if (!in_array($this->paymentGateway, ['legacy', 'pawapay'], true)) {
            throw new \InvalidArgumentException('PAYMENT_GATEWAY doit valoir legacy ou pawapay.');
        }
    }


    private function normalizeXafAmount(mixed $value): ?int
    {
        try {
            $amount = XafAmount::parse($value, 'payment.amount');
        } catch (\InvalidArgumentException|\OverflowException) {
            return null;
        }

        return $amount > 0 ? $amount : null;
    }

    #[Route('/api/payments/pawapay/predict-provider', name: 'api_payments_pawapay_predict_provider', methods: ['POST'])]
    public function predictPawaPayProvider(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $phoneNumber = is_array($data) ? ($data['phoneNumber'] ?? $data['phone_number'] ?? null) : null;
        if (!is_string($phoneNumber) || trim($phoneNumber) === '') {
            return new JsonResponse(['error' => 'phoneNumber est requis.'], 400);
        }

        try {
            return new JsonResponse($this->pawaPayGatewayFactory->predictProvider($phoneNumber));
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 400);
        } catch (MobileMoneyException $exception) {
            $this->logger->warning('Prédiction du fournisseur PawaPay indisponible.', [
                'exceptionClass' => $exception::class,
                'providerHttpStatus' => $exception->getHttpStatusCode(),
            ]);
            return new JsonResponse(['error' => 'La sélection de l’opérateur est momentanément indisponible.'], 503);
        }
    }

    public function initiate(Request $request): JsonResponse
    {


        $data = json_decode($request->getContent(), true) ?? [];
        $reservationId = $data['reservationId'] ?? $data['reservation_id'] ?? null;
        $requestedMethod = $data['paymentMethod'] ?? $data['payment_method'] ?? null;
        $idempotencyKey = trim((string) $request->headers->get('Idempotency-Key', ''));
        if ($idempotencyKey !== '' && !preg_match('/^[A-Za-z0-9._:-]{8,100}$/', $idempotencyKey)) {
            return new JsonResponse(['error' => 'Idempotency-Key invalide.'], 400);
        }

        if (!$reservationId) {
            return new JsonResponse(['error' => 'reservationId is required'], 400);
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['error' => 'Authentification requise.'], 401);
        }

        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            // Une seule tentative PENDING peut exister pour une réservation.
            // Le verrou sur la réservation empêche deux appels simultanés
            // d'ouvrir deux paiements concurrents pour le même billet.
            $reservation = $this->em->getRepository(Reservation::class)->find($reservationId, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            if (!$reservation) {
                $connection->rollBack();
                return new JsonResponse(['error' => 'Reservation not found'], 404);
            }
            if ($reservation->getUser()?->getId() !== $user->getId()) {
                $connection->rollBack();
                return new JsonResponse(['error' => 'Vous n’êtes pas autorisé à initier le paiement de cette réservation.'], 403);
            }
            $provider = $this->providerResolver->tryResolve(
                is_string($requestedMethod) ? $requestedMethod : $reservation->getPaymentMethod(),
            );
            if ($provider === null || !$this->momoFeeService->isOperatorEnabled($provider->value)) {
                $connection->rollBack();
                return new JsonResponse(['error' => 'Méthode de paiement invalide ou désactivée.'], 400);
            }
            $method = $provider->value;
            try {
                $reservation->assertPricingSnapshotInvariant();
            } catch (\LogicException) {
                $connection->rollBack();
                return new JsonResponse(['error' => 'Cette réservation ne possède pas un snapshot de prix payable.'], 409);
            }
            $paymentExpiresAt = $reservation->getPaymentExpiresAt();
            if ($paymentExpiresAt !== null && $paymentExpiresAt <= new \DateTime()) {
                $connection->rollBack();
                return new JsonResponse(['error' => 'Le délai de paiement de cette réservation est expiré.'], 409);
            }

            if ($idempotencyKey !== '') {
                $existingByKey = $this->em->getRepository(PaymentLog::class)->findOneBy(['idempotencyKey' => $idempotencyKey]);
                if ($existingByKey) {
                    if (
                        $existingByKey->getReservation()?->getId() !== $reservation->getId()
                        || $existingByKey->getUser()?->getId() !== $user->getId()
                    ) {
                        $connection->rollBack();
                        return new JsonResponse(['error' => 'Cette Idempotency-Key est déjà utilisée pour une autre opération.'], 409);
                    }
                    $connection->commit();
                    return new JsonResponse([
                        'success' => true,
                        'transactionId' => $existingByKey->getReference(),
                        'status' => $existingByKey->getStatus(),
                        'paymentLogId' => $existingByKey->getId(),
                        'idempotent' => true,
                    ], 200);
                }
            }

            $existing = $this->em->getRepository(PaymentLog::class)->findOneBy([
                'reservation' => $reservation,
                'status' => 'PENDING',
            ]);
            if ($existing) {
                $connection->commit();
                return new JsonResponse([
                    'success' => true,
                    'transactionId' => $existing->getReference(),
                    'status' => $existing->getStatus(),
                    'paymentLogId' => $existing->getId(),
                    'idempotent' => true,
                ], 200);
            }

            if ($reservation->getPaymentStatus() === 'echoue') {
                $lastAttempt = $this->em->getRepository(PaymentLog::class)->findOneBy(
                    ['reservation' => $reservation],
                    ['createdAt' => 'DESC', 'id' => 'DESC'],
                );
                if ($lastAttempt?->getStatus() !== 'FAILED') {
                    $connection->rollBack();
                    return new JsonResponse(['error' => 'Cette réservation ne peut pas être relancée.'], 409);
                }
                $this->stateTransitions->transitionReservationPayment($reservation, 'en_attente');
            } elseif ($reservation->getPaymentStatus() !== 'en_attente') {
                $connection->rollBack();
                return new JsonResponse(['error' => 'Cette réservation n’est plus payable.'], 409);
            }

            // 👈 CORRIGÉ (audit intégrité) : le montant du PaymentLog était
            // auparavant celui envoyé par le client (`$data['amount']`), non
            // vérifié. Le crédit réel du portefeuille (creditForReservationPayment)
            // se base bien sur reservation.totalAmount côté serveur, donc le
            // grand livre lui-même n'était pas corruptible — mais le PaymentLog
            // (utilisé pour les reçus, l'historique et la réconciliation admin)
            // pouvait afficher un montant différent de ce qui était réellement dû.
            // On recalcule désormais TOUJOURS depuis la réservation, seule
            // source de vérité, comme le fait déjà BookingController::create().
            $amount = $reservation->getTotalAmountXaf();
            if ($amount === null) {
                throw new \LogicException('Snapshot de paiement manquant après validation.');
            }

            $pawaPayGateway = null;
            if ($this->paymentGateway === 'pawapay') {
                try {
                    $pawaPayGateway = $this->pawaPayGatewayFactory->get($method);
                    $pawaPayGateway->assertDepositAllowed($amount);
                } catch (PawaPayRejectedException $exception) {
                    $connection->rollBack();
                    return new JsonResponse(['error' => $exception->getMessage()], 422);
                } catch (MobileMoneyException $exception) {
                    $connection->rollBack();
                    $this->logger->error('Prévalidation du dépôt PawaPay impossible : ' . $exception->getMessage(), [
                        'provider' => $method,
                        'exceptionClass' => $exception::class,
                        'providerHttpStatus' => $exception->getHttpStatusCode(),
                    ]);
                    return new JsonResponse(['error' => 'Le paiement Mobile Money est momentanément indisponible.  '. $exception->getMessage()], 503);
                }
            }

            $log = new PaymentLog();
            $log->setReservation($reservation);
            $log->setUser($user);
            $log->setIdempotencyKey($idempotencyKey !== '' ? $idempotencyKey : null);
            $log->setOperator($method);
            $log->setPaymentGateway($this->paymentGateway);
            $reference = Uuid4Generator::generate();
            $log->setReference($reference);
            $log->setAmount($amount);
            $log->setStatus('PENDING');
            $log->setRawResponse(null);

            $this->em->persist($log);
            $this->em->flush();
            $connection->commit();

            // 👈 NOUVEAU : déclenche le push USSD / demande de paiement réelle.
            // Le PaymentLog reste PENDING : seul le webhook (ou le polling en
            // sandbox, voir PollMobileMoneyPaymentsCommand) le fera passer à
            // SUCCESS/FAILED — comme le fait déjà remarquer le commentaire existant
            // juste au-dessus de confirm().
            try {
                $gateway = $pawaPayGateway ?? $this->mobileMoneyGatewayFactory->get($method);
                $gateway->requestToPay(
                    referenceId: $reference,               // même valeur que PaymentLog::reference
                    amount: $this->paymentGateway === 'pawapay'
                        ? (string) $amount
                        : XafAmount::providerAmount($amount),
                    msisdn: $reservation->getPaymentPhone(),
                    externalId: $reference,
                    payerMessage: MobileMoneyTextSanitizer::sanitize(sprintf('Reservation #%d', $reservation->getId())),
                    payeeNote: 'Transito',
                );
            } catch (PawaPayRejectedException $exception) {
                $log->setStatus('FAILED')
                    ->setProcessedAt(new \DateTime())
                    ->setRawResponse(json_encode([
                        'source' => 'pawapay_initiation',
                        'failureCode' => $exception->getFailureCode(),
                    ], JSON_THROW_ON_ERROR));
                if ($reservation->getPaymentStatus() === 'en_attente') {
                    $this->stateTransitions->transitionReservationPayment($reservation, 'echoue');
                    $this->em->persist($reservation);
                }
                $this->em->flush();
                return new JsonResponse([
                    'success' => false,
                    'status' => 'failure',
                    'message' => $exception->getMessage(),
                ], 422);
            } catch (\App\Service\MobileMoney\MobileMoneyException $e) {
                $this->logger->warning('Initiation Mobile Money incertaine; le paiement reste à réconcilier.', [
                    'paymentLogId' => $log->getId(),
                    'exceptionClass' => $e::class,
                    'providerHttpStatus' => $e->getHttpStatusCode(),
                ]);
                return new JsonResponse([
                    'success' => true,
                    'transactionId' => $reference,
                    'status' => 'PENDING',
                    'paymentLogId' => $log->getId(),
                    'message' => 'La demande a été enregistrée. Le statut sera vérifié auprès du fournisseur.',
                ], 202);
            }

            // NB : à ce stade, la réservation est en attente de paiement (payment_status = 'en_attente').
            // Elle ne doit JAMAIS être comptabilisée dans le chiffre d'affaires ni dans le solde d'une
            // agence tant que confirm() n'a pas marqué le PaymentLog en SUCCESS. C'était la source de
            // l'incohérence signalée : des réservations non payées gonflaient les stats du partenaire.

            return new JsonResponse([
                'success' => true,
                'transactionId' => $reference,
                'status' => $log->getStatus(),
                'paymentLogId' => $log->getId()
            ], 201);
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $e;
        }
    }

    #[Route('/api/payments/reschedule-intents/{reference}/initiate', name: 'reschedule_payment_intent_initiate', methods: ['POST'])]
    public function initiateReschedulePayment(string $reference): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['error' => 'Authentification requise.'], 401);
        }

        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        $pawaPayGateway = null;
        try {
            $intent = $this->em->getRepository(PaymentIntent::class)->findOneBy(['reference' => $reference]);
            if (!$intent || $intent->getUser()?->getId() !== $user->getId()) {
                $connection->rollBack();
                return new JsonResponse(['error' => 'Intention de paiement introuvable.'], 404);
            }
            $intent = $this->em->getRepository(PaymentIntent::class)->find(
                $intent->getId(),
                LockMode::PESSIMISTIC_WRITE,
            );
            $adjustment = $intent?->getReschedule();
            $reservation = $intent?->getReservation();
            if (!$intent || !$adjustment || !$reservation) {
                throw new \RuntimeException('L’intention de paiement est incomplète.');
            }
            if ($intent->getStatus() !== PaymentIntent::STATUS_PENDING
                || $adjustment->getStatus() !== ReservationReschedule::STATUS_PAYMENT_PENDING) {
                $connection->commit();
                return new JsonResponse(['error' => 'Cette intention de paiement n’est plus en attente.'], 409);
            }
            if ($adjustment->getQuoteExpiresAt() && $adjustment->getQuoteExpiresAt() <= new \DateTimeImmutable()) {
                $intent->setStatus(PaymentIntent::STATUS_FAILED)->setProcessedAt(new \DateTimeImmutable());
                $adjustment->setStatus(ReservationReschedule::STATUS_FAILED);
                $this->em->persist($intent);
                $this->em->persist($adjustment);
                $this->em->flush();
                $connection->commit();
                return new JsonResponse(['error' => 'Le devis de report a expiré.'], 409);
            }
            if ($intent->getInitiatedAt() !== null) {
                $connection->commit();
                return new JsonResponse([
                    'success' => true,
                    'transactionId' => $intent->getReference(),
                    'status' => PaymentIntent::STATUS_PENDING,
                    'idempotent' => true,
                ], 202);
            }
            if ($this->paymentGateway === 'pawapay') {
                try {
                    $pawaPayGateway = $this->pawaPayGatewayFactory->get($intent->getOperator());
                    $pawaPayGateway->assertDepositAllowed($intent->getAmount());
                } catch (PawaPayRejectedException $exception) {
                    $connection->rollBack();
                    return new JsonResponse(['error' => $exception->getMessage()], 422);
                } catch (MobileMoneyException $exception) {
                    $connection->rollBack();
                    $this->logger->error('Prévalidation du dépôt PawaPay du report impossible : ' . $exception->getMessage(), [
                        'paymentIntentId' => $intent->getId(),
                        'exceptionClass' => $exception::class,
                        'providerHttpStatus' => $exception->getHttpStatusCode(),
                    ]);
                    return new JsonResponse(['error' => 'Le paiement Mobile Money est momentanément indisponible : ' . $exception->getMessage()], 503);
                }
            }
            $intent->markInitiated();
            $intent->setPaymentGateway($this->paymentGateway);
            $this->em->persist($intent);
            $this->em->flush();
            $connection->commit();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            return new JsonResponse(['error' => $exception->getMessage()], 409);
        }

        try {
            $gateway = $intent->getPaymentGateway() === 'pawapay'
                ? $pawaPayGateway
                : $this->mobileMoneyGatewayFactory->get($intent->getOperator());
            if ($gateway === null) {
                throw new \LogicException('La passerelle de paiement PawaPay attendue n’est pas disponible.');
            }
            $gateway->requestToPay(
                referenceId: $intent->getReference(),
                amount: $intent->getPaymentGateway() === 'pawapay'
                    ? (string) $intent->getAmount()
                    : XafAmount::providerAmount($intent->getAmount()),
                msisdn: $reservation->getPaymentPhone(),
                externalId: $intent->getReference(),
                payerMessage: MobileMoneyTextSanitizer::sanitize(sprintf('Reschedule #%d', $adjustment->getId())),
                payeeNote: 'Transito',
            );
        } catch (PawaPayRejectedException $exception) {
            $intent->setStatus(PaymentIntent::STATUS_FAILED)->setProcessedAt(new \DateTimeImmutable());
            $adjustment->setStatus(ReservationReschedule::STATUS_FAILED);
            $this->em->flush();
            return new JsonResponse(['error' => $exception->getMessage()], 422);
        } catch (\App\Service\MobileMoney\MobileMoneyException $exception) {
            $this->logger->warning('Initiation Mobile Money du report incertaine; le statut reste à réconcilier.', [
                'paymentIntentId' => $intent->getId(),
                'exceptionClass' => $exception::class,
                'providerHttpStatus' => $exception->getHttpStatusCode(),
            ]);
            return new JsonResponse([
                'success' => true,
                'transactionId' => $intent->getReference(),
                'status' => PaymentIntent::STATUS_PENDING,
                'message' => 'La demande a été enregistrée. Le statut sera vérifié auprès du fournisseur.',
            ], 202);
        }

        return new JsonResponse([
            'success' => true,
            'transactionId' => $intent->getReference(),
            'status' => PaymentIntent::STATUS_PENDING,
        ], 202);
    }


    /** Consulte le fournisseur avec la référence conservée dans le journal puis règle le paiement. */
    public function confirm(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true) ?? [];
        $tx = $data['transaction_id'] ?? $data['transactionId'] ?? null;
        if (!is_string($tx) || trim($tx) === '') {
            return new JsonResponse(['error' => 'transaction_id is required'], 400);
        }

        $log = $this->em->getRepository(PaymentLog::class)->findOneBy(['reference' => $tx]);
        $currentUser = $this->getUser();
        $reservation = $log?->getReservation();
        if (!$log || !$currentUser instanceof User || !$reservation
            || $reservation->getUser()?->getId() !== $currentUser->getId()) {
            return new JsonResponse(['error' => 'Paiement introuvable.'], 404);
        }

        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $log = $this->em->getRepository(PaymentLog::class)->find(
                $log->getId(),
                LockMode::PESSIMISTIC_WRITE,
            );
            if (!$log || $log->getReservation()?->getUser()?->getId() !== $currentUser->getId()) {
                $connection->rollBack();
                return new JsonResponse(['error' => 'Paiement introuvable.'], 404);
            }

            $now = new \DateTimeImmutable();
            $cooldownSeconds = max(1, $this->confirmCooldownSeconds);
            $nextCheckIn = $cooldownSeconds;
            $lastCheck = $log->getProcessedAt();
            if ($this->isFinalPaymentStatus($log->getStatus())) {
                $connection->commit();
                return $this->paymentStatusResponse($log, 0);
            }
            if ($lastCheck !== null) {
                $elapsed = $now->getTimestamp() - $lastCheck->getTimestamp();
                if ($elapsed < $cooldownSeconds) {
                    $nextCheckIn = max(1, $cooldownSeconds - $elapsed);
                    $connection->commit();
                    return $this->paymentStatusResponse($log, $nextCheckIn, null, null, 'pending');
                }
            }

            $rateLimit = $this->paymentConfirmUserLimiter
                ->create((string) $currentUser->getId())
                ->consume(1);
            if (!$rateLimit->isAccepted()) {
                $retryAt = $rateLimit->getRetryAfter();
                $nextCheckIn = max(1, $retryAt->getTimestamp() - $now->getTimestamp());
                $connection->commit();
                return $this->paymentStatusResponse($log, $nextCheckIn, null, null, 'pending');
            }

            $log->setProcessedAt(new \DateTime());
            $this->em->flush();
            $connection->commit();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }

        try {
            $providerStatus = $this->collectionGateway($log->getPaymentGateway(), (string) $log->getOperator())
                ->getCollectionStatus((string) $log->getReference());
        } catch (\Throwable $exception) {
            $this->logger->warning('Consultation du statut Mobile Money momentanément indisponible.', [
                'paymentLogId' => $log->getId(),
                'exception' => $exception,
            ]);
            return $this->paymentStatusResponse(
                $log,
                max(1, $this->confirmCooldownSeconds),
                'Vérification momentanément indisponible. Le paiement reste en attente.',
                null,
                'pending',
            );
        }

        if ($providerStatus->status === \App\Service\MobileMoney\MobileMoneyStatus::NEEDS_ATTENTION) {
            $log->setStatus('NEEDS_ATTENTION')->setProcessedAt(new \DateTime());
            $this->em->flush();
            $this->logger->critical('Statut de paiement inconnu renvoyé par PawaPay.', [
                'paymentLogId' => $log->getId(),
            ]);
            return $this->paymentStatusResponse(
                $log,
                max(1, $this->confirmCooldownSeconds),
                'Le statut du paiement doit être vérifié par notre support.',
                null,
                'pending',
            );
        }

        $observedAt = new \DateTimeImmutable();
        $rawResponse = json_encode([
            'source' => 'payment_confirm',
            'observedAt' => $observedAt->format(\DateTimeInterface::ATOM),
            'providerResponse' => $providerStatus->rawResponse,
        ], JSON_THROW_ON_ERROR);
        $settlement = $this->paymentSettlementService->process(
            $log,
            $providerStatus->status,
            $providerStatus->providerReference,
            (string) $log->getAmount(),
            $observedAt,
            $rawResponse,
        );

        return $this->paymentStatusResponse(
            $log,
            max(1, $this->confirmCooldownSeconds),
            $log->getPaymentGateway() === 'pawapay'
                && $providerStatus->status === \App\Service\MobileMoney\MobileMoneyStatus::FAILED
                ? $this->pawaPayFailureMessages->message($providerStatus->reason ?? 'UNSPECIFIED_FAILURE')
                : null,
            $settlement['status'],
        );
    }

    private function collectionGateway(string $gateway, string $operator): MobileMoneyGatewayInterface
    {
        return $gateway === 'pawapay'
            ? $this->pawaPayGatewayFactory->get($operator)
            : $this->mobileMoneyGatewayFactory->get($operator);
    }

    private function isFinalPaymentStatus(?string $status): bool
    {
        return in_array($status, ['SUCCESS', 'FAILED', 'DUPLICATE', 'REFUND_PENDING', 'REFUNDED', 'REFUNDED_COMPLETED'], true);
    }

    private function paymentStatusResponse(
        PaymentLog $log,
        int $nextCheckInSeconds,
        ?string $message = null,
        ?string $settlementStatus = null,
        ?string $statusOverride = null,
    ): JsonResponse {
        $reservation = $log->getReservation();
        $expiresAt = $reservation?->getPaymentExpiresAt();
        $now = new \DateTimeImmutable();
        $secondsUntilExpiration = $expiresAt
            ? max(0, \DateTimeImmutable::createFromInterface($expiresAt)->getTimestamp() - $now->getTimestamp())
            : 0;
        $expired = $expiresAt !== null && $secondsUntilExpiration === 0;
        $providerStatus = $settlementStatus ?? $log->getStatus();

        $status = $statusOverride ?? match ($providerStatus) {
            'SUCCESS' => 'confirmed',
            'FAILED', 'DUPLICATE' => 'failure',
            'REFUND_PENDING', 'REFUNDED', 'REFUNDED_COMPLETED' => 'refund_pending',
            default => $expired ? 'expired' : 'pending',
        };

        return new JsonResponse([
            'success' => true,
            'transactionId' => $log->getReference(),
            'status' => $status,
            'secondsUntilExpiration' => $secondsUntilExpiration,
            'nextCheckInSeconds' => in_array($status, ['confirmed', 'failure', 'refund_pending'], true)
                ? 0
                : max(0, $nextCheckInSeconds),
            'message' => $message,
        ], 200);
    }

    #[Route('/api/payments/webhook', name: 'api_payments_webhook', methods: ['POST'])]
    public function webhook(Request $request): JsonResponse
    {
        $secret = (string) ($_ENV['TRANSITO_PAYMENT_WEBHOOK_SECRET'] ?? $_SERVER['TRANSITO_PAYMENT_WEBHOOK_SECRET'] ?? '');
        if ($secret === '') {
            return new JsonResponse(['error' => 'Payment webhook is not configured.'], 503);
        }

        $rawBody = $request->getContent();
        $signature = (string) $request->headers->get('X-Transito-Signature', '');
        $timestamp = (string) $request->headers->get('X-Transito-Timestamp', '');
        if ($signature === '' || !ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300) {
            return new JsonResponse(['error' => 'Invalid webhook authentication.'], 401);
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
        if (!hash_equals($expected, $signature)) {
            return new JsonResponse(['error' => 'Invalid webhook signature.'], 401);
        }

        $data = json_decode($rawBody, true);
        if (!is_array($data)) {
            return new JsonResponse(['error' => 'Invalid JSON payload.'], 400);
        }

        $reference = $data['reference'] ?? $data['transactionId'] ?? null;
        $providerReference = $data['providerReference'] ?? $data['provider_reference'] ?? null;
        $status = strtoupper((string) ($data['status'] ?? ''));
        $amount = $this->normalizeXafAmount($data['amount'] ?? null);
        $paidAtRaw = $data['paidAt'] ?? $data['paid_at'] ?? null;
        if (!$reference || $amount === null || !$paidAtRaw || !in_array($status, ['SUCCESS', 'FAILED'], true)
            || ($status === 'SUCCESS' && !$providerReference)) {
            return new JsonResponse(['error' => 'reference, amount, paidAt and a valid status are required; SUCCESS also requires providerReference.'], 400);
        }
        try {
            $paidAt = new \DateTimeImmutable($paidAtRaw);
        } catch (\Throwable) {
            return new JsonResponse(['error' => 'Invalid paidAt.'], 400);
        }

        // Les reports utilisent un PaymentIntent distinct : ils ne doivent
        // jamais passer dans le flux PaymentLog d'une réservation initiale.
        $intent = $this->em->getRepository(PaymentIntent::class)->findOneBy(['reference' => $reference]);
        if ($intent) {
            if ($intent->getAmount() !== $amount) {
                return new JsonResponse(['error' => 'Payment intent amount mismatch.'], 409);
            }
            if (in_array($intent->getStatus(), [
                PaymentIntent::STATUS_SUCCESS,
                PaymentIntent::STATUS_FAILED,
                PaymentIntent::STATUS_REFUND_PENDING,
            ], true)) {
                return new JsonResponse(['success' => true, 'status' => $intent->getStatus(), 'idempotent' => true], 200);
            }
            $connection = $this->em->getConnection();
            $connection->beginTransaction();
            try {
                $intent = $this->em->getRepository(PaymentIntent::class)->find($intent->getId(), \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
                if (!$intent) throw new \RuntimeException('Payment intent not found.');
                if (in_array($intent->getStatus(), [
                    PaymentIntent::STATUS_SUCCESS,
                    PaymentIntent::STATUS_FAILED,
                    PaymentIntent::STATUS_REFUND_PENDING,
                ], true)) {
                    $connection->commit();
                    return new JsonResponse(['success' => true, 'status' => $intent->getStatus(), 'idempotent' => true], 200);
                }
                $adjustment = $intent->getReschedule();
                if (!$adjustment || $adjustment->getStatus() !== ReservationReschedule::STATUS_PAYMENT_PENDING) {
                    throw new \RuntimeException('Le report associé n’est plus en attente de paiement.');
                }
                $intent->setProviderReference((string) $providerReference)->setRawResponse($rawBody)->setProcessedAt(new \DateTimeImmutable())->setStatus($status);
                if ($status === 'FAILED') {
                    $adjustment->setStatus(ReservationReschedule::STATUS_FAILED);
                    $this->em->persist($intent);
                    $this->em->persist($adjustment);
                    $this->em->flush();
                    $connection->commit();
                    return new JsonResponse(['success' => true, 'status' => 'FAILED'], 200);
                }
                $reservation = $intent->getReservation();
                if (!$reservation) throw new \RuntimeException('Réservation du report introuvable.');
                if ($adjustment->getQuoteExpiresAt() && $adjustment->getQuoteExpiresAt() < new \DateTimeImmutable()) {
                    $user = $intent->getUser();
                    $agency = $reservation->getTrip()?->getAgency();
                    if (!$user || !$agency) {
                        throw new \RuntimeException('Impossible de tracer le remboursement du paiement de report tardif.');
                    }

                    $latePayment = (new PaymentLog())
                        ->setReservation($reservation)
                        ->setUser($user)
                        ->setOperator($this->providerResolver->resolve($intent->getOperator())->value)
                        ->setReference(Uuid4Generator::generate())
                        ->setProviderReference(is_string($providerReference) ? $providerReference : null)
                        ->setAmount($amount)
                        ->setStatus('REFUND_PENDING')
                        ->setRawResponse($rawBody)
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
                        ->setReason('Paiement de report reçu après expiration du devis; remboursement intégral requis.');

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
                    $this->logger->critical('Un paiement de report reçu après expiration requiert un remboursement.', [
                        'paymentIntentId' => $intent->getId(),
                        'refundRequestId' => $refundRequest->getId(),
                    ]);
                    $this->em->flush();
                    $connection->commit();
                    return new JsonResponse([
                        'success' => true,
                        'status' => PaymentIntent::STATUS_REFUND_PENDING,
                        'refundRequestId' => $refundRequest->getId(),
                    ], 202);
                }

                $intent->setStatus(PaymentIntent::STATUS_SUCCESS);
                $adjustment->setStatus(ReservationReschedule::STATUS_READY);
                $this->em->persist($intent);
                $this->em->persist($adjustment);
                $this->em->flush();
                $this->rescheduleService->finalize($adjustment);
                $this->em->flush();
                $this->auditLogger->record(
                    'RESCHEDULE_PAYMENT_SUCCEEDED',
                    'PaymentIntent',
                    (string) $intent->getId(),
                    ['status' => PaymentIntent::STATUS_PENDING],
                    ['status' => PaymentIntent::STATUS_SUCCESS],
                    ['reservationId' => $reservation->getId(), 'rescheduleId' => $adjustment->getId(), 'amount' => $amount]
                );
                $this->em->flush();
                $connection->commit();
                return new JsonResponse(['success' => true, 'status' => 'SUCCESS', 'rescheduleId' => $adjustment->getId()], 200);
            } catch (\Throwable $e) {
                if ($connection->isTransactionActive()) $connection->rollBack();
                return new JsonResponse(['error' => $e->getMessage()], 409);
            }
        }

        $log = $this->em->getRepository(PaymentLog::class)->findOneBy(['reference' => $reference]);
        if (!$log) {
            return new JsonResponse(['error' => 'Transaction not found.'], 404);
        }

        try {
            $result = $this->paymentSettlementService->process(
                $log,
                $status,
                is_string($providerReference) ? $providerReference : null,
                $amount,
                $paidAt,
                $rawBody,
            );
        } catch (\RuntimeException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 409);
        }

        return new JsonResponse(['success' => true] + $result, 200);
    }

    public function history(): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse([], 200);
        }

        $qb = $this->em->getRepository(PaymentLog::class)->createQueryBuilder('p')
            ->join('p.reservation', 'r')
            ->join('r.user', 'u')
            ->where('u.id = :uid')
            ->setParameter('uid', $user->getId())
            ->orderBy('p.createdAt', 'DESC');

        $logs = $qb->getQuery()->getResult();
        $out = array_map(function ($l) {
            return [
                'id' => $l->getId(),
                'reservationId' => $l->getReservation()?->getId(),
                'amount' => $l->getAmount(),
                'paymentMethod' => $l->getOperator(),
                'reference' => $l->getReference(),
                'status' => $l->getStatus(),
                'createdAt' => $l->getCreatedAt()?->format('c')
            ];
        }, $logs);

        return new JsonResponse($out, 200);
    }

    public function methods(): JsonResponse
    {
        $methods = [
            ['id' => PaymentProvider::MTN_MOMO_COG->value, 'name' => PaymentProvider::MTN_MOMO_COG->label()],
            ['id' => PaymentProvider::AIRTEL_COG->value, 'name' => PaymentProvider::AIRTEL_COG->label()],
            ['id' => 'CARD', 'name' => 'Card (Visa/Mastercard)'],
        ];
        return new JsonResponse($methods, 200);
    }


    /**
     * Liste des transactions de remboursement en attente de traitement par
     * l'administration, générées automatiquement par BookingController::cancel().
     * Permet à l'admin de retrouver rapidement les annulations clients à rembourser.
     */
    #[Route('/api/payments/refunds/pending', name: 'payments_pending_refunds', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function pendingRefunds(): JsonResponse
    {
        $qb = $this->em->getRepository(PaymentLog::class)->createQueryBuilder('p')
            ->where('p.status = :status')
            ->setParameter('status', 'REFUND_PENDING')
            ->orderBy('p.createdAt', 'ASC');

        $logs = $qb->getQuery()->getResult();

        $out = array_map(function (PaymentLog $l) {
            $reservation = $l->getReservation();
            $trip = $reservation?->getTrip();
            $rawResponse = json_decode($l->getRawResponse() ?? '{}', true);

            return [
                'paymentLogId' => $l->getId(),
                'reference' => $l->getReference(),
                'amount' => $l->getAmount(),
                'operator' => $l->getOperator(),
                'reservationId' => $reservation?->getId(),
                'paymentPhone' => $reservation?->getPaymentPhone(),
                'trip' => $trip ? [
                    'departureCity' => $trip->getDepartureCity(),
                    'arrivalCity' => $trip->getArrivalCity(),
                    'departureTime' => $trip->getDepartureTime()?->format('c'),
                ] : null,
                'reason' => $rawResponse['reason'] ?? null,
                'requestedAt' => $rawResponse['requested_at'] ?? $l->getCreatedAt()?->format('c'),
                'createdAt' => $l->getCreatedAt()?->format('c'),
            ];
        }, $logs);

        return new JsonResponse($out, 200);
    }

    /**
     * 👈 CORRIGÉ (audit sécurité — IDOR) : cette action ne vérifiait
     * auparavant AUCUNE propriété ni rôle, contrairement à history() qui
     * scope correctement sur l'utilisateur connecté. N'importe quel
     * utilisateur authentifié pouvait donc consulter le PaymentLog (y
     * compris le rawResponse brut de l'opérateur) de n'importe quelle
     * réservation en devinant/énumérant des id.
     */
    public function detail(int $id): JsonResponse
    {
        $log = $this->em->getRepository(PaymentLog::class)->find($id);
        if (!$log) return new JsonResponse(['error' => 'Not found'], 404);

        $connection = $this->em->getConnection();
        $connection->beginTransaction();

        try {
            if ($log->isLatePaymentRefund()) {
                $connection->rollBack();
                return new JsonResponse([
                    'error' => 'Ce paiement tardif doit être remboursé auprès du fournisseur, pas débité du portefeuille de l’agence.',
                ], 409);
            }

            $currentUser = $this->getUser();
            $isOwner = $currentUser instanceof User
                && $log->getReservation()?->getUser()
                && $log->getReservation()->getUser()->getId() === $currentUser->getId();
            $isAdmin = $currentUser instanceof User && $this->isGranted('ROLE_ADMIN');

            if (!$isOwner && !$isAdmin) {
                $connection->rollBack();
                return new JsonResponse(['error' => 'Not found'], 404);
            }

            $response = new JsonResponse([
                'id' => $log->getId(),
                'reservationId' => $log->getReservation()?->getId(),
                'amount' => $log->getAmount(),
                'operator' => $log->getOperator(),
                'reference' => $log->getReference(),
                'status' => $log->getStatus(),
                // rawResponse (payload brut de l'opérateur) réservé aux admins
                'rawResponse' => $isAdmin ? $log->getRawResponse() : null,
                'createdAt' => $log->getCreatedAt()?->format('c')
            ], 200);

            $connection->commit();
            return $response;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * 👈 CORRIGÉ (audit sécurité) : action réservée aux admins désormais.
     * Elle déclenche un débit réel du portefeuille d'une agence
     * (WalletService::debitForRefund) — elle ne doit en aucun cas être
     * accessible à un utilisateur standard.
     */
    #[IsGranted('ROLE_ADMIN')]
    public function refund(int $id, Request $request): JsonResponse
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();

        try {
            $log = $this->em->getRepository(PaymentLog::class)->find($id);
            if (!$log) return new JsonResponse(['error' => 'Not found'], 404);

            // 👈 NOUVEAU : ne rembourser qu'une transaction réellement payée
            // (SUCCESS) ou explicitement en attente de remboursement
            // (REFUND_PENDING, cas normal issu de BookingController::cancel()).
            // Empêche de "rembourser" un log encore PENDING (jamais confirmé) ou
            // déjà REFUNDED/FAILED.
            $refundableStatuses = ['SUCCESS', 'REFUND_PENDING'];
            if (!in_array($log->getStatus(), $refundableStatuses, true)) {
                return new JsonResponse([
                    'error' => sprintf('Cette transaction (statut: %s) ne peut pas être remboursée.', $log->getStatus()),
                ], 409);
            }

            $data = json_decode($request->getContent(), true) ?? [];
            $reason = $data['reason'] ?? 'requested_by_user';

            $log->setStatus('REFUNDED');
            $log->setProcessedAt(new \DateTime());
            $raw = json_decode($log->getRawResponse() ?? '{}', true);
            $raw['refund'] = ['reason' => $reason, 'at' => (new \DateTime())->format('c')];
            $log->setRawResponse(json_encode($raw));

            // mark reservation as refunded
            $reservation = $log->getReservation();
            if ($reservation) {
                // 👈 SÉCURITÉ : ne jamais rembourser une réservation dont un billet a déjà été validé/embarqué.
                // Un passager qui est monté dans le bus ne peut pas être remboursé.
                $existingTickets = $this->em->getRepository(Ticket::class)->findBy(['reservation' => $reservation]);
                $hasBoardedTicket = false;
                foreach ($existingTickets as $ticket) {
                    if ($ticket->getStatus() === 'embarque') {
                        $hasBoardedTicket = true;
                        break;
                    }
                }
                if ($hasBoardedTicket) {
                    return new JsonResponse([
                        'error' => "Impossible de rembourser : au moins un billet de cette réservation a déjà été validé à l'embarquement.",
                    ], 409);
                }

                $this->stateTransitions->transitionReservationPayment($reservation, 'rembourse');
                $this->em->persist($reservation);

                // Si l'agence avait déjà été créditée pour cette réservation, on retire
                // le montant net de son portefeuille (voir WalletService::debitForRefund).
                $this->walletService->debitForRefund($reservation, $reason);
            }

            if ($reservation?->getUser()) {
                $notification = new Notification();
                $notification->setRecipientType('user')
                    ->setRecipientId($reservation->getUser()->getId())
                    ->setTitle('Remboursement effectué')
                    ->setContent(sprintf('Le remboursement de votre réservation #%d a été traité.', $reservation->getId()))
                    ->setCategory('PAYMENT');
                $this->em->persist($notification);
            }

            $this->em->persist($log);
            $this->em->flush();
            $connection->commit();

            if (isset($notification)) {
                $this->notificationBroadcaster->broadcast($notification);
            }

            return new JsonResponse(['success' => true], 200);
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }



    public function validateCard(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true) ?? [];
        $number = preg_replace('/\s+/', '', ($data['card_number'] ?? ''));
        $expiryMonth = $data['expiry_month'] ?? null;
        $expiryYear = $data['expiry_year'] ?? null;

        if (!$number || !$expiryMonth || !$expiryYear) {
            return new JsonResponse(['valid' => false, 'reason' => 'missing_fields'], 400);
        }

        $isValid = $this->luhnCheck($number);
        return new JsonResponse(['valid' => $isValid], 200);
    }

    public function transactionStatus(string $transactionId): JsonResponse
     {
        $log = $this->em->getRepository(PaymentLog::class)->findOneBy(['reference' => $transactionId]);
        if (!$log) return new JsonResponse(['error' => 'Not found'], 404);

        $user = $this->getUser();
        $reservation = $log->getReservation();
        if (!$user instanceof User || !$reservation || $reservation->getUser()?->getId() !== $user->getId()) {
            return new JsonResponse(['error' => 'Not found'], 404);
        }

        return new JsonResponse([
            'transactionId' => $transactionId,
            'status' => $log->getStatus(),
            'amount' => $log->getAmount(),
            'createdAt' => $log->getCreatedAt()?->format('c')
        ], 200);
    }
    private function luhnCheck(string $number): bool
    {
        $digits = array_reverse(str_split($number));
        $sum = 0;
        foreach ($digits as $i => $d) {
            $n = (int)$d;
            if ($i % 2 === 1) {
                $n *= 2;
                if ($n > 9) $n -= 9;
            }
            $sum += $n;
        }
        return $sum % 10 === 0;
    }

    #[Route('/api/payments/{id}/receipt', name: 'payment_receipt', methods: ['GET'])]
    public function paymentReceipt(int $id): Response
    {
        $log = $this->em->getRepository(PaymentLog::class)->find($id);
        if (!$log) return new Response('Not found', 404);

        $user = $this->getUser();
        $reservation = $log->getReservation();
        $isAdmin = $user instanceof User && $this->isGranted('ROLE_ADMIN');
        $isOwner = $user instanceof User && $reservation?->getUser()?->getId() === $user->getId();
        if (!$isOwner && !$isAdmin) return new Response('Not found', 404);

        $content = "Payment Receipt #{$log->getId()}\n";
        $content .= "Reservation: " . ($log->getReservation()?->getId() ?? 'N/A') . "\n";
        $content .= "Amount: " . $log->getAmount() . "\n";
        $content .= "Status: " . $log->getStatus() . "\n";

        return new Response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('attachment; filename="receipt_payment_%d.pdf"', $log->getId()),
        ]);
    }
}
