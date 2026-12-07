<?php

declare(strict_types=1);

namespace App\Service\MobileMoney;

use App\Enum\PaymentProvider;
use InvalidArgumentException;

final class PaymentProviderResolver
{
    public function resolve(string|PaymentProvider $provider): PaymentProvider
    {
        if ($provider instanceof PaymentProvider) {
            return $provider;
        }

        return match (strtoupper(trim($provider))) {
            'MTN_MOMO_COG', 'MTN_MOMO' => PaymentProvider::MTN_MOMO_COG,
            'AIRTEL_COG', 'AIRTEL_MONEY', 'AIRTEL_MOMO' => PaymentProvider::AIRTEL_COG,
            default => throw new InvalidArgumentException(sprintf(
                'Identifiant d’opérateur mobile money inconnu : "%s".',
                $provider,
            )),
        };
    }

    public function tryResolve(?string $provider): ?PaymentProvider
    {
        if ($provider === null || trim($provider) === '') {
            return null;
        }

        try {
            return $this->resolve($provider);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
