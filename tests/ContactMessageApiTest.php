<?php

declare(strict_types=1);

namespace App\Tests;

use App\Controller\Admin\AdminContactMessageController;
use App\Controller\PublicContactMessageController;
use App\Entity\Admin;
use App\Entity\ContactMessage;
use App\Entity\User;
use App\Security\AdminRoleVoter;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validation;

final class ContactMessageApiTest extends TestCase
{
    public function testValidPublicSubmissionIsStoredWithHashedIpAndReturnsMinimalResponse(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())
            ->method('persist')
            ->with(self::callback(static function (ContactMessage $message): bool {
                return $message->getName() === 'Ada Lovelace'
                    && $message->getStatus() === ContactMessage::STATUS_NEW
                    && $message->getIpHash() === hash('sha256', '203.0.113.10')
                    && $message->getIpHash() !== '203.0.113.10'
                    && strlen((string) $message->getUserAgent()) === 512;
            }));
        $entityManager->expects(self::once())->method('flush');

        $response = $this->publicController($entityManager)->submit($this->request($this->validPayload(), '203.0.113.10'));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('{"success":true}', $response->getContent());
    }

    public function testValidationErrorsAreReturnedByFieldWithoutPersisting(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');

        $payload = $this->validPayload();
        $payload['email'] = 'not-an-email';
        $payload['subject'] = "Injection\r\nBcc: recipient@example.invalid\n";
        $payload['message'] = 'short';
        $response = $this->publicController($entityManager)->submit($this->request($payload));

        self::assertSame(422, $response->getStatusCode());
        $errors = json_decode((string) $response->getContent(), true)['errors'];
        self::assertArrayHasKey('email', $errors);
        self::assertArrayHasKey('subject', $errors);
        self::assertArrayHasKey('message', $errors);
    }

    public function testFilledHoneypotReturnsAcceptedWithoutStorageOrRateLimitConsumption(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');
        $limiter = new ContactMessageInMemoryRateLimiterFactory(0);
        $controller = $this->publicController($entityManager, $limiter);

        $response = $controller->submit($this->request(['website' => 'automated submission']));

        self::assertSame(202, $response->getStatusCode());
        self::assertSame([], $limiter->consumed);
    }

    public function testIpRateLimitReturnsTooManyRequests(): void
    {
        $limiter = new ContactMessageInMemoryRateLimiterFactory(1);
        $controller = $this->publicController($this->createMock(EntityManagerInterface::class), $limiter);
        $request = $this->request($this->validPayload(), '203.0.113.11');

        self::assertSame(201, $controller->submit($request)->getStatusCode());
        $response = $controller->submit($request);

        self::assertSame(429, $response->getStatusCode());
        self::assertTrue($response->headers->has('Retry-After'));
    }

    public function testPersistenceErrorReturnsGenericMessageWithoutExceptionDetails(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('flush')->willThrowException(new class('internal database detail') extends \RuntimeException implements DBALException {});
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'Échec de l’enregistrement d’un message de contact.',
            self::callback(static fn (array $context): bool => isset($context['exceptionClass'])
                && is_a($context['exceptionClass'], \RuntimeException::class, true)),
        );

        $response = $this->publicController($entityManager, null, $logger)->submit($this->request($this->validPayload()));

        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString('internal database detail', (string) $response->getContent());
        self::assertStringContainsString('Une erreur est survenue.', (string) $response->getContent());
    }

    public function testPayloadLimitReturnsTooLarge(): void
    {
        $controller = $this->publicController($this->createMock(EntityManagerInterface::class));
        $request = Request::create('/api/public/contact', 'POST', [], [], [], [], str_repeat('x', 8193));

        self::assertSame(413, $controller->submit($request)->getStatusCode());
    }

    public function testAdminEndpointsAreProtectedBySupportVoterAndFinanceRoleIsDenied(): void
    {
        $attributes = (new \ReflectionClass(AdminContactMessageController::class))->getAttributes(IsGranted::class);
        self::assertCount(1, $attributes);
        self::assertSame(AdminRoleVoter::SUPPORT, $attributes[0]->newInstance()->attribute);

        $user = new User();
        $user->setAdmin((new Admin())->setAdminRole('FINANCE_ADMIN')->setStatus('active'));
        $token = $this->createMock(TokenInterface::class);
        $token->method('getUser')->willReturn($user);

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            (new AdminRoleVoter())->vote($token, null, [AdminRoleVoter::SUPPORT]),
        );
    }

    public function testPublicRouteIsDeclaredWithPostMethod(): void
    {
        $method = new \ReflectionMethod(PublicContactMessageController::class, 'submit');
        $attributes = $method->getAttributes(Route::class);
        self::assertCount(1, $attributes);
        self::assertSame(['POST'], $attributes[0]->newInstance()->getMethods());
        self::assertSame('/api/public/contact', (new \ReflectionClass(PublicContactMessageController::class))
            ->getAttributes(Route::class)[0]->newInstance()->getPath());
    }

    private function publicController(
        ?EntityManagerInterface $entityManager = null,
        ?ContactMessageInMemoryRateLimiterFactory $limiter = null,
        ?LoggerInterface $logger = null,
    ): PublicContactMessageController {
        return new PublicContactMessageController(
            $entityManager ?? $this->createMock(EntityManagerInterface::class),
            Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
            $limiter ?? new ContactMessageInMemoryRateLimiterFactory(5),
            $this->createMock(MailerInterface::class),
            $logger ?? $this->createMock(LoggerInterface::class),
            '',
            'noreply@example.invalid',
            'Transito',
        );
    }

    private function request(array $payload, string $ip = '203.0.113.10'): Request
    {
        return Request::create(
            '/api/public/contact',
            'POST',
            [],
            [],
            [],
            ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => str_repeat('a', 600)],
            json_encode($payload, JSON_THROW_ON_ERROR),
        );
    }

    private function validPayload(): array
    {
        return [
            'name' => 'Ada Lovelace',
            'email' => 'ada@example.invalid',
            'subject' => 'Question sur le service',
            'message' => 'Je souhaite obtenir des informations supplémentaires.',
        ];
    }
}

final class ContactMessageInMemoryRateLimiterFactory implements RateLimiterFactoryInterface
{
    /** @var array<string, int> */
    public array $consumed = [];

    public function __construct(private readonly int $limit) {}

    public function create(?string $key = null): LimiterInterface
    {
        return new ContactMessageInMemoryRateLimiter($this, $key ?? '', $this->limit);
    }
}

final class ContactMessageInMemoryRateLimiter implements LimiterInterface
{
    public function __construct(
        private readonly ContactMessageInMemoryRateLimiterFactory $factory,
        private readonly string $key,
        private readonly int $limit,
    ) {}

    public function reserve(int $tokens = 1, ?float $maxTime = null): \Symfony\Component\RateLimiter\Reservation
    {
        throw new \LogicException('Not used by this test.');
    }

    public function consume(int $tokens = 1): RateLimit
    {
        $count = ($this->factory->consumed[$this->key] ?? 0) + $tokens;
        $this->factory->consumed[$this->key] = $count;

        return new RateLimit(
            max(0, $this->limit - $count),
            new \DateTimeImmutable('+60 seconds'),
            $count <= $this->limit,
            $this->limit,
        );
    }

    public function reset(): void
    {
        $this->factory->consumed[$this->key] = 0;
    }
}
