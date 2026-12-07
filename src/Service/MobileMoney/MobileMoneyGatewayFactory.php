<?php

namespace App\Service\MobileMoney;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;

/**
 * Sélectionne le gateway à partir des identifiants canoniques ou historiques
 * résolus par PaymentProviderResolver.
 *
 * Injectée automatiquement par Symfony via le tag 'app.mobile_money_gateway'
 * (voir config/services.yaml).
 */
final class MobileMoneyGatewayFactory
{
    /** @param iterable<MobileMoneyGatewayInterface> $gateways */
    public function __construct(
        private readonly iterable $gateways,
        private readonly PaymentProviderResolver $providerResolver,
        string $environment,
        string $mtnBaseUrl,
        string $mtnTargetEnvironment,
        string $mtnCurrency,
        LoggerInterface $logger,
    ) {
        try {
            $this->validateMtnConfiguration(
                $environment,
                $mtnBaseUrl,
                $mtnTargetEnvironment,
                $mtnCurrency,
            );
        } catch (MobileMoneyException $exception) {
            $logger->critical('Configuration MTN Mobile Money incohérente.', [
                'environment' => $environment,
                'reason' => $exception->getMessage(),
            ]);
            throw $exception;
        }
    }

    public function get(string $operatorCode): MobileMoneyGatewayInterface
    {
        try {
            $provider = $this->providerResolver->resolve($operatorCode);
        } catch (InvalidArgumentException $exception) {
            throw new MobileMoneyException($exception->getMessage(), 0, $exception);
        }

        foreach ($this->gateways as $gateway) {
            try {
                $gatewayProvider = $this->providerResolver->resolve($gateway->getOperatorCode());
            } catch (InvalidArgumentException $exception) {
                throw new MobileMoneyException(
                    sprintf('Identifiant canonique invalide dans un gateway : "%s".', $gateway->getOperatorCode()),
                    0,
                    $exception,
                );
            }

            if ($gatewayProvider === $provider) {
                return $gateway;
            }
        }

        throw new MobileMoneyException(sprintf('Aucun gateway mobile money configuré pour l\'opérateur "%s".', $provider->value));
    }

    private function validateMtnConfiguration(
        string $environment,
        string $baseUrl,
        string $targetEnvironment,
        string $currency,
    ): void {
        $sandbox = preg_match('/sandbox|uat/i', $baseUrl . ' ' . $targetEnvironment) === 1;
        $isProduction = strtolower($environment) === 'prod';

        if ($isProduction && $sandbox) {
            throw new MobileMoneyException('MTN Mobile Money sandbox/UAT est interdit avec APP_ENV=prod.');
        }

        $expectedCurrency = $sandbox ? 'EUR' : 'XAF';
        if (strtoupper($currency) !== $expectedCurrency) {
            throw new MobileMoneyException(sprintf(
                'Devise MTN Mobile Money incohérente : %s attendue pour cette configuration.',
                $expectedCurrency,
            ));
        }
    }
}
