<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\PawaPayCallbackEvent;

interface PawaPayCallbackSettlementInterface
{
    public function processCallback(PawaPayCallbackEvent $event): string;

    public function markCallbackNeedsAttention(PawaPayCallbackEvent $event, string $reason): void;
}
