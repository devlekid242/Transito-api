<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\PricingService;
use PHPUnit\Framework\TestCase;

final class PricingServiceTest extends TestCase
{
    private PricingService $pricingService;

    protected function setUp(): void
    {
        $this->pricingService = new PricingService();
    }

    public function testOnePassengerGrossUpRoundsOnceAtTheEnd(): void
    {
        $price = $this->pricingService->calculate(10_000, 1, 500, 400);

        self::assertSame(10_000, $price->ticketAmount);
        self::assertSame(500, $price->serviceFeeAmount);
        self::assertSame(438, $price->gatewayFeeAmount);
        self::assertSame(10_938, $price->totalAmount);
    }

    public function testTwoPassengersApplyServiceFeePerPassenger(): void
    {
        $price = $this->pricingService->calculate(10_000, 2, 500, 400);

        self::assertSame(20_000, $price->ticketAmount);
        self::assertSame(1_000, $price->serviceFeeAmount);
        self::assertSame(875, $price->gatewayFeeAmount);
        self::assertSame(21_875, $price->totalAmount);
    }

    public function testZeroAmountsAndZeroRateRemainIntegerXaf(): void
    {
        $zero = $this->pricingService->calculate(0, 1, 0, 400);
        $noGatewayFee = $this->pricingService->calculate(1, 1, 0, 0);

        self::assertSame(0, $zero->totalAmount);
        self::assertSame(1, $noGatewayFee->totalAmount);
        self::assertSame(0, $noGatewayFee->gatewayFeeAmount);
    }

    public function testLargeAmountsAndEverySupportedPassengerCountAreExact(): void
    {
        for ($passengers = 1; $passengers <= 10; ++$passengers) {
            $price = $this->pricingService->calculate(1_000_000_000, $passengers, 500, 400);
            $base = (1_000_000_000 + 500) * $passengers;

            self::assertSame($price->totalAmount, $price->ticketAmount + $price->serviceFeeAmount + $price->gatewayFeeAmount);
            self::assertGreaterThanOrEqual(intdiv($base * 10_000 + 9_599, 9_600), $price->totalAmount);
        }
    }

    public function testOneXafSeatPriceIsAcceptedAndGrossedUp(): void
    {
        $price = $this->pricingService->calculate(1, 1, 0, 400);

        self::assertSame(2, $price->totalAmount);
        self::assertSame(1, $price->gatewayFeeAmount);
    }

    public function testRejectsInvalidPassengerCountRateAndFractionalXaf(): void
    {
        foreach ([
            fn() => $this->pricingService->calculate(1, 0, 0, 400),
            fn() => $this->pricingService->calculate(1, 11, 0, 400),
            fn() => $this->pricingService->calculate(1, 1, 0, 10_000),
            fn() => $this->pricingService->parseXafAmount('1.50'),
        ] as $invalidInput) {
            try {
                $invalidInput();
                self::fail('Expected invalid pricing input to throw.');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testRejectsOverflowInsteadOfUsingFloatingPoint(): void
    {
        $this->expectException(\OverflowException::class);
        $this->pricingService->calculate(PHP_INT_MAX, 2, 0, 400);
    }
}
