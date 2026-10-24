<?php

declare(strict_types=1);

namespace App\Service\Otp;

final class PhoneNumberNormalizer
{
    public function normalize(?string $phoneNumber): ?string
    {
        if ($phoneNumber === null) {
            return null;
        }

        $phone = preg_replace('/[\s().-]+/', '', trim($phoneNumber)) ?? '';
        if ($phone === '') {
            return null;
        }

        if (str_starts_with($phone, '00')) {
            $phone = '+' . substr($phone, 2);
        }
        if (str_starts_with($phone, '242')) {
            $phone = '+' . $phone;
        }
        if (preg_match('/^0[0-9]{8}$/', $phone)) {
            $phone = '+242' . $phone;
        }

        return preg_match('/^\+242[0-9]{9}$/', $phone) ? $phone : null;
    }
}
