<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\DatabaseAvailabilityInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class HealthController
{
    #[Route('/api/health', name: 'api_health', methods: ['GET'])]
    public function __invoke(DatabaseAvailabilityInterface $database): JsonResponse
    {
        if (!$database->isAvailable()) {
            return new JsonResponse(['status' => 'unavailable'], JsonResponse::HTTP_SERVICE_UNAVAILABLE);
        }

        return new JsonResponse(['status' => 'ok']);
    }
}
