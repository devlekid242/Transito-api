<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Admin;
use App\Entity\ContactMessage;
use App\Entity\User;
use App\Repository\ContactMessageRepository;
use App\Security\AdminRoleVoter;
use App\Service\AuditLoggerInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/admin/contact-messages')]
#[IsGranted(AdminRoleVoter::SUPPORT)]
final class AdminContactMessageController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ContactMessageRepository $repository,
        private readonly AuditLoggerInterface $auditLogger,
    ) {}

    #[Route('', name: 'api_admin_contact_messages_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $status = $request->query->get('status');
        if ($status !== null && !in_array($status, ContactMessage::STATUSES, true)) {
            return new JsonResponse([
                'success' => false,
                'errors' => ['status' => ['Le statut demandé est invalide.']],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $rawSearch = $request->query->get('search', '');
        if (!is_string($rawSearch)) {
            return new JsonResponse([
                'success' => false,
                'errors' => ['search' => ['Le terme recherché doit être du texte.']],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $search = trim($rawSearch);
        if (strlen($search) > 100) {
            return new JsonResponse([
                'success' => false,
                'errors' => ['search' => ['La recherche ne peut pas dépasser 100 caractères.']],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $page = max(1, (int) $request->query->get('page', 1));
        $limit = min(100, max(1, (int) $request->query->get('limit', 20)));
        $result = $this->repository->findPage($status, $search, $page, $limit);

        return new JsonResponse([
            'success' => true,
            'data' => array_map(fn (ContactMessage $message): array => $this->normalize($message), $result['items']),
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $result['total'],
                'totalPages' => $result['total'] === 0 ? 0 : (int) ceil($result['total'] / $limit),
            ],
        ]);
    }

    #[Route('/{id}', name: 'api_admin_contact_messages_detail', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function detail(int $id): JsonResponse
    {
        $message = $this->repository->find($id);
        if (!$message) {
            return new JsonResponse(['success' => false, 'message' => 'Message introuvable.'], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse(['success' => true, 'data' => $this->normalize($message, true)]);
    }

    #[Route('/{id}/status', name: 'api_admin_contact_messages_status', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function updateStatus(int $id, Request $request): JsonResponse
    {
        $message = $this->repository->find($id);
        if (!$message) {
            return new JsonResponse(['success' => false, 'message' => 'Message introuvable.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $payload = json_decode($request->getContent(), false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $payload = null;
        }
        $status = $payload instanceof \stdClass ? ($payload->status ?? null) : null;
        if (!is_string($status) || !in_array($status, ContactMessage::STATUSES, true)) {
            return new JsonResponse([
                'success' => false,
                'errors' => ['status' => ['Le statut doit être NEW, READ ou ARCHIVED.']],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $before = ['status' => $message->getStatus()];
        $user = $this->getUser();
        $admin = $user instanceof User ? $user->getAdmin() : null;
        if ($status === ContactMessage::STATUS_READ && !($admin instanceof Admin)) {
            return new JsonResponse(['success' => false, 'message' => 'Accès refusé.'], Response::HTTP_FORBIDDEN);
        }
        $message->changeStatus($status, $admin instanceof Admin ? $admin : null);
        $this->auditLogger->record(
            'CONTACT_MESSAGE_STATUS_UPDATED',
            'ContactMessage',
            (string) $message->getId(),
            $before,
            ['status' => $message->getStatus()],
            ['source' => 'admin.contact-message.status'],
        );
        $this->entityManager->flush();

        return new JsonResponse(['success' => true, 'data' => $this->normalize($message)]);
    }

    #[Route('/{id}', name: 'api_admin_contact_messages_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function delete(int $id): JsonResponse
    {
        $message = $this->repository->find($id);
        if (!$message) {
            return new JsonResponse(['success' => false, 'message' => 'Message introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $targetId = (string) $message->getId();
        $before = ['status' => $message->getStatus()];
        $this->entityManager->remove($message);
        $this->auditLogger->record(
            'CONTACT_MESSAGE_DELETED',
            'ContactMessage',
            $targetId,
            $before,
            null,
            ['source' => 'admin.contact-message.delete'],
        );
        $this->entityManager->flush();

        return new JsonResponse(['success' => true]);
    }

    private function normalize(ContactMessage $message, bool $includeBody = false): array
    {
        $admin = $message->getReadBy();
        $user = $admin?->getUser();
        $data = [
            'id' => $message->getId(),
            'name' => $message->getName(),
            'email' => $message->getEmail(),
            'subject' => $message->getSubject(),
            'status' => $message->getStatus(),
            'createdAt' => $message->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'readAt' => $message->getReadAt()?->format(\DateTimeInterface::ATOM),
            'readBy' => $admin ? [
                'id' => $admin->getId(),
                'name' => $user?->getFullName(),
            ] : null,
        ];
        if ($includeBody) {
            $data['message'] = $message->getMessage();
        }

        return $data;
    }
}
