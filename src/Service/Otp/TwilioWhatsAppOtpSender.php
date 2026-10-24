<?php

declare(strict_types=1);

namespace App\Service\Otp;

use App\Service\TwilioService;
use Psr\Log\LoggerInterface;

final class TwilioWhatsAppOtpSender implements OtpSenderInterface
{
    public function __construct(
        private readonly TwilioService $twilioService,
        private readonly LoggerInterface $logger,
        private readonly string $environment,
        private readonly string $authenticationTemplateSid,
    ) {}

    public function send(string $phoneNumber, string $code): bool
    {
        if ($this->environment === 'prod') {
            if ($this->authenticationTemplateSid === '') {
                $this->logger->critical('Le modèle WhatsApp d’authentification OTP n’est pas configuré.');
                return false;
            }

            return $this->twilioService->sendWhatsAppTemplate(
                $phoneNumber,
                $this->authenticationTemplateSid,
                ['1' => $code],
            );
        }

        return $this->twilioService->sendWhatsApp(
            $phoneNumber,
            sprintf('Votre code Transito est : %s. Il expire dans 5 minutes.', $code),
        );
    }
}
