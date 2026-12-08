<?php

declare(strict_types=1);

namespace App\Service;

final class DatabaseServerVersionMatcher
{
    public static function matches(string $configuredVersion, string $actualVersion): bool
    {
        $configuredIsMariaDb = preg_match('/\Amariadb[- ]?/i', $configuredVersion) === 1;
        $actualIsMariaDb = stripos($actualVersion, 'mariadb') !== false;
        if ($configuredVersion === '' || $configuredIsMariaDb !== $actualIsMariaDb) {
            return false;
        }

        $configuredMajor = preg_match('/\A(?:mariadb[- ]?)?(\d+)/i', $configuredVersion, $configuredMatch) === 1
            ? $configuredMatch[1]
            : null;
        $actualMajor = preg_match('/\A(\d+)/', $actualVersion, $actualMatch) === 1
            ? $actualMatch[1]
            : null;

        return $configuredMajor !== null && $configuredMajor === $actualMajor;
    }
}
