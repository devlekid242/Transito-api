<?php

namespace App\Service\MobileMoney;

use Psr\Log\LoggerInterface;

/**
 * Sélectionne le gateway (MTN ou Airtel) à partir du code opérateur déjà
 * utilisé dans votre système : Reservation::paymentMethod ('MTN_MOMO' |
 * 'AIRTEL_MONEY') et PaymentLog::operator.
 *
 * Injectée automatiquement par Symfony via le tag 'app.mobile_money_gateway'
 * (voir config/services.yaml).
 */
final class MobileMoneyGatewayFactory
{
    /** @param iterable<MobileMoneyGatewayInterface> $gateways */
    public function __construct(
        private readonly iterable $gateways,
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
        $operatorCode = strtoupper($operatorCode);
        foreach ($this->gateways as $gateway) {
            if ($gateway->getOperatorCode() === $operatorCode) {
                return $gateway;
            }
        }

        throw new MobileMoneyException(sprintf('Aucun gateway mobile money configuré pour l\'opérateur "%s".', $operatorCode));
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
