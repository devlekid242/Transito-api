<?php

namespace App\Controller;

use App\Entity\Agent;
use App\Entity\Notification;
use App\Entity\Reservation;
use App\Entity\Ticket;
use Doctrine\ORM\EntityManagerInterface;
use App\Service\DomainStateTransitionService;
use App\Service\AuditLogger;
use App\Service\NotificationBroadcastService;
use App\Service\StatusMapperService;
use App\Service\WalletService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use App\Security\AgencyAccessVoter;
use Doctrine\DBAL\LockMode;

class TicketController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $em,
        private NotificationBroadcastService $notificationBroadcaster,
        private StatusMapperService $statusMapperService,
        private WalletService $walletService,
        private DomainStateTransitionService $stateTransitions,
        private AuditLogger $auditLogger,
    ) {}

    /**
     * Point d'entrée UNIQUE de validation d'un billet (scan QR ou saisie manuelle
     * du n° de billet). C'est la route appelée par PartnerApiService.validateTicket()
     * côté front (POST /api/tickets/validate), qui jusqu'ici n'existait pas côté
     * back — d'où l'erreur de synchronisation front/back.
     *
     * Règles de sécurité :
     *  - L'agent validateur n'est JAMAIS lu dans le corps de la requête. Il est
     *    déduit exclusivement de la session serveur ($this->getUser()), ce qui
     *    empêche un client d'usurper l'identité d'un autre agent en forgeant
     *    un "agentId" dans le payload (faille présente dans l'ancien code).
     *  - Le billet doit appartenir à l'agence de l'agent connecté (un agent ne
     *    peut valider que les billets de ses propres trajets).
     *  - Un billet annulé (remboursé) ou déjà embarqué n'est jamais re-validable.
     */
    #[Route('/api/tickets/validate', name: 'validate_ticket', methods: ['PATCH'])]
    #[IsGranted(AgencyAccessVoter::AGENT_OPERATION)]
    public function validate(Request $request): JsonResponse
    {
        $agent = $this->resolveAuthenticatedAgent();
        if ($agent instanceof JsonResponse) {
            return $agent;
        }

        $body = json_decode($request->getContent(), true) ?? [];
        $qrCodeToken = trim((string)($body['qrCodeToken'] ?? ''));
        $ticketCode = trim((string)($body['ticketCode'] ?? ''));
        $expectedTripId = $this->parseExpectedTripId($body['tripId'] ?? $body['trip_id'] ?? null);

        if ($expectedTripId === null) {
            return new JsonResponse([
                'success' => false,
                'boardingStatus' => 'TRIP_REQUIRED',
                'message' => 'Le trajet attendu est obligatoire pour valider ce billet.',
            ], 400);
        }

        if ($qrCodeToken === '' && $ticketCode === '') {
            return new JsonResponse([
                'success' => false,
                'boardingStatus' => 'NOT_FOUND',
                'message' => 'Veuillez scanner un QR code ou saisir un numéro de billet.',
            ], 400);
        }

        $ticket = $this->findTicketByCode($qrCodeToken, $ticketCode);
        if (!$ticket) {
            return new JsonResponse([
                'success' => false,
                'boardingStatus' => 'NOT_FOUND',
                'message' => 'Billet introuvable.',
            ], 404);
        }

        // Le verrou de réservation suit le même ordre que les chemins de
        // paiement/expiration; le verrou de billet sérialise les scans.
        $this->em->beginTransaction();
        try {
            $reservationId = $ticket->getReservation()?->getId();
            $reservation = $reservationId === null
                ? null
                : $this->em->getRepository(Reservation::class)->find($reservationId, LockMode::PESSIMISTIC_WRITE);
            if (!$reservation) {
                $this->em->rollback();
                return new JsonResponse([
                    'success' => false,
                    'boardingStatus' => 'NOT_FOUND',
                    'message' => 'La réservation associée au billet est introuvable.',
                ], 404);
            }
            $this->em->refresh($reservation);

            $ticket = $this->em->getRepository(Ticket::class)->createQueryBuilder('t')
                ->andWhere('t.id = :id')
                ->setParameter('id', $ticket->getId())
                ->getQuery()
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->getSingleResult();
            $this->em->refresh($ticket);
            $ticket->setReservation($reservation);
        } catch (\Throwable $e) {
            if ($this->em->getConnection()->isTransactionActive()) {
                $this->em->rollback();
            }
            throw $e;
        }

        if ($deny = $this->denyIfNotBoardable($ticket, $agent, $expectedTripId)) {
            $this->em->rollback();
            return $deny;
        }

        $this->stateTransitions->transitionTicket($ticket, 'embarque');
        $ticket->setValidatedByAgent($agent);
        $ticket->setValidatedAt(new \DateTime());
        $this->em->persist($ticket);

        // Déblocage financier : transfert de la valeur du billet du Solde Bloqué vers le Solde Disponible
        try {
            $this->walletService->processTicketBoarding($ticket);
        } catch (\Throwable $e) {
            $this->em->rollback();
            return new JsonResponse([
                'success' => false,
                'boardingStatus' => 'FINANCIAL_ERROR',
                'message' => 'Impossible de valider ce billet : le solde financier associé est incohérent.',
            ], 409);
        }

        // Le passager ET l'agence/partenaire doivent être notifiés : jusqu'ici
        // seul le passager recevait une notification, le partenaire n'avait
        // aucune visibilité sur les validations effectuées par ses agents.
        $passengerNotification = $this->notifyPassengerOfBoarding($ticket);
        $agencyNotification = $this->notifyAgencyOfBoarding($ticket, $agent);
        $this->em->flush();
        $this->auditLogger->record('TICKET_BOARDED', 'Ticket', (string) $ticket->getId(),
            ['status' => 'en_attente'],
            ['status' => $ticket->getStatus()],
            ['source' => 'ticket.validate', 'tripId' => $ticket->getReservation()?->getTrip()?->getId(), 'agentId' => $agent->getId(), 'settlementAmount' => $ticket->getSettlementAmount()]
        );
        $this->em->flush();
        $this->em->commit();
        if ($passengerNotification) {
            $this->notificationBroadcaster->broadcast($passengerNotification);
        }
        if ($agencyNotification) {
            $this->notificationBroadcaster->broadcast($agencyNotification);
        }

        return new JsonResponse(array_merge($this->mapTicket($ticket), [
            'success' => true,
            'boardingStatus' => 'VALID',
            'message' => 'Billet validé avec succès.',
        ]), 200);
    }

    /**
     * Variante REST par identifiant, pour les écrans de back-office qui affichent
     * déjà un billet précis. Mêmes règles de sécurité que validate() ci-dessus :
     * l'agent vient de la session, jamais du corps de la requête.
     */
    #[Route('/api/tickets/{id}/validate', name: 'validate_ticket_by_id', methods: ['PATCH'])]
    #[IsGranted(AgencyAccessVoter::AGENT_OPERATION)]
    public function validateById(int $id, Request $request): JsonResponse
    {
        $agent = $this->resolveAuthenticatedAgent();
        if ($agent instanceof JsonResponse) {
            return $agent;
        }

        $body = json_decode($request->getContent(), true) ?? [];
        $expectedTripId = $this->parseExpectedTripId(
            $request->query->get('trip_id')
                ?? $request->query->get('tripId')
                ?? ($body['tripId'] ?? $body['trip_id'] ?? null)
        );
        if ($expectedTripId === null) {
            return new JsonResponse([
                'success' => false,
                'boardingStatus' => 'TRIP_REQUIRED',
                'message' => 'Le trajet attendu est obligatoire pour valider ce billet.',
            ], 400);
        }

        $this->em->beginTransaction();
        $unlockedTicket = $this->em->getRepository(Ticket::class)->find($id);
        if (!$unlockedTicket) {
            $this->em->rollback();
            return new JsonResponse(['error' => 'Billet introuvable.'], 404);
        }

        try {
            $reservationId = $unlockedTicket->getReservation()?->getId();
            $reservation = $reservationId === null
                ? null
                : $this->em->getRepository(Reservation::class)->find($reservationId, LockMode::PESSIMISTIC_WRITE);
            if (!$reservation) {
                $this->em->rollback();
                return new JsonResponse(['error' => 'La réservation associée au billet est introuvable.'], 404);
            }
            $this->em->refresh($reservation);

            $ticket = $this->em->getRepository(Ticket::class)->createQueryBuilder('t')
                ->andWhere('t.id = :id')
                ->setParameter('id', $id)
                ->getQuery()
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->getOneOrNullResult();
            if (!$ticket) {
                $this->em->rollback();
                return new JsonResponse(['error' => 'Billet introuvable.'], 404);
            }
            $this->em->refresh($ticket);
            $ticket->setReservation($reservation);
        } catch (\Throwable $e) {
            if ($this->em->getConnection()->isTransactionActive()) {
                $this->em->rollback();
            }
            throw $e;
        }

        if ($deny = $this->denyIfNotBoardable($ticket, $agent, $expectedTripId)) {
            $this->em->rollback();
            return $deny;
        }

        $this->stateTransitions->transitionTicket($ticket, 'embarque');
        $ticket->setValidatedByAgent($agent);
        $ticket->setValidatedAt(new \DateTime());
        $this->em->persist($ticket);

        // Déblocage financier : transfert de la valeur du billet du Solde Bloqué vers le Solde Disponible
        try {
            $this->walletService->processTicketBoarding($ticket);
        } catch (\Throwable $e) {
            $this->em->rollback();
            return new JsonResponse([
                'success' => false,
                'boardingStatus' => 'FINANCIAL_ERROR',
                'message' => 'Impossible de valider ce billet : le solde financier associé est incohérent.',
            ], 409);
        }

        $passengerNotification = $this->notifyPassengerOfBoarding($ticket);
        $agencyNotification = $this->notifyAgencyOfBoarding($ticket, $agent);
        $this->em->flush();
        $this->auditLogger->record('TICKET_BOARDED', 'Ticket', (string) $ticket->getId(),
            ['status' => 'en_attente'],
            ['status' => $ticket->getStatus()],
            ['source' => 'ticket.validate', 'tripId' => $ticket->getReservation()?->getTrip()?->getId(), 'agentId' => $agent->getId(), 'settlementAmount' => $ticket->getSettlementAmount()]
        );
        $this->em->flush();
        $this->em->commit();
        if ($passengerNotification) {
            $this->notificationBroadcaster->broadcast($passengerNotification);
        }
        if ($agencyNotification) {
            $this->notificationBroadcaster->broadcast($agencyNotification);
        }

        return new JsonResponse(array_merge($this->mapTicket($ticket), ['ok' => true]), 200);
    }

    /**
     * Endpoint manquant jusqu'ici (référencé par Ticket.php mais jamais
     * implémenté -> 404/500 garanti à l'appel). Liste les billets encore
     * "en_attente" (non validés, non annulés) pour l'agence de l'agent
     * connecté, éventuellement filtrés par trajet. Sert par exemple à l'écran
     * partenaire qui affiche les billets restant à embarquer sur un trajet.
     */
    #[Route('/api/tickets/available', name: 'tickets_available', methods: ['GET'])]
    #[IsGranted(AgencyAccessVoter::AGENCY_ADMIN)]
    public function getAvailableTickets(Request $request): JsonResponse
    {
        $agent = $this->resolveAuthenticatedAgent();
        if ($agent instanceof JsonResponse) {
            return $agent;
        }
        $agentAgency = method_exists($agent, 'getAgency') ? $agent->getAgency() : null;

        $tripId = $request->query->get('trip_id');
        $repo = $this->em->getRepository(Ticket::class);

        $qb = $repo->createQueryBuilder('t')
            ->join('t.reservation', 'r')
            ->join('r.trip', 'tr')
            ->andWhere('t.status = :status')
            ->setParameter('status', $this->statusMapperService->normalizeTicketStatus('pending'));

        if ($tripId) {
            $qb->andWhere('tr.id = :tripId')->setParameter('tripId', $tripId);
        }
        // Même règle que list() : un agent ne voit que les billets de sa propre agence.
        if ($agentAgency) {
            $qb->andWhere('tr.agency = :agency')->setParameter('agency', $agentAgency->getId());
        }

        $tickets = $qb->getQuery()->getResult();
        return new JsonResponse(array_map([$this, 'mapTicket'], $tickets), 200);
    }

    #[Route('/api/tickets/list', name: 'tickets_list', methods: ['GET'])]
    #[IsGranted(AgencyAccessVoter::AGENCY_ADMIN)]
    public function list(Request $request): JsonResponse
    {
        $agent = $this->resolveAuthenticatedAgent();
        if ($agent instanceof JsonResponse) {
            return $agent;
        }
        $agentAgency = method_exists($agent, 'getAgency') ? $agent->getAgency() : null;

        $reservationId = $request->query->get('reservation_id');
        $tripId = $request->query->get('trip_id');
        $repo = $this->em->getRepository(Ticket::class);

        $qb = $repo->createQueryBuilder('t')
            ->join('t.reservation', 'r')
            ->join('r.trip', 'tr');

        if ($reservationId) {
            $qb->andWhere('r.id = :reservationId')->setParameter('reservationId', $reservationId);
        }
        if ($tripId) {
            $qb->andWhere('tr.id = :tripId')->setParameter('tripId', $tripId);
        }
        // Un agent ne doit jamais pouvoir lister les billets d'une autre agence,
        // même en devinant un trip_id / reservation_id qui ne lui appartient pas.
        if ($agentAgency) {
            $qb->andWhere('tr.agency = :agency')->setParameter('agency', $agentAgency->getId());
        }

        $tickets = $qb->getQuery()->getResult();
        $out = array_map([$this, 'mapTicket'], $tickets);
        return new JsonResponse($out, 200);
    }

    #[Route('/api/tickets/{id}', name: 'get_ticket_by_id', methods: ['GET'])]
    #[IsGranted(AgencyAccessVoter::AGENCY_ADMIN)]
    public function getTicketById(int $id): JsonResponse
    {
        $agent = $this->resolveAuthenticatedAgent();
        if ($agent instanceof JsonResponse) {
            return $agent;
        }

        $ticket = $this->em->getRepository(Ticket::class)->find($id);
        if (!$ticket) {
            return new JsonResponse(['error' => 'Not found'], 404);
        }

        if ($deny = $this->denyIfOutsideAgentAgency($ticket, $agent)) {
            return $deny;
        }

        return new JsonResponse($this->mapTicket($ticket), 200);
    }

    /**
     * Récupère l'Agent lié à l'utilisateur authentifié côté serveur et vérifie
     * qu'il a le droit de valider des billets. Ne fait JAMAIS confiance à une
     * quelconque valeur envoyée par le client pour identifier l'agent.
     *
     * @return Agent|JsonResponse L'agent si tout est en ordre, sinon une réponse
     *                            d'erreur (401/403) déjà prête à être renvoyée.
     */
    private function resolveAuthenticatedAgent(): Agent|JsonResponse
    {
        $user = $this->getUser();
        if (!$user) {
            return new JsonResponse(['success' => false, 'message' => 'Authentification requise.'], 401);
        }

        $agent = $this->em->getRepository(Agent::class)->findOneBy(['user' => $user]);
        if (!$agent) {
            return new JsonResponse(['success' => false, 'message' => "Ce compte n'est pas rattaché à un agent d'agence."], 403);
        }

        // Vérification du rôle métier côté serveur : ne jamais se fier au flag
        // "canValidateTickets" calculé côté front (PartnerPermissionService), qui
        // ne sert qu'à l'affichage. Adapter le nom de la méthode ci-dessous à
        // votre entité Agent si elle diffère (ex: $agent->hasPermission('validate_tickets')).
        if (method_exists($agent, 'canValidateTickets') && !$agent->canValidateTickets()) {
            return new JsonResponse(['success' => false, 'message' => "Vous n'avez pas la permission de valider des billets."], 403);
        }

        return $agent;
    }

    /**
     * Vérifie que le billet appartient bien à l'agence de l'agent connecté.
     * Retourne une JsonResponse 403 si ce n'est pas le cas, ou null si c'est ok.
     */
    private function denyIfOutsideAgentAgency(Ticket $ticket, Agent $agent): ?JsonResponse
    {
        $ticketAgency = $ticket->getReservation()?->getTrip()?->getAgency();
        $agentAgency = method_exists($agent, 'getAgency') ? $agent->getAgency() : null;

        if (!$ticketAgency || !$agentAgency || $ticketAgency->getId() !== $agentAgency->getId()) {
            return new JsonResponse([
                'success' => false,
                'boardingStatus' => 'WRONG_AGENCY',
                'error' => "Ce billet n'appartient pas à votre agence.",
                'message' => "Ce billet n'appartient pas à votre agence.",
            ], 403);
        }

        return null;
    }

    private function denyIfNotBoardable(Ticket $ticket, Agent $agent, int $expectedTripId): ?JsonResponse
    {
        if ($deny = $this->denyIfOutsideAgentAgency($ticket, $agent)) {
            return $deny;
        }

        $trip = $ticket->getReservation()?->getTrip();
        if ($trip?->getId() !== $expectedTripId) {
            return new JsonResponse([
                'success' => false,
                'boardingStatus' => 'WRONG_TRIP',
                'message' => 'Ce billet ne correspond pas au trajet sélectionné.',
            ], 409);
        }

        if ($ticket->getStatus() === 'annule') {
            return new JsonResponse([
                'success' => false,
                'boardingStatus' => 'CANCELLED',
                'message' => "Ce billet a été annulé et n'est plus valide.",
            ], 409);
        }
        if ($ticket->getStatus() === 'embarque') {
            return new JsonResponse(array_merge($this->mapTicket($ticket), [
                'success' => false,
                'boardingStatus' => 'ALREADY_BOARDED',
                'message' => 'Ce billet a déjà été validé.',
            ]), 409);
        }
        if (in_array($ticket->getStatus(), ['expire', 'no_show'], true)) {
            return new JsonResponse([
                'success' => false,
                'boardingStatus' => 'EXPIRED',
                'message' => "Ce billet est expiré et ne peut plus être validé.",
            ], 409);
        }
        if ($ticket->getStatus() !== 'en_attente') {
            return new JsonResponse([
                'success' => false,
                'boardingStatus' => 'INVALID_TICKET_STATUS',
                'message' => 'Le statut de ce billet ne permet pas sa validation.',
            ], 409);
        }

        if ($deny = $this->denyIfNotTravelDay($ticket)) {
            return $deny;
        }

        $reservation = $ticket->getReservation();
        if (!$reservation || in_array($reservation->getPaymentStatus(), ['annule', 'rembourse'], true)) {
            return new JsonResponse([
                'success' => false,
                'boardingStatus' => 'CANCELLED',
                'message' => 'Cette réservation a été annulée ou remboursée.',
            ], 409);
        }
        if ($reservation->isPaymentExpired() || $reservation->getPaymentStatus() === 'echoue') {
            return new JsonResponse([
                'success' => false,
                'boardingStatus' => 'EXPIRED',
                'message' => 'Le délai de paiement de cette réservation est expiré.',
            ], 409);
        }
        if ($reservation->getPaymentStatus() !== 'paye' || !$this->walletService->hasConfirmedReservationPayment($reservation)) {
            return new JsonResponse([
                'success' => false,
                'boardingStatus' => 'PAYMENT_NOT_CONFIRMED',
                'message' => 'Ce billet ne peut pas être validé : aucun paiement SUCCESS du montant attendu n’est associé à cette réservation.',
            ], 409);
        }

        return null;
    }

    private function parseExpectedTripId(mixed $value): ?int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
            return (int) $value;
        }

        return null;
    }

    /**
     * Recherche un billet d'abord par jeton QR (canal principal, scan caméra),
     * puis par numéro de billet au format "TKT-<id>" (saisie manuelle).
     */
    private function findTicketByCode(string $qrCodeToken, string $ticketCode): ?Ticket
    {
        $repo = $this->em->getRepository(Ticket::class);

        if ($qrCodeToken !== '') {
            $ticket = $repo->findOneBy(['qrCodeToken' => $qrCodeToken]);
            if ($ticket) {
                return $ticket;
            }
        }

        if ($ticketCode !== '') {
            if (!preg_match('/^TKT-(\d+)$/i', $ticketCode, $matches)) {
                return null;
            }
            $id = (int) $matches[1];
            if ($id > 0) {
                return $repo->find($id);
            }
        }

        return null;
    }

    /**
     * Sécurité manquante jusqu'ici : un billet pouvait être validé n'importe
     * quel jour (avant ou longtemps après le voyage). On compare la date du
     * jour serveur à la date du voyage (tripDate si renseignée, sinon la date
     * de departureTime) :
     *  - voyage dans le futur  -> refusé, pas encore le jour J.
     *  - voyage dans le passé  -> refusé, billet expiré.
     *  - pas de date exploitable -> refusé par prudence plutôt que d'accepter
     *    silencieusement n'importe quand.
     */
    private function denyIfNotTravelDay(Ticket $ticket): ?JsonResponse
    {
        $trip = $ticket->getReservation()?->getTrip();
        $travelDate = $trip?->getTripDate() ?? $trip?->getDepartureTime();

        if (!$travelDate) {
            return new JsonResponse([
                'success' => false,
                'boardingStatus' => 'NO_TRAVEL_DATE',
                'message' => "Impossible de vérifier la date de voyage de ce billet.",
            ], 400);
        }

        $today = new \DateTime('today');
        $travelDay = new \DateTime($travelDate->format('Y-m-d'));

        if ($travelDay < $today) {
            return new JsonResponse([
                'success' => false,
                'boardingStatus' => 'EXPIRED',
                'message' => sprintf(
                    "Ce billet était valable pour le %s. Il ne peut plus être validé.",
                    $travelDay->format('d/m/Y')
                ),
            ], 400);
        }

        if ($travelDay > $today) {
            return new JsonResponse([
                'success' => false,
                'boardingStatus' => 'NOT_YET_VALID',
                'message' => sprintf(
                    "Ce billet est prévu pour le %s. Il ne peut pas être validé avant cette date.",
                    $travelDay->format('d/m/Y')
                ),
            ], 400);
        }

        return null;
    }

    /**
     * Manquait jusqu'ici : seul le passager était notifié d'une validation.
     * L'agence (le partenaire) doit aussi être informée qu'un de ses agents
     * vient d'embarquer un passager, avec le nom de l'agent pour la traçabilité.
     */
    private function notifyAgencyOfBoarding(Ticket $ticket, Agent $agent): ?Notification
    {
        $agency = $ticket->getReservation()?->getTrip()?->getAgency();
        if (!$agency) {
            return null;
        }

        $agentName = method_exists($agent, 'getFullName') ? $agent->getFullName() : 'Un agent';
        $trip = $ticket->getReservation()?->getTrip();

        $notification = new Notification();
        $notification->setRecipientType('agency_all')
            ->setRecipientId($agency->getId())
            ->setTitle('Billet validé par un agent')
            ->setContent(sprintf(
                'Le billet %s de %s a été validé par %s pour le trajet %s → %s.',
                'TKT-' . $ticket->getId(),
                $ticket->getPassengerName(),
                $agentName,
                $trip?->getDepartureCity() ?? '',
                $trip?->getArrivalCity() ?? '',
            ))
            ->setCategory('TICKET');
        $this->em->persist($notification);

        return $notification;
    }

    private function notifyPassengerOfBoarding(Ticket $ticket): ?Notification
    {
        $user = $ticket->getReservation()?->getUser();
        if (!$user) {
            return null;
        }

        $notification = new Notification();
        $notification->setRecipientType('user')
            ->setRecipientId($user->getId())
            ->setTitle('Billet validé')
            ->setContent(sprintf(
                'Votre billet pour le trajet %s → %s a été validé.',
                $ticket->getReservation()->getTrip()?->getDepartureCity() ?? '',
                $ticket->getReservation()->getTrip()?->getArrivalCity() ?? '',
            ))
            ->setCategory('TICKET');
        $this->em->persist($notification);

        return $notification;
    }

    /**
     * Sérialise un billet avec toutes les informations essentielles pour un
     * reçu / écran de validation : agence, trajet, bus, siège, agent validateur...
     */
    private function mapTicket(Ticket $ticket): array
    {
        $reservation = $ticket->getReservation();
        $agency = $reservation?->getTrip()?->getAgency();
        $agencyName = $agency?->getName() ?? '';
        $trip = $reservation?->getTrip();
        $departureTime = $trip?->getDepartureTime();
        $arrivalTime = $trip?->getEstimatedArrivalTime();
        $normalizedStatus = $this->statusMapperService->normalizeTicketStatus($ticket->getStatus());
        $statusMap = [
            'en_attente' => 'Actif',
            'embarque' => 'Utilisé',
            'annule' => 'Annulé',
        ];
        $amount = $ticket->getTicketAmount();
        $isCancelled = $normalizedStatus === 'annule';
        $departureCity = $trip?->getDepartureCity() ?? $trip?->getDeparturePoint()?->getCity() ?? '';
        $arrivalCity = $trip?->getArrivalCity() ?? $trip?->getArrivalPoint()?->getCity() ?? '';
        $validatedByAgent = $ticket->getValidatedByAgent();

        return [
            'id' => $ticket->getId(),
            'reservationId' => $reservation?->getId(),
            'ticketNumber' => 'TKT-' . $ticket->getId(),
            'passengerName' => $ticket->getPassengerName(),
            'passengerPhone' => $ticket->getPassengerPhone(),
            'ticketAmount' => $amount !== null ? (float)$amount : null,
            'agencyName' => $agencyName,
            'tripNumber' => $trip ? 'TRIP-' . $trip->getId() : null,
            'departureCity' => $departureCity,
            'arrivalCity' => $arrivalCity,
            // Alias "origin"/"destination" consommés par l'écran de validation partenaire.
            'origin' => $departureCity,
            'destination' => $arrivalCity,
            'departureTime' => $departureTime ? $departureTime->format('c') : null,
            'arrivalTime' => $arrivalTime ? $arrivalTime->format('c') : null,
            'departureDate' => $departureTime ? $departureTime->format('Y-m-d') : null,
            'seatNumber' => (string)$ticket->getSeatNumber(),
            'busLicensePlate' => $trip?->getBus()?->getRegistrationNumber() ?? '',
            // Renseignés par le passager à la réservation (Reservation::boardingPoint /
            // deboardingPoint) : affichés sur le billet et utiles à l'agent lors de
            // l'embarquement pour savoir où le passager doit être pris en charge.
            'boardingPoint' => $reservation?->getBoardingPoint(),
            'deboardingPoint' => $reservation?->getDeboardingPoint(),
            // Un billet annulé ne doit plus jamais exposer de QR code exploitable.
            'qrCode' => $isCancelled ? null : $ticket->getQrCodeToken(),
            'status' => $statusMap[$normalizedStatus] ?? 'Expiré',
            'statusCode' => $normalizedStatus,
            'isCancelled' => $isCancelled,
            'canDisplayDetails' => !$isCancelled,
            'validatedByAgentId' => $validatedByAgent?->getId(),
            'validatedByAgentName' => ($validatedByAgent && method_exists($validatedByAgent, 'getFullName'))
                ? $validatedByAgent->getFullName()
                : null,
            'boardingTime' => $ticket->getValidatedAt()?->format('H:i'),
            'createdAt' => $ticket->getCreatedAt()?->format('c'),
            'updatedAt' => $ticket->getValidatedAt()?->format('c'),
        ];
    }
}