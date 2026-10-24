<?php

declare(strict_types=1);

namespace App\Service\Otp;

use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final class OtpRequestLimiter
{
    public function __construct(
        private readonly RateLimiterFactoryInterface $phoneHourlyLimiter,
        private readonly RateLimiterFactoryInterface $ipHourlyLimiter,
        private readonly RateLimiterFactoryInterface $phoneDailyLimiter,
    ) {}

    public function consume(string $phoneNumber, ?string $clientIp): ?int
    {
        $limits = [
            [$this->phoneHourlyLimiter, hash('sha256', $phoneNumber)],
            [$this->ipHourlyLimiter, hash('sha256', $clientIp ?: 'unknown')],
            [$this->phoneDailyLimiter, hash('sha256', $phoneNumber)],
        ];

        $retryAfter = null;
        foreach ($limits as [$factory, $key]) {
            $rateLimit = $factory->create($key)->consume();
            if (!$rateLimit->isAccepted()) {
                $seconds = max(1, $rateLimit->getRetryAfter()->getTimestamp() - time());
                $retryAfter = $retryAfter === null ? $seconds : max($retryAfter, $seconds);
            }
        }

        return $retryAfter;
    }
}
