<?php

declare(strict_types=1);

namespace App\Tests;

use App\Controller\HealthController;
use App\Service\DatabaseAvailabilityInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PublicRoutesHardeningTest extends WebTestCase
{
    public function testHealthEndpointIsPublicAndContainsNoDetails(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/health');

        self::assertResponseIsSuccessful();
        self::assertSame(['status' => 'ok'], json_decode((string) $client->getResponse()->getContent(), true));
    }

    public function testHealthEndpointReturnsSanitizedUnavailableResponseWhenDatabaseIsDown(): void
    {
        $database = $this->createMock(DatabaseAvailabilityInterface::class);
        $database->method('isAvailable')->willReturn(false);

        $response = (new HealthController())->__invoke($database);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(['status' => 'unavailable'], json_decode((string) $response->getContent(), true));
    }

    public function testApiDocumentationRequiresAuthentication(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/docs');

        self::assertContains($client->getResponse()->getStatusCode(), [401, 403]);
    }

    public function testApiContextsRequireAuthentication(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/contexts/JobRun');

        self::assertContains($client->getResponse()->getStatusCode(), [401, 403]);
    }
}
