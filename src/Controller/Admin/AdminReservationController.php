<?php

namespace App\Controller\Admin;

use App\Security\AdminRoleVoter;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use App\Entity\Agency;
use App\Entity\PaymentLog;
use App\Entity\RefundRequest;
use App\Entity\Reservation;
use App\Entity\ReservationPriceSnapshot;
use App\Entity\Ticket;
use App\Entity\Trip;
use App\Entity\User;
use App\Repository\AgencyRepository;
use App\Repository\PaymentLogRepository;
use App\Repository\ReservationRepository;
use App\Repository\TicketRepository;
use App\Repository\TripRepository;
use App\Repository\UserRepository;
use App\Service\DomainStateTransitionService;
use App\Service\AdminNotificationService;
use App\Service\AuditLoggerInterface;
use App\Service\MobileMoney\MobileMoneyException;
use App\Service\MobileMoney\MobileMoneyGatewayFactory;
use App\Service\MobileMoney\PaymentProviderResolver;
use App\Service\PaymentSettlementService;
use App\Service\PricingService;
use App\Service\PricingSettingsService;
use App\Service\WalletService;
use App\Service\XafAmount;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Admin Reservation Controller for Reservation Management in Super Admin Dashboard.
 * Provides endpoints for listing, filtering, creating, and managing platform reservations.
 */
#[Route('/api/admin/reservations')]
#[IsGranted(AdminRoleVoter::MODERATION)]
class AdminReservationController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $em,
        private SerializerInterface $serializer,
        private ReservationRepository $reservationRepository,
        private PaymentLogRepository $paymentLogRepository,
        private UserRepository $userRepository,
        private AgencyRepository $agencyRepository,
        private TripRepository $tripRepository,
        private TicketRepository $ticketRepository,
        private DomainStateTransitionService $stateTransitions,
        private AdminNotificationService $adminNotificationService,
        private \App\Service\SidebarBadgeBroadcastService $badgeBroadcastService,
        private MobileMoneyGatewayFactory $mobileMoneyGatewayFactory,
        private PaymentProviderResolver $providerResolver,
        private PaymentSettlementService $paymentSettlementService,
        private AuditLoggerInterface $auditLogger,
        private PricingService $pricingService,
        private PricingSettingsService $pricingSettings,
    ) {}

    /**
     * Get all reservations with optional filtering and pagination.
     * Supports filtering by date range, status, agency, and search keyword.
     */
    #[Route('', name: 'api_admin_reservations_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        // Parse query parameters
        $page = max(1, (int) $request->query->get('page', 1));
        $limit = min(100, max(1, (int) $request->query->get('limit', 10)));
        $offset = ($page - 1) * $limit;

        $startDate = $request->query->get('start_date');
        $endDate = $request->query->get('end_date');
        $status = $request->query->get('status');
        $agencyId = $request->query->get('agency_id');
        $search = $request->query->get('search', '');
        $sortBy = $request->query->get('sort_by', 'createdAt');
        $sortOrder = $request->query->get('sort_order', 'DESC');

        // Validate sort fields
        $validSortFields = ['createdAt', 'totalAmount', 'paymentStatus'];
        if (!in_array($sortBy, $validSortFields, true)) {
            $sortBy = 'createdAt';
        }

        // Build query
        $qb = $this->reservationRepository->createQueryBuilder('r')
            ->leftJoin('r.user', 'u')
            ->leftJoin('r.trip', 't')
            ->leftJoin('t.agency', 'a')
            ->orderBy("r.{$sortBy}", $sortOrder);

        // Apply filters
        if ($startDate) {
            $startDateTime = new \DateTime($startDate);
            $qb->andWhere('r.createdAt >= :startDate')->setParameter('startDate', $startDateTime);
        }

        if ($endDate) {
            $endDateTime = new \DateTime($endDate);
            $qb->andWhere('r.createdAt <= :endDate')->setParameter('endDate', $endDateTime);
        }

        if ($status) {
            $qb->andWhere('r.paymentStatus = :status')->setParameter('status', $status);
        }

        if ($agencyId) {
            $qb->andWhere('a.id = :agencyId')->setParameter('agencyId', $agencyId);
        }

        if (!empty($search)) {
            $searchParam = '%' . $search . '%';
            $qb->andWhere('(
                r.transactionReference LIKE :search OR
                u.fullName LIKE :search OR
                u.phoneNumber LIKE :search OR
                t.departureCity LIKE :search OR
                t.arrivalCity LIKE :search OR
                a.name LIKE :search
            )')->setParameter('search', $searchParam);
        }

        // Get total count
        $countQb = clone $qb;
        $total = (int) $countQb->select('COUNT(r.id)')->getQuery()->getSingleScalarResult();

        // Get paginated results
        $qb->setFirstResult($offset)->setMaxResults($limit);
        $reservations = $qb->getQuery()->getResult();

        // Normalize reservation data
        $data = array_map([$this, 'normalizeReservationForList'], $reservations);

        return $this->json([
            'success' => true,
            'data' => $data,
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'totalPages' => (int) ceil($total / $limit),
            ],
        ]);
    }

    /**
     * Get reservation KPI statistics.
     */
    #[Route('/kpis', name: 'api_admin_reservations_kpis', methods: ['GET'])]
    public function getKpis(Request $request): JsonResponse
    {
        // Parse date range
        $startDate = $request->query->get('start_date') ? new \DateTime($request->query->get('start_date')) : new \DateTime('-30 days');
        $endDate = $request->query->get('end_date') ? new \DateTime($request->query->get('end_date')) : new \DateTime('now');

        // Total reservations
        $total = $this->reservationRepository->count([]);

        // Count by status
        $confirmed = $this->reservationRepository->count(['paymentStatus' => 'paye']);
        $completed = $this->reservationRepository->count(['paymentStatus' => 'termine']);
        $cancelled = $this->reservationRepository->count(['paymentStatus' => 'annule', 'paymentStatus' => 'Remboursé']);
        $noShow = $this->reservationRepository->count(['paymentStatus' => 'no_show']);
        $pending = $this->reservationRepository->count(['paymentStatus' => 'en_attente']);
        $failed = $this->reservationRepository->count(['paymentStatus' => 'echoue']);

        // Reservations today
        $startOfDay = new \DateTime('today');
        $endOfDay = new \DateTime('tomorrow');
        $todayCount = $this->reservationRepository->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->where('r.createdAt BETWEEN :start AND :end')
            ->setParameter('start', $startOfDay)
            ->setParameter('end', $endOfDay)
            ->getQuery()
            ->getSingleScalarResult();

        // Pending payments (not paye, not annule, not echoue)
        $pendingPayments = $this->reservationRepository->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->where('r.paymentStatus NOT IN (:statuses)')
            ->setParameter('statuses', ['paye', 'annule', 'echoue'])
            ->getQuery()
            ->getSingleScalarResult();

        // Total revenue (only paid reservations)
        $totalRevenue = $this->reservationRepository->createQueryBuilder('r')
            ->select('SUM(r.totalAmount)')
            ->where('r.paymentStatus = :status')
            ->setParameter('status', 'paye')
            ->getQuery()
            ->getSingleScalarResult();

        // New reservations this week
        $startOfWeek = new \DateTime('this week');
        $newThisWeek = $this->reservationRepository->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->where('r.createdAt >= :start')
            ->setParameter('start', $startOfWeek)
            ->getQuery()
            ->getSingleScalarResult();

        return $this->json([
            'success' => true,
            'data' => [
                'total' => $total,
                'confirmed' => $confirmed,
                'completed' => $completed,
                'cancelled' => $cancelled,
                'noShow' => $noShow,
                'pending' => $pending,
                'failed' => $failed,
                'todayVolume' => (int) $todayCount,
                'pendingPayments' => (int) $pendingPayments,
                'totalRevenue' => XafAmount::parse($totalRevenue ?? 0, 'adminReservation.totalRevenue'),
                'newThisWeek' => (int) $newThisWeek,
            ],
            'timestamp' => (new \DateTime())->format(\DateTimeInterface::ATOM),
        ]);
    }

    /**
     * Get a single reservation with full details.
     * Includes tickets, trip information, and payment logs.
     */
    #[Route('/{id}', name: 'api_admin_reservations_detail', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function detail(int $id): JsonResponse
    {
        $reservation = $this->reservationRepository->find($id);

        if (!$reservation) {
            return $this->json([
                'success' => false,
                'message' => 'Réservation introuvable',
            ], Response::HTTP_NOT_FOUND);
        }

        $data = $this->normalizeReservationDetail($reservation);

        return $this->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    /**
     * Create a new reservation manually on behalf of a client.
     */
    #[Route('', name: 'api_admin_reservations_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);

        // Validate required fields
        if (!isset($data['userId']) || !$data['userId']) {
            return $this->json(['success' => false, 'message' => 'L\'utilisateur est obligatoire.'], 400);
        }

        if (!isset($data['tripId']) || !$data['tripId']) {
            return $this->json(['success' => false, 'message' => 'Le trajet est obligatoire.'], 400);
        }

        if (!isset($data['totalAmount']) || $data['totalAmount'] <= 0) {
            return $this->json(['success' => false, 'message' => 'Le montant doit être supérieur à 0.'], 400);
        }

        if (!isset($data['paymentMethod']) || !$data['paymentMethod']) {
            return $this->json(['success' => false, 'message' => 'Le moyen de paiement est obligatoire.'], 400);
        }

        $user = $this->userRepository->find($data['userId']);
        if (!$user) {
            return $this->json(['success' => false, 'message' => 'Utilisateur introuvable.'], 404);
        }

        $trip = $this->tripRepository->find($data['tripId']);
        if (!$trip) {
            return $this->json(['success' => false, 'message' => 'Trajet introuvable.'], 404);
        }

        $seatCount = (int) ($data['seatCount'] ?? 1);
        if ($seatCount < 1 || $seatCount > PricingService::MAX_PASSENGERS) {
            return $this->json(['success' => false, 'message' => 'Le nombre de places doit être compris entre 1 et 10.'], 400);
        }

        // Check seat availability
        if ($seatCount > 0) {
            $availableSeats = $this->getAvailableSeatsForTrip($trip);
            if ($seatCount > $availableSeats) {
                return $this->json([
                    'success' => false,
                    'message' => sprintf('Seulement %d places disponibles pour ce trajet.', $availableSeats),
                ], 400);
            }
        }

        $ticketPrice = $trip->getPrice();
        if ($ticketPrice === null) {
            throw new \LogicException('Le prix XAF du trajet est absent.');
        }
        $serviceFeePerPassenger = $this->pricingSettings->getServiceFee();
        $pricing = $this->pricingService->calculate(
            $ticketPrice,
            $seatCount,
            $serviceFeePerPassenger,
            $this->pricingSettings->getGatewayRateBps(),
        );
        if (isset($data['totalAmount'])) {
            try {
                $requestedTotal = XafAmount::parse($data['totalAmount'], 'reservation.totalAmount');
            } catch (\InvalidArgumentException|\OverflowException $exception) {
                return $this->json(['success' => false, 'message' => $exception->getMessage()], 400);
            }
            if ($requestedTotal !== $pricing->totalAmount) {
                return $this->json(['success' => false, 'message' => 'Le total fourni ne correspond pas au tarif calculé côté serveur.'], 400);
            }
        }

        // Create reservation
        $reservation = new Reservation();
        $reservation->setUser($user);
        $reservation->setTrip($trip);
        $reservation->setPaymentExpiresAt((new \DateTimeImmutable())->modify('+15 minutes'));
        $reservation->setPaymentPhone($user->getPhoneNumber() ?? $data['paymentPhone'] ?? '');
        $reservation->setPaymentMethod($this->normalizePaymentMethod($data['paymentMethod']));
        $reservation->setPaymentStatus('en_attente');
        $reservation->setTransactionReference($this->generateTransactionReference());
        $reservation->setPricingSnapshot(
            ticketAmount: $pricing->ticketAmount,
            serviceFeeAmount: $pricing->serviceFeeAmount,
            gatewayFeeAmount: $pricing->gatewayFeeAmount,
            totalAmount: $pricing->totalAmount,
            gatewayRateBps: $pricing->gatewayRateBps,
        );

        $this->em->persist($reservation);
        $this->em->flush();

        $priceSnapshot = new ReservationPriceSnapshot(
            reservation: $reservation,
            trip: $trip,
            version: 1,
            reason: 'admin_booking',
            ticketAmount: $pricing->ticketAmount,
            serviceFeeAmount: $pricing->serviceFeeAmount,
            gatewayFeeAmount: $pricing->gatewayFeeAmount,
            totalPaid: $pricing->totalAmount,
            gatewayRateBps: $pricing->gatewayRateBps,
            pricingVersion: PricingService::PRICING_VERSION,
        );
        $this->em->persist($priceSnapshot);
        $reservation->assignPriceSnapshot($priceSnapshot);
        $this->em->persist($reservation);

        // Create tickets if seat count specified
        $passengerName = $data['passengerName'] ?? $user->getFullName();
        $passengerPhone = $data['passengerPhone'] ?? $user->getPhoneNumber();
        $passengerCni = $data['passengerCni'] ?? '';

        for ($i = 0; $i < $seatCount; $i++) {
            $ticket = new Ticket();
            $ticket->setReservation($reservation);
            $ticket->setPassengerName($passengerName);
            $ticket->setPassengerPhone($passengerPhone);
            $ticket->setPassengerCni($passengerCni);
            $ticket->setSeatNumber($data['seatNumbers'][$i] ?? null);
            $ticket->setTicketAmount($ticketPrice);
            $ticket->setServiceFeeAmount($serviceFeePerPassenger);
            $ticket->setQrCodeToken($this->generateQrCodeToken($reservation->getId(), $i));
            $ticket->setStatus('en_attente');

            $this->em->persist($ticket);
        }

        $this->em->flush();

        // 👈 Notifier les admins de la création d'une réservation par un admin
        $this->adminNotificationService->notifyEvent(
            'Réservation créée manuellement par un admin',
            sprintf(
                'Une réservation a été créée manuellement par un administrateur pour %s. Montant: %s FCFA. Trajet: %s → %s',
                $user->getFullName(),
                number_format($reservation->getTotalAmountXaf() ?? 0, 0, ',', ' '),
                $trip->getDepartureCity() ?? 'N/A',
                $trip->getArrivalCity() ?? 'N/A'
            ),
            'RESERVATION_CREATED',
            ['reservationId' => $reservation->getId(), 'userId' => $user->getId(), 'tripId' => $trip->getId()]
        );

        return $this->json([
            'success' => true,
            'message' => 'Réservation créée avec succès',
            'data' => $this->normalizeReservationDetail($reservation),
        ], Response::HTTP_CREATED);
    }

    /**
     * Update an existing reservation.
     */
    #[Route('/{id}', name: 'api_admin_reservations_update', methods: ['PUT', 'PATCH'])]
    public function update(int $id, Request $request): JsonResponse
    {
        $reservation = $this->reservationRepository->find($id);

        if (!$reservation) {
            return $this->json([
                'success' => false,
                'message' => 'Réservation introuvable',
            ], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return $this->json(['success' => false, 'message' => 'Payload JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }

        foreach (['paymentStatus', 'payment_status', 'reservationStatus', 'reservation_status', 'status'] as $statusField) {
            if (array_key_exists($statusField, $data)) {
                $submittedStatus = $this->normalizePaymentStatus((string) $data[$statusField]);
                $currentStatus = $this->normalizePaymentStatus($reservation->getPaymentStatus());
                if ($submittedStatus !== $currentStatus) {
                    return $this->json([
                        'success' => false,
                        'message' => 'Le statut d’une réservation ne peut être modifié que par un parcours dédié.',
                    ], Response::HTTP_CONFLICT);
                }
            }
        }

        $forbiddenFields = array_intersect(
            ['paymentMethod', 'totalAmount', 'tripId', 'existingPaymentLogId'],
            array_keys($data),
        );
        if ($forbiddenFields !== []) {
            return $this->json([
                'success' => false,
                'message' => 'Les champs financiers et le trajet ne peuvent être modifiés par cette route.',
            ], Response::HTTP_CONFLICT);
        }

        if (array_key_exists('notes', $data)) {
            return $this->json([
                'success' => false,
                'message' => 'Les notes ne sont pas prises en charge par le modèle de réservation actuel.',
            ], Response::HTTP_BAD_REQUEST);
        }

        $passengerFields = ['passengerName', 'passengerPhone', 'passengerCni'];
        $topLevelPassengerData = array_intersect_key($data, array_flip($passengerFields));
        $topLevelTicket = null;
        if ($topLevelPassengerData !== []) {
            $tickets = $reservation->getTickets();
            if ($tickets->count() !== 1) {
                return $this->json([
                    'success' => false,
                    'message' => 'Pour plusieurs passagers, fournissez les informations par billet.',
                ], Response::HTTP_BAD_REQUEST);
            }
            $topLevelTicket = $tickets->first();
        }

        $ticketUpdates = [];
        if (array_key_exists('tickets', $data)) {
            if (!is_array($data['tickets'])) {
                return $this->json(['success' => false, 'message' => 'La liste des billets est invalide.'], Response::HTTP_BAD_REQUEST);
            }
            foreach ($data['tickets'] as $ticketData) {
                if (!is_array($ticketData) || !isset($ticketData['id'])) {
                    return $this->json(['success' => false, 'message' => 'Chaque billet doit comporter un identifiant.'], Response::HTTP_BAD_REQUEST);
                }
                $ticket = null;
                foreach ($reservation->getTickets() as $reservationTicket) {
                    if ($reservationTicket->getId() === (int) $ticketData['id']) {
                        $ticket = $reservationTicket;
                        break;
                    }
                }
                if (!$ticket) {
                    return $this->json(['success' => false, 'message' => 'Billet introuvable pour cette réservation.'], Response::HTTP_BAD_REQUEST);
                }
                foreach (['status', 'ticketStatus'] as $ticketStatusField) {
                    if (
                        array_key_exists($ticketStatusField, $ticketData)
                        && $this->normalizeTicketStatus((string) $ticketData[$ticketStatusField]) !== $this->normalizeTicketStatus($ticket->getStatus())
                    ) {
                        return $this->json([
                            'success' => false,
                            'message' => 'Le statut d’un billet ne peut être modifié que par un parcours dédié.',
                        ], Response::HTTP_CONFLICT);
                    }
                }
                $ticketUpdates[] = [$ticket, array_intersect_key($ticketData, array_flip($passengerFields))];
            }
        }

        if ($topLevelTicket !== null) {
            $this->updateTicketPassengerDetails($topLevelTicket, $topLevelPassengerData);
        }
        foreach ($ticketUpdates as [$ticket, $passengerData]) {
            $this->updateTicketPassengerDetails($ticket, $passengerData);
        }

        $this->em->flush();

        // 👈 Notifier les admins de la modification d'une réservation
        $this->adminNotificationService->notifyEvent(
            'Réservation mise à jour',
            sprintf('Les informations passager de la réservation #%d ont été mises à jour.', $reservation->getId()),
            'RESERVATION_UPDATED',
            ['reservationId' => $reservation->getId()]
        );

        return $this->json([
            'success' => true,
            'message' => 'Réservation mise à jour avec succès',
            'data' => $this->normalizeReservationDetail($reservation),
        ]);
    }

    #[Route('/{id}/verify-payment', name: 'api_admin_reservations_verify_payment', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted(AdminRoleVoter::SUPER)]
    public function verifyPayment(int $id): JsonResponse
    {
        $reservation = $this->reservationRepository->find($id);
        if (!$reservation) {
            return $this->json(['success' => false, 'message' => 'Réservation introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $paymentLogs = $this->paymentLogRepository->findBy(['reservation' => $reservation], ['createdAt' => 'DESC']);
        $paymentLog = null;
        foreach ($paymentLogs as $candidate) {
            if (in_array($candidate->getStatus(), ['PENDING', 'FAILED'], true)) {
                $paymentLog = $candidate;
                break;
            }
        }

        if (!$paymentLog) {
            foreach ($paymentLogs as $candidate) {
                if (in_array($candidate->getStatus(), ['SUCCESS', 'REFUND_PENDING', 'DUPLICATE'], true)) {
                    $this->auditLogger->record(
                        'ADMIN_PAYMENT_VERIFICATION',
                        'Reservation',
                        (string) $id,
                        null,
                        ['result' => 'already_settled', 'paymentLogId' => $candidate->getId()],
                    );
                    $this->em->flush();

                    return $this->json([
                        'success' => true,
                        'data' => ['status' => $candidate->getStatus(), 'idempotent' => true],
                    ]);
                }
            }

            $this->auditLogger->record(
                'ADMIN_PAYMENT_VERIFICATION',
                'Reservation',
                (string) $id,
                null,
                ['result' => 'payment_log_not_found'],
            );
            $this->em->flush();

            return $this->json([
                'success' => false,
                'message' => 'Aucun journal de paiement vérifiable n’est lié à cette réservation.',
            ], Response::HTTP_CONFLICT);
        }

        $reference = $paymentLog->getReference();
        $operator = $paymentLog->getOperator();
        if (!$reference || !$operator || !$paymentLog->getAmount()) {
            $this->auditLogger->record(
                'ADMIN_PAYMENT_VERIFICATION',
                'PaymentLog',
                (string) $paymentLog->getId(),
                null,
                ['result' => 'payment_log_incomplete', 'reservationId' => $id],
            );
            $this->em->flush();

            return $this->json([
                'success' => false,
                'message' => 'Le journal de paiement ne contient pas les références requises pour une vérification fournisseur.',
            ], Response::HTTP_CONFLICT);
        }

        try {
            $providerStatus = $this->mobileMoneyGatewayFactory
                ->get($operator)
                ->getCollectionStatus($reference);
        } catch (MobileMoneyException) {
            $this->auditLogger->record(
                'ADMIN_PAYMENT_VERIFICATION',
                'PaymentLog',
                (string) $paymentLog->getId(),
                ['status' => $paymentLog->getStatus()],
                ['result' => 'provider_error', 'reservationId' => $id],
            );
            $this->em->flush();

            return $this->json([
                'success' => false,
                'message' => 'Le fournisseur n’a pas pu confirmer le statut. Le paiement reste à vérifier.',
            ], Response::HTTP_BAD_GATEWAY);
        }

        $checkedAt = new \DateTimeImmutable();
        $statusBefore = $paymentLog->getStatus();
        $rawResponse = json_encode([
            'source' => 'admin_provider_verification',
            'observedAt' => $checkedAt->format(\DateTimeInterface::ATOM),
            'providerResponse' => $providerStatus->rawResponse,
        ], JSON_THROW_ON_ERROR);
        $paymentAmount = $paymentLog->getAmount();
        if ($paymentAmount === null) {
            return $this->json([
                'success' => false,
                'message' => 'Le montant XAF du journal de paiement est absent.',
            ], Response::HTTP_CONFLICT);
        }

        try {
            $settlement = $this->paymentSettlementService->process(
                $paymentLog,
                $providerStatus->status,
                $providerStatus->providerReference,
                $paymentAmount,
                $this->reportedPaidAt($providerStatus) ?? $checkedAt,
                $rawResponse,
            );
        } catch (\RuntimeException) {
            $this->auditLogger->record(
                'ADMIN_PAYMENT_VERIFICATION',
                'PaymentLog',
                (string) $paymentLog->getId(),
                ['status' => $statusBefore],
                ['result' => 'settlement_error', 'providerStatus' => $providerStatus->status, 'reservationId' => $id],
            );
            $this->em->flush();

            return $this->json([
                'success' => false,
                'message' => 'Le résultat fournisseur n’a pas pu être enregistré. Le paiement nécessite une vérification.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->auditLogger->record(
            'ADMIN_PAYMENT_VERIFICATION',
            'PaymentLog',
            (string) $paymentLog->getId(),
            ['status' => $statusBefore],
            [
                'result' => $settlement['status'],
                'providerStatus' => $providerStatus->status,
                'reservationId' => $id,
                'checkedAt' => $checkedAt->format(\DateTimeInterface::ATOM),
            ],
        );
        $this->em->flush();

        return $this->json([
            'success' => true,
            'data' => ['status' => $settlement['status'], 'idempotent' => $settlement['idempotent'] ?? false],
        ]);
    }

    /**
     * Cancel a reservation and queue a refund when it was paid.
     */
    #[Route('/{id}/cancel', name: 'api_admin_reservations_cancel', methods: ['PUT', 'PATCH'])]
    public function cancel(int $id, Request $request): JsonResponse
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();

        try {
            $reservation = $this->reservationRepository->find($id, LockMode::PESSIMISTIC_WRITE);

            if (!$reservation) {
                $connection->rollBack();
                return $this->json([
                    'success' => false,
                    'message' => 'Réservation introuvable',
                ], Response::HTTP_NOT_FOUND);
            }

            $data = json_decode($request->getContent(), true);
            if (!is_array($data)) {
                $connection->rollBack();
                return $this->json(['success' => false, 'message' => 'Payload JSON invalide.'], Response::HTTP_BAD_REQUEST);
            }
            $reasonValue = $data['reason'] ?? '';
            if (!is_string($reasonValue)) {
                $connection->rollBack();
                return $this->json(['success' => false, 'message' => 'La raison doit être une chaîne de caractères.'], Response::HTTP_BAD_REQUEST);
            }
            $reason = trim($reasonValue) ?: 'Annulation administrative';
            $admin = $this->getUser();
            if (!$admin instanceof User) {
                $connection->rollBack();
                return $this->json(['success' => false, 'message' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
            }

            // Check if cancellation is allowed
            if (!$this->canCancel($reservation)) {
                $connection->rollBack();
                return $this->json([
                    'success' => false,
                    'message' => 'Impossible d\'annuler cette réservation (déjà terminée ou annulée)',
                ], Response::HTTP_CONFLICT);
            }

            $wasPaid = $reservation->getPaymentStatus() === 'paye';
            $tickets = $reservation->getTickets();
            foreach ($tickets as $ticket) {
                if (in_array($ticket->getStatus(), ['embarque', 'no_show'], true)) {
                    $connection->rollBack();
                    return $this->json([
                        'success' => false,
                        'message' => 'Une réservation avec un billet embarqué ou clôturé comme no-show ne peut pas être annulée.',
                    ], Response::HTTP_CONFLICT);
                }
            }
            $trip = $reservation->getTrip();
            $lockedTrip = $trip ? $this->tripRepository->find($trip->getId(), LockMode::PESSIMISTIC_WRITE) : null;
            if (!$trip || !$lockedTrip) {
                $connection->rollBack();
                return $this->json([
                    'success' => false,
                    'message' => 'Le trajet lié à cette réservation est introuvable.',
                ], Response::HTTP_CONFLICT);
            }
            if ($wasPaid && !$lockedTrip->getAgency()) {
                $connection->rollBack();
                return $this->json([
                    'success' => false,
                    'message' => 'Impossible de créer une demande de remboursement sans agence liée à la réservation.',
                ], Response::HTTP_CONFLICT);
            }

            $this->stateTransitions->transitionReservationPayment($reservation, 'annule');

            $pendingSeatCount = 0;
            foreach ($tickets as $ticket) {
                if ($ticket->getStatus() === 'en_attente') {
                    ++$pendingSeatCount;
                }
                $this->stateTransitions->transitionTicket($ticket, 'annule');
                $ticket->setQrCodeToken(null);
                $this->em->persist($ticket);
            }

            if ($lockedTrip) {
                $lockedTrip->setSeatsReserved(max(0, $lockedTrip->getSeatsReserved() - $pendingSeatCount));
                $this->em->persist($lockedTrip);
            }

            if ($wasPaid) {
                $ticketAmount = $reservation->getTicketAmount();
                if ($ticketAmount === null) {
                    throw new \RuntimeException('Le snapshot ticket_amount est requis pour créer ce remboursement.');
                }
                $refundAmount = $ticketAmount . '.00';
                $paymentLog = (new PaymentLog())
                    ->setReservation($reservation)
                    ->setAmount($refundAmount)
                    ->setOperator($this->providerResolver->tryResolve($reservation->getPaymentMethod())?->value ?? 'N/A')
                    ->setReference(\App\Service\MobileMoney\Uuid4Generator::generate())
                    ->setStatus('REFUND_PENDING')
                    ->setRawResponse(json_encode([
                        'type' => 'refund_request',
                        'reason' => $reason,
                        'requested_at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                        'requested_by_user_id' => $admin->getId(),
                        'original_transaction_reference' => $reservation->getTransactionReference(),
                    ], JSON_THROW_ON_ERROR));
                $refundRequest = (new RefundRequest())
                    ->setAgency($trip?->getAgency())
                    ->setReservation($reservation)
                    ->setPaymentLog($paymentLog)
                    ->setRequestedBy($admin)
                    ->setRequestedAmount($refundAmount)
                    ->setReason($reason);
                $this->em->persist($paymentLog);
                $this->em->persist($refundRequest);
            }

            $this->em->persist($reservation);
            $this->em->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $e;
        }

        $this->adminNotificationService->notifyEvent(
            'Réservation annulée',
            sprintf('La réservation #%d a été annulée par un administrateur', $reservation->getId()),
            'RESERVATION_CANCELLED',
            ['reservationId' => $reservation->getId(), 'reason' => $reason]
        );

        return $this->json([
            'success' => true,
            'message' => 'Réservation annulée avec succès',
            'data' => $this->normalizeReservationDetail($reservation),
        ]);
    }

    /**
     * Get available trips for an agency (for SearchSelect).
     */
    #[Route('/trips', name: 'api_admin_reservations_trips', methods: ['GET'])]
    public function getTrips(Request $request): JsonResponse
    {
        $agencyId = $request->query->get('agency_id');
        $search = $request->query->get('search', '');
        $limit = min(50, max(1, (int) $request->query->get('limit', 20)));

        $qb = $this->tripRepository->createQueryBuilder('t')
            ->leftJoin('t.agency', 'a')
            ->leftJoin('t.bus', 'b')
            ->where('t.departureTime >= :now')
            ->setParameter('now', new \DateTime())
            ->orderBy('t.departureTime', 'ASC')
            ->setMaxResults($limit);

        if ($agencyId) {
            $qb->andWhere('a.id = :agencyId')->setParameter('agencyId', $agencyId);
        }

        if (!empty($search)) {
            $searchParam = '%' . $search . '%';
            $qb->andWhere('(
                t.departureCity LIKE :search OR
                t.arrivalCity LIKE :search OR
                CONCAT(t.departureCity, " -> ", t.arrivalCity) LIKE :search
            )')->setParameter('search', $searchParam);
        }

        $trips = $qb->getQuery()->getResult();

        $data = array_map([$this, 'normalizeTripForSelect'], $trips);

        return $this->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    /**
     * Get users for search (for SearchSelect).
     */
    #[Route('/users', name: 'api_admin_reservations_users', methods: ['GET'])]
    public function getUsers(Request $request): JsonResponse
    {
        $search = $request->query->get('search', '');
        $limit = min(50, max(1, (int) $request->query->get('limit', 20)));

        $qb = $this->userRepository->createQueryBuilder('u')
            ->leftJoin('u.admin', 'a')
            ->leftJoin('u.agent', 'ag')
            // 👈 CORRECTIF : `u.roles LIKE '%ROLE_USER%'` ne filtrait rien, car la
            // colonne `roles` persistée vaut toujours ["ROLE_USER"] pour tout le
            // monde (les rôles ROLE_ADMIN/ROLE_AGENT sont dérivés à la volée dans
            // User::getRoles(), jamais stockés). On exclut donc explicitement les
            // comptes qui ont un Admin ou un Agent associé, pour ne garder que les
            // vrais clients dans ce sélecteur de réservation.
            ->andWhere('a.id IS NULL AND ag.id IS NULL')
            ->orderBy('u.fullName', 'ASC')
            ->setMaxResults($limit);

        if (!empty($search)) {
            $searchParam = '%' . $search . '%';
            $qb->andWhere('(
                u.fullName LIKE :search OR
                u.phoneNumber LIKE :search OR
                u.email LIKE :search
            )')->setParameter('search', $searchParam);
        }

        $users = $qb->getQuery()->getResult();

        $data = array_map([$this, 'normalizeUserForSelect'], $users);

        return $this->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    /**
     * Get unlinked payment logs for a user (for payment linking).
     */
    #[Route('/users/{userId}/unlinked-payments', name: 'api_admin_reservations_user_unlinked_payments', methods: ['GET'])]
    public function getUnlinkedPayments(int $userId): JsonResponse
    {
        $user = $this->userRepository->find($userId);

        if (!$user) {
            return $this->json([
                'success' => false,
                'message' => 'Utilisateur introuvable',
            ], Response::HTTP_NOT_FOUND);
        }

        $payments = $this->paymentLogRepository->createQueryBuilder('pl')
            ->where('pl.reservation IS NULL')
            ->andWhere('pl.status = :status')
            ->andWhere('pl.user = :userId')
            ->setParameter('status', 'SUCCESS')
            ->setParameter('userId', $userId)
            ->orderBy('pl.createdAt', 'DESC')
            ->getQuery()
            ->getResult();

        $data = array_map([$this, 'normalizePaymentLogForSelect'], $payments);

        return $this->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    /**
     * Get trip details by ID for form autofill.
     */
    #[Route('/trips/{id}', name: 'api_admin_reservations_trip_detail', methods: ['GET'])]
    public function getTripDetail(int $id): JsonResponse
    {
        $trip = $this->tripRepository->find($id);

        if (!$trip) {
            return $this->json([
                'success' => false,
                'message' => 'Trajet introuvable',
            ], Response::HTTP_NOT_FOUND);
        }

        $data = $this->normalizeTripDetail($trip);

        return $this->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    // ========================================================================
    // PRIVATE HELPER METHODS
    // ========================================================================

    /**
     * Normalize reservation for list response.
     */
    private function normalizeReservationForList(Reservation $reservation): array
    {
        $trip = $reservation->getTrip();
        $user = $reservation->getUser();
        $agency = $trip ? $trip->getAgency() : null;

        $route = 'Inconnue';
        if ($trip) {
            $departureCity = $trip->getDepartureCity() ?? 'N/A';
            $arrivalCity = $trip->getArrivalCity() ?? 'N/A';
            $route = $departureCity !== 'N/A' && $arrivalCity !== 'N/A'
                ? $departureCity . ' → ' . $arrivalCity
                : 'Inconnue';
        }

        $departureTime = 'N/A';
        if ($trip && $trip->getDepartureTime()) {
            $departureTime = $trip->getDepartureTime()->format('H:i');
        }

        return [
            'id' => $reservation->getId(),
            'reference' => $reservation->getTransactionReference() ?? 'N/A',
            'user' => $user ? [
                'id' => $user->getId(),
                'fullName' => $user->getFullName(),
                'phoneNumber' => $user->getPhoneNumber(),
            ] : null,
            'trip' => $trip ? [
                'id' => $trip->getId(),
                'route' => $route,
                'date' => $trip->getDepartureTime() ? $trip->getDepartureTime()->format('Y-m-d') : null,
                'departure' => $departureTime,
            ] : null,
            'agency' => $agency ? [
                'id' => $agency->getId(),
                'name' => $agency->getName(),
            ] : null,
            'totalAmount' => $reservation->getTotalAmountXaf(),
            'seats' => $reservation->getTickets()->count(),
            // Points d'embarquement / débarquement choisis par le client à la
            // réservation (Reservation::boardingPoint / deboardingPoint).
            'boardingPoint' => $reservation->getBoardingPoint(),
            'deboardingPoint' => $reservation->getDeboardingPoint(),
            'paymentMethod' => $this->formatPaymentMethod($reservation->getPaymentMethod()),
            'paymentStatus' => $this->normalizePaymentStatus($reservation->getPaymentStatus()),
            'status' => $this->normalizeReservationStatus($reservation->getPaymentStatus()),
            'createdAt' => $reservation->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            'ticketsCount' => $reservation->getTickets()->count(),
        ];
    }

    /**
     * Normalize reservation detail with full information.
     */
    private function normalizeReservationDetail(Reservation $reservation): array
    {
        $trip = $reservation->getTrip();
        $user = $reservation->getUser();
        $agency = $trip ? $trip->getAgency() : null;

        // Route
        $route = 'Inconnue';
        $departureTime = 'N/A';
        $departureDate = 'N/A';
        if ($trip) {
            $departureCity = $trip->getDepartureCity() ?? 'N/A';
            $arrivalCity = $trip->getArrivalCity() ?? 'N/A';
            $route = $departureCity !== 'N/A' && $arrivalCity !== 'N/A'
                ? $departureCity . ' → ' . $arrivalCity
                : 'Inconnue';

            if ($trip->getDepartureTime()) {
                $departureTime = $trip->getDepartureTime()->format('H:i');
                $departureDate = $trip->getDepartureTime()->format('Y-m-d');
            }
        }

        // Tickets
        $tickets = [];
        foreach ($reservation->getTickets() as $ticket) {
            $tickets[] = [
                'id' => $ticket->getId(),
                'passengerName' => $ticket->getPassengerName(),
                'passengerPhone' => $ticket->getPassengerPhone(),
                'passengerCni' => $ticket->getPassengerCni(),
                'seatNumber' => $ticket->getSeatNumber(),
                'qrCodeToken' => $ticket->getQrCodeToken(),
                'status' => $this->normalizeTicketStatus($ticket->getStatus()),
            ];
        }

        // Payment logs
        $paymentLogs = $this->paymentLogRepository->findBy(['reservation' => $reservation]);
        $paymentLogsData = array_map([$this, 'normalizePaymentLog'], $paymentLogs);

        return [
            'id' => $reservation->getId(),
            'reference' => $reservation->getTransactionReference() ?? 'N/A',
            'user' => $user ? [
                'id' => $user->getId(),
                'fullName' => $user->getFullName(),
                'phoneNumber' => $user->getPhoneNumber(),
                'email' => $user->getEmail(),
                'createdAt' => $user->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            ] : null,
            'trip' => $trip ? [
                'id' => $trip->getId(),
                'route' => $route,
                'date' => $departureDate,
                'departure' => $departureTime,
                'bus' => $trip->getBus() ? [
                    'id' => $trip->getBus()->getId(),
                    'licensePlate' => $trip->getBus()->getRegistrationNumber(),
                    'capacity' => $trip->getBus()->getCapacity(),
                ] : null,
            ] : null,
            'agency' => $agency ? [
                'id' => $agency->getId(),
                'name' => $agency->getName(),
                'phone' => $agency->getPhone(),
                'email' => $agency->getEmail(),
            ] : null,
            'totalAmount' => $reservation->getTotalAmountXaf(),
            'paymentPhone' => $reservation->getPaymentPhone(),
            // Points d'embarquement / débarquement choisis par le client à la
            // réservation (Reservation::boardingPoint / deboardingPoint).
            'boardingPoint' => $reservation->getBoardingPoint(),
            'deboardingPoint' => $reservation->getDeboardingPoint(),
            'paymentMethod' => $this->formatPaymentMethod($reservation->getPaymentMethod()),
            'paymentStatus' => $this->normalizePaymentStatus($reservation->getPaymentStatus()),
            'status' => $this->normalizeReservationStatus($reservation->getPaymentStatus()),
            'createdAt' => $reservation->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            'tickets' => $tickets,
            'paymentLogs' => $paymentLogsData,
            'ticketsCount' => count($tickets),
        ];
    }

    /**
     * Normalize trip for search select.
     */
    private function normalizeTripForSelect(Trip $trip): array
    {
        $departureCity = $trip->getDepartureCity() ?? 'N/A';
        $arrivalCity = $trip->getArrivalCity() ?? 'N/A';
        $route = $departureCity !== 'N/A' && $arrivalCity !== 'N/A'
            ? $departureCity . ' → ' . $arrivalCity
            : 'Inconnue';

        $departureTime = $trip->getDepartureTime() ? $trip->getDepartureTime()->format('Y-m-d H:i') : 'N/A';
        $agency = $trip->getAgency();

        return [
            'id' => $trip->getId(),
            'label' => $route,
            'sublabel' => $departureTime . ' · ' . ($agency ? $agency->getName() : 'N/A'),
            'departureTime' => $departureTime,
            'agencyId' => $agency ? $agency->getId() : null,
            'agencyName' => $agency ? $agency->getName() : null,
        ];
    }

    /**
     * Normalize user for search select.
     */
    private function normalizeUserForSelect(User $user): array
    {
        return [
            'id' => $user->getId(),
            'label' => $user->getFullName(),
            'sublabel' => $user->getPhoneNumber() . ($user->getEmail() ? ' · ' . $user->getEmail() : ''),
            'phoneNumber' => $user->getPhoneNumber(),
            'email' => $user->getEmail(),
        ];
    }

    /**
     * Normalize payment log for select.
     */
    private function normalizePaymentLogForSelect(PaymentLog $paymentLog): array
    {
        return [
            'id' => $paymentLog->getId(),
            'label' => 'Paiement #' . $paymentLog->getId() . ' - ' . $paymentLog->getAmount() . ' FCFA',
            'sublabel' => $paymentLog->getOperator() . ' · ' . $paymentLog->getReference() . ' · ' . $paymentLog->getCreatedAt()?->format('Y-m-d H:i'),
            'amount' => $paymentLog->getAmount(),
            'operator' => $paymentLog->getOperator(),
            'reference' => $paymentLog->getReference(),
            'createdAt' => $paymentLog->getCreatedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }

    /**
     * Normalize payment log for detail.
     */
    private function normalizePaymentLog(PaymentLog $paymentLog): array
    {
        return [
            'id' => $paymentLog->getId(),
            'operator' => $paymentLog->getOperator(),
            'reference' => $paymentLog->getReference(),
            'amount' => $paymentLog->getAmount(),
            'status' => $this->normalizeTransactionStatus($paymentLog->getStatus()),
            'createdAt' => $paymentLog->getCreatedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }

    private function updateTicketPassengerDetails(Ticket $ticket, array $data): void
    {
        if (isset($data['passengerName'])) {
            $ticket->setPassengerName((string) $data['passengerName']);
        }
        if (isset($data['passengerPhone'])) {
            $ticket->setPassengerPhone((string) $data['passengerPhone']);
        }
        if (isset($data['passengerCni'])) {
            $ticket->setPassengerCni((string) $data['passengerCni']);
        }
        $this->em->persist($ticket);
    }

    /**
     * Check if reservation can be cancelled.
     */
    private function canCancel(Reservation $reservation): bool
    {
        $status = strtolower($reservation->getPaymentStatus() ?? '');

        // Cannot cancel if already cancelled, completed, or failed
        // Note: 'annule' and 'rembourse' are both terminal states that prevent re-cancellation
        $cannotCancelStatuses = ['annule', 'annulée', 'rembourse', 'remboursée', 'termine', 'completee', 'completée', 'echoue', 'failed', 'no_show'];

        return !in_array($status, $cannotCancelStatuses, true);
    }

    /**
     * Get available seats for a trip.
     */
    private function getAvailableSeatsForTrip(Trip $trip): int
    {
        $bus = $trip->getBus();
        if (!$bus) {
            return 0;
        }

        $totalSeats = $bus->getCapacity();
        $bookedSeats = $this->ticketRepository->countPendingForTrip($trip);

        return max(0, $totalSeats - $bookedSeats);
    }

    /**
     * Generate transaction reference.
     */
    private function generateTransactionReference(): string
    {
        return 'TKT-' . strtoupper(uniqid());
    }

    /**
     * Generate QR code token.
     */
    private function generateQrCodeToken(int $reservationId, int $index): string
    {
        return 'QR-' . $reservationId . '-' . $index . '-' . strtoupper(uniqid());
    }

    /**
     * Normalize reservation status.
     */
    private function normalizeReservationStatus(?string $status): string
    {
        if (!$status) return 'PENDING';

        $statusMap = [
            'en_attente' => 'PENDING',
            'confirmed' => 'CONFIRMED',
            'confirmee' => 'CONFIRMED',
            'paye' => 'CONFIRMED',
            'payée' => 'CONFIRMED',
            'completee' => 'COMPLETED',
            'completée' => 'COMPLETED',
            'termine' => 'COMPLETED',
            'terminée' => 'COMPLETED',
            'cancelled' => 'CANCELLED',
            'annulee' => 'CANCELLED',
            'annulée' => 'CANCELLED',
            'no_show' => 'NO_SHOW',
            'echoue' => 'FAILED',
            'échouée' => 'FAILED',
            'remboursee' => 'REFUNDED',
            'remboursée' => 'REFUNDED',
        ];

        return $statusMap[strtolower($status)] ?? strtoupper($status);
    }

    /**
     * Normalize payment status.
     */
    private function normalizePaymentStatus(?string $status): string
    {
        if (!$status) return 'PENDING';

        $statusMap = [
            'en_attente' => 'PENDING',
            'pending' => 'PENDING',
            'paye' => 'PAID',
            'payée' => 'PAID',
            'success' => 'PAID',
            'réussi' => 'PAID',
            'reussi' => 'PAID',
            'annule' => 'CANCELLED',
            'annulée' => 'CANCELLED',
            'echoue' => 'FAILED',
            'échouée' => 'FAILED',
            'remboursee' => 'REFUNDED',
            'remboursée' => 'REFUNDED',
        ];

        return $statusMap[strtolower($status)] ?? strtoupper($status);
    }

    private function reportedPaidAt(\App\Service\MobileMoney\MobileMoneyStatus $status): ?\DateTimeImmutable
    {
        $payload = json_decode($status->rawResponse ?? '{}', true);
        if (!is_array($payload)) {
            return null;
        }

        foreach (['paidAt', 'paid_at', 'transactionDate', 'transaction_date', 'financialTransactionDate'] as $key) {
            if (isset($payload[$key]) && is_string($payload[$key])) {
                try {
                    return new \DateTimeImmutable($payload[$key]);
                } catch (\Exception) {
                    return null;
                }
            }
        }

        return null;
    }

    /**
     * Normalize transaction status.
     */
    private function normalizeTransactionStatus(?string $status): string
    {
        if (!$status) return 'PENDING';

        $statusMap = [
            'en_attente' => 'PENDING',
            'pending' => 'PENDING',
            'success' => 'SUCCESS',
            'succes' => 'SUCCESS',
            'réussi' => 'SUCCESS',
            'reussi' => 'SUCCESS',
            'failed' => 'FAILED',
            'échoué' => 'FAILED',
            'echoue' => 'FAILED',
            'refunded' => 'REFUNDED',
            'remboursé' => 'REFUNDED',
            'remboursee' => 'REFUNDED',
        ];

        return $statusMap[strtolower($status)] ?? strtoupper($status);
    }

    /**
     * Normalize ticket status.
     */
    private function normalizeTicketStatus(?string $status): string
    {
        if (!$status) return 'PENDING';

        $statusMap = [
            'en_attente' => 'PENDING',
            'embarque' => 'BOARDED',
            'embarqué' => 'BOARDED',
            'annule' => 'CANCELLED',
            'annulé' => 'CANCELLED',
            'annulée' => 'CANCELLED',
        ];

        return $statusMap[strtolower($status)] ?? strtoupper($status);
    }

    /**
     * Format payment method for display.
     */
    private function formatPaymentMethod(?string $method): string
    {
        if (!$method) return 'N/A';

        $provider = $this->providerResolver->tryResolve($method);
        if ($provider !== null) {
            return $provider->label();
        }

        $methodMap = [
            'WAVE' => 'Wave',
            'ORANGE_MONEY' => 'Orange Money',
            'CARTE_BANCAIRE' => 'Carte bancaire',
            'ESPECES' => 'Espèces',
        ];

        return $methodMap[$method] ?? $method;
    }

    /**
     * Normalize payment method from frontend to backend format.
     */
    private function normalizePaymentMethod(string $method): string
    {
        $provider = $this->providerResolver->tryResolve($method);
        if ($provider !== null) {
            return $provider->value;
        }

        $methodMap = [
            'Wave' => 'WAVE',
            'Orange Money' => 'ORANGE_MONEY',
            'MTN Mobile Money' => 'MTN_MOMO_COG',
            'Airtel Money' => 'AIRTEL_COG',
            'Carte bancaire' => 'CARTE_BANCAIRE',
            'Espèces' => 'ESPECES',
        ];

        return $methodMap[$method] ?? strtoupper(str_replace(' ', '_', $method));
    }

    /**
     * Normalize trip detail for form autofill.
     */
    private function normalizeTripDetail(Trip $trip): array
    {
        $agency = $trip->getAgency();
        $bus = $trip->getBus();
        $departureCity = $trip->getDepartureCity() ?? 'N/A';
        $arrivalCity = $trip->getArrivalCity() ?? 'N/A';
        $route = $departureCity !== 'N/A' && $arrivalCity !== 'N/A'
            ? $departureCity . ' → ' . $arrivalCity
            : 'Inconnue';

        $departureTime = null;
        $departureDate = null;
        if ($trip->getDepartureTime()) {
            $departureTime = $trip->getDepartureTime()->format('H:i');
            $departureDate = $trip->getDepartureTime()->format('Y-m-d');
        }

        return [
            'id' => $trip->getId(),
            'route' => $route,
            'departureCity' => $departureCity,
            'arrivalCity' => $arrivalCity,
            'departureTime' => $departureTime,
            'departureDate' => $departureDate,
            'agency' => $agency ? [
                'id' => $agency->getId(),
                'name' => $agency->getName(),
            ] : null,
            'bus' => $bus ? [
                'id' => $bus->getId(),
                'licensePlate' => $bus->getRegistrationNumber(),
                'capacity' => $bus->getCapacity(),
            ] : null,
            'price' => $trip->getPrice(),
        ];
    }
}
