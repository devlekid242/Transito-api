<?php

namespace App\Tests;

use App\Service\Otp\ConfiguredOtpSender;
use App\Service\Otp\DevelopmentOtpJournalSender;
use App\Service\Otp\OtpRequestLimiter;
use App\Service\Otp\PhoneNumberNormalizer;
use App\Service\Otp\TwilioWhatsAppOtpSender;
use App\Service\TwilioService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Reservation;

final class OtpDeliveryTest extends TestCase
{
    public function testPhoneNumberIsNormalizedForDelivery(): void
    {
        $normalizer = new PhoneNumberNormalizer();
        $twilio = $this->createMock(TwilioService::class);
        $twilio->expects(self::once())
            ->method('sendWhatsApp')
            ->with('+242060000001', self::callback(static fn (string $message): bool => str_contains($message, '123456')))
            ->willReturn(true);

        $sender = new ConfiguredOtpSender(
            new TwilioWhatsAppOtpSender($twilio, $this->createMock(LoggerInterface::class), 'dev', ''),
            new DevelopmentOtpJournalSender($this->createMock(LoggerInterface::class), 'dev'),
            $this->createMock(LoggerInterface::class),
            $normalizer,
            'dev',
            'whatsapp',
            null,
        );

        self::assertSame('+242060000001', $normalizer->normalize('00242 060 000 001'));
        $phoneNumber = $normalizer->normalize('060 000 001');
        self::assertSame('+242060000001', $phoneNumber);
        self::assertTrue($sender->send($phoneNumber, '123456'));
    }

    public function testDevelopmentJournalWritesCodeWithoutSending(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('info')
            ->with('Code OTP de développement généré.', [
                'phoneNumber' => '+242060000001',
                'code' => '123456',
            ]);

        $twilio = $this->createMock(TwilioService::class);
        $twilio->expects(self::never())->method('sendWhatsApp');
        $sender = new ConfiguredOtpSender(
            new TwilioWhatsAppOtpSender($twilio, $logger, 'dev', ''),
            new DevelopmentOtpJournalSender($logger, 'dev'),
            $logger,
            new PhoneNumberNormalizer(),
            'dev',
            'development_log',
            null,
        );

        self::assertTrue($sender->send('+242060000001', '123456'));
    }

    public function testProductionRejectsDevelopmentJournalAndTestRedirect(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('critical');
        $normalizer = new PhoneNumberNormalizer();
        $developmentSender = new DevelopmentOtpJournalSender($logger, 'prod');
        self::assertFalse($developmentSender->send('+242060000001', '123456'));

        $this->expectException(\LogicException::class);
        new ConfiguredOtpSender(
            new TwilioWhatsAppOtpSender(
                $this->createMock(TwilioService::class),
                $logger,
                'prod',
                'test-template-id',
            ),
            $developmentSender,
            $logger,
            $normalizer,
            'prod',
            'whatsapp',
            '+242060000002',
        );
    }

    public function testProductionRejectsJournalMode(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('critical');

        $this->expectException(\LogicException::class);
        new ConfiguredOtpSender(
            new TwilioWhatsAppOtpSender(
                $this->createMock(TwilioService::class),
                $logger,
                'prod',
                'test-template-id',
            ),
            new DevelopmentOtpJournalSender($logger, 'prod'),
            $logger,
            new PhoneNumberNormalizer(),
            'prod',
            'development_log',
            null,
        );
    }

    public function testProductionRequiresApprovedAuthenticationTemplate(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('critical');
        $twilio = $this->createMock(TwilioService::class);
        $twilio->expects(self::never())->method('sendWhatsAppTemplate');

        $sender = new TwilioWhatsAppOtpSender($twilio, $logger, 'prod', '');
        self::assertFalse($sender->send('+242060000001', '123456'));
    }

    public function testRequestLimiterEnforcesPhoneIpAndDailyLimits(): void
    {
        $phoneHourly = new InMemoryRateLimiterFactory(2);
        $ipHourly = new InMemoryRateLimiterFactory(1);
        $phoneDaily = new InMemoryRateLimiterFactory(1);
        $limiter = new OtpRequestLimiter($phoneHourly, $ipHourly, $phoneDaily);

        self::assertNull($limiter->consume('+242060000001', '192.0.2.1'));
        self::assertNotNull($limiter->consume('+242060000001', '192.0.2.2'));
        self::assertNotNull($limiter->consume('+242060000002', '192.0.2.1'));
        self::assertNotNull($limiter->consume('+242060000003', '192.0.2.1'));
    }
}

final class InMemoryRateLimiterFactory implements RateLimiterFactoryInterface
{
    /** @var array<string, int> */
    public array $consumed = [];

    public function __construct(private readonly int $limit) {}

    public function create(?string $key = null): LimiterInterface
    {
        return new InMemoryRateLimiter($this, $key ?? '', $this->limit);
    }
}

final class InMemoryRateLimiter implements LimiterInterface
{
    public function __construct(
        private readonly InMemoryRateLimiterFactory $factory,
        private readonly string $key,
        private readonly int $limit,
    ) {}

    public function reserve(int $tokens = 1, ?float $maxTime = null): Reservation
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
