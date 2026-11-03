<?php

declare(strict_types=1);

namespace App\Service;

interface CityImageStorageInterface
{
    public function write(string $filename, string $contents): void;

    public function read(string $filename): ?string;

    public function delete(string $filename): void;
}
