<?php

declare(strict_types=1);

namespace App\Tests;

use App\Controller\EnrollmentController;
use App\Entity\Application;
use App\Entity\City;
use App\Repository\ApplicationRepository;
use App\Repository\CityRepository;
use App\Service\FileUploadService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping as ORM;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validation;

final class EnrollmentControllerTest extends TestCase
{
    public function testValidApplicationIsStoredAndReturnsCreatedResponse(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $storedApplication = null;
        $entityManager->expects(self::once())
            ->method('persist')
            ->with(self::callback(static function (Application $application) use (&$storedApplication): bool {
                $storedApplication = $application;
                return $application->getCity() === 'Brazzaville'
                    && $application->getRoutesPlanned() === ['Brazzaville – Pointe-Noire'];
            }));
        $entityManager->expects(self::once())->method('flush');

        $response = $this->controller($entityManager)->submitApplication($this->request($this->validPayload()));
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(201, $response->getStatusCode());
        self::assertTrue($payload['success']);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $payload['documentUploadToken']);
        self::assertSame(
            hash('sha256', $payload['documentUploadToken']),
            $storedApplication->getDocumentUploadTokenHash(),
        );
        self::assertGreaterThan(
            new \DateTimeImmutable(),
            $storedApplication->getDocumentUploadTokenExpiresAt(),
        );
        self::assertSame($storedApplication->getReference(), $payload['applicationReference']);
    }

    #[DataProvider('invalidPayloads')]
    public function testInvalidFieldsReturn422WithFieldSpecificErrors(array $changes, string $field): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');
        $payload = array_replace($this->validPayload(), $changes);

        $response = $this->controller($entityManager)->submitApplication($this->request($payload));

        self::assertSame(422, $response->getStatusCode());
        self::assertArrayHasKey($field, json_decode((string) $response->getContent(), true)['errors']);
    }

    public static function invalidPayloads(): iterable
    {
        yield 'agency name required' => [['agencyName' => ''], 'agencyName'];
        yield 'agency name max length' => [['agencyName' => str_repeat('a', 101)], 'agencyName'];
        yield 'representative required' => [['legalRepresentative' => ''], 'legalRepresentative'];
        yield 'representative max length' => [['legalRepresentative' => str_repeat('a', 101)], 'legalRepresentative'];
        yield 'email required' => [['email' => ''], 'email'];
        yield 'email invalid' => [['email' => 'not-an-email'], 'email'];
        yield 'email max length' => [['email' => str_repeat('a', 172) . '@test.invalid'], 'email'];
        yield 'phone required' => [['phone' => ''], 'phone'];
        yield 'phone invalid' => [['phone' => 'telephone'], 'phone'];
        yield 'phone max length' => [['phone' => str_repeat('1', 21)], 'phone'];
        yield 'city required' => [['city' => ''], 'city'];
        yield 'city max length' => [['city' => str_repeat('a', 51)], 'city'];
        yield 'fleet size must be integer' => [['fleetSize' => '2'], 'fleetSize'];
        yield 'fleet size positive' => [['fleetSize' => 0], 'fleetSize'];
        yield 'routes must be array' => [['routesPlanned' => 'Brazzaville - Pointe-Noire'], 'routesPlanned'];
        yield 'routes minimum count' => [['routesPlanned' => []], 'routesPlanned'];
        yield 'routes maximum count' => [['routesPlanned' => array_fill(0, 11, 'Route valide')], 'routesPlanned'];
        yield 'route must be text' => [['routesPlanned' => [12]], 'routesPlanned'];
        yield 'route minimum length' => [['routesPlanned' => ['x']], 'routesPlanned'];
        yield 'route maximum length' => [['routesPlanned' => [str_repeat('x', 81)]], 'routesPlanned'];
        yield 'description minimum length' => [['description' => str_repeat('x', 49)], 'description'];
        yield 'description maximum length' => [['description' => str_repeat('x', 2001)], 'description'];
        yield 'honeypot must be text' => [['website' => 12], 'website'];
    }

    public function testHoneypotReturnsAcceptedWithoutCheckingOrStoringApplication(): void
    {
        $applications = $this->createMock(ApplicationRepository::class);
        $applications->expects(self::never())->method('hasPendingByEmail');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');
        $limiter = new EnrollmentTestRateLimiterFactory(false);

        $response = $this->controller($entityManager, $applications, null, $limiter)
            ->submitApplication($this->request(['website' => 'spam']));

        self::assertSame(202, $response->getStatusCode());
        self::assertSame('{"success":true}', $response->getContent());
        self::assertSame([], $limiter->consumedKeys);
    }

    public function testUnknownOrInactiveCityIsRejected(): void
    {
        $cities = $this->createMock(CityRepository::class);
        $cities->expects(self::once())->method('findActiveByName')->with('Brazzaville')->willReturn(null);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');

        $response = $this->controller($entityManager, null, $cities)
            ->submitApplication($this->request($this->validPayload()));

        self::assertSame(422, $response->getStatusCode());
        self::assertArrayHasKey('city', json_decode((string) $response->getContent(), true)['errors']);
    }

    public function testRateLimitReturns429AndRetryAfter(): void
    {
        $limiter = new EnrollmentTestRateLimiterFactory(false, 0);
        $response = $this->controller(null, null, null, $limiter)
            ->submitApplication($this->request($this->validPayload()));

        self::assertSame(429, $response->getStatusCode());
        self::assertTrue($response->headers->has('Retry-After'));
        self::assertSame(['203.0.113.25'], $limiter->consumedKeys);
    }

    public function testNumericApplicationIdWithoutUploadTokenIsRejectedBeforeLookup(): void
    {
        $applications = $this->createMock(ApplicationRepository::class);
        $applications->expects(self::never())->method('findByReference');

        $response = $this->controller(null, $applications)->uploadDocuments(
            '123',
            Request::create('/api/public/enrollment/123/documents', 'POST'),
        );

        self::assertSame(401, $response->getStatusCode());
    }

    public function testUnknownAndExpiredUploadTokensAreRejected(): void
    {
        $token = bin2hex(random_bytes(32));
        $application = (new Application())
            ->setDocumentUploadTokenHash(hash('sha256', 'another-token'))
            ->setDocumentUploadTokenExpiresAt(new \DateTimeImmutable('+1 hour'));
        $applications = $this->createMock(ApplicationRepository::class);
        $applications->method('findByReference')->willReturn($application);
        $request = Request::create('/api/public/enrollment/APP-REF/documents', 'POST', server: [
            'HTTP_X_ENROLLMENT_UPLOAD_TOKEN' => $token,
        ]);

        $response = $this->controller(null, $applications)->uploadDocuments('APP-REF', $request);

        self::assertSame(404, $response->getStatusCode());

        $application->setDocumentUploadTokenHash(hash('sha256', $token))
            ->setDocumentUploadTokenExpiresAt(new \DateTimeImmutable('-1 second'));
        $response = $this->controller(null, $applications)->uploadDocuments('APP-REF', $request);

        self::assertSame(404, $response->getStatusCode());
    }

    public function testValidUploadTokenAllowsDocumentsWithoutReturningPublicFileUrl(): void
    {
        $token = bin2hex(random_bytes(32));
        $application = (new Application())
            ->setReference('APP-REF')
            ->setDocumentUploadTokenHash(hash('sha256', $token))
            ->setDocumentUploadTokenExpiresAt(new \DateTimeImmutable('+1 hour'));
        $applications = $this->createMock(ApplicationRepository::class);
        $applications->expects(self::once())->method('findByReference')->with('APP-REF')->willReturn($application);
        $tempPath = tempnam(sys_get_temp_dir(), 'enrollment-upload-');
        self::assertNotFalse($tempPath);
        file_put_contents($tempPath, '%PDF-1.4 test');
        $uploadedFile = new UploadedFile($tempPath, 'legal.pdf', 'text/plain', null, true);

        $document = (new \App\Entity\ApplicationDocument())
            ->setName('legal.pdf')
            ->setType('RCCM')
            ->setSize('13')
            ->setUrl('');
        $uploadService = $this->createMock(FileUploadService::class);
        $uploadService->expects(self::once())->method('validateFileUpload')->with($uploadedFile)->willReturn([
            'valid' => true,
            'errors' => [],
            'mimeType' => 'application/pdf',
        ]);
        $uploadService->expects(self::once())->method('getAllowedDocumentTypes')->willReturn(['RCCM' => 'RCCM']);
        $uploadService->expects(self::once())
            ->method('uploadApplicationDocument')
            ->with($uploadedFile, $application, 'RCCM', null)
            ->willReturn($document);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('persist')->with($application);
        $entityManager->expects(self::once())->method('flush');

        try {
            $response = $this->controller($entityManager, $applications, null, null, null, $uploadService)
                ->uploadDocuments('APP-REF', Request::create(
                    '/api/public/enrollment/APP-REF/documents',
                    'POST',
                    ['document_type' => 'RCCM'],
                    [],
                    ['document' => $uploadedFile],
                    ['HTTP_X_ENROLLMENT_UPLOAD_TOKEN' => $token],
                ));
        } finally {
            @unlink($tempPath);
        }

        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('APP-REF', $payload['data']['applicationReference']);
        self::assertArrayNotHasKey('documents', $payload['data']);
        self::assertSame(1, $payload['data']['documentsCount']);
    }

    public function testPendingDuplicateReturnsNeutralResponseWithoutStorage(): void
    {
        $applications = $this->createMock(ApplicationRepository::class);
        $applications->expects(self::once())
            ->method('hasPendingByEmail')
            ->with('partner@example.invalid')
            ->willReturn(true);
        $applications->expects(self::never())->method('generateReference');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');

        $response = $this->controller($entityManager, $applications)
            ->submitApplication($this->request($this->validPayload()));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('{"success":true}', $response->getContent());
    }

    public function testStatusResponseContainsOnlyStatusAndUpdatedAt(): void
    {
        $application = (new Application())
            ->setStatus('REJECTED')
            ->setUpdatedAt(new \DateTimeImmutable('2026-10-24T10:00:00+00:00'));
        $applications = $this->createMock(ApplicationRepository::class);
        $applications->expects(self::once())->method('findByReference')->with('APP-REFERENCE')->willReturn($application);

        $response = $this->controller(null, $applications)
            ->checkStatus('APP-REFERENCE');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['status', 'updatedAt'],
            array_keys(json_decode((string) $response->getContent(), true)),
        );
        self::assertSame('REJECTED', json_decode((string) $response->getContent(), true)['status']);
    }

    public function testApplicationUpdatedAtIsConfiguredAsLifecycleCallback(): void
    {
        self::assertCount(
            1,
            (new \ReflectionClass(Application::class))->getAttributes(ORM\HasLifecycleCallbacks::class),
        );
        self::assertCount(
            1,
            (new \ReflectionMethod(Application::class, 'setUpdatedAtValue'))->getAttributes(ORM\PreUpdate::class),
        );
    }

    public function testUnexpectedStorageExceptionIsLoggedWithoutLeakingItsMessage(): void
    {
        $applications = $this->createMock(ApplicationRepository::class);
        $applications->method('hasPendingByEmail')->willReturn(false);
        $applications->method('generateReference')->willThrowException(new \RuntimeException('private database detail'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'Échec de la soumission publique d’une candidature partenaire.',
            self::callback(static fn (array $context): bool => isset($context['exceptionClass'])),
        );

        $response = $this->controller(null, $applications, null, null, $logger)
            ->submitApplication($this->request($this->validPayload()));

        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString('private database detail', (string) $response->getContent());
    }

    public function testStatusNotFoundIsNeutralAndMinimal(): void
    {
        $applications = $this->createMock(ApplicationRepository::class);
        $applications->method('findByReference')->willReturn(null);

        $response = $this->controller(null, $applications)->checkStatus('unknown');

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(['message' => 'Candidature introuvable.'], json_decode((string) $response->getContent(), true));
    }

    public function testStatusExceptionIsLoggedAndReturnsGenericError(): void
    {
        $applications = $this->createMock(ApplicationRepository::class);
        $applications->method('findByReference')->willThrowException(new \RuntimeException('private database detail'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'Échec de la lecture du statut d’une candidature partenaire.',
            self::callback(static fn (array $context): bool => isset($context['exceptionClass'])),
        );

        $response = $this->controller(null, $applications, null, null, $logger)->checkStatus('APP-REFERENCE');

        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString('private database detail', (string) $response->getContent());
    }

    private function controller(
        ?EntityManagerInterface $entityManager = null,
        ?ApplicationRepository $applications = null,
        ?CityRepository $cities = null,
        ?EnrollmentTestRateLimiterFactory $limiter = null,
        ?LoggerInterface $logger = null,
        ?FileUploadService $fileUploadService = null,
    ): EnrollmentController {
        if ($cities === null) {
            $city = (new City())->setName('Brazzaville')->setIsActive(1);
            $cities = $this->createMock(CityRepository::class);
            $cities->method('findActiveByName')->willReturn($city);
        }

        $controller = new EnrollmentController(
            $entityManager ?? $this->createMock(EntityManagerInterface::class),
            $this->createMock(SerializerInterface::class),
            $applications ?? $this->createMock(ApplicationRepository::class),
            $fileUploadService ?? $this->createMock(FileUploadService::class),
            Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
            $cities,
            $limiter ?? new EnrollmentTestRateLimiterFactory(),
            new EnrollmentTestRateLimiterFactory(),
            $logger ?? $this->createMock(LoggerInterface::class),
        );
        $controller->setContainer(new Container());

        return $controller;
    }

    private function request(array $payload, string $ip = '203.0.113.25'): Request
    {
        return Request::create(
            '/api/public/enrollment',
            'POST',
            [],
            [],
            [],
            ['REMOTE_ADDR' => $ip],
            json_encode($payload, JSON_THROW_ON_ERROR),
        );
    }

    private function validPayload(): array
    {
        return [
            'agencyName' => 'Agence Exemple',
            'legalRepresentative' => 'Nom Exemple',
            'email' => 'partner@example.invalid',
            'phone' => '+242060000000',
            'city' => 'Brazzaville',
            'fleetSize' => 2,
            'routesPlanned' => ['Brazzaville – Pointe-Noire'],
            'description' => str_repeat('Cette agence souhaite proposer des trajets interurbains. ', 2),
            'website' => '',
        ];
    }
}

final class EnrollmentTestRateLimiterFactory implements RateLimiterFactoryInterface
{
    /** @var list<string> */
    public array $consumedKeys = [];

    public function __construct(public readonly bool $accepted = true, public readonly int $remainingTokens = 2) {}

    public function create(?string $key = null): LimiterInterface
    {
        $factory = $this;
        $key ??= '';
        return new class($factory, $key) implements LimiterInterface {
            public function __construct(
                private readonly EnrollmentTestRateLimiterFactory $factory,
                private readonly string $key,
            ) {}

            public function reserve(int $tokens = 1, ?float $maxTime = null): \Symfony\Component\RateLimiter\Reservation
            {
                throw new \LogicException('Not used by this test.');
            }

            public function consume(int $tokens = 1): RateLimit
            {
                $this->factory->consumedKeys[] = $this->key;

                return new RateLimit(
                    $this->factory->remainingTokens,
                    new \DateTimeImmutable('+60 seconds'),
                    $this->factory->accepted,
                    3,
                );
            }

            public function reset(): void {}
        };
    }
}
