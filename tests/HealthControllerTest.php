<?php

declare(strict_types=1);

namespace App\Tests;

use App\Controller\HealthController;
use App\Service\DatabaseAvailabilityInterface;
use PHPUnit\Framework\TestCase;

final class HealthControllerTest extends TestCase
{
    public function testHealthReturnsOnlyOkWhenDatabaseConnects(): void
    {
        $database = $this->createMock(DatabaseAvailabilityInterface::class);
        $database->expects(self::once())->method('isAvailable')->willReturn(true);

        $response = (new HealthController())($database);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"status":"ok"}', $response->getContent());
    }

    public function testHealthReturnsGenericUnavailableWhenDatabaseIsDown(): void
    {
        $database = $this->createMock(DatabaseAvailabilityInterface::class);
        $database->expects(self::once())->method('isAvailable')->willReturn(false);

        $response = (new HealthController())($database);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('{"status":"unavailable"}', $response->getContent());
    }
}
