<?php

namespace App\Service;

use Pusher\Pusher;
use Psr\Log\LoggerInterface;

/**
 * Service pour diffuser les mises à jour des badges de la sidebar admin.
 * 
 * Ce service émet des événements Pusher spécifiques pour les badges de section
 * dans le dashboard admin. Il permet de mettre à jour en temps réel le nombre
 * d'actions par section (Finance, Modération, Services clients, Administration).
 */
class SidebarBadgeBroadcastService
{
    public function __construct(
        private Pusher $pusher,
        private ?LoggerInterface $logger = null,
    ) {}

    /**
     * Diffuse une nouvelle alerte pour les badges de la sidebar.
     * 
     * @param string $id Identifiant unique de l'alerte (ex: 'alert_withdrawals')
     * @param string $type Type de l'alerte (withdrawal, refund, agency, reservation, support, user, trip, application, finance, admin)
     * @param string $label Libellé court de l'alerte
     * @param string|null $description Description détaillée
     * @param int|null $amount Montant associé en XAF (si applicable)
     * @param int $count Nombre d'actions (par défaut 1)
     * @param string $severity Gravité : 'danger', 'warning', ou 'info'
     */
    public function broadcastNewAlert(
        string $id,
        string $type,
        string $label,
        ?string $description = null,
        ?int $amount = null,
        int $count = 1,
        string $severity = 'info'
    ): void {
        $payload = [
            'id' => $id,
            'type' => $type,
            'label' => $label,
            'description' => $description,
            'amount' => $amount,
            'count' => $count,
            'severity' => $severity,
        ];

        $this->triggerAlertEvent('new-alert', $payload);
    }

    /**
     * Diffuse une mise à jour d'une alerte existante.
     * 
     * @param string $id Identifiant de l'alerte à mettre à jour
     * @param int|null $count Nouveau count (si null, le count n'est pas mis à jour)
     * @param string|null $severity Nouvelle gravité (si null, la gravité n'est pas mise à jour)
     * @param string|null $label Nouveau libellé (si null, le libellé n'est pas mis à jour)
     * @param string|null $description Nouvelle description (si null, la description n'est pas mise à jour)
     */
    public function broadcastAlertUpdate(
        string $id,
        ?int $count = null,
        ?string $severity = null,
        ?string $label = null,
        ?string $description = null,
    ): void {
        $payload = [];

        if ($count !== null) {
            $payload['count'] = $count;
        }
        if ($severity !== null) {
            $payload['severity'] = $severity;
        }
        if ($label !== null) {
            $payload['label'] = $label;
        }
        if ($description !== null) {
            $payload['description'] = $description;
        }

        $payload['id'] = $id;

        $this->triggerAlertEvent('alert-updated', $payload);
    }

    /**
     * Incrémente une alerte existante sans remplacer son compteur agrégé.
     */
    public function broadcastAlertIncrement(string $id, int $increment = 1): void
    {
        $this->triggerAlertEvent('alert-incremented', [
            'id' => $id,
            'increment' => $increment,
        ]);
    }

    /**
     * Diffuse la suppression d'une alerte.
     * 
     * @param string $id Identifiant de l'alerte à supprimer
     */
    public function broadcastAlertDeleted(string $id): void
    {
        $this->triggerAlertEvent('alert-deleted', ['id' => $id]);
    }

    /**
     * Diffuse un rafraîchissement complet des alertes.
     * Utile lorsqu'une action affecte plusieurs alertes simultanément.
     */
    public function broadcastAlertsRefresh(): void
    {
        $this->triggerAlertEvent('alerts-refresh', []);
    }

    /**
     * Déclenche un événement Pusher sur les canaux admin.
     * 
     * @param string $event Nom de l'événement
     * @param array $payload Données à envoyer
     */
    private function triggerAlertEvent(string $event, array $payload): void
    {
        // Les badges contiennent des informations internes au back-office.
        // Ils ne doivent pas être diffusés sur private-global, accessible aux
        // utilisateurs authentifiés non administrateurs.
        $channels = ['private-admin-dashboard'];

        foreach ($channels as $channel) {
            try {
                $this->pusher->trigger($channel, $event, $payload);

                $this->logger?->info('Événement de badge diffusé avec succès', [
                    'channel' => $channel,
                    'event' => $event,
                    'payload' => $payload,
                ]);
            } catch (\Throwable $e) {
                $this->logger?->error('Échec de la diffusion de l\'événement de badge', [
                    'channel' => $channel,
                    'event' => $event,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Méthodes pratiques pour les types d'actions courants.
     * Ces méthodes simplifient l'appel depuis les contrôleurs.
     */

    /**
     * Nouvelle demande de retrait en attente.
     */
    public function newWithdrawalRequest(int $count = 1): void
    {
        $this->broadcastNewAlert(
            'alert_withdrawals',
            'withdrawal',
            'Demande(s) de retrait en attente',
            'De nouvelles demandes de retrait nécessitent votre attention',
            null,
            $count,
            $count > 5 ? 'danger' : 'warning'
        );
    }

    /**
     * Mise à jour du nombre de demandes de retrait en attente.
     */
    public function updateWithdrawalCount(int $count): void
    {
        $this->broadcastAlertUpdate(
            'alert_withdrawals',
            $count,
            $count > 5 ? 'danger' : ($count > 0 ? 'warning' : 'info')
        );
    }

    /**
     * Nouvelle demande de remboursement en attente.
     */
    public function newRefundRequest(int $count = 1): void
    {
        $this->broadcastNewAlert(
            'alert_refunds',
            'refund',
            'Remboursement(s) en attente',
            'De nouveaux remboursements nécessitent votre attention',
            null,
            $count,
            $count > 3 ? 'danger' : 'warning'
        );
    }

    /**
     * Mise à jour du nombre de remboursements en attente.
     */
    public function updateRefundCount(int $count): void
    {
        $this->broadcastAlertUpdate(
            'alert_refunds',
            $count,
            $count > 3 ? 'danger' : ($count > 0 ? 'warning' : 'info')
        );
    }

    /**
     * Nouvelle agence à modérer.
     */
    public function newAgencyForModeration(int $count = 1): void
    {
        $this->broadcastNewAlert(
            'alert_agencies',
            'agency',
            'Agence(s) à modérer',
            'De nouvelles agences nécessitent une vérification KYC',
            null,
            $count,
            $count > 5 ? 'danger' : 'warning'
        );
    }

    /**
     * Mise à jour du nombre d'agences à modérer.
     */
    public function updateAgencyCount(int $count): void
    {
        $this->broadcastAlertUpdate(
            'alert_agencies',
            $count,
            $count > 5 ? 'danger' : ($count > 0 ? 'warning' : 'info')
        );
    }

    /**
     * Nouvelle réservation à modérer.
     */
    public function newReservationForModeration(int $count = 1): void
    {
        $this->broadcastNewAlert(
            'alert_reservations',
            'reservation',
            'Réservation(s) à modérer',
            'De nouvelles réservations nécessitent votre attention',
            null,
            $count,
            'warning'
        );
    }

    /**
     * Nouveau ticket de support.
     */
    public function newSupportTicket(int $count = 1): void
    {
        $this->broadcastNewAlert(
            'alert_support',
            'support',
            'Ticket(s) de support ouvert',
            'De nouveaux tickets de support nécessitent votre attention',
            null,
            $count,
            $count > 5 ? 'danger' : 'warning'
        );
    }

    /**
     * Mise à jour du nombre de tickets de support.
     */
    public function updateSupportCount(int $count): void
    {
        $this->broadcastAlertUpdate(
            'alert_support',
            $count,
            $count > 5 ? 'danger' : ($count > 0 ? 'warning' : 'info')
        );
    }

    /**
     * Nouveau utilisateur à modérer.
     */
    public function newUserForModeration(int $count = 1): void
    {
        $this->broadcastNewAlert(
            'alert_users',
            'user',
            'Utilisateur(s) à modérer',
            'De nouveaux utilisateurs nécessitent une vérification',
            null,
            $count,
            'warning'
        );
    }

    /**
     * Nouveau trajet à modérer.
     */
    public function newTripForModeration(int $count = 1): void
    {
        $this->broadcastNewAlert(
            'alert_trips',
            'trip',
            'Trajet(s) à modérer',
            'De nouveaux trajets nécessitent votre attention',
            null,
            $count,
            'warning'
        );
    }

    /**
     * Nouvelle candidature à modérer.
     */
    public function newApplicationForModeration(int $count = 1): void
    {
        $this->broadcastNewAlert(
            'alert_applications',
            'application',
            'Candidature(s) à modérer',
            'De nouvelles candidatures nécessitent votre attention',
            null,
            $count,
            'warning'
        );
    }

    /**
     * Nouveau document d'agence à vérifier.
     */
    public function newAgencyDocumentForModeration(int $count = 1): void
    {
        $this->broadcastNewAlert(
            'alert_agency_documents',
            'agency_document',
            'Document(s) d\'agence à vérifier',
            'De nouveaux documents d\'agence nécessitent une validation',
            null,
            $count,
            'warning'
        );
    }

    /**
     * Met à jour le nombre réel de candidatures encore à examiner.
     */
    public function updateApplicationCount(int $count): void
    {
        $this->broadcastAlertUpdate(
            'alert_applications',
            $count,
            $count > 5 ? 'danger' : ($count > 0 ? 'warning' : 'info')
        );
    }

    /**
     * Supprime toutes les alertes pour un type spécifique.
     * Appelé lorsqu'une action est traitée (ex: approbation d'une demande de retrait).
     */
    public function clearAlertsForType(string $alertId): void
    {
        $this->broadcastAlertDeleted($alertId);
    }
}
