<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\PawaPayCallbackEvent;
use App\Service\MobileMoney\PawaPayCallbackVerifier;
use App\Service\MobileMoney\PawaPayPublicKeyFetchException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class PawaPayCallbackController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PawaPayCallbackVerifier $verifier,
    ) {}

    #[Route('/api/payments/pawapay/callback', name: 'api_payments_pawapay_callback', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        try {
            $valid = $this->verifier->verify(
                $request->getMethod(),
                $request->headers->all(),
                $request->getContent(),
            );
        } catch (PawaPayPublicKeyFetchException) {
            return new JsonResponse(['error' => 'La vérification de signature est momentanément indisponible.'], 503);
        }
        if (!$valid) {
            return new JsonResponse(['error' => 'Signature PawaPay invalide.'], 401);
        }

        $rawBody = $request->getContent();
        try {
            $payload = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new JsonResponse(['error' => 'Corps de callback JSON invalide.'], 400);
        }
        $depositId = is_array($payload) ? ($payload['depositId'] ?? null) : null;
        $status = is_array($payload) ? strtoupper((string) ($payload['status'] ?? '')) : '';
        if (!is_string($depositId) || !preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD',
            $depositId,
        ) || $status === '' || strlen($status) > 40) {
            return new JsonResponse(['error' => 'depositId et status sont requis dans le callback.'], 400);
        }

        try {
            $this->em->getConnection()->insert('pawapay_callback_events', [
                'deposit_id' => $depositId,
                'final_status' => $status,
                'raw_body' => $rawBody,
                'processing_status' => 'pending',
                'attempt_count' => 0,
                'received_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ]);
        } catch (UniqueConstraintViolationException) {
            $connection = $this->em->getConnection();
            $existing = $connection->fetchAssociative(
                'SELECT processing_status FROM pawapay_callback_events WHERE deposit_id = ? AND final_status = ?',
                [$depositId, $status],
            );
            $requeued = false;
            if (($existing['processing_status'] ?? null) === PawaPayCallbackEvent::STATUS_FAILED) {
                $requeued = $connection->executeStatement(
                    'UPDATE pawapay_callback_events
                     SET processing_status = ?, next_attempt_at = NULL, last_error = NULL
                     WHERE deposit_id = ? AND final_status = ? AND processing_status = ?',
                    [
                        PawaPayCallbackEvent::STATUS_PENDING,
                        $depositId,
                        $status,
                        PawaPayCallbackEvent::STATUS_FAILED,
                    ],
                ) === 1;
            }
            if ($requeued) {
                return new JsonResponse(['success' => true, 'duplicate' => true, 'requeued' => true], 200);
            }
            return new JsonResponse(['success' => true, 'duplicate' => true], 200);
        }

        return new JsonResponse(['success' => true], 200);
    }
}
