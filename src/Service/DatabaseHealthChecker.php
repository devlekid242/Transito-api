<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;

final class DatabaseHealthChecker implements DatabaseAvailabilityInterface
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function isAvailable(): bool
    {
        try {
            $this->connection->executeQuery('SELECT 1')->free();
            return true;
        } catch (Exception) {
            return false;
        }
    }
}
