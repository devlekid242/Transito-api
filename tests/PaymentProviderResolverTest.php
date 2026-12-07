<?php

declare(strict_types=1);

namespace App\Tests;

use App\Enum\PaymentProvider;
use App\Service\MobileMoney\PaymentProviderResolver;
use PHPUnit\Framework\TestCase;

final class PaymentProviderResolverTest extends TestCase
{
    public function testCanonicalAndHistoricalIdentifiersResolveToOneProvider(): void
    {
        $resolver = new PaymentProviderResolver();

        self::assertSame(PaymentProvider::MTN_MOMO_COG, $resolver->resolve('MTN_MOMO_COG'));
        self::assertSame(PaymentProvider::MTN_MOMO_COG, $resolver->resolve('MTN_MOMO'));
        self::assertSame(PaymentProvider::AIRTEL_COG, $resolver->resolve('AIRTEL_COG'));
        self::assertSame(PaymentProvider::AIRTEL_COG, $resolver->resolve('AIRTEL_MONEY'));
        self::assertSame(PaymentProvider::AIRTEL_COG, $resolver->resolve('AIRTEL_MOMO'));
    }

    public function testUnknownIdentifierIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new PaymentProviderResolver())->resolve('UNKNOWN');
    }
}
