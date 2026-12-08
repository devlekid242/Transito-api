<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\DatabaseServerVersionMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatabaseServerVersionMatcherTest extends TestCase
{
    #[DataProvider('versionPairs')]
    public function testConfiguredFamilyAndMajorVersionMustMatch(
        string $configuredVersion,
        string $actualVersion,
        bool $expected,
    ): void {
        self::assertSame($expected, DatabaseServerVersionMatcher::matches($configuredVersion, $actualVersion));
    }

    public static function versionPairs(): iterable
    {
        yield 'matching MariaDB' => ['mariadb-10.4.32', '10.4.32-MariaDB-1:10.4.32+maria~ubu2004', true];
        yield 'matching MySQL' => ['8.0.32', '8.0.36', true];
        yield 'family differs' => ['8.0.32', '10.4.32-MariaDB', false];
        yield 'major differs' => ['mariadb-10.4.32', '11.4.2-MariaDB', false];
        yield 'missing configured version' => ['', '10.4.32-MariaDB', false];
        yield 'malformed actual version' => ['8.0.32', 'unknown', false];
    }
}
