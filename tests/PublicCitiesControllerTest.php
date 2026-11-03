<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use App\Controller\CityController;
use App\Controller\PublicCityImageController;
use App\Controller\Admin\AdminCityController;
use App\Entity\Admin;
use App\Entity\Agency;
use App\Entity\City;
use App\Entity\User;
use App\Repository\CityRepository;
use App\Security\AdminRoleVoter;
use Doctrine\ORM\Mapping as ORM;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Yaml\Yaml;

final class PublicCitiesControllerTest extends TestCase
{
    public function testAnonymousCityListContainsOnlyActiveWhitelistedFieldsAndPagination(): void
    {
        $activeCity = (new City())
            ->setName('Brazzaville')
            ->setCode('BZV')
            ->setCountry('Congo')
            ->setIsActive(1)
            ->setShowOnSite(true);
        $repository = $this->createMock(CityRepository::class);
        $repository->expects(self::once())->method('findActivePublicPage')->with(100, 0)->willReturn([$activeCity]);
        $repository->expects(self::once())->method('countActiveForSite')->willReturn(1);

        $response = $this->controller($repository)->getCities(Request::create('/api/public/cities'));
        $body = json_decode((string) $response->getContent(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['id' => null, 'name' => 'Brazzaville', 'code' => 'BZV', 'country' => 'Congo', 'imageUrl' => null],
            $body['data'][0],
        );
        self::assertSame(['limit' => 100, 'offset' => 0, 'total' => 1], $body['pagination']);
        self::assertSame('max-age=300, public', $response->headers->get('Cache-Control'));
        self::assertNotEmpty($response->getEtag());
    }

    public function testInactiveCitiesAreNotReturnedByThePublicEndpoint(): void
    {
        $activeCity = (new City())->setName('Brazzaville')->setIsActive(1)->setShowOnSite(true);
        $repository = $this->createMock(CityRepository::class);
        $repository->expects(self::once())
            ->method('findActivePublicPage')
            ->with(100, 0)
            ->willReturn([$activeCity]);
        $repository->expects(self::once())->method('countActiveForSite')->willReturn(1);

        $response = $this->controller($repository)->getCities(Request::create('/api/public/cities'));
        $body = json_decode((string) $response->getContent(), true);

        self::assertCount(1, $body['data']);
        self::assertSame('Brazzaville', $body['data'][0]['name']);
    }

    public function testPaginationQueryParametersAreApplied(): void
    {
        $repository = $this->createMock(CityRepository::class);
        $repository->expects(self::once())->method('findActivePublicPage')->with(25, 50)->willReturn([]);
        $repository->expects(self::once())->method('countActiveForSite')->willReturn(80);

        $response = $this->controller($repository)->getCities(Request::create('/api/public/cities?limit=25&offset=50'));
        $body = json_decode((string) $response->getContent(), true);

        self::assertSame(['limit' => 25, 'offset' => 50, 'total' => 80], $body['pagination']);
    }

    public function testInvalidPaginationIsRejected(): void
    {
        $repository = $this->createMock(CityRepository::class);
        $repository->expects(self::never())->method('findActivePublicPage');

        $response = $this->controller($repository)->getCities(Request::create('/api/public/cities?limit=101'));

        self::assertSame(400, $response->getStatusCode());
    }

    public function testMatchingEtagReturnsNotModified(): void
    {
        $repository = $this->createMock(CityRepository::class);
        $repository->method('findActivePublicPage')->willReturn([]);
        $repository->method('countActiveForSite')->willReturn(0);
        $controller = $this->controller($repository);

        $firstResponse = $controller->getCities(Request::create('/api/public/cities'));
        $request = Request::create('/api/public/cities');
        $request->headers->set('If-None-Match', $firstResponse->getEtag());

        $secondResponse = $controller->getCities($request);

        self::assertSame(304, $secondResponse->getStatusCode());
        self::assertSame('max-age=300, public', $secondResponse->headers->get('Cache-Control'));
    }

    public function testListEtagChangesWhenOrderImageOrSelectionChanges(): void
    {
        $city = (new City())
            ->setName('Brazzaville')
            ->setIsActive(1)
            ->setShowOnSite(true)
            ->setSiteDisplayOrder(1)
            ->setImagePath(str_repeat('a', 64) . '.webp')
            ->setImageUpdatedAt(new \DateTimeImmutable('2026-10-26T12:00:00.100000+00:00'));
        $repository = $this->createMock(CityRepository::class);
        $repository->method('findActivePublicPage')->willReturnOnConsecutiveCalls([$city], [$city], [$city], []);
        $repository->method('countActiveForSite')->willReturnOnConsecutiveCalls(1, 1, 1, 0);
        $controller = $this->controller($repository);

        $initial = $controller->getCities(Request::create('/api/public/cities'));
        $city->setSiteDisplayOrder(2);
        $reordered = $controller->getCities(Request::create('/api/public/cities'));
        $city->setImageUpdatedAt(new \DateTimeImmutable('2026-10-26T12:00:00.200000+00:00'));
        $imageUpdated = $controller->getCities(Request::create('/api/public/cities'));
        $city->setShowOnSite(false);
        $selectionChanged = $controller->getCities(Request::create('/api/public/cities'));

        self::assertNotSame($initial->getEtag(), $reordered->getEtag());
        self::assertNotSame($reordered->getEtag(), $imageUpdated->getEtag());
        self::assertNotSame($imageUpdated->getEtag(), $selectionChanged->getEtag());
    }

    public function testApiPlatformCityReadsRequireAuthenticationAndAdminWritesRemainProtected(): void
    {
        $resource = $this->apiResource(City::class);
        $collection = $this->operationOfType($resource, GetCollection::class);
        self::assertSame("is_granted('IS_AUTHENTICATED_FULLY')", $collection->getSecurity());

        $item = $this->operationOfType($resource, Get::class);
        self::assertSame("is_granted('IS_AUTHENTICATED_FULLY')", $item->getSecurity());

        $post = $this->operationOfType($resource, Post::class);
        self::assertSame("is_granted('ROLE_ADMIN')", $post->getSecurity());
        self::assertCount(1, (new \ReflectionClass(City::class))->getAttributes(ORM\Entity::class));
    }

    public function testPublicCityRouteAndSecurityAreScopedToDedicatedPath(): void
    {
        $method = new \ReflectionMethod(CityController::class, 'getCities');
        $route = $method->getAttributes(Route::class)[0]->newInstance();
        self::assertSame('/api/public/cities', $route->getPath());
        self::assertSame('api_public_cities_list', $route->getName());
        self::assertSame(['GET'], $route->getMethods());

        $security = Yaml::parseFile(dirname(__DIR__) . '/config/packages/security.yaml')['security'];
        $publicRuleIndex = null;
        $apiRuleIndex = null;
        foreach ($security['access_control'] as $index => $rule) {
            if ($rule['path'] === '^/api/public/cities$') {
                $publicRuleIndex = $index;
                self::assertSame(['GET'], $rule['methods']);
                self::assertSame('PUBLIC_ACCESS', $rule['roles']);
            }
            self::assertNotSame('^/api/cities$', $rule['path']);
            if ($rule['path'] === '^/api') {
                $apiRuleIndex = $index;
            }
        }
        self::assertNotNull($publicRuleIndex);
        self::assertNotNull($apiRuleIndex);
        self::assertLessThan($apiRuleIndex, $publicRuleIndex);
        self::assertSame('^/api/public/cities$', $security['firewalls']['public_cities']['pattern']);
        self::assertTrue($security['firewalls']['public_cities']['stateless']);

        $imageAccessRule = null;
        foreach ($security['access_control'] as $index => $rule) {
            if ($rule['path'] === '^/api/public/cities/\\d+/image$') {
                $imageAccessRule = $index;
                self::assertSame(['GET'], $rule['methods']);
                self::assertSame('PUBLIC_ACCESS', $rule['roles']);
            }
        }
        self::assertNotNull($imageAccessRule);
        self::assertLessThan($apiRuleIndex, $imageAccessRule);
        self::assertSame('^/api/public/cities/\\d+/image$', $security['firewalls']['public_city_images']['pattern']);
    }

    public function testChangingGlobalActivationDoesNotChangeSiteVisibility(): void
    {
        $city = (new City())->setShowOnSite(true)->setIsActive(1);
        $city->setIsActive(0);
        self::assertTrue($city->isShowOnSite());
    }

    public function testCityImageEndpointsAndAdminRoutesAreExplicitlyScoped(): void
    {
        $publicImageMethod = new \ReflectionMethod(PublicCityImageController::class, 'show');
        $publicImageRoute = $publicImageMethod->getAttributes(Route::class)[0]->newInstance();
        self::assertSame('/api/public/cities/{id}/image', $publicImageRoute->getPath());
        self::assertSame('\d+', $publicImageRoute->getRequirements()['id']);
        self::assertSame(['GET'], $publicImageRoute->getMethods());

        $adminAttributes = (new \ReflectionClass(AdminCityController::class))->getAttributes(IsGranted::class);
        self::assertCount(1, $adminAttributes);
        self::assertSame(AdminRoleVoter::MODERATION, $adminAttributes[0]->newInstance()->attribute);

        $voter = new AdminRoleVoter();
        foreach ([
            'SUPPORT_ADMIN' => VoterInterface::ACCESS_DENIED,
            'FINANCE_ADMIN' => VoterInterface::ACCESS_DENIED,
            'MODERATION_ADMIN' => VoterInterface::ACCESS_GRANTED,
            'SUPER_ADMIN' => VoterInterface::ACCESS_GRANTED,
        ] as $role => $expected) {
            $user = (new User())->setAdmin((new Admin())->setAdminRole($role)->setStatus('active'));
            $token = new UsernamePasswordToken($user, 'api', ['ROLE_ADMIN']);
            self::assertSame($expected, $voter->vote($token, null, [AdminRoleVoter::MODERATION]), $role);
        }
    }

    public function testOrphanedActiveAgencyRouteIsRemoved(): void
    {
        foreach ($this->apiResource(Agency::class)->getOperations() as $operation) {
            self::assertNotSame('/agencies/active', $operation->getUriTemplate());
        }
    }

    private function controller(CityRepository $repository): CityController
    {
        $serializer = new Serializer([
            new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader())),
        ]);
        $controller = new CityController($repository, $serializer);
        $controller->setContainer(new Container());

        return $controller;
    }

    private function apiResource(string $entity): ApiResource
    {
        $attributes = (new \ReflectionClass($entity))->getAttributes(ApiResource::class);
        self::assertCount(1, $attributes);

        return $attributes[0]->newInstance();
    }

    private function operationOfType(ApiResource $resource, string $class): object
    {
        foreach ($resource->getOperations() as $operation) {
            if ($operation instanceof $class) {
                return $operation;
            }
        }

        self::fail(sprintf('No operation of type %s was configured.', $class));
    }
}
