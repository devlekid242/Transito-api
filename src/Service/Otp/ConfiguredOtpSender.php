<?php

declare(strict_types=1);

namespace App\Service\Otp;

use Psr\Log\LoggerInterface;

final class ConfiguredOtpSender implements OtpSenderInterface
{
    public function __construct(
        private readonly TwilioWhatsAppOtpSender $whatsAppSender,
        private readonly DevelopmentOtpJournalSender $developmentSender,
        private readonly LoggerInterface $logger,
        private readonly PhoneNumberNormalizer $phoneNumberNormalizer,
        private readonly string $environment,
        private readonly string $deliveryMode,
        private readonly ?string $testRedirectPhone,
    ) {
        if ($this->environment === 'prod' && $this->deliveryMode !== 'whatsapp') {
            $this->logger->critical('Le mode journal OTP est interdit en production.');
            throw new \LogicException('Le mode OTP doit être whatsapp en production.');
        }
        if ($this->environment === 'prod' && $this->testRedirectPhone !== null && $this->testRedirectPhone !== '') {
            $this->logger->critical('La redirection OTP de test est interdite en production.');
            throw new \LogicException('La redirection OTP de test est interdite en production.');
        }
        if (!in_array($this->deliveryMode, ['whatsapp', 'development_log'], true)) {
            $this->logger->critical('Mode d’envoi OTP invalide.', ['mode' => $this->deliveryMode]);
            throw new \InvalidArgumentException('Mode d’envoi OTP invalide.');
        }
        if ($this->testRedirectPhone !== null && $this->testRedirectPhone !== '') {
            if ($this->phoneNumberNormalizer->normalize($this->testRedirectPhone) === null) {
                throw new \InvalidArgumentException('Le numéro de redirection OTP de test est invalide.');
            }
        }
    }

    public function send(string $phoneNumber, string $code): bool
    {
        $destination = $this->testRedirectPhone
            ? $this->phoneNumberNormalizer->normalize($this->testRedirectPhone)
            : $phoneNumber;
        if ($destination === null) {
            throw new \LogicException('La destination OTP configurée est invalide.');
        }

        return $this->deliveryMode === 'development_log'
            ? $this->developmentSender->send($destination, $code)
            : $this->whatsAppSender->send($destination, $code);
    }
}
