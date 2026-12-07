<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\PricingBreakdown;

final class PricingService
{
    public const PRICING_VERSION = 'xaf-v1';
    public const MAX_PASSENGERS = 10;

    public function calculate(
        int $ticketPrice,
        int $passengerCount,
        int $serviceFeePerPassenger,
        int $gatewayRateBps,
    ): PricingBreakdown {
        if ($ticketPrice < 0 || $serviceFeePerPassenger < 0) {
            throw new \InvalidArgumentException('Le prix et les frais doivent être des montants XAF positifs ou nuls.');
        }
        if ($passengerCount < 1 || $passengerCount > self::MAX_PASSENGERS) {
            throw new \InvalidArgumentException(sprintf('Le nombre de passagers doit être compris entre 1 et %d.', self::MAX_PASSENGERS));
        }
        if ($gatewayRateBps < 0 || $gatewayRateBps >= 10_000) {
            throw new \InvalidArgumentException('Le taux passerelle doit être compris entre 0 et 9999 points de base.');
        }

        $perPassengerBase = $ticketPrice + $serviceFeePerPassenger;
        if ($perPassengerBase < $ticketPrice || $perPassengerBase > intdiv(PHP_INT_MAX, $passengerCount)) {
            throw new \OverflowException('Le montant de base dépasse la capacité de calcul XAF.');
        }

        $ticketAmount = $ticketPrice * $passengerCount;
        $serviceFeeAmount = $serviceFeePerPassenger * $passengerCount;
        $baseAmount = $perPassengerBase * $passengerCount;
        $denominator = 10_000 - $gatewayRateBps;
        $whole = intdiv($baseAmount, $denominator);

        if ($whole > intdiv(PHP_INT_MAX, 10_000)) {
            throw new \OverflowException('Le total dépasse la capacité de calcul XAF.');
        }

        $totalAmount = $whole * 10_000;
        $remainder = $baseAmount % $denominator;
        $fraction = intdiv($remainder * 10_000 + $denominator - 1, $denominator);
        if ($totalAmount > PHP_INT_MAX - $fraction) {
            throw new \OverflowException('Le total dépasse la capacité de calcul XAF.');
        }
        $totalAmount += $fraction;

        return new PricingBreakdown(
            ticketAmount: $ticketAmount,
            serviceFeeAmount: $serviceFeeAmount,
            gatewayFeeAmount: $totalAmount - $baseAmount,
            totalAmount: $totalAmount,
            gatewayRateBps: $gatewayRateBps,
        );
    }

    public function parseXafAmount(mixed $value): int
    {
        if (is_int($value)) {
            if ($value < 0) {
                throw new \InvalidArgumentException('Le prix du siège ne peut pas être négatif.');
            }

            return $value;
        }

        if (!is_string($value) || !preg_match('/^(\d+)(?:\.0{1,2})?$/', trim($value), $matches)) {
            throw new \InvalidArgumentException('Le prix du siège doit être un montant entier en XAF.');
        }

        $digits = ltrim($matches[1], '0');
        $digits = $digits === '' ? '0' : $digits;
        $max = (string) PHP_INT_MAX;
        if (strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
            throw new \OverflowException('Le prix du siège dépasse la capacité de calcul XAF.');
        }

        return (int) $digits;
    }
}
