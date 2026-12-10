<?php

namespace App\Service;

use App\Service\Messaging\SmsSenderInterface;
use App\Service\Messaging\WhatsAppSenderInterface;
use Psr\Log\LoggerInterface;

class TwilioService implements WhatsAppSenderInterface, SmsSenderInterface
{
    private string $accountSid;
    private string $authToken;
    private string $whatsappFrom;
    private string $smsFrom;
    private ?\Psr\Log\LoggerInterface $logger;

    public function __construct(
        string $twilioAccountSid,
        string $twilioAuthToken,
        string $twilioWhatsAppFrom,
        ?LoggerInterface $logger = null,
        string $twilioSmsFrom = ''
    ) {
        $this->accountSid = (string) (getenv('TWILIO_ACCOUNT_SID') ? getenv('TWILIO_ACCOUNT_SID') : $twilioAccountSid);
        $this->authToken = (string) (getenv('TWILIO_AUTH_TOKEN') ? getenv('TWILIO_AUTH_TOKEN') : $twilioAuthToken);
        // En version gratuite Twilio, le numéro expéditeur doit être le sandbox WhatsApp de Twilio.
        // En production, on peut remplacer cette valeur par un vrai numéro WhatsApp approuvé.
        $this->whatsappFrom = (string) (getenv('TWILIO_WHATSAPP_FROM') ? getenv('TWILIO_WHATSAPP_FROM') : $twilioWhatsAppFrom);
        // Numéro Twilio dédié au SMS (distinct du numéro/sandbox WhatsApp)
        $this->smsFrom = (string) (getenv('TWILIO_SMS_FROM') ? getenv('TWILIO_SMS_FROM') : $twilioSmsFrom);
        $this->logger = $logger;
    }

    public function sendWhatsApp(string $to, string $message): bool
    {
        return $this->sendWhatsAppMessage($to, ['body' => $message]);
    }

    public function sendWhatsAppTemplate(string $to, string $contentSid, array $contentVariables): bool
    {
        if ($contentSid === '') {
            if ($this->logger) {
                $this->logger->error('Twilio WhatsApp authentication template is not configured.');
            }
            return false;
        }

        return $this->sendWhatsAppMessage($to, [
            'contentSid' => $contentSid,
            'contentVariables' => json_encode($contentVariables, JSON_THROW_ON_ERROR),
        ]);
    }

    private function sendWhatsAppMessage(string $to, array $content): bool
    {
        if (empty($this->accountSid) || empty($this->authToken) || empty($this->whatsappFrom)) {
            if ($this->logger) {
                $this->logger->error('Twilio credentials not configured.');
            }
            return false;
        }

        try {
            $client = new \Twilio\Rest\Client($this->accountSid, $this->authToken);
            $toFormatted = preg_match('/^whatsapp:/', $to) ? $to : 'whatsapp:'.$to;
            $fromFormatted = preg_match('/^whatsapp:/', $this->whatsappFrom) ? $this->whatsappFrom : 'whatsapp:'.$this->whatsappFrom;
            $client->messages->create($toFormatted, ['from' => $fromFormatted] + $content);

            return true;
        } catch (\Throwable $e) {
            if ($this->logger) {
                $this->logger->error(
                    'Twilio WhatsApp message could not be sent: {error} (code {code})',
                    [
                        'error' => $e->getMessage(),
                        'code'  => $e->getCode(),
                    ]
                );
            }
            return false;
        }
    }

    public function sendSms(string $to, string $message): bool
    {
        if (empty($this->accountSid) || empty($this->authToken) || empty($this->smsFrom)) {
            if ($this->logger) {
                $this->logger->error('Twilio SMS credentials not configured.');
            }
            return false;
        }

        try {
            $client = new \Twilio\Rest\Client($this->accountSid, $this->authToken);
            // Le SMS n'utilise pas le préfixe "whatsapp:", on le retire si jamais présent
            $toFormatted = preg_replace('/^whatsapp:/', '', $to);
            $fromFormatted = preg_replace('/^whatsapp:/', '', $this->smsFrom);

            $client->messages->create($toFormatted, [
                'from' => $fromFormatted,
                'body' => $message,
            ]);

            return true;
        } catch (\Throwable $e) {
            if ($this->logger) {
                $this->logger->error('Twilio SMS send error: '.$e->getMessage());
            }
            return false;
        }
    }
}