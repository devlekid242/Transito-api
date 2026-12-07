<?php

namespace App\Controller\Admin;

use App\Security\AdminRoleVoter;

use App\Entity\Agency;
use App\Entity\PaymentLog;
use App\Entity\PayoutTransaction;
use App\Entity\RefundRequest;
use App\Entity\ReservationReschedule;
use App\Entity\Reservation;
use App\Entity\User;
use App\Entity\Wallet;
use App\Repository\AgencyRepository;
use App\Repository\RefundRequestRepository;
use App\Repository\ReservationRepository;
use App\Repository\WalletRepository;
use App\Repository\WalletTransactionRepository;
use App\Service\DomainStateTransitionService;
use App\Service\AuditLogger;
use App\Service\WalletService;
use App\Service\RescheduleService;
use App\Service\AdminNotificationService;
use App\Service\MobileMoney\PaymentProviderResolver;
use App\Service\LatePaymentRefundService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Doctrine\DBAL\LockMode;
use App\Service\PayoutService;

/**
 * Admin Refund Management Controller
 * Handles listing refund requests, processing standard refunds, and force refunds.
 *
 * SÉCURITÉ : #[IsGranted('ROLE_ADMIN')] ajouté au niveau du contrôleur —
 * auparavant seule la connexion (getUser() instanceof User) était vérifiée
 * dans chaque action, ce qui permettait à N'IMPORTE QUEL utilisateur
 * authentifié (client, agent d'agence...) de forcer des remboursements et
 * de manipuler les portefeuilles des agences. Adapter le rôle exact
 * ('ROLE_SUPER_ADMIN', etc.) à votre hiérarchie de rôles réelle.
 */
#[Route('/api/admin/refunds')]
#[IsGranted(AdminRoleVoter::FINANCE)]
#[IsGranted('ROLE_ADMIN')]
class AdminRefundController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $em,
        private WalletService $walletService,
        private RefundRequestRepository $refundRequestRepository,
        private ReservationRepository $reservationRepository,
        private AgencyRepository $agencyRepository,
        private WalletRepository $walletRepository,
        private WalletTransactionRepository $walletTransactionRepository,
        private DomainStateTransitionService $stateTransitions,
        private AuditLogger $auditLogger,
        private RescheduleService $rescheduleService,
        private PayoutService $payoutService,
        private AdminNotificationService $adminNotificationService,
        private \App\Service\SidebarBadgeBroadcastService $badgeBroadcastService,
        private LatePaymentRefundService $latePaymentRefundService,
        private PaymentProviderResolver $providerResolver,
    ) {
        // Inject repositories into wallet service for advanced features
        $this->walletService->setRefundRequestRepository($this->refundRequestRepository);
    }

    /**
     * List all refund requests with filtering and pagination
     */
    #[Route('', name: 'api_admin_refunds_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $page = (int) $request->query->get('page', 1);
        $perPage = (int) $request->query->get('perPage', 20);
        $status = $request->query->get('status');
        $agencyId = $request->query->get('agencyId');
        $search = $request->query->get('search');
        $forceOnly = $request->query->getBoolean('forceOnly', false);
        $type = $request->query->get('type');
        if ($type !== null && !in_array($type, ['normal', 'late'], true)) {
            return new JsonResponse(['message' => 'Le type de remboursement est invalide.'], Response::HTTP_BAD_REQUEST);
        }

        $queryBuilder = $this->refundRequestRepository->createQueryBuilder('rr')
            ->addSelect('a', 'r', 'u', 'pl')
            ->join('rr.agency', 'a')
            ->join('rr.reservation', 'r')
            ->leftJoin('rr.requestedBy', 'u')
            ->leftJoin('rr.paymentLog', 'pl')
            ->orderBy('rr.createdAt', 'DESC');

        // Apply filters
        if ($status) {
            $queryBuilder->andWhere('rr.status = :status')->setParameter('status', $status);
        }

        if ($agencyId) {
            $queryBuilder->andWhere('a.id = :agencyId')->setParameter('agencyId', $agencyId);
        }

        if ($search) {
            $queryBuilder
                ->andWhere('r.transactionReference LIKE :search OR u.fullName LIKE :search OR a.name LIKE :search')
                ->setParameter('search', '%' . $search . '%');
        }

        if ($forceOnly) {
            $queryBuilder->andWhere('rr.forceProcessed = :forceProcessed')
                ->setParameter('forceProcessed', true);
        }

        if ($type === 'late') {
            $queryBuilder->andWhere('pl.latePaymentRefund = :latePaymentRefund')
                ->setParameter('latePaymentRefund', true);
        } elseif ($type === 'normal') {
            $queryBuilder->andWhere('(pl.id IS NULL OR pl.latePaymentRefund = :latePaymentRefund)')
                ->setParameter('latePaymentRefund', false);
        }

        // Pagination
        $total = count($queryBuilder->getQuery()->getResult());
        $offset = ($page - 1) * $perPage;
        $totalPages = ceil($total / $perPage);

        $queryBuilder
            ->setFirstResult($offset)
            ->setMaxResults($perPage);

        /** @var RefundRequest[] $refundRequests */
        $refundRequests = $queryBuilder->getQuery()->getResult();

        // Format response data
        $data = [];
        foreach ($refundRequests as $refundRequest) {
            $agency = $refundRequest->getAgency();
            $reservation = $refundRequest->getReservation();
            $user = $refundRequest->getRequestedBy();
            $latePayment = $this->latePaymentDetails($refundRequest);
            $isLatePaymentRefund = $latePayment !== null;
            $wallet = $isLatePaymentRefund ? null : $this->walletRepository->findOneBy(['agency' => $agency]);

            // Check if agent has negative balance
            $hasNegativeBalance = $wallet && (float) $wallet->getAvailableBalance() < 0;

            // Check if standard refund is possible (sufficient funds)
            $canStandardRefund = $this->canProcessStandardRefund($refundRequest);

            $data[] = [
                'id' => $refundRequest->getId(),
                'agencyId' => $agency ? $agency->getId() : null,
                'agencyName' => $agency ? $agency->getName() : 'Inconnue',
                'clientId' => $user ? $user->getId() : null,
                'clientName' => $user ? $user->getFullName() : 'Inconnu',
                'clientPhone' => $user ? $user->getPhoneNumber() : null,
                'reservationId' => $reservation ? $reservation->getId() : null,
                'bookingReference' => $reservation ? $reservation->getTransactionReference() : null,
                'type' => $this->refundType($refundRequest),
                'latePayment' => $latePayment,
                'amount' => (float) $refundRequest->getRequestedAmount(),
                'netAmount' => $isLatePaymentRefund
                    ? (float) $refundRequest->getRequestedAmount()
                    : $this->calculateNetRefundAmount($refundRequest),
                'reason' => $refundRequest->getReason(),
                'status' => $refundRequest->getStatus(),
                'forceProcessed' => $refundRequest->isPending() ? false : ($refundRequest->getProcessedByAdmin() ? true : false),
                'processedByAdminId' => $refundRequest->getProcessedByAdmin()?->getId(),
                'processedByAdminName' => $refundRequest->getProcessedByAdmin()?->getFullName(),
                'processedAt' => $refundRequest->getProcessedAt()?->format(\DateTimeInterface::ATOM),
                'createdAt' => $refundRequest->getCreatedAt()?->format(\DateTimeInterface::ATOM),
                // 👈 NOUVEAU : alias explicites pour le suivi pending -> completed/rejected
                'initiatedAt' => $refundRequest->getCreatedAt()?->format(\DateTimeInterface::ATOM),
                'validatedAt' => $refundRequest->getProcessedAt()?->format(\DateTimeInterface::ATOM),
                'hasNegativeBalance' => $hasNegativeBalance,
                'agentAvailableBalance' => $wallet ? (float) $wallet->getAvailableBalance() : 0,
                'agentReservedBalance' => $wallet ? (float) $wallet->getReservedBalance() : 0,
                'canStandardRefund' => $isLatePaymentRefund ? false : $canStandardRefund,
            ];
        }

        // Calculate KPIs
        $kpis = [
            'totalPending' => $this->refundRequestRepository->count(['status' => RefundRequest::STATUS_PENDING]),
            'totalApproved' => $this->refundRequestRepository->count(['status' => RefundRequest::STATUS_APPROVED]),
            'totalRejected' => $this->refundRequestRepository->count(['status' => RefundRequest::STATUS_REJECTED]),
            'totalCompleted' => $this->refundRequestRepository->count(['status' => RefundRequest::STATUS_COMPLETED]),
            'totalAmountPending' => $this->refundRequestRepository->getTotalPendingRefundsAmount(),
        ];

        return $this->json([
            'success' => true,
            'data' => $data,
            'kpis' => $kpis,
            'pagination' => [
                'total' => $total,
                'page' => $page,
                'perPage' => $perPage,
                'totalPages' => $totalPages,
            ],
        ]);
    }

    /**
     * Get a single refund request detail
     */
    #[Route('/{id}', name: 'api_admin_refunds_detail', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function detail(int $id): JsonResponse
    {
        $refundRequest = $this->em->getRepository(RefundRequest::class)->find($id);

        if (!$refundRequest) {
            return new JsonResponse(['message' => 'Demande de remboursement introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $agency = $refundRequest->getAgency();
        $reservation = $refundRequest->getReservation();
        $user = $refundRequest->getRequestedBy();
        $latePayment = $this->latePaymentDetails($refundRequest);
        $isLatePaymentRefund = $latePayment !== null;
        $wallet = $isLatePaymentRefund ? null : $this->walletRepository->findOneBy(['agency' => $agency]);

        $hasNegativeBalance = $wallet && (float) $wallet->getAvailableBalance() < 0;
        $canStandardRefund = !$isLatePaymentRefund && $this->canProcessStandardRefund($refundRequest);

        $data = [
            'id' => $refundRequest->getId(),
            'type' => $this->refundType($refundRequest),
            'latePayment' => $latePayment,
            'agency' => [
                'id' => $agency ? $agency->getId() : null,
                'name' => $agency ? $agency->getName() : 'Inconnue',
                'city' => $agency ? $agency->getCity() : null,
                'phone' => $agency ? $agency->getPhone() : null,
                'hasNegativeBalance' => $hasNegativeBalance,
                'availableBalance' => $wallet ? (float) $wallet->getAvailableBalance() : 0,
                'reservedBalance' => $wallet ? (float) $wallet->getReservedBalance() : 0,
            ],
            'client' => [
                'id' => $user ? $user->getId() : null,
                'name' => $user ? $user->getFullName() : 'Inconnu',
                'phone' => $user ? $user->getPhoneNumber() : null,
                'email' => $user ? $user->getEmail() : null,
            ],
            'reservation' => [
                'id' => $reservation ? $reservation->getId() : null,
                'bookingReference' => $reservation ? $reservation->getTransactionReference() : null,
                'totalAmount' => $reservation ? (float) $reservation->getTotalAmount() : 0,
                'paymentStatus' => $reservation ? $reservation->getPaymentStatus() : null,
                'createdAt' => $reservation ? $reservation->getCreatedAt()?->format(\DateTimeInterface::ATOM) : null,
            ],
            'refund' => [
                'requestedAmount' => (float) $refundRequest->getRequestedAmount(),
                'netAmount' => $isLatePaymentRefund
                    ? (float) $refundRequest->getRequestedAmount()
                    : $this->calculateNetRefundAmount($refundRequest),
                'refundedAmount' => (float) $refundRequest->getRefundedAmount(),
                'reason' => $refundRequest->getReason(),
                'status' => $refundRequest->getStatus(),
                'adminNote' => $refundRequest->getAdminNote(),
            ],
            'processing' => [
                'canStandardRefund' => $canStandardRefund,
                'requiresForce' => !$isLatePaymentRefund && !$canStandardRefund && $refundRequest->getStatus() === RefundRequest::STATUS_PENDING,
                'processedByAdminId' => $refundRequest->getProcessedByAdmin()?->getId(),
                'processedByAdminName' => $refundRequest->getProcessedByAdmin()?->getFullName(),
                'processedAt' => $refundRequest->getProcessedAt()?->format(\DateTimeInterface::ATOM),
                'createdAt' => $refundRequest->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            ],
        ];

        return $this->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    /**
     * Process a standard refund (with balance check)
     */
    #[Route('/{id}/process-standard', name: 'api_admin_refunds_process_standard', methods: ['POST'])]
    public function processStandard(int $id, Request $request): JsonResponse
    {
        $refundRequest = $this->em->getRepository(RefundRequest::class)->find($id);

        if (!$refundRequest) {
            return new JsonResponse(['message' => 'Demande de remboursement introuvable.'], Response::HTTP_NOT_FOUND);
        }

        if ($refundRequest->isLatePaymentRefund()) {
            return new JsonResponse(['message' => 'Un paiement tardif doit être clôturé avec la référence du remboursement fournisseur.'], Response::HTTP_CONFLICT);
        }

        if ($refundRequest->getStatus() !== RefundRequest::STATUS_PENDING) {
            return new JsonResponse(['message' => 'Cette demande a déjà été traitée.'], Response::HTTP_CONFLICT);
        }

        $currentAdmin = $this->getUser();
        if (!$currentAdmin instanceof User) {
            return new JsonResponse(['message' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $adminNote = $data['adminNote'] ?? null;

        // Check if standard refund is possible
        if (!$this->canProcessStandardRefund($refundRequest)) {
            return new JsonResponse([
                'success' => false,
                'message' => 'Fonds insuffisants pour traiter ce remboursement standard. Utilisez le remboursement forcé si nécessaire.',
                'requiresForce' => true,
                'agentAvailableBalance' => $this->getAgentAvailableBalance($refundRequest),
                'agentBlockedBalance' => $this->getAgentBlockedBalance($refundRequest),
                'mobilisableBalance' => $this->getAgentAvailableBalance($refundRequest) + $this->getAgentBlockedBalance($refundRequest),
                'refundAmount' => (float) $refundRequest->getRequestedAmount(),
            ], Response::HTTP_CONFLICT);
        }

        try {
            $result = $this->processRefund($refundRequest, $currentAdmin, $adminNote, false);
            $this->em->flush();
            $this->auditLogger->record(
                'REFUND_COMPLETED',
                'RefundRequest',
                (string) $refundRequest->getId(),
                ['status' => RefundRequest::STATUS_PENDING],
                ['status' => $refundRequest->getStatus(), 'refundedAmount' => $refundRequest->getRefundedAmount()],
                ['source' => 'admin.refund.process-standard', 'reservationId' => $refundRequest->getReservation()?->getId(), 'transactionId' => $result['transactionId']]
            );
            $this->em->flush();

            // 👈 Notifier les admins du remboursement traité
            $this->adminNotificationService->notifyEvent(
                'Remboursement traité',
                sprintf(
                    'Un remboursement de %s FCFA a été traité avec succès pour la réservation #%d. Transaction: %s',
                    number_format((float)$refundRequest->getRequestedAmount(), 2, ',', ' '),
                    $refundRequest->getReservation()?->getId(),
                    $result['transactionId'] ?? 'N/A'
                ),
                'REFUND_PROCESSED',
                ['refundId' => $refundRequest->getId(), 'amount' => (float)$refundRequest->getRequestedAmount(), 'transactionId' => $result['transactionId']]
            );

            // Mettre à jour le badge de remboursements en attente
            $remainingRefunds = $this->refundRequestRepository->count(['status' => RefundRequest::STATUS_PENDING]);
            $this->badgeBroadcastService->updateRefundCount($remainingRefunds);

            return new JsonResponse([
                'success' => true,
                'message' => 'Remboursement standard traité avec succès.',
                'refundId' => $refundRequest->getId(),
                'newAgentBalance' => $result['newBalance'],
                'transactionId' => $result['transactionId'],
                'status' => $refundRequest->getStatus(),
                'processedAt' => $refundRequest->getProcessedAt()?->format(\DateTimeInterface::ATOM),
            ], Response::HTTP_OK);
        } catch (\Exception $e) {
            return new JsonResponse(['message' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Process a forced refund (override balance check)
     */
    #[Route('/{id}/process-forced', name: 'api_admin_refunds_process_forced', methods: ['POST'])]
    public function processForced(int $id, Request $request): JsonResponse
    {
        $refundRequest = $this->em->getRepository(RefundRequest::class)->find($id);

        if (!$refundRequest) {
            return new JsonResponse(['message' => 'Demande de remboursement introuvable.'], Response::HTTP_NOT_FOUND);
        }

        if ($refundRequest->isLatePaymentRefund()) {
            return new JsonResponse(['message' => 'Un paiement tardif ne peut pas être débité du portefeuille de l’agence.'], Response::HTTP_CONFLICT);
        }

        if ($refundRequest->getStatus() !== RefundRequest::STATUS_PENDING) {
            return new JsonResponse(['message' => 'Cette demande a déjà été traitée.'], Response::HTTP_CONFLICT);
        }

        $currentAdmin = $this->getUser();
        if (!$currentAdmin instanceof User) {
            return new JsonResponse(['message' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $adminNote = $data['adminNote'] ?? 'Remboursement forcé par admin';

        try {
            $result = $this->processRefund($refundRequest, $currentAdmin, $adminNote, true);
            $this->em->flush();
            $this->auditLogger->record(
                'REFUND_FORCE_COMPLETED',
                'RefundRequest',
                (string) $refundRequest->getId(),
                ['status' => RefundRequest::STATUS_PENDING],
                ['status' => $refundRequest->getStatus(), 'refundedAmount' => $refundRequest->getRefundedAmount()],
                ['source' => 'admin.refund.process-forced', 'reservationId' => $refundRequest->getReservation()?->getId(), 'transactionId' => $result['transactionId'], 'force' => true]
            );
            $this->em->flush();

            $wallet = $this->walletRepository->findOneBy(['agency' => $refundRequest->getAgency()]);
            $hasNegativeBalance = $wallet && (float) $wallet->getAvailableBalance() < 0;

            // 👈 Notifier les admins du remboursement forcé
            $this->adminNotificationService->notifyEvent(
                'Remboursement forcé traité',
                sprintf(
                    '⚠️ Un remboursement forcé de %s FCFA a été traité pour la réservation #%d. Agence: %s. Transaction: %s. Solde: %s FCFA',
                    number_format((float)$refundRequest->getRequestedAmount(), 2, ',', ' '),
                    $refundRequest->getReservation()?->getId(),
                    $refundRequest->getAgency()?->getName() ?? 'N/A',
                    $result['transactionId'] ?? 'N/A',
                    number_format((float)$result['newBalance'], 2, ',', ' ')
                ),
                'REFUND_FORCED',
                ['refundId' => $refundRequest->getId(), 'amount' => (float)$refundRequest->getRequestedAmount(), 'transactionId' => $result['transactionId'], 'force' => true]
            );

            // Mettre à jour le badge de remboursements en attente
            $remainingRefunds = $this->refundRequestRepository->count(['status' => RefundRequest::STATUS_PENDING]);
            $this->badgeBroadcastService->updateRefundCount($remainingRefunds);

            return new JsonResponse([
                'success' => true,
                'message' => 'Remboursement forcé traité avec succès.',
                'refundId' => $refundRequest->getId(),
                'newAgentBalance' => $result['newBalance'],
                'transactionId' => $result['transactionId'],
                'status' => $refundRequest->getStatus(),
                'hasNegativeBalance' => $hasNegativeBalance,
                'processedAt' => $refundRequest->getProcessedAt()?->format(\DateTimeInterface::ATOM),
                'forceProcessed' => true,
            ], Response::HTTP_OK);
        } catch (\Exception $e) {
            return new JsonResponse(['message' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    #[Route('/{id}/retry-payout', name: 'api_admin_refunds_retry_payout', methods: ['POST'])]
    #[IsGranted(AdminRoleVoter::SUPER)]
    public function retryRefundPayout(int $id): JsonResponse
    {
        $refundRequest = $this->em->getRepository(RefundRequest::class)->find($id);
        if (!$refundRequest) {
            return new JsonResponse(['message' => 'Demande de remboursement introuvable.'], Response::HTTP_NOT_FOUND);
        }
        if ($refundRequest->isLatePaymentRefund()) {
            return new JsonResponse(['message' => 'Les remboursements tardifs ne peuvent pas utiliser le décaissement agence.'], Response::HTTP_CONFLICT);
        }

        $admin = $this->getUser();
        if (!$admin instanceof User) {
            return new JsonResponse(['message' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $result = $this->payoutService->retryFailedRefund($refundRequest, $admin);
        } catch (\DomainException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], Response::HTTP_CONFLICT);
        }

        return new JsonResponse([
            'success' => true,
            'message' => $result['idempotent']
                ? 'Un décaissement actif existe déjà; aucune nouvelle tentative n’a été envoyée.'
                : 'Nouvelle tentative de décaissement enregistrée.',
            'refundId' => $id,
            'payoutId' => $result['payout']->getId(),
            'reference' => $result['payout']->getReference(),
            'status' => $result['payout']->getStatus(),
            'idempotent' => $result['idempotent'],
        ], Response::HTTP_OK);
    }

    #[Route('/payout-transactions/{id}/mark-failed-after-verification', name: 'api_admin_refunds_mark_payout_failed', methods: ['POST'])]
    #[IsGranted(AdminRoleVoter::SUPER)]
    public function markPayoutFailedAfterVerification(int $id, Request $request): JsonResponse
    {
        $payout = $this->em->getRepository(PayoutTransaction::class)->find($id);
        if (!$payout instanceof PayoutTransaction) {
            return new JsonResponse(['message' => 'Tentative de décaissement introuvable.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $payload = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new JsonResponse(['message' => 'Le corps JSON est invalide.'], Response::HTTP_BAD_REQUEST);
        }
        $justification = is_array($payload) ? ($payload['justification'] ?? null) : null;
        if (!is_string($justification) || trim($justification) === '') {
            return new JsonResponse(['message' => 'Une justification est obligatoire.'], Response::HTTP_BAD_REQUEST);
        }

        $admin = $this->getUser();
        if (!$admin instanceof User) {
            return new JsonResponse(['message' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $result = $this->payoutService->markRefundPayoutFailedAfterVerification(
                $payout,
                $admin,
                $justification,
            );
        } catch (\DomainException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], Response::HTTP_CONFLICT);
        }

        if ($result['providerStatus'] !== PayoutTransaction::STATUS_FAILED) {
            return new JsonResponse([
                'success' => false,
                'message' => $result['providerStatus'] === \App\Service\MobileMoney\MobileMoneyStatus::SUCCESS
                    ? 'Le fournisseur confirme le succès; la tentative ne peut pas être marquée comme échouée.'
                    : 'Le fournisseur indique que le décaissement est toujours en cours; la tentative reste ouverte.',
                'providerStatus' => $result['providerStatus'],
                'payoutId' => $id,
            ], Response::HTTP_CONFLICT);
        }

        return new JsonResponse([
            'success' => true,
            'message' => $result['idempotent']
                ? 'La tentative était déjà marquée comme échouée.'
                : 'Le fournisseur confirme l’échec; la tentative a été clôturée.',
            'providerStatus' => $result['providerStatus'],
            'payoutId' => $id,
            'idempotent' => $result['idempotent'],
        ], Response::HTTP_OK);
    }

    /**
     * 👈 NOUVEAU : endpoint manquant. Jusqu'ici, une RefundRequest ne pouvait
     * transitionner que de STATUS_PENDING vers STATUS_COMPLETED (via
     * process-standard / process-forced) — il n'existait AUCUN moyen de la
     * faire passer à STATUS_REJECTED. Une demande jugée non fondée par
     * l'admin restait donc éternellement "pending" (et gonflait indéfiniment
     * le KPI totalPending / totalAmountPending).
     *
     * Contrairement à processStandard()/processForced(), cette action ne
     * touche à AUCUN portefeuille : aucun argent n'a encore été débité pour
     * une demande encore pending, il n'y a donc rien à annuler côté wallet.
     * On se contente de clôturer proprement la demande et de synchroniser le
     * PaymentLog "REFUND_PENDING" associé (créé par BookingController::cancel())
     * pour qu'il ne reste pas orphelin dans PaymentController::pendingRefunds().
     */
    #[Route('/{id}/reject', name: 'api_admin_refunds_reject', methods: ['POST'])]
    public function reject(int $id, Request $request): JsonResponse
    {
        $refundRequest = $this->em->getRepository(RefundRequest::class)->find($id);

        if (!$refundRequest) {
            return new JsonResponse(['message' => 'Demande de remboursement introuvable.'], Response::HTTP_NOT_FOUND);
        }

        if ($refundRequest->isLatePaymentRefund()) {
            return new JsonResponse(['message' => 'Une demande de remboursement tardif ne peut pas être rejetée.'], Response::HTTP_CONFLICT);
        }

        if ($refundRequest->getStatus() !== RefundRequest::STATUS_PENDING) {
            return new JsonResponse(['message' => 'Cette demande a déjà été traitée.'], Response::HTTP_CONFLICT);
        }

        $currentAdmin = $this->getUser();
        if (!$currentAdmin instanceof User) {
            return new JsonResponse(['message' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $adminNote = trim((string) ($data['adminNote'] ?? ''));
        if ($adminNote === '') {
            return new JsonResponse(['message' => 'Un motif de rejet est obligatoire.'], Response::HTTP_BAD_REQUEST);
        }

        $this->stateTransitions->transitionRefund($refundRequest, RefundRequest::STATUS_REJECTED);
        $reschedule = $refundRequest->getReschedule();
        if ($reschedule && $reschedule->getStatus() === ReservationReschedule::STATUS_REFUND_REQUIRED) {
            $reschedule->setStatus(ReservationReschedule::STATUS_FAILED);
            $this->em->persist($reschedule);
        }
        $refundRequest->setProcessedAt(new \DateTime());
        $refundRequest->setProcessedByAdmin($currentAdmin);
        $refundRequest->setAdminNote($adminNote);
        $this->em->persist($refundRequest);

        // Synchroniser le PaymentLog "REFUND_PENDING" d'origine s'il existe,
        // pour qu'il n'apparaisse plus dans les files d'attente de remboursement.
        $reservation = $refundRequest->getReservation();
        if ($reservation) {
            $paymentLog = $this->em->getRepository(PaymentLog::class)->findOneBy([
                'reservation' => $reservation,
                'status' => 'REFUND_PENDING',
            ]);
            if ($paymentLog) {
                $paymentLog->setStatus('REFUND_REJECTED');
                $raw = json_decode($paymentLog->getRawResponse() ?? '{}', true);
                $raw['refund_rejection'] = [
                    'rejected_by_admin_id' => $currentAdmin->getId(),
                    'reason' => $adminNote,
                    'rejected_at' => (new \DateTime())->format('c'),
                ];
                $paymentLog->setRawResponse(json_encode($raw));
                $this->em->persist($paymentLog);
            }
        }

        $this->em->flush();
        $this->auditLogger->record(
            'REFUND_REJECTED',
            'RefundRequest',
            (string) $refundRequest->getId(),
            ['status' => RefundRequest::STATUS_PENDING],
            ['status' => $refundRequest->getStatus()],
            ['source' => 'admin.refund.reject', 'reason' => $adminNote]
        );
        $this->em->flush();

        // Notifier les admins du remboursement rejeté
        $this->adminNotificationService->notifyEvent(
            'Remboursement rejeté',
            sprintf('La demande de remboursement #%d a été rejetée. Motif: %s', $refundRequest->getId(), $adminNote),
            'REFUND_REJECTED',
            ['refundId' => $refundRequest->getId(), 'reason' => $adminNote]
        );

        // Mettre à jour le badge de remboursements en attente
        $remainingRefunds = $this->refundRequestRepository->count(['status' => RefundRequest::STATUS_PENDING]);
        $this->badgeBroadcastService->updateRefundCount($remainingRefunds);

        return new JsonResponse([
            'success' => true,
            'message' => 'Demande de remboursement rejetée.',
            'refundId' => $refundRequest->getId(),
            'status' => $refundRequest->getStatus(),
            'processedAt' => $refundRequest->getProcessedAt()?->format(\DateTimeInterface::ATOM),
        ], Response::HTTP_OK);
    }

    #[Route('/{id}/mark-as-refunded', name: 'api_admin_refunds_mark_late_refunded', methods: ['POST'])]
    #[IsGranted(AdminRoleVoter::SUPER)]
    public function markLateRefundAsRefunded(int $id, Request $request): JsonResponse
    {
        $refundRequest = $this->em->getRepository(RefundRequest::class)->find($id);
        if (!$refundRequest) {
            return new JsonResponse(['message' => 'Demande de remboursement introuvable.'], Response::HTTP_NOT_FOUND);
        }
        if (!$refundRequest->isLatePaymentRefund()) {
            return new JsonResponse(['message' => 'Cette action est réservée aux paiements tardifs.'], Response::HTTP_CONFLICT);
        }

        $admin = $this->getUser();
        if (!$admin instanceof User) {
            return new JsonResponse(['message' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }

        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return new JsonResponse(['message' => 'Le corps de la requête doit être un objet JSON valide.'], Response::HTTP_BAD_REQUEST);
        }
        $providerReference = trim((string) ($data['providerRefundReference'] ?? ''));
        $providerRefundedAt = trim((string) ($data['providerRefundedAt'] ?? ''));
        $adminNote = trim((string) ($data['adminNote'] ?? ''));
        if ($providerReference === '' || strlen($providerReference) > 150 || $providerRefundedAt === '' || $adminNote === '') {
            return new JsonResponse([
                'message' => 'La référence fournisseur, la date du remboursement et la note administrative sont obligatoires.',
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $providerRefundedAt = new \DateTimeImmutable($providerRefundedAt);
        } catch (\Exception|\ValueError) {
            return new JsonResponse(['message' => 'La date du remboursement fournisseur est invalide.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $result = $this->latePaymentRefundService->markAsRefunded(
                $id,
                $providerReference,
                $providerRefundedAt,
                $adminNote,
                $admin,
            );
        } catch (\DomainException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], Response::HTTP_CONFLICT);
        }

        $remainingRefunds = $this->refundRequestRepository->count(['status' => RefundRequest::STATUS_PENDING]);
        $this->badgeBroadcastService->updateRefundCount($remainingRefunds);

        return new JsonResponse([
            'success' => true,
            'message' => $result['idempotent'] ? 'Ce remboursement fournisseur était déjà enregistré.' : 'Remboursement fournisseur enregistré.',
            ...$result,
        ], Response::HTTP_OK);
    }

    /**
     * Create a manual refund request (admin-initiated)
     */
    #[Route('/create-manual', name: 'api_admin_refunds_create_manual', methods: ['POST'])]
    public function createManual(Request $request): JsonResponse
    {
        $currentAdmin = $this->getUser();
        if (!$currentAdmin instanceof User) {
            return new JsonResponse(['message' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }

        $data = json_decode($request->getContent(), true) ?? [];

        // Validate required fields
        if (empty($data['userId'])) {
            return new JsonResponse(['message' => 'L\'utilisateur est obligatoire.'], Response::HTTP_BAD_REQUEST);
        }

        if (empty($data['reservationId'])) {
            return new JsonResponse(['message' => 'La réservation est obligatoire.'], Response::HTTP_BAD_REQUEST);
        }

        if (empty($data['amount']) || $data['amount'] <= 0) {
            return new JsonResponse(['message' => 'Le montant doit être supérieur à 0.'], Response::HTTP_BAD_REQUEST);
        }

        if (empty($data['reason'])) {
            return new JsonResponse(['message' => 'La raison est obligatoire.'], Response::HTTP_BAD_REQUEST);
        }

        $user = $this->em->getRepository(User::class)->find($data['userId']);
        if (!$user) {
            return new JsonResponse(['message' => 'Utilisateur introuvable.'], Response::HTTP_BAD_REQUEST);
        }

        $reservation = $this->em->getRepository(Reservation::class)->find($data['reservationId']);
        if (!$reservation) {
            return new JsonResponse(['message' => 'Réservation introuvable.'], Response::HTTP_BAD_REQUEST);
        }

        $trip = $reservation->getTrip();
        $agency = $trip?->getAgency();
        if (!$agency) {
            return new JsonResponse(['message' => 'Agence introuvable pour cette réservation.'], Response::HTTP_BAD_REQUEST);
        }

        // Create refund request
        $refundRequest = new RefundRequest();
        $refundRequest->setAgency($agency);
        $refundRequest->setReservation($reservation);
        $refundRequest->setRequestedBy($user);
        $refundRequest->setRequestedAmount((string) $data['amount']);
        $refundRequest->setReason($data['reason']);
        $this->stateTransitions->transitionRefund($refundRequest, RefundRequest::STATUS_PENDING);
        $refundRequest->setAdminNote($data['adminNote'] ?? 'Créé manuellement par admin');

        $this->em->persist($refundRequest);
        $this->em->flush();

        return new JsonResponse([
            'success' => true,
            'message' => 'Demande de remboursement créée avec succès.',
            'refundId' => $refundRequest->getId(),
            'status' => $refundRequest->getStatus(),
        ], Response::HTTP_CREATED);
    }

    /**
     * Search standard clients for the manual refund creation form's user
     * search-select. Excludes staff/admin accounts (and, where applicable,
     * agency/partner accounts) so only end-customers are selectable.
     */
    #[Route('/lookup/clients', name: 'api_admin_refunds_lookup_clients', methods: ['GET'])]
    public function lookupClients(Request $request): JsonResponse
    {
        $query = trim((string) $request->query->get('q', ''));
        $limit = max(1, min(50, (int) $request->query->get('limit', 20)));

        $qb = $this->em->getRepository(User::class)->createQueryBuilder('u')
            // Exclude staff accounts (ROLE_ADMIN / ROLE_SUPER_ADMIN etc. are
            // derived from a linked Admin record — see User::getRoles()).
            // Agencies/partners authenticate as the separate Agency entity,
            // so they are naturally excluded from the users table already.
            ->orderBy('u.fullName', 'ASC')
            ->setMaxResults($limit);

        if ($query !== '') {
            $qb->andWhere('u.fullName LIKE :q OR u.phoneNumber LIKE :q OR u.email LIKE :q')
                ->setParameter('q', '%' . $query . '%');
        }

        /** @var User[] $users */
        $users = $qb->getQuery()->getResult();

        $data = array_map(static fn(User $u) => [
            'id' => (string) $u->getId(),
            'label' => $u->getFullName() ?? ('Utilisateur #' . $u->getId()),
            'sublabel' => $u->getPhoneNumber(),
            'email' => $u->getEmail(),
        ], $users);

        return $this->json(['success' => true, 'data' => $data]);
    }

    /**
     * Search reservations for the manual refund creation form's reservation
     * search-select. Optionally scoped to a previously selected client via
     * `userId`, since a refund is always tied to a specific booking.
     */
    #[Route('/lookup/reservations', name: 'api_admin_refunds_lookup_reservations', methods: ['GET'])]
    public function lookupReservations(Request $request): JsonResponse
    {
        $query = trim((string) $request->query->get('q', ''));
        $userId = $request->query->get('userId');
        $limit = max(1, min(50, (int) $request->query->get('limit', 20)));

        $qb = $this->reservationRepository->createQueryBuilder('r')
            ->addSelect('u')
            ->join('r.user', 'u')
            ->orderBy('r.createdAt', 'DESC')
            ->setMaxResults($limit);

        if ($userId) {
            $qb->andWhere('u.id = :userId')->setParameter('userId', (int) $userId);
        }

        if ($query !== '') {
            $qb->andWhere('r.transactionReference LIKE :q OR u.fullName LIKE :q OR u.phoneNumber LIKE :q')
                ->setParameter('q', '%' . $query . '%');
        }

        /** @var Reservation[] $reservations */
        $reservations = $qb->getQuery()->getResult();

        $data = array_map(static fn(Reservation $r) => [
            'id' => (string) $r->getId(),
            'label' => $r->getTransactionReference() ?? ('Réservation #' . $r->getId()),
            'sublabel' => sprintf(
                '%s — %s XAF',
                $r->getUser()?->getFullName() ?? 'Client inconnu',
                number_format((float) $r->getTotalAmount(), 0, ',', ' ')
            ),
            'userId' => $r->getUser()?->getId(),
            'totalAmount' => (float) $r->getTotalAmount(),
            'paymentStatus' => $r->getPaymentStatus(),
        ], $reservations);

        return $this->json(['success' => true, 'data' => $data]);
    }

    /**
     * Search agencies for the manual refund creation form's agency
     * search-select.
     */
    #[Route('/lookup/agencies', name: 'api_admin_refunds_lookup_agencies', methods: ['GET'])]
    public function lookupAgencies(Request $request): JsonResponse
    {
        $query = trim((string) $request->query->get('q', ''));
        $limit = max(1, min(50, (int) $request->query->get('limit', 20)));

        $qb = $this->agencyRepository->createQueryBuilder('a')
            ->orderBy('a.name', 'ASC')
            ->setMaxResults($limit);

        if ($query !== '') {
            $qb->andWhere('a.name LIKE :q OR a.phone LIKE :q')
                ->setParameter('q', '%' . $query . '%');
        }

        /** @var Agency[] $agencies */
        $agencies = $qb->getQuery()->getResult();

        $data = array_map(static fn(Agency $a) => [
            'id' => (string) $a->getId(),
            'label' => $a->getName(),
            'sublabel' => $a->getPhone(),
            'status' => $a->getStatus(),
        ], $agencies);

        return $this->json(['success' => true, 'data' => $data]);
    }

    /**
     * Check if a standard refund can be processed (sufficient funds)
     */
    private function canProcessStandardRefund(RefundRequest $refundRequest): bool
    {
        $agency = $refundRequest->getAgency();
        if (!$agency) {
            return false;
        }

        $wallet = $this->walletRepository->findOneBy(['agency' => $agency]);
        if (!$wallet) {
            return false;
        }

        // 👈 CORRIGÉ : comparer au montant NET (ce qui sera réellement
        // débité par processRefund()/debitForRefund()), pas au montant brut
        // demandé — sinon ce flag pouvait dire "standard possible" alors que
        // le traitement standard échouait ensuite (ou inversement).
        $netAmount = $this->calculateNetRefundAmount($refundRequest);
        $availableBalance = (float) $wallet->getAvailableBalance();
        $blockedBalance = (float) $wallet->getBlockedBalance();

        // A reschedule refund is backed by the price adjustment held in the
        // agency's blocked balance. It must not mobilize unrelated available
        // funds or the original reservation credit.
        if (method_exists($refundRequest, 'getReschedule') && $refundRequest->getReschedule()) {
            return $blockedBalance >= $netAmount;
        }

        // Un remboursement avant embarquement débite d'abord le solde bloqué,
        // puis le disponible. La solvabilité doit donc considérer les deux.
        return ($availableBalance + $blockedBalance) >= $netAmount;
    }

    /**
     * Get agent's available balance for a refund request
     */
    private function getAgentAvailableBalance(RefundRequest $refundRequest): float
    {
        $agency = $refundRequest->getAgency();
        if (!$agency) {
            return 0.0;
        }

        $wallet = $this->walletRepository->findOneBy(['agency' => $agency]);
        return $wallet ? (float) $wallet->getAvailableBalance() : 0.0;
    }

    /**
     * Calculate net refund amount (amount minus platform fee if applicable)
     */
    private function getAgentBlockedBalance(RefundRequest $refundRequest): float
    {
        $agency = $refundRequest->getAgency();
        if (!$agency) {
            return 0.0;
        }

        $wallet = $this->walletRepository->findOneBy(['agency' => $agency]);
        return $wallet ? (float) $wallet->getBlockedBalance() : 0.0;
    }

    /**
     * Calculate net refund amount (amount minus platform fee if applicable)
     */
    private function calculateNetRefundAmount(RefundRequest $refundRequest): string
    {
        $reservation = $refundRequest->getReservation();
        if (!$reservation) {
            throw new \RuntimeException('Réservation introuvable pour calculer le remboursement.');
        }

        return $refundRequest->getNetAmount();
    }

    /**
     * Process a refund (standard or forced)
     * 
     * @param RefundRequest $refundRequest The refund request to process
     * @param User $admin The admin processing the refund
     * @param string|null $adminNote Optional admin note
     * @param bool $isForced Whether this is a forced refund
     * @return array Result with new balance and transaction ID
     * @throws \RuntimeException If processing fails
     */
    /**
     * 👈 CORRIGÉ (audit sécurité/intégrité financière) :
     *
     * AVANT : cette méthode mutait `Wallet::availableBalance` directement,
     * en dehors de WalletService, en violation de la règle d'or documentée
     * dans Wallet.php ("ce solde ne doit JAMAIS être modifié directement
     * depuis un contrôleur"). Elle ne vérifiait également JAMAIS si une
     * transaction SOURCE_REFUND existait déjà pour cette réservation.
     *
     * Or PaymentController::refund() peut débiter la MÊME réservation via
     * WalletService::debitForRefund() (qui, lui, est idempotent). Sans garde
     * commune, une même annulation pouvait donc être remboursée deux fois :
     * une fois via /api/payments/{id}/refund (file d'attente PaymentLog),
     * une fois via /api/admin/refunds/{id}/process-* (file RefundRequest) —
     * ces deux files étant alimentées simultanément par le même événement
     * dans BookingController::cancel().
     *
     * APRÈS : on délègue à WalletService::debitForRefund(), la SEULE méthode
     * autorisée à débiter un portefeuille suite à un remboursement. Elle
     * retrouve/évite tout doublon par réservation, que l'appel vienne d'ici
     * ou de PaymentController. Le PaymentLog "REFUND_PENDING" d'origine
     * (créé par BookingController::cancel()) est mis à jour en place au lieu
     * d'être dupliqué, pour ne plus laisser d'enregistrement fantôme dans
     * PaymentController::pendingRefunds().
     */
    private function processRefund(RefundRequest $refundRequest, User $admin, ?string $adminNote, bool $isForced): array
    {
        $connection = $this->em->getConnection();
        $startedHere = !$connection->isTransactionActive();
        if ($startedHere) {
            $connection->beginTransaction();
        }

        try {
            // Toutes les écritures financières de remboursement sont sérialisées
            // sur la demande. Cela évite qu'un double-clic ou un retry réseau ne
            // puisse débiter deux fois le même wallet.
            $locked = $this->em->getRepository(RefundRequest::class)->find(
                $refundRequest->getId(),
                LockMode::PESSIMISTIC_WRITE
            );
            if (!$locked || $locked->getStatus() !== RefundRequest::STATUS_PENDING) {
                throw new \RuntimeException('Cette demande de remboursement a déjà été traitée.');
            }
            $refundRequest = $locked;

            $agency = $refundRequest->getAgency();
            if (!$agency) {
                throw new \RuntimeException('Agence introuvable pour cette demande de remboursement.');
            }

            $reservation = $refundRequest->getReservation();
            if (!$reservation) {
                throw new \RuntimeException('Réservation introuvable pour cette demande de remboursement.');
            }

            if ($refundRequest->getPaymentLog()?->isLatePaymentRefund()) {
                throw new \RuntimeException('Ce paiement tardif doit être remboursé auprès du fournisseur et ne peut pas être débité du portefeuille de l’agence.');
            }

            // 👈 SÉCURITÉ : ne jamais rembourser une réservation dont un billet a déjà été validé/embarqué.
            // Un passager qui est monté dans le bus ne peut pas être remboursé.
            $existingTickets = $this->em->getRepository(\App\Entity\Ticket::class)->findBy(['reservation' => $reservation]);
            $hasBoardedTicket = false;
            foreach ($existingTickets as $ticket) {
                if ($ticket->getStatus() === 'embarque') {
                    $hasBoardedTicket = true;
                    break;
                }
            }
            if ($hasBoardedTicket) {
                throw new \RuntimeException('Impossible de rembourser : au moins un billet de cette réservation a déjà été validé à l\'embarquement.');
            }

            $wallet = $this->getOrCreateWallet($agency);
            $netAmount = $this->calculateNetRefundAmount($refundRequest);

            // Un remboursement avant embarquement débite d'abord le bloqué puis
            // le disponible. Le contrôle doit donc refléter exactement debitForRefund().
            if (!$isForced) {
                $available = $wallet->getAvailableBalance();
                $blocked = $wallet->getBlockedBalance();
                $totalRefundable = bcadd($available, $blocked, 2);
                if (bccomp($totalRefundable, $netAmount, 2) < 0) {
                    throw new \RuntimeException(sprintf(
                        'Fonds insuffisants pour le remboursement standard. Fonds mobilisables: %s XAF, Montant requis: %s XAF',
                        $totalRefundable,
                        $netAmount
                    ));
                }
            }

            $reason = $adminNote ?? ($isForced ? 'Remboursement forcé par admin' : 'Remboursement standard');

            // Point d'écriture UNIQUE. A reschedule refund is different from a
            // normal booking refund: the adjustment amount is already represented
            // by the reservation's blocked agency balance. Calling debitForRefund()
            // here would refund the FULL original booking amount.
            $reschedule = $refundRequest->getReschedule();
            if ($reschedule) {
                if ($reschedule->getStatus() !== ReservationReschedule::STATUS_REFUND_REQUIRED) {
                    throw new \RuntimeException('Le report associé n’est plus en attente de remboursement.');
                }
                $difference = $reschedule->getDifference();
                if (bccomp($difference, '0.00', 2) >= 0) {
                    throw new \RuntimeException('Le report associé ne nécessite pas de remboursement.');
                }
                $expected = bcsub('0.00', $difference, 2);
                if (bccomp($expected, (string) $refundRequest->getRequestedAmount(), 2) !== 0
                    || (int) $refundRequest->getRefundAmount() !== (int) $expected) {
                    throw new \RuntimeException('Le montant du remboursement de report ne correspond pas à la différence de prix.');
                }
                $tx = $this->rescheduleService->finalize($reschedule);
                if (!$tx) {
                    throw new \RuntimeException('Impossible de débiter la différence de report.');
                }
            } else {
                // Standard reservation refund. $allowNegative = $isForced allows
                // the forced workflow to represent an actual agency debt.
                $tx = $this->walletService->debitForRefund($reservation, $reason, $isForced);

                if (!$tx) {
                    throw new \RuntimeException('Aucun crédit trouvé pour cette réservation — impossible de déterminer le montant à rembourser.');
                }
            }

            // Enrichir la transaction avec la traçabilité admin (WalletService
            // ne connaît pas l'admin qui a déclenché l'action)
            $tx->setAdmin($admin);
            $tx->setAdminReason($reason);
            $this->em->persist($tx);

            // 👈 CORRIGÉ : on met à jour le PaymentLog "REFUND_PENDING" créé par
            // BookingController::cancel() au lieu d'en créer un nouveau — évite
            // qu'il reste orphelin dans PaymentController::pendingRefunds().
            $paymentLog = $this->em->getRepository(PaymentLog::class)->findOneBy([
                'reservation' => $reservation,
                'status' => 'REFUND_PENDING',
            ]);
            if (!$paymentLog) {
                // Remboursement créé manuellement par un admin (pas d'annulation
                // client préalable) : pas de log en attente à retrouver, on en
                // trace un nouveau pour garder l'historique complet.
                $paymentLog = new PaymentLog();
                $paymentLog->setReservation($reservation);
                $paymentLog->setOperator($this->providerResolver->tryResolve($reservation->getPaymentMethod())?->value ?? 'N/A');
                $paymentLog->setReference(\App\Service\MobileMoney\Uuid4Generator::generate());
            }
            $paymentLog->setAmount((string) $tx->getAmount());
            $paymentLog->setStatus($isForced ? 'REFUNDED_FORCE' : 'REFUNDED_COMPLETED');
            $paymentLog->setRawResponse(json_encode([
                'type' => 'refund_processed',
                'refund_request_id' => $refundRequest->getId(),
                'processed_by_admin_id' => $admin->getId(),
                'is_forced' => $isForced,
                'admin_note' => $adminNote,
                'processed_at' => (new \DateTime())->format('c'),
            ]));
            $this->em->persist($paymentLog);

            // Update refund request status
            // 👈 CORRIGÉ : refundedAmount stocke désormais le montant NET
            // réellement débité du portefeuille ($tx->getAmount()), et non plus
            // le montant brut demandé (RefundRequest::requestedAmount) — c'était
            // une incohérence de reporting entre ce champ et le grand livre.
            $this->stateTransitions->transitionRefund($refundRequest, RefundRequest::STATUS_COMPLETED);
            $refundRequest->setRefundedAmount($tx->getAmount());
            $refundRequest->setProcessedAt(new \DateTime());
            $refundRequest->setProcessedByAdmin($admin);
            $refundRequest->setAdminNote($reason);

            $this->em->persist($refundRequest);

            // A reschedule refund does NOT cancel/refund the original reservation.
            // It only settles the price difference; the reservation is finalized
            // onto the new trip after the financial adjustment succeeds.
            if (!$reschedule && $reservation->getPaymentStatus() !== 'rembourse') {
                $this->stateTransitions->transitionReservationPayment($reservation, 'rembourse');
                $this->em->persist($reservation);
            }

            $result = [
                'newBalance' => $wallet->getAvailableBalance(),
                'transactionId' => $tx->getId(),
            ];

            $this->em->flush();
            if ($startedHere) {
                $connection->commit();
            }

            // 👈 NOUVEAU : déclenche le vrai transfert d'argent vers le client, une
            // fois le débit du wallet agence déjà commité en base. Un échec ici ne
            // remet JAMAIS en cause l'écriture comptable déjà actée — il produit un
            // PayoutTransaction FAILED visible et rejouable par un admin.
            $phone = $reservation->getPaymentPhone();
            $operator = $this->providerResolver->tryResolve($reservation->getPaymentMethod())?->value;
            if ($phone && $operator) {
                $this->payoutService->payoutForRefund($refundRequest, $operator, $phone, $tx->getAmount());
            }

            return $result;
        } catch (\Throwable $e) {
            if ($startedHere && $connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Get list of clients (users who are not admins or partners) for selection
     */
    #[Route('/clients/list', name: 'api_admin_refunds_clients_list', methods: ['GET'])]
    public function listClients(Request $request): JsonResponse
    {
        $search = $request->query->get('search', '');
        $limit = (int) $request->query->get('limit', 50);

        $queryBuilder = $this->em->getRepository(User::class)->createQueryBuilder('u')
            ->where('u.roles NOT LIKE :adminRole')
            ->andWhere('u.roles NOT LIKE :partnerRole')
            ->setParameter('adminRole', '%ROLE_ADMIN%')
            ->setParameter('partnerRole', '%ROLE_PARTNER%')
            ->orderBy('u.fullName', 'ASC')
            ->setMaxResults($limit);

        if ($search) {
            $queryBuilder->andWhere('u.fullName LIKE :search OR u.email LIKE :search OR u.phone LIKE :search')
                ->setParameter('search', '%' . $search . '%');
        }

        $users = $queryBuilder->getQuery()->getResult();

        $data = [];
        foreach ($users as $user) {
            $data[] = [
                'id' => $user->getId(),
                'name' => $user->getFullName(),
                'email' => $user->getEmail(),
                'phone' => $user->getPhoneNumber() ?? $user->getPhone(),
            ];
        }

        return $this->json([
            'success' => true,
            'data' => $data,
            'count' => count($data),
        ]);
    }

    /**
     * Get list of reservations for selection
     */
    #[Route('/reservations/list', name: 'api_admin_refunds_reservations_list', methods: ['GET'])]
    public function listReservations(Request $request): JsonResponse
    {
        $search = $request->query->get('search', '');
        $limit = (int) $request->query->get('limit', 50);

        $queryBuilder = $this->em->getRepository(Reservation::class)->createQueryBuilder('r')
            ->join('r.user', 'u')
            ->join('r.trip', 't')
            ->join('t.agency', 'a')
            ->orderBy('r.createdAt', 'DESC')
            ->setMaxResults($limit);

        if ($search) {
            $queryBuilder->andWhere('r.transactionReference LIKE :search OR u.fullName LIKE :search OR a.name LIKE :search')
                ->setParameter('search', '%' . $search . '%');
        }

        $reservations = $queryBuilder->getQuery()->getResult();

        $data = [];
        foreach ($reservations as $reservation) {
            $user = $reservation->getUser();
            $trip = $reservation->getTrip();
            $agency = $trip ? $trip->getAgency() : null;

            $data[] = [
                'id' => $reservation->getId(),
                'bookingReference' => $reservation->getTransactionReference(),
                'totalAmount' => (float) $reservation->getTotalAmount(),
                'paymentStatus' => $reservation->getPaymentStatus(),
                'clientName' => $user ? $user->getFullName() : 'Inconnu',
                'agencyName' => $agency ? $agency->getName() : 'Inconnue',
                'createdAt' => $reservation->getCreatedAt()?->format('Y-m-d H:i'),
            ];
        }

        return $this->json([
            'success' => true,
            'data' => $data,
            'count' => count($data),
        ]);
    }

    /**
     * Get list of agencies for selection
     */
    #[Route('/agencies/list', name: 'api_admin_refunds_agencies_list', methods: ['GET'])]
    public function listAgencies(Request $request): JsonResponse
    {
        $search = $request->query->get('search', '');
        $limit = (int) $request->query->get('limit', 50);

        $queryBuilder = $this->em->getRepository(Agency::class)->createQueryBuilder('a')
            ->orderBy('a.name', 'ASC')
            ->setMaxResults($limit);

        if ($search) {
            $queryBuilder->andWhere('a.name LIKE :search OR a.city LIKE :search OR a.phone LIKE :search')
                ->setParameter('search', '%' . $search . '%');
        }

        $agencies = $queryBuilder->getQuery()->getResult();

        $data = [];
        foreach ($agencies as $agency) {
            $data[] = [
                'id' => $agency->getId(),
                'name' => $agency->getName(),
                'city' => $agency->getCity(),
                'phone' => $agency->getPhone(),
            ];
        }

        return $this->json([
            'success' => true,
            'data' => $data,
            'count' => count($data),
        ]);
    }

    /**
     * Get or create wallet for an agency
     */
    private function getOrCreateWallet(Agency $agency): Wallet
    {
        $wallet = $this->walletRepository->findOneBy(['agency' => $agency]);
        if (!$wallet) {
            $wallet = new Wallet();
            $wallet->setAgency($agency);
            $wallet->setType(Wallet::TYPE_AGENCY);
            $this->em->persist($wallet);
        }
        return $wallet;
    }

    private function latePaymentDetails(RefundRequest $refundRequest): ?array
    {
        $paymentLog = $refundRequest->getPaymentLog();
        if (!$paymentLog?->isLatePaymentRefund()) {
            return null;
        }

        $paidAt = $paymentLog->getProviderPaidAt();
        $ageStart = $paidAt ?? $paymentLog->getCreatedAt();

        return [
            'providerReference' => $paymentLog->getProviderReference(),
            'amount' => (string) $paymentLog->getAmount(),
            'payerPhone' => $paymentLog->getUser()?->getPhoneNumber()
                ?? $refundRequest->getRequestedBy()?->getPhoneNumber(),
            'paidAt' => $paidAt?->format(\DateTimeInterface::ATOM),
            'reservationExpiredAt' => $paymentLog->getReservationExpiredAt()?->format(\DateTimeInterface::ATOM),
            'ageHours' => $ageStart
                ? round(max(0, (new \DateTimeImmutable())->getTimestamp() - $ageStart->getTimestamp()) / 3600, 1)
                : null,
            'refundProviderReference' => $refundRequest->getRefundProviderReference(),
            'refundProviderPaidAt' => $refundRequest->getRefundProviderPaidAt()?->format(\DateTimeInterface::ATOM),
        ];
    }

    private function refundType(RefundRequest $refundRequest): string
    {
        return $refundRequest->isLatePaymentRefund() ? 'late' : 'normal';
    }
}
