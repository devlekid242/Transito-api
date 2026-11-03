<?php

declare(strict_types=1);

namespace App\Service;

final class CityImageUploadException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $statusCode,
        public readonly array $fieldErrors = ['image' => []],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
