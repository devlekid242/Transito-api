<?php

namespace App\Tests;

use App\Service\MobileMoney\MobileMoneyException;
use App\Service\MobileMoney\MobileMoneyGatewayFactory;
use App\Service\MobileMoney\MobileMoneyGatewayInterface;
use App\Service\MobileMoney\PaymentProviderResolver;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class MobileMoneyGatewayFactoryTest extends TestCase
{
    public function testProductionRejectsSandboxConfiguration(): void
    {
        $this->expectException(MobileMoneyException::class);
        $this->expectExceptionMessage('sandbox/UAT est interdit');

        $this->createFactory('prod', 'https://sandbox.example.invalid', 'sandbox', 'EUR');
    }

    public function testProductionRejectsSandboxTargetWithProductionBaseUrl(): void
    {
        $this->expectException(MobileMoneyException::class);
        $this->expectExceptionMessage('sandbox/UAT est interdit');

        $this->createFactory('prod', 'https://api.example.invalid', 'sandbox', 'EUR');
    }

    public function testProductionRejectsUatBaseUrlWithProductionTarget(): void
    {
        $this->expectException(MobileMoneyException::class);
        $this->expectExceptionMessage('sandbox/UAT est interdit');

        $this->createFactory('prod', 'https://api.uat.example.invalid', 'region-x', 'XAF');
    }

    public function testProductionAcceptsProductionConfiguration(): void
    {
        $factory = $this->createFactory('prod', 'https://api.example.invalid', 'region-x', 'XAF');

        self::assertInstanceOf(MobileMoneyGatewayInterface::class, $factory->get('MTN_MOMO'));
    }

    public function testDevelopmentAcceptsSandboxConfiguration(): void
    {
        $factory = $this->createFactory('dev', 'https://sandbox.example.invalid', 'sandbox', 'EUR');

        self::assertInstanceOf(MobileMoneyGatewayInterface::class, $factory->get('MTN_MOMO'));
    }

    public function testRejectsCurrencyThatDoesNotMatchGatewayEnvironment(): void
    {
        $this->expectException(MobileMoneyException::class);
        $this->expectExceptionMessage('Devise MTN Mobile Money incohérente');

        $this->createFactory('prod', 'https://api.example.invalid', 'region-x', 'EUR');
    }

    public function testSandboxRejectsProductionCurrency(): void
    {
        $this->expectException(MobileMoneyException::class);
        $this->expectExceptionMessage('Devise MTN Mobile Money incohérente');

        $this->createFactory('dev', 'https://sandbox.example.invalid', 'sandbox', 'XAF');
    }

    private function createFactory(
        string $environment,
        string $baseUrl,
        string $targetEnvironment,
        string $currency,
    ): MobileMoneyGatewayFactory {
        $gateway = $this->createMock(MobileMoneyGatewayInterface::class);
        $gateway->method('getOperatorCode')->willReturn('MTN_MOMO');

        return new MobileMoneyGatewayFactory(
            [$gateway],
            new PaymentProviderResolver(),
            $environment,
            $baseUrl,
            $targetEnvironment,
            $currency,
            $this->createMock(LoggerInterface::class),
        );
    }
}
