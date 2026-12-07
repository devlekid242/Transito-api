<?php

namespace App\Controller;

use App\Service\MomoFeeService;
use App\Service\PricingSettingsService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Expose en LECTURE SEULE, sans authentification, le strict nécessaire pour
 * qu'un client (app mobile) calcule le prix exact d'une réservation :
 * frais de service, taux passerelle et liste des opérateurs actifs.
 *
 * Cette route n'expose aucune donnée interne de portefeuille ou de configuration.
 */
#[Route('/api/public/payment-config')]
class PublicPaymentConfigController extends AbstractController
{
    public function __construct(
        private readonly PricingSettingsService $pricingSettings,
        private readonly MomoFeeService $momoFeeService,
    ) {
    }

    #[Route('', name: 'api_public_payment_config', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        $operators = $this->momoFeeService->listOperators(true);
        $publicOperators = array_map(static function (array $operator): array {
            $id = trim((string) ($operator['id'] ?? ''));
            $name = trim((string) ($operator['name'] ?? ''));
            if ($id === '' || $name === '') {
                throw new \LogicException('Un opérateur de paiement actif est incomplet.');
            }

            return [
                'id' => $id,
                'name' => $name,
            ];
        }, $operators);
        if ($publicOperators === []) {
            throw new \LogicException('Aucun opérateur de paiement actif n’est configuré.');
        }

        return $this->json([
            'success' => true,
            'data' => [
                'serviceFee' => $this->pricingSettings->getServiceFee(),
                'gatewayRateBps' => $this->pricingSettings->getGatewayRateBps(),
                'momoOperators' => $publicOperators,
            ],
        ], JsonResponse::HTTP_OK, [
            'Cache-Control' => 'no-store',
        ]);
    }
}
