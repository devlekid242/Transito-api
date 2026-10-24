<?php

declare(strict_types=1);

namespace App\Service\Otp;

use Psr\Log\LoggerInterface;

final class DevelopmentOtpJournalSender implements OtpSenderInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly string $environment,
    ) {}

    public function send(string $phoneNumber, string $code): bool
    {
        if ($this->environment === 'prod') {
            $this->logger->critical('Le journal OTP de développement est interdit en production.');
            return false;
        }

        $this->logger->info('Code OTP de développement généré.', [
            'phoneNumber' => $phoneNumber,
            'code' => $code,
        ]);

        return true;
    }
}
