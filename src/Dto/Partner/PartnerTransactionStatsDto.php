<?php

namespace App\Dto\Partner;

final readonly class PartnerTransactionStatsDto
{
    public function __construct(
        private array $transactionStats,
    ) {}

    public function toArray(): array
    {
        return ['transactionStats' => $this->transactionStats];
    }
}
