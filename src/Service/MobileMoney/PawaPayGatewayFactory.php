<?php

declare(strict_types=1);

namespace App\Service\MobileMoney;

use App\Enum\PaymentProvider;

final class PawaPayGatewayFactory
{
    /** @param iterable<PawaPayGateway> $gateways */
    public function __construct(
        private readonly iterable $gateways,
        private readonly PaymentProviderResolver $providerResolver,
    ) {}

    public function get(string $provider): PawaPayGateway
    {
        $resolved = $this->providerResolver->resolve($provider);
        if (!in_array($resolved, [PaymentProvider::MTN_MOMO_COG, PaymentProvider::AIRTEL_COG], true)) {
            throw new MobileMoneyException('Opérateur non pris en charge par PawaPay au Congo.');
        }

        foreach ($this->gateways as $gateway) {
            if ($this->providerResolver->resolve($gateway->getOperatorCode()) === $resolved) {
                return $gateway;
            }
        }

        throw new MobileMoneyException(sprintf('Aucun gateway PawaPay sandbox configuré pour %s.', $resolved->value));
    }

    public function predictProvider(string $phoneNumber): array
    {
        foreach ($this->gateways as $gateway) {
            return $gateway->predictProvider($phoneNumber);
        }

        throw new MobileMoneyException('Aucun gateway PawaPay sandbox n’est configuré.');
    }
}
