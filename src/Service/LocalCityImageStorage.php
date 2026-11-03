<?php

declare(strict_types=1);

namespace App\Service;

final class LocalCityImageStorage implements CityImageStorageInterface
{
    public function __construct(private readonly string $directory) {}

    public function write(string $filename, string $contents): void
    {
        $path = $this->path($filename);
        if (!is_dir($this->directory) && !mkdir($this->directory, 0750, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Unable to create private city image storage.');
        }

        $handle = fopen($path, 'xb');
        if ($handle === false) {
            throw new \RuntimeException('Unable to create private city image file.');
        }

        try {
            $written = 0;
            $length = strlen($contents);
            while ($written < $length) {
                $count = fwrite($handle, substr($contents, $written));
                if ($count === false || $count === 0) {
                    throw new \RuntimeException('Unable to write private city image file.');
                }
                $written += $count;
            }
        } catch (\Throwable $exception) {
            fclose($handle);
            @unlink($path);
            throw $exception;
        }

        fclose($handle);
        chmod($path, 0640);
    }

    public function read(string $filename): ?string
    {
        $path = $this->path($filename);
        if (!is_file($path) || is_link($path)) {
            return null;
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new \RuntimeException('Unable to read private city image file.');
        }

        return $contents;
    }

    public function delete(string $filename): void
    {
        $path = $this->path($filename);
        if (is_file($path) && !is_link($path) && !unlink($path)) {
            throw new \RuntimeException('Unable to delete private city image file.');
        }
    }

    private function path(string $filename): string
    {
        if (!preg_match('/^[a-f0-9]{64}\.(?:webp|jpg)$/', $filename)) {
            throw new \InvalidArgumentException('Invalid private city image key.');
        }

        return rtrim($this->directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $filename;
    }
}
