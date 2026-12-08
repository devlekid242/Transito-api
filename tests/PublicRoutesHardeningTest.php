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

    public function testApplicationDocumentEnumerationRequiresUploadToken(): void
    {
        $client = static::createClient();
        $client->request('POST', '/api/public/enrollment/123/documents');

        self::assertResponseStatusCodeSame(401);
        self::assertStringNotContainsString('filePath', (string) $client->getResponse()->getContent());
    }

    public function testApplicationDocumentDownloadRouteRequiresAuthentication(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/admin/application-documents/123/file');

        self::assertContains($client->getResponse()->getStatusCode(), [401, 403]);
    }

    public function testGenericApiPlatformDocumentRoutesAreNotRegistered(): void
    {
        $client = static::createClient();
        $routes = static::getContainer()->get('router')->getRouteCollection();

        self::assertNull($routes->get('api_application_documents_list'));
        self::assertNull($routes->get('api_application_documents_detail'));
    }
}
