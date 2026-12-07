<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class PricingBreakdown
{
    public function __construct(
        public int $ticketAmount,
        public int $serviceFeeAmount,
        public int $gatewayFeeAmount,
        public int $totalAmount,
        public int $gatewayRateBps,
    ) {}
}
