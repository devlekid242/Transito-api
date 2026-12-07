<?php

declare(strict_types=1);

namespace App\Tests;

use App\Migration\XafIntegerBackfillGuard;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;

final class XafIntegerBackfillGuardTest extends TestCase
{
    #[DoesNotPerformAssertions]
    public function testIntegralValuesCanBeBackfilled(): void
    {
        XafIntegerBackfillGuard::assertRowsAreIntegral('wallets', 'available_balance', [
            ['id' => 1, 'amount' => '0.00'],
            ['id' => 2, 'amount' => '500'],
        ]);
    }

    public function testFractionalRowsFailWithEveryRowListed(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('wallets.available_balance');
        $this->expectExceptionMessage('id=12 value=10.50');
        $this->expectExceptionMessage('id=19 value=0.25');

        XafIntegerBackfillGuard::assertRowsAreIntegral('wallets', 'available_balance', [
            ['id' => 12, 'amount' => '10.50'],
            ['id' => 19, 'amount' => '0.25'],
        ]);
    }
}
