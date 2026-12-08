<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\DatabaseHealthChecker;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

final class DatabaseHealthCheckerTest extends TestCase
{
    public function testHealthCheckSucceedsAgainstAnAvailableDatabase(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        self::assertTrue((new DatabaseHealthChecker($connection))->isAvailable());
    }

    public function testHealthCheckFailsAgainstAnUnavailableLocalDatabasePort(): void
    {
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_mysql',
            'host' => '127.0.0.1',
            'port' => 1,
            'dbname' => 'health_check_unavailable',
            'user' => 'unused',
            'password' => 'unused',
            'driverOptions' => [\PDO::ATTR_TIMEOUT => 1],
        ]);

        self::assertFalse((new DatabaseHealthChecker($connection))->isAvailable());
    }
}
