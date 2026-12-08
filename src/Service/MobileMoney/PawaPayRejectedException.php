<?php

declare(strict_types=1);

namespace App\Service\MobileMoney;

final class PawaPayRejectedException extends MobileMoneyException
{
    public function __construct(
        private readonly string $failureCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public function getFailureCode(): string
    {
        return $this->failureCode;
    }
}
