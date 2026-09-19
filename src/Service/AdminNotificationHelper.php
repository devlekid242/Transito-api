<?php

namespace App\Service;

use App\Entity\Notification;
use App\Entity\User;
use App\Entity\Admin;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Notifie tous les comptes ROLE_ADMIN d'un évènement nécessitant leur
 * attention (nouveau ticket de support, relance client sur un ticket
 * existant, document d'agence à valider, nouveau staff créé, etc.).
 *
 * Les notifications sont envoyées sur le canal personnel de chaque admin,
 * tandis que les compteurs de sidebar passent par le canal admin dédié.
 *
 */
class AdminNotificationHelper
{
    public function __construct(
        private EntityManagerInterface $em,
        private NotificationBroadcastService $broadcaster,
        private SidebarBadgeBroadcastService $badgeBroadcaster,
    ) {}

    public function notifyAdmins(string $title, string $content, string $category, ?array $payload = null): void
    {
        $admins = $this->getAdminUsers();
        if (empty($admins)) {
            return;
        }

        $notifications = [];
        foreach ($admins as $admin) {
            $notification = new Notification();
            $notification->setRecipientType('user')
                ->setRecipientId($admin->getId())
                ->setTitle($title)
                ->setContent($content)
                ->setCategory($category);
            if ($payload !== null) {
                $notification->setPayload($payload);
            }

            $this->em->persist($notification);
            $notifications[] = $notification;
        }

        $this->em->flush();

        foreach ($notifications as $notification) {
            $this->broadcaster->broadcast($notification);
        }

        $this->broadcastBadgeForCategory($category);
    }

    private function broadcastBadgeForCategory(string $category): void
    {
        match (strtoupper($category)) {
            'SUPPORT' => $this->badgeBroadcaster->broadcastAlertIncrement('alert_support'),
            'AGENCY' => $this->badgeBroadcaster->broadcastAlertIncrement('alert_agencies'),
            'AGENCY_DOCUMENT' => $this->badgeBroadcaster->broadcastAlertIncrement('alert_agency_documents'),
            'KYC' => $this->badgeBroadcaster->broadcastAlertIncrement('alert_agencies'),
            default => null,
        };
    }

    /**
     * @return User[]
     */
    private function getAdminUsers(): array
    {
        return $this->em->createQueryBuilder()
            ->select('DISTINCT u')
            ->from(User::class, 'u')
            ->leftJoin(Admin::class, 'a', 'WITH', 'a.user = u')
            ->where('(a.id IS NOT NULL AND a.status = :active) OR u.roles LIKE :role')
            ->setParameter('active', 'active')
            ->setParameter('role', '%"ROLE_ADMIN"%')
            ->getQuery()
            ->getResult();
    }
}
