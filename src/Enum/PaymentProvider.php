<?php

declare(strict_types=1);

namespace App\Enum;

enum PaymentProvider: string
{
    case MTN_MOMO_COG = 'MTN_MOMO_COG';
    case AIRTEL_COG = 'AIRTEL_COG';

    public function label(): string
    {
        return match ($this) {
            self::MTN_MOMO_COG => 'MTN Mobile Money',
            self::AIRTEL_COG => 'Airtel Money',
        };
    }
}
