<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\City;
use App\Entity\Admin;
use App\Entity\User;
use App\Repository\CityRepository;
use App\Security\AdminRoleVoter;
use App\Service\AuditLoggerInterface;
use App\Service\CityImageService;
use App\Service\CityImageStorageInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class CityPublicRoutesTest extends KernelTestCase
{
    public function testPublicListRunsThroughRouterForAnonymousAndInvalidBearerRequests(): void
    {
        $city = (new City())
            ->setName('Brazzaville')
            ->setCode('BZV')
            ->setCountry('Congo')
            ->setIsActive(1)
            ->setShowOnSite(true);
        $repository = $this->createMock(CityRepository::class);
        $repository->method('findActivePublicPage')->willReturn([$city]);
        $repository->method('countActiveForSite')->willReturn(1);

        $anonymous = $this->request('GET', '/api/public/cities', [], $repository);
        $invalidBearer = $this->request(
            'GET',
            '/api/public/cities',
            ['HTTP_AUTHORIZATION' => 'Bearer invalid'],
            $repository,
        );

        foreach ([$anonymous, $invalidBearer] as $response) {
            self::assertSame(Response::HTTP_OK, $response->getStatusCode());
            $payload = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(
                ['id', 'name', 'code', 'country', 'imageUrl'],
                array_keys($payload['data'][0]),
            );
            self::assertTrue($payload['data'][0]['imageUrl'] === null);
        }
    }

    public function testPublicListPreservesConfiguredOrderThroughRouter(): void
    {
        $firstByOrder = $this->publicCity(2, 'Alpha', 1);
        $secondByOrder = $this->publicCity(1, 'Zeta', 2);
        $firstWithoutOrder = $this->publicCity(3, 'Zulu', null);
        $secondWithoutOrder = $this->publicCity(4, 'Beta', null);

        $repository = $this->createMock(CityRepository::class);
        $repository->method('findActivePublicPage')->willReturn([
            $firstByOrder,
            $secondByOrder,
            $firstWithoutOrder,
            $secondWithoutOrder,
        ]);
        $repository->method('countActiveForSite')->willReturn(4);

        $response = $this->request('GET', '/api/public/cities', [], $repository);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([2, 1, 3, 4], array_column($payload['data'], 'id'));
    }

    public function testPublicImageRouteChecksVisibilityHeadersAndEtagThroughRouter(): void
    {
        $city = (new City())
            ->setName('Brazzaville')
            ->setIsActive(1)
            ->setShowOnSite(true)
            ->setImagePath(str_repeat('a', 64) . '.webp')
            ->setImageUpdatedAt(new \DateTimeImmutable('2026-10-26T12:00:00.123456+00:00'));
        $repository = $this->createMock(CityRepository::class);
        $repository->method('find')->with(1)->willReturn($city);
        $storage = $this->createMock(CityImageStorageInterface::class);
        $storage->method('read')->with($city->getImagePath())->willReturn('webp-image-data');
        $imageService = new CityImageService(
            $storage,
            $this->createMock(AuditLoggerInterface::class),
            $this->createMock(EntityManagerInterface::class),
            new NullLogger(),
        );

        $response = $this->request('GET', '/api/public/cities/1/image', [], $repository, $imageService);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('image/webp', $response->headers->get('Content-Type'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame(86400, $response->getMaxAge());
        self::assertStringContainsString('public', (string) $response->headers->get('Cache-Control'));
        self::assertSame('webp-image-data', $response->getContent());
        self::assertNotEmpty($response->getEtag());

        $notModified = $this->request(
            'GET',
            '/api/public/cities/1/image',
            ['HTTP_IF_NONE_MATCH' => $response->getEtag()],
            $repository,
            $imageService,
        );
        self::assertSame(Response::HTTP_NOT_MODIFIED, $notModified->getStatusCode());

        $city->setIsActive(0);
        $hidden = $this->request('GET', '/api/public/cities/1/image', [], $repository, $imageService);
        self::assertSame(Response::HTTP_NOT_FOUND, $hidden->getStatusCode());

        $city->setIsActive(1)->setShowOnSite(false);
        $notVisible = $this->request('GET', '/api/public/cities/1/image', [], $repository, $imageService);
        self::assertSame(Response::HTTP_NOT_FOUND, $notVisible->getStatusCode());

        $city->setShowOnSite(true)->setImagePath(null);
        $withoutImage = $this->request('GET', '/api/public/cities/1/image', [], $repository, $imageService);
        self::assertSame(Response::HTTP_NOT_FOUND, $withoutImage->getStatusCode());
    }

    public function testApiPlatformCityCollectionAndWritesRemainProtectedThroughRouter(): void
    {
        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->request('GET', '/api/cities')->getStatusCode());
        self::assertSame(
            Response::HTTP_UNAUTHORIZED,
            $this->request('POST', '/api/cities', [], null, null, '{}')->getStatusCode(),
        );
        self::assertSame(
            Response::HTTP_UNAUTHORIZED,
            $this->request('GET', '/api/cities/1')->getStatusCode(),
        );
    }

    public function testBulkVisibilityLimitAndAdminRolesThroughRouter(): void
    {
        $payload = json_encode(array_fill(0, 101, [
            'id' => 1,
            'showOnSite' => true,
            'siteDisplayOrder' => 0,
        ]), JSON_THROW_ON_ERROR);

        foreach ([
            'MODERATION_ADMIN' => Response::HTTP_UNPROCESSABLE_ENTITY,
            'SUPPORT_ADMIN' => Response::HTTP_FORBIDDEN,
            'FINANCE_ADMIN' => Response::HTTP_FORBIDDEN,
        ] as $role => $expectedStatus) {
            $response = $this->request(
                'PATCH',
                '/api/admin/cities/site-visibility',
                ['CONTENT_TYPE' => 'application/json'],
                null,
                null,
                $payload,
                $role,
            );
            self::assertSame($expectedStatus, $response->getStatusCode(), $role);
        }
    }

    private function request(
        string $method,
        string $uri,
        array $server = [],
        ?CityRepository $repository = null,
        ?CityImageService $imageService = null,
        string $content = '',
        ?string $adminRole = null,
    ): Response {
        static::ensureKernelShutdown();
        $kernel = static::bootKernel();
        $container = static::getContainer();
        if ($repository !== null) {
            $container->set(CityRepository::class, $repository);
        }
        if ($imageService !== null) {
            $container->set(CityImageService::class, $imageService);
        }
        if ($adminRole !== null) {
            $admin = (new Admin())->setAdminRole($adminRole)->setStatus('active');
            $user = (new User())->setAdmin($admin);
            $container->get('security.token_storage')->setToken(
                new UsernamePasswordToken($user, 'api', ['ROLE_ADMIN']),
            );
        }

        return $kernel->handle(Request::create($uri, $method, server: $server, content: $content));
    }

    private function publicCity(int $id, string $name, ?int $siteDisplayOrder): City
    {
        $city = (new City())
            ->setName($name)
            ->setCode(strtoupper(substr($name, 0, 3)))
            ->setCountry('Congo')
            ->setIsActive(1)
            ->setShowOnSite(true)
            ->setSiteDisplayOrder($siteDisplayOrder);
        (new \ReflectionProperty(City::class, 'id'))->setValue($city, $id);

        return $city;
    }
}
