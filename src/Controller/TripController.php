<?php

namespace App\Controller;

use App\Entity\Trip;
use App\Entity\Agency;
use App\Entity\User;
use App\Entity\Notification;
use App\Entity\Reservation;
use App\Repository\AgentRepository;
use App\Repository\AgencyPointRepository;
use App\Repository\BusRepository;
use App\Repository\TripRepository;
use App\Service\DomainStateTransitionService;
use App\Service\AdminNotificationService;
use App\Service\NotificationBroadcastService;
use App\Service\StatusMapperService;
use App\Service\TripCancellationService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\Types\Types;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use App\Security\AgencyAccessVoter;

class TripController extends AbstractController
{
    public function __construct(
        private TripRepository $tripRepository,
        private AgentRepository $agentRepository,
        private BusRepository $busRepository,
        private AgencyPointRepository $agencyPointRepository,
        private EntityManagerInterface $em,
        private NotificationBroadcastService $notificationBroadcaster,
        private AdminNotificationService $adminNotificationService,
        private StatusMapperService $statusMapperService,
        private DomainStateTransitionService $stateTransitions,
        private TripCancellationService $tripCancellationService,
    ) {}

    #[IsGranted(AgencyAccessVoter::TRIP_READ)]
    public function index(Request $request, AgentRepository $agentRepository): JsonResponse
    {
        $departureCity = $request->query->get('departure_city') ?? null;
        $arrivalCity = $request->query->get('arrival_city') ?? null;
        $departureDate = $request->query->get('departure_date') ?? null;
        $category = $request->query->get('category') ?? null;
        $maxPrice = $request->query->get('max_price') ?? null;
        $status = $request->query->get('status') ?? null;
        $search = trim((string)($request->query->get('search') ?? ''));
        $page = max(1, (int)$request->query->get('page', 1));
        $limit = max(1, (int)$request->query->get('limit', 10));

        // checher if the user is an agent
        $agency = $this->getAuthenticatedAgency();

        $user = $this->getUser();


        $qb = $this->tripRepository->createQueryBuilder('t')
            ->leftJoin('t.departurePoint', 'dp')
            ->leftJoin('t.arrivalPoint', 'ap')
            ->join('t.agency', 'a')
            ->join('t.bus', 'b')
            ->orderBy('t.departureTime', 'ASC');

        if ($agency) {
            $qb->andWhere('t.agency = :agency')
                ->setParameter('agency', $agency);
        }

        if ($user instanceof User) {
            if(!isset($departureDate) || $departureDate === null) {
                if (!in_array('ROLE_PARTNER', $user->getRoles())) {
                    $qb->andWhere('t.departureTime >= :now')
                        ->setParameter('now', new \DateTime());
                    $qb->andWhere('t.departureTimeOfDay >= :now')
                        ->setParameter('now', new \DateTime());
                }
            }
        }



        if ($departureCity) {
            $qb->andWhere(
                'LOWER(t.departureCity) LIKE :departureCity OR LOWER(dp.city) LIKE :departureCity'
            )
                ->setParameter('departureCity', '%' . mb_strtolower($departureCity) . '%');
        }

        if ($arrivalCity) {
            $qb->andWhere(
                'LOWER(t.arrivalCity) LIKE :arrivalCity OR LOWER(ap.city) LIKE :arrivalCity'
            )
                ->setParameter('arrivalCity', '%' . mb_strtolower($arrivalCity) . '%');
        }

        if ($search !== '') {
            $qb->andWhere(
                'LOWER(t.departureCity) LIKE :search '
                . 'OR LOWER(t.arrivalCity) LIKE :search '
                . 'OR LOWER(dp.city) LIKE :search '
                . 'OR LOWER(ap.city) LIKE :search '
                . 'OR LOWER(COALESCE(t.busNumber, b.registrationNumber)) LIKE :search'
            )
                ->setParameter('search', '%' . mb_strtolower($search) . '%');
        }

        if ($status) {
            $allowedStatuses = ['planifie', 'embarquement', 'en_route', 'termine', 'annule'];
            $normalizedStatus = strtolower(trim((string)$status));

            if ($normalizedStatus === 'scheduled') {
                $normalizedStatus = 'planifie';
            } elseif ($normalizedStatus === 'active') {
                $normalizedStatus = 'en_route';
            } elseif ($normalizedStatus === 'completed') {
                $normalizedStatus = 'termine';
            }

            if (in_array($normalizedStatus, $allowedStatuses, true)) {
                $qb->andWhere('t.status = :status')
                    ->setParameter('status', $normalizedStatus);
            }
        }

        if ($departureDate) {
            try {
                $dateFrom = new \DateTime($departureDate);
                $dateTo = (clone $dateFrom)->modify('+1 day');
                // return $this->json([$dateFrom, $dateTo], Response::HTTP_BAD_REQUEST);
                $qb->andWhere('t.departureTime >= :dateFrom')
                    ->andWhere('t.departureTime < :dateTo')
                    ->setParameter('dateFrom', $dateFrom, Types::DATE_MUTABLE)
                    ->setParameter('dateTo', $dateTo, Types::DATE_MUTABLE);
            } catch (\Exception $exception) {
                return $this->json(['message' => 'Date de départ invalide.'], Response::HTTP_BAD_REQUEST);
            }
        }

        if ($category) {
            $qb->andWhere('LOWER(b.name) LIKE :category')
                ->setParameter('category', '%' . mb_strtolower($category) . '%');
        }

        if ($maxPrice !== null && is_numeric($maxPrice)) {
            $qb->andWhere('t.price <= :maxPrice')
                ->setParameter('maxPrice', $maxPrice);
        }

        $countQb = clone $qb;
        $count = (int)$countQb->select('COUNT(t.id)')->getQuery()->getSingleScalarResult();

        $trips = $qb->setFirstResult(($page - 1) * $limit)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        $data = array_map([$this, 'normalizeTrip'], $trips);

        return $this->json([
            'data' => $data,
            'total' => $count,
            'page' => $page,
            'pageSize' => $limit,
        ]);
    }

    #[IsGranted(AgencyAccessVoter::TRIP_READ)]
    public function uncoming(Request $request): JsonResponse
    {
        $now = new \DateTime();

        $qb = $this->tripRepository->createQueryBuilder('t')
            ->leftJoin('t.agency', 'a')
            ->addSelect('a')
            ->leftJoin('t.bus', 'b')
            ->addSelect('b')
            ->where('t.status IN (:statuses)')
            ->setParameter('statuses', ['planifie', 'embarquement'])
            ->andWhere('t.departureTime >= :now')
            ->setParameter('now', $now)
            ->orderBy('t.departureTime', 'ASC');

        $trips = $qb->getQuery()->getResult();

        return $this->json(array_map([$this, 'normalizeTrip'], $trips));
    }

    #[IsGranted(AgencyAccessVoter::TRIP_READ)]
    public function detail(int $id): JsonResponse
    {
        $trip = $this->tripRepository->find($id);
        if (!$trip) {
            return $this->json(['message' => 'Trajet introuvable.'], JsonResponse::HTTP_NOT_FOUND);
        }

        return $this->json($this->normalizeTrip($trip));
    }

    #[IsGranted(AgencyAccessVoter::AGENCY_ADMIN)]
    public function create(Request $request): JsonResponse
    {
        $agency = $this->getAuthenticatedAgency();
        if (!$agency) {
            return $this->json(['message' => 'Agence introuvable pour l\'utilisateur connecté.'], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $bus = $this->busRepository->find($data['busId'] ?? null);
        $departureCity = trim($data['departureCity'] ?? '');
        $arrivalCity = trim($data['arrivalCity'] ?? '');
        $boardingPointIds = array_filter(array_map('intval', (array)($data['boardingPointIds'] ?? [])));
        $deboardingPointIds = array_filter(array_map('intval', (array)($data['deboardingPointIds'] ?? [])));

        if (!$bus || $bus->getAgency()?->getId() !== $agency->getId()) {
            return $this->json(['message' => 'Bus invalide ou non autorisé.'], Response::HTTP_BAD_REQUEST);
        }
        if (!in_array($bus->getStatus(), ['disponible'], true)) {
            return $this->json(['message' => 'Ce bus n’est pas disponible pour planifier un voyage.'], Response::HTTP_CONFLICT);
        }
        if (!$departureCity) {
            return $this->json(['message' => 'Ville de départ invalide ou manquante.'], Response::HTTP_BAD_REQUEST);
        }
        if (!$arrivalCity) {
            return $this->json(['message' => 'Ville d\'arrivée invalide ou manquante.'], Response::HTTP_BAD_REQUEST);
        }
        if (empty($boardingPointIds)) {
            return $this->json(['message' => 'Au moins un point d\'embarquement est requis.'], Response::HTTP_BAD_REQUEST);
        }
        if (empty($deboardingPointIds)) {
            return $this->json(['message' => 'Au moins un point de débarquement est requis.'], Response::HTTP_BAD_REQUEST);
        }

        $boardingPoints = $this->resolveAgencyPoints($boardingPointIds, $agency);
        $deboardingPoints = $this->resolveAgencyPoints($deboardingPointIds, $agency);

        if (count($boardingPoints) !== count(array_unique($boardingPointIds))) {
            return $this->json(['message' => 'Certains points d\'embarquement sont invalides ou non autorisés.'], Response::HTTP_BAD_REQUEST);
        }
        if (count($deboardingPoints) !== count(array_unique($deboardingPointIds))) {
            return $this->json(['message' => 'Certains points de débarquement sont invalides ou non autorisés.'], Response::HTTP_BAD_REQUEST);
        }

        // Support new separated fields: tripDate (Y-m-d), departureTimeOfDay (H:i), arrivalTimeOfDay (H:i)
        $tripDate = null;
        $departureTime = null;
        $estimatedArrivalTime = null;
        $departureTimeOfDay = null;
        $arrivalTimeOfDay = null;

        if (!empty($data['tripDate'])) {
            try {
                $tripDate = new \DateTime($data['tripDate']);
            } catch (\Exception $e) {
                $tripDate = null;
            }
        }

        $depTimeStr = $data['departureTimeOfDay'] ?? $data['departureTime'] ?? null;
        $arrTimeStr = $data['arrivalTimeOfDay'] ?? $data['estimatedArrivalTime'] ?? $data['arrivalTime'] ?? null;

        if ($tripDate && $depTimeStr) {
            try {
                $departureTime = new \DateTime($tripDate->format('Y-m-d') . ' ' . $depTimeStr);
            } catch (\Exception $e) {
                $departureTime = null;
            }
            try {
                $departureTimeOfDay = new \DateTime($depTimeStr);
            } catch (\Exception $e) {
                $departureTimeOfDay = null;
            }
        } else {
            $departureTime = $this->parseDateTime($data['departureTime'] ?? null);
            if ($departureTime) {
                $tripDate = new \DateTime($departureTime->format('Y-m-d'));
                try {
                    $departureTimeOfDay = new \DateTime($departureTime->format('H:i'));
                } catch (\Exception $e) {
                    $departureTimeOfDay = null;
                }
            }
        }

        if ($tripDate && $arrTimeStr) {
            try {
                $estimatedArrivalTime = new \DateTime($tripDate->format('Y-m-d') . ' ' . $arrTimeStr);
            } catch (\Exception $e) {
                $estimatedArrivalTime = null;
            }
            try {
                $arrivalTimeOfDay = new \DateTime($arrTimeStr);
            } catch (\Exception $e) {
                $arrivalTimeOfDay = null;
            }
        } else {
            $estimatedArrivalTime = $this->parseDateTime($data['estimatedArrivalTime'] ?? null);
            if ($estimatedArrivalTime && !$tripDate) {
                $tripDate = new \DateTime($estimatedArrivalTime->format('Y-m-d'));
            }
            if ($estimatedArrivalTime) {
                try {
                    $arrivalTimeOfDay = new \DateTime($estimatedArrivalTime->format('H:i'));
                } catch (\Exception $e) {
                    $arrivalTimeOfDay = null;
                }
            }
        }

        // return $this->Json($data);

        if (!$departureTime) {
            return $this->json(['message' => 'Date/heure de départ invalide.'], Response::HTTP_BAD_REQUEST);
        }
        if ($estimatedArrivalTime && $estimatedArrivalTime <= $departureTime) {
            return $this->json(['message' => 'L’heure d’arrivée estimée doit être postérieure au départ.'], Response::HTTP_BAD_REQUEST);
        }
        if ($departureTime <= new \DateTime()) {
            return $this->json(['message' => 'Un voyage doit être planifié dans le futur.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $overlap = $this->tripRepository->createQueryBuilder('existing')
            ->select('COUNT(existing.id)')
            ->where('existing.bus = :bus')
            ->andWhere('existing.status NOT IN (:cancelled)')
            ->andWhere('existing.departureTime < :newArrival')
            ->andWhere('COALESCE(existing.estimatedArrivalTime, existing.departureTime) > :newDeparture')
            ->setParameter('bus', $bus)
            ->setParameter('cancelled', ['annule', 'termine'])
            ->setParameter('newDeparture', $departureTime)
            ->setParameter('newArrival', $estimatedArrivalTime ?? $departureTime)
            ->getQuery()
            ->getSingleScalarResult();

        if ((int)$overlap > 0) {
            return $this->json(['message' => 'Ce bus est déjà affecté à un voyage sur cette période.'], Response::HTTP_CONFLICT);
        }

        $statusValue = $data['status'] ?? 'planifie';
        if (is_array($statusValue)) {
            $statusValue = $statusValue[0] ?? 'planifie';
        }

        $trip = new Trip();
        $trip->setAgency($agency)
            ->setBus($bus)
            ->setDepartureCity($departureCity)
            ->setArrivalCity($arrivalCity)
            ->setBoardingPoints(array_map(fn($point) => [
                'id' => $point->getId(),
                'name' => $point->getName(),
                'address' => $point->getAddress(),
                'city' => $point->getCity(),
            ], $boardingPoints))
            ->setDeboardingPoints(array_map(fn($point) => [
                'id' => $point->getId(),
                'name' => $point->getName(),
                'address' => $point->getAddress(),
                'city' => $point->getCity(),
            ], $deboardingPoints))
            ->setDeparturePoint($boardingPoints[0])
            ->setArrivalPoint($deboardingPoints[0])
            ->setDepartureTime($departureTime)
            ->setEstimatedArrivalTime($estimatedArrivalTime)
            ->setTripDate($tripDate)
            ->setDepartureTimeOfDay($departureTimeOfDay)
            ->setArrivalTimeOfDay($arrivalTimeOfDay)
            ->setPrice((string)($data['price'] ?? '0'))
            ->setDriverName($data['driverName'] ?? null)
            ->setStatus($this->statusMapperService->normalizeTripStatus((string)$statusValue))
            ->setSeatsReserved((int)($data['seatsReserved'] ?? 0));

        $this->em->persist($trip);
        $this->em->flush();

        $this->adminNotificationService->notifyEvent(
            'Nouveau voyage créé',
            sprintf('Le voyage %s → %s a été créé par %s.', $trip->getDepartureCity(), $trip->getArrivalCity(), $agency->getName()),
            'TRIP',
            ['tripId' => $trip->getId(), 'agencyId' => $agency->getId()]
        );

        return $this->json($this->normalizeTrip($trip), Response::HTTP_CREATED);
    }

    #[\Symfony\Component\Routing\Attribute\Route('/api/trips/{id}/cancel', name: 'api_trip_cancel', methods: ['POST'])]
    #[IsGranted(AgencyAccessVoter::AGENCY_ADMIN)]
    public function cancel(int $id, Request $request): JsonResponse
    {
        $trip = $this->tripRepository->find($id);
        if (!$trip) {
            return $this->json(['message' => 'Voyage introuvable.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->isAllowedAgency($trip->getAgency())) {
            return $this->json(['message' => 'Accès refusé.'], Response::HTTP_FORBIDDEN);
        }

        $actor = $this->getUser();
        if (!$actor instanceof User) {
            return $this->json(['message' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $reason = trim((string)($data['reason'] ?? 'Voyage annulé par l’agence'));

        try {
            $result = $this->tripCancellationService->cancel($trip, $actor, $reason);
            // 👈 Notifier les admins de l'annulation du voyage
            $cancelledCount = $result['cancelledReservations'] ?? 0;
            $refundedAmount = number_format((int)($result['refundedAmount'] ?? 0), 0, ',', ' ');
            $this->adminNotificationService->notifyEvent(
                'Voyage annulé',
                sprintf(
                    'Le voyage %s → %s du %s a été annulé. Raison: %s. %d réservation(s) affectée(s). Montant en attente de remboursement: %s FCFA',
                    $trip->getDepartureCity(),
                    $trip->getArrivalCity(),
                    $trip->getDepartureTime()?->format('d/m/Y H:i') ?? 'date inconnue',
                    $reason,
                    $cancelledCount,
                    $refundedAmount
                ),
                'TRIP_CANCELLED',
                ['tripId' => $trip->getId(), 'agencyId' => $trip->getAgency()?->getId(), 'cancelledReservationsCount' => $cancelledCount]
            );
            return $this->json([
                'success' => true,
                'message' => 'Voyage annulé. Les billets concernés ont été invalidés et les demandes de remboursement ont été transmises à l’administration.',
                'trip' => $this->normalizeTrip($result['trip']),
                'cancelledReservations' => $result['cancelledReservations'],
                'refundRequests' => $result['refundRequests'],
                'refundAmountPending' => $result['refundedAmount'],
            ]);
        } catch (\RuntimeException $e) {
            return $this->json(['message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable $e) {
            return $this->json(['message' => 'Impossible d’annuler ce voyage pour le moment.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[IsGranted(AgencyAccessVoter::AGENCY_ADMIN)]
    public function update(int $id, Request $request): JsonResponse
    {
        $trip = $this->tripRepository->find($id);
        if (!$trip) {
            return $this->json(['message' => 'Trajet introuvable.'], JsonResponse::HTTP_NOT_FOUND);
        }

        if (!$this->isAllowedAgency($trip->getAgency())) {
            return $this->json(['message' => 'Accès refusé.'], Response::HTTP_FORBIDDEN);
        }

        // 👈 NOUVEAU : capturé AVANT toute modification, pour pouvoir détecter
        // plus bas si l'agence vient d'annuler le trajet ou d'en changer
        // l'horaire — les deux cas qui doivent alerter les passagers déjà
        // réservés. Sans ça, un client apprend l'annulation de son trajet en
        // se présentant à l'agence, ou pas du tout.
        $previousStatus = $this->statusMapperService->normalizeTripStatus($trip->getStatus());
        $previousDepartureTime = $trip->getDepartureTime();

        $data = json_decode($request->getContent(), true) ?? [];

        if (array_key_exists('busId', $data)) {
            $bus = $this->busRepository->find($data['busId']);
            if (!$bus || $bus->getAgency()?->getId() !== $trip->getAgency()?->getId()) {
                return $this->json(['message' => 'Bus invalide ou non autorisé.'], Response::HTTP_BAD_REQUEST);
            }
            $trip->setBus($bus);
        }
        if (array_key_exists('departureCity', $data)) {
            $departureCity = trim($data['departureCity'] ?? '');
            if (!$departureCity) {
                return $this->json(['message' => 'Ville de départ invalide ou manquante.'], Response::HTTP_BAD_REQUEST);
            }
            $trip->setDepartureCity($departureCity);
        }
        if (array_key_exists('arrivalCity', $data)) {
            $arrivalCity = trim($data['arrivalCity'] ?? '');
            if (!$arrivalCity) {
                return $this->json(['message' => 'Ville d\'arrivée invalide ou manquante.'], Response::HTTP_BAD_REQUEST);
            }
            $trip->setArrivalCity($arrivalCity);
        }
        if (array_key_exists('boardingPointIds', $data)) {
            $boardingPointIds = array_filter(array_map('intval', (array)$data['boardingPointIds']));
            if (empty($boardingPointIds)) {
                return $this->json(['message' => 'Au moins un point d\'embarquement est requis.'], Response::HTTP_BAD_REQUEST);
            }
            $boardingPoints = $this->resolveAgencyPoints($boardingPointIds, $trip->getAgency());
            if (count($boardingPoints) !== count(array_unique($boardingPointIds))) {
                return $this->json(['message' => 'Certains points d\'embarquement sont invalides ou non autorisés.'], Response::HTTP_BAD_REQUEST);
            }
            $trip->setBoardingPoints(array_map(fn($point) => [
                'id' => $point->getId(),
                'name' => $point->getName(),
                'address' => $point->getAddress(),
                'city' => $point->getCity(),
            ], $boardingPoints));
            $trip->setDeparturePoint($boardingPoints[0]);
        }
        if (array_key_exists('deboardingPointIds', $data)) {
            $deboardingPointIds = array_filter(array_map('intval', (array)$data['deboardingPointIds']));
            if (empty($deboardingPointIds)) {
                return $this->json(['message' => 'Au moins un point de débarquement est requis.'], Response::HTTP_BAD_REQUEST);
            }
            $deboardingPoints = $this->resolveAgencyPoints($deboardingPointIds, $trip->getAgency());
            if (count($deboardingPoints) !== count(array_unique($deboardingPointIds))) {
                return $this->json(['message' => 'Certains points de débarquement sont invalides ou non autorisés.'], Response::HTTP_BAD_REQUEST);
            }
            $trip->setDeboardingPoints(array_map(fn($point) => [
                'id' => $point->getId(),
                'name' => $point->getName(),
                'address' => $point->getAddress(),
                'city' => $point->getCity(),
            ], $deboardingPoints));
            $trip->setArrivalPoint($deboardingPoints[0]);
        }
        if (array_key_exists('departureTime', $data)) {
            $departureTime = $this->parseDateTime($data['departureTime']);
            if (!$departureTime) {
                return $this->json(['message' => 'Date/heure de départ invalide.'], Response::HTTP_BAD_REQUEST);
            }
            $trip->setDepartureTime($departureTime);
            // also update tripDate and time-of-day fields for compatibility
            try {
                $trip->setTripDate(new \DateTime($departureTime->format('Y-m-d')));
            } catch (\Exception $e) {
            }
            try {
                $trip->setDepartureTimeOfDay(new \DateTime($departureTime->format('H:i')));
            } catch (\Exception $e) {
            }
        }
        if (array_key_exists('estimatedArrivalTime', $data)) {
            $trip->setEstimatedArrivalTime($this->parseDateTime($data['estimatedArrivalTime']));
            try {
                $trip->setArrivalTimeOfDay(new \DateTime($trip->getEstimatedArrivalTime()?->format('H:i')));
            } catch (\Exception $e) {
            }
            try {
                $trip->setTripDate(new \DateTime($trip->getEstimatedArrivalTime()?->format('Y-m-d')));
            } catch (\Exception $e) {
            }
        }
        if (array_key_exists('tripDate', $data) || array_key_exists('departureTimeOfDay', $data) || array_key_exists('arrivalTimeOfDay', $data)) {
            // process separated fields on update
            if (array_key_exists('tripDate', $data)) {
                try {
                    $trip->setTripDate(new \DateTime($data['tripDate']));
                } catch (\Exception $e) {
                }
            }
            if (array_key_exists('departureTimeOfDay', $data) && !empty($data['departureTimeOfDay'])) {
                try {
                    $trip->setDepartureTimeOfDay(new \DateTime($data['departureTimeOfDay']));
                } catch (\Exception $e) {
                }
            }
            if (array_key_exists('arrivalTimeOfDay', $data) && !empty($data['arrivalTimeOfDay'])) {
                try {
                    $trip->setArrivalTimeOfDay(new \DateTime($data['arrivalTimeOfDay']));
                } catch (\Exception $e) {
                }
            }
            // if we have tripDate and departure time of day, update the datetime fields too
            if ($trip->getTripDate() && $trip->getDepartureTimeOfDay()) {
                try {
                    $dt = new \DateTime($trip->getTripDate()->format('Y-m-d') . ' ' . $trip->getDepartureTimeOfDay()->format('H:i'));
                    $trip->setDepartureTime($dt);
                } catch (\Exception $e) {
                }
            }
            if ($trip->getTripDate() && $trip->getArrivalTimeOfDay()) {
                try {
                    $at = new \DateTime($trip->getTripDate()->format('Y-m-d') . ' ' . $trip->getArrivalTimeOfDay()->format('H:i'));
                    $trip->setEstimatedArrivalTime($at);
                } catch (\Exception $e) {
                }
            }
        }
        if (array_key_exists('price', $data)) {
            $trip->setPrice((string)$data['price']);
        }
        if (array_key_exists('driverName', $data)) {
            $trip->setDriverName($data['driverName']);
        }
        if (array_key_exists('status', $data)) {
            $requestedStatus = $this->statusMapperService->normalizeTripStatus((string)$data['status']);
            if ($requestedStatus === 'annule' && $previousStatus !== 'annule') {
                $actor = $this->getUser();
                if (!$actor instanceof User) {
                    return $this->json(['message' => 'Authentification requise.'], Response::HTTP_UNAUTHORIZED);
                }
                try {
                    $result = $this->tripCancellationService->cancel(
                        $trip,
                        $actor,
                        trim((string)($data['cancellationReason'] ?? 'Voyage annulé par l’agence'))
                    );
                    return $this->json([
                        'success' => true,
                        'message' => 'Voyage annulé et remboursements transmis à l’administration.',
                        'trip' => $this->normalizeTrip($result['trip']),
                        'cancelledReservations' => $result['cancelledReservations'],
                        'refundRequests' => $result['refundRequests'],
                        'refundAmountPending' => $result['refundedAmount'],
                    ]);
                } catch (\RuntimeException $e) {
                    return $this->json(['message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
            }
            $this->stateTransitions->transitionTrip($trip, $requestedStatus);
        }
        if (array_key_exists('seatsReserved', $data)) {
            $trip->setSeatsReserved((int)$data['seatsReserved']);
        }

        $this->em->persist($trip);
        $this->em->flush();

        // 👈 NOUVEAU : voir notifyAffectedPassengersIfNeeded() plus bas.
        $this->notifyAffectedPassengersIfNeeded($trip, $previousStatus, $previousDepartureTime);

        if ($previousStatus !== $trip->getStatus() || $previousDepartureTime?->getTimestamp() !== $trip->getDepartureTime()?->getTimestamp()) {
            $this->adminNotificationService->notifyEvent(
                'Voyage modifié',
                sprintf('Le voyage %s → %s a été mis à jour.', $trip->getDepartureCity(), $trip->getArrivalCity()),
                'TRIP',
                ['tripId' => $trip->getId(), 'agencyId' => $trip->getAgency()?->getId()]
            );
        }

        return $this->json($this->normalizeTrip($trip));
    }

    /**
     * 👈 NOUVEAU : c'était le trou le plus critique du système de
     * notifications — une agence pouvait annuler un trajet ou en changer
     * l'horaire de départ via cette même route `update()` sans qu'AUCUN des
     * passagers déjà réservés n'en soit informé.
     *
     * - Trajet annulé (`status` -> 'annule') : notifie tous les clients avec
     *   une réservation active (non remboursée) sur ce trajet.
     * - Horaire de départ modifié (retard, avancement...) : idem.
     *
     * ⚠️ Ceci notifie seulement — ça ne déclenche PAS automatiquement de
     * remboursement pour les réservations d'un trajet annulé par l'agence
     * (contrairement à BookingController::cancel(), qui lui crée un
     * PaymentLog `REFUND_PENDING`). Si l'agence doit pouvoir annuler un
     * trajet en générant aussi les remboursements côté client, il faut
     * répliquer cette logique ici — dis-moi si tu veux que je l'ajoute.
     */
    private function notifyAffectedPassengersIfNeeded(
        Trip $trip,
        string $previousStatus,
        ?\DateTimeInterface $previousDepartureTime,
    ): void {
        $normalizedCurrentStatus = $this->statusMapperService->normalizeTripStatus($trip->getStatus());
        $isNowCancelled = $normalizedCurrentStatus === 'annule';
        $statusJustCancelled = $isNowCancelled && $previousStatus !== 'annule';

        $departureTimeChanged = $previousDepartureTime
            && $trip->getDepartureTime()
            && $previousDepartureTime->getTimestamp() !== $trip->getDepartureTime()->getTimestamp();

        if (!$statusJustCancelled && !$departureTimeChanged) {
            return;
        }

        $reservations = $this->em->getRepository(Reservation::class)->createQueryBuilder('r')
            ->andWhere('r.trip = :trip')
            ->andWhere('r.paymentStatus != :cancelled')
            ->setParameter('trip', $trip)
            ->setParameter('cancelled', 'rembourse')
            ->getQuery()
            ->getResult();

        foreach ($reservations as $reservation) {
            $user = $reservation->getUser();
            if (!$user) {
                continue;
            }

            if ($statusJustCancelled) {
                $title = 'Trajet annulé';
                $content = sprintf(
                    "Votre trajet %s → %s du %s a été annulé par l'agence. Contactez le support pour votre remboursement.",
                    $trip->getDepartureCity() ?? '',
                    $trip->getArrivalCity() ?? '',
                    $trip->getDepartureTime()?->format('d/m/Y à H:i') ?? '',
                );
            } else {
                $title = 'Horaire de trajet modifié';
                $content = sprintf(
                    "Le départ de votre trajet %s → %s a été modifié. Nouvel horaire : %s.",
                    $trip->getDepartureCity() ?? '',
                    $trip->getArrivalCity() ?? '',
                    $trip->getDepartureTime()?->format('d/m/Y à H:i') ?? 'à confirmer',
                );
            }

            $notification = new Notification();
            $notification->setRecipientType('user')
                ->setRecipientId($user->getId())
                ->setTitle($title)
                ->setContent($content)
                ->setCategory('TRIP');
            $this->em->persist($notification);
            $this->em->flush();

            $this->notificationBroadcaster->broadcast($notification);
        }
    }

    /**
     * 👈 NOUVEAU : notifie les passagers d'un trajet sur le point d'être
     * supprimé. Contrairement à notifyAffectedPassengersIfNeeded() (qui se
     * base sur une transition de `status` vers 'annule'), ici il n'y a pas de
     * "nouveau statut" à comparer — le trajet va simplement disparaître.
     */
    private function notifyReservationsOfDeletedTrip(Trip $trip): void
    {
        $reservations = $this->em->getRepository(Reservation::class)->createQueryBuilder('r')
            ->andWhere('r.trip = :trip')
            ->andWhere('r.paymentStatus != :cancelled')
            ->setParameter('trip', $trip)
            ->setParameter('cancelled', 'rembourse')
            ->getQuery()
            ->getResult();

        foreach ($reservations as $reservation) {
            $user = $reservation->getUser();
            if (!$user) {
                continue;
            }

            $notification = new Notification();
            $notification->setRecipientType('user')
                ->setRecipientId($user->getId())
                ->setTitle('Trajet annulé')
                ->setContent(sprintf(
                    "Votre trajet %s → %s du %s a été annulé par l'agence. Contactez le support pour votre remboursement.",
                    $trip->getDepartureCity() ?? '',
                    $trip->getArrivalCity() ?? '',
                    $trip->getDepartureTime()?->format('d/m/Y à H:i') ?? '',
                ))
                ->setCategory('TRIP');
            $this->em->persist($notification);
            $this->em->flush();

            $this->notificationBroadcaster->broadcast($notification);
        }
    }

    #[IsGranted(AgencyAccessVoter::AGENCY_ADMIN)]
    public function delete(int $id): JsonResponse
    {
        $trip = $this->tripRepository->find($id);
        if (!$trip) {
            return $this->json(['message' => 'Trajet introuvable.'], JsonResponse::HTTP_NOT_FOUND);
        }

        if (!$this->isAllowedAgency($trip->getAgency())) {
            return $this->json(['message' => 'Accès refusé.'], Response::HTTP_FORBIDDEN);
        }

        // 👈 NOUVEAU : même trou que sur update() — supprimer un trajet qui a
        // des réservations actives ne prévenait personne, et les clients
        // concernés se seraient retrouvés avec un billet pointant vers un
        // trajet qui n'existe plus. On notifie AVANT suppression (on a
        // encore besoin des infos du trajet dans le message).
        $this->notifyReservationsOfDeletedTrip($trip);

        $this->em->remove($trip);
        $this->em->flush();

        $this->adminNotificationService->notifyEvent(
            'Voyage supprimé',
            sprintf('Le voyage #%d a été supprimé.', $id),
            'TRIP',
            ['tripId' => $id]
        );

        return $this->json(['success' => true, 'message' => 'Trajet supprimé.']);
    }

    private function parseDateTime(?string $dateTime): ?\DateTimeInterface
    {
        if ($dateTime === null || trim((string)$dateTime) === '') {
            return null;
        }

        $value = trim((string)$dateTime);

        if (preg_match('/^\d{1,2}:\d{2}$/', $value)) {
            return new \DateTimeImmutable('today ' . $value);
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception $exception) {
            return null;
        }
    }

    private function formatDateTime(?\DateTimeInterface $dateTime): ?string
    {
        return $dateTime ? $dateTime->format(\DateTimeInterface::ATOM) : null;
    }

    private function resolveAgencyPoints(array $pointIds, Agency $agency): array
    {
        if (empty($pointIds)) {
            return [];
        }

        $points = $this->agencyPointRepository->findBy(['id' => $pointIds]);
        $pointMap = [];
        foreach ($points as $point) {
            if ($point->getAgency()?->getId() === $agency->getId()) {
                $pointMap[$point->getId()] = $point;
            }
        }

        $orderedPoints = [];
        foreach ($pointIds as $pointId) {
            if (isset($pointMap[$pointId])) {
                $orderedPoints[] = $pointMap[$pointId];
            }
        }

        return $orderedPoints;
    }

    private function getAuthenticatedAgency(): ?\App\Entity\Agency
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return null;
        }

        $agent = $this->agentRepository->findOneBy(['user' => $user]);
        return $agent?->getAgency();
    }

    private function isAllowedAgency(?\App\Entity\Agency $agency): bool
    {
        if (!$agency) {
            return false;
        }

        $authenticatedAgency = $this->getAuthenticatedAgency();
        return $authenticatedAgency && $authenticatedAgency->getId() === $agency->getId();
    }

    #[IsGranted(AgencyAccessVoter::TRIP_READ)]
    public function departureCities(): JsonResponse
    {
        $qb = $this->tripRepository->createQueryBuilder('t')
            ->select('DISTINCT COALESCE(t.departureCity, dp.city) AS city')
            ->leftJoin('t.departurePoint', 'dp')
            ->orderBy('city', 'ASC');

        $rows = $qb->getQuery()->getArrayResult();
        $cities = array_filter(array_map(fn($row) => $row['city'], $rows));

        return $this->json(array_values($cities));
    }

    #[IsGranted(AgencyAccessVoter::TRIP_READ)]
    public function arrivalCities(): JsonResponse
    {
        $qb = $this->tripRepository->createQueryBuilder('t')
            ->select('DISTINCT COALESCE(t.arrivalCity, ap.city) AS city')
            ->leftJoin('t.arrivalPoint', 'ap')
            ->orderBy('city', 'ASC');

        $rows = $qb->getQuery()->getArrayResult();
        $cities = array_filter(array_map(fn($row) => $row['city'], $rows));

        return $this->json(array_values($cities));
    }


    #[IsGranted(AgencyAccessVoter::TRIP_READ)]
    public function popular(): JsonResponse
    {
        $trips = $this->tripRepository->createQueryBuilder('t')
            ->join('t.agency', 'a')
            ->join('t.bus', 'b')
            ->where('t.status = :status')
            ->setParameter('status', 'planifie')
            ->orderBy('t.departureTime', 'ASC')
            ->setMaxResults(10)
            ->getQuery()
            ->getResult();

        return $this->json(array_map([$this, 'normalizeTrip'], $trips));
    }

    private function normalizeTrip(Trip $trip): array
    {
        $busCategory = $trip->getBus()?->getCategory() ?? '';
        $category = strtoupper($busCategory) === 'VIP' ? 'VIP' : 'Classique';

        $boardingPoints = $trip->getBoardingPoints() ?: [];
        $deboardingPoints = $trip->getDeboardingPoints() ?: [];

        return [
            'id' => $trip->getId(),
            'departureCity' => $trip->getDepartureCity(),
            'arrivalCity' => $trip->getArrivalCity(),
            'boardingPoints' => $boardingPoints,
            'deboardingPoints' => $deboardingPoints,
            'departurePoint' => $trip->getDeparturePoint() ? [
                'id' => $trip->getDeparturePoint()?->getId(),
                'name' => $trip->getDeparturePoint()?->getName(),
                'address' => $trip->getDeparturePoint()?->getAddress(),
                'city' => $trip->getDeparturePoint()?->getCity(),
            ] : null,
            'arrivalPoint' => $trip->getArrivalPoint() ? [
                'id' => $trip->getArrivalPoint()?->getId(),
                'name' => $trip->getArrivalPoint()?->getName(),
                'address' => $trip->getArrivalPoint()?->getAddress(),
                'city' => $trip->getArrivalPoint()?->getCity(),
            ] : null,
            'departureTime' => $this->formatDateTime($trip->getDepartureTime()),
            'estimatedArrivalTime' => $this->formatDateTime($trip->getEstimatedArrivalTime()),
            'tripDate' => $trip->getTripDate()?->format('Y-m-d'),
            'departureTimeOfDay' => $trip->getDepartureTimeOfDay()?->format('H:i'),
            'arrivalTimeOfDay' => $trip->getArrivalTimeOfDay()?->format('H:i'),
            'departureDate' => $trip->getTripDate()?->format('Y-m-d') ?? $trip->getDepartureTime()?->format('Y-m-d'),
            'price' => $trip->getPrice(),
            'driverName' => $trip->getDriverName(),
            'status' => $this->statusMapperService->normalizeTripStatus($trip->getStatus()),
            'seatsReserved' => $trip->getSeatsReserved(),
            'category' => $category,
            'maxSeats' => $trip->getBus()?->getCapacity() ?? 0,
            'availableSeats' => max(0, ($trip->getBus()?->getCapacity() ?? 0) - $trip->getSeatsReserved()),
            'pricePerSeat' => $trip->getPrice(),
            'pricePerSeatAmount' => $trip->getPrice(),
            'agencyName' => $trip->getAgency()?->getName(),
            'agencyLogo' => $trip->getAgency()?->getLogoUrl(),
            'bus' => [
                'id' => $trip->getBus()?->getId(),
                'registrationNumber' => $trip->getBus()?->getRegistrationNumber(),
                'category' => $trip->getBus()?->getCategory(),
                'capacity' => $trip->getBus()?->getCapacity(),
                'brand' => $trip->getBus()?->getBrand(),
                'model' => $trip->getBus()?->getModel(),
                'seatLayout' => $trip->getBus()?->getSeatLayout() ?? '2+2',
                'seatMap' => $trip->getBus()?->getSeatMap(),
                'amenities' => $trip->getBus()?->getAmenities() ?? [],
            ],
            'busType' => $trip->getBus()?->getCategory() ?? null,
            'boardingPoint' => $boardingPoints[0]['name'] ?? null,
            'createdAt' => $this->formatDateTime($trip->getCreatedAt()),
            'updatedAt' => $this->formatDateTime($trip->getCreatedAt()),
        ];
    }
}