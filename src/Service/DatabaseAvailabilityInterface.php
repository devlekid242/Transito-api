<?php

declare(strict_types=1);

namespace App\Service;

interface DatabaseAvailabilityInterface
{
    public function isAvailable(): bool;
}
