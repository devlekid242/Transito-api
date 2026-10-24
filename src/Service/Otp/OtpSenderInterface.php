<?php

declare(strict_types=1);

namespace App\Service\Otp;

interface OtpSenderInterface
{
    public function send(string $phoneNumber, string $code): bool;
}
