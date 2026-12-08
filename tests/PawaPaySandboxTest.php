<?php

declare(strict_types=1);

namespace App\Tests;

use App\Enum\PaymentProvider;
use App\Service\MobileMoney\MobileMoneyException;
use App\Service\MobileMoney\PawaPayFailureMessageMapper;
use App\Service\MobileMoney\PawaPayGateway;
use App\Service\MobileMoney\PaymentProviderResolver;
use App\Service\MobileMoney\Uuid4Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;

final class PawaPaySandboxTest extends TestCase
{
    #[DataProvider('congoleseTestNumbers')]
    public function testSandboxDepositWithCongoleseTestNumber(string $provider, string $phoneNumber): void
    {
        if (getenv('PAWAPAY_SANDBOX_TEST') !== '1') {
            self::markTestSkipped('Set PAWAPAY_SANDBOX_TEST=1 to initiate an explicit sandbox deposit.');
        }

        $baseUrl = getenv('PAWAPAY_BASE_URL') ?: 'https://api.sandbox.pawapay.io';
        self::assertSame('https://api.sandbox.pawapay.io', $baseUrl);
        $apiToken = (string) getenv('PAWAPAY_API_TOKEN');
        self::assertNotSame('', $apiToken, 'PAWAPAY_API_TOKEN is required for the opt-in sandbox test.');

        $amount = (string) (getenv('PAWAPAY_SANDBOX_TEST_AMOUNT') ?: '1000');
        self::assertMatchesRegularExpression('/^[1-9]\d*$/D', $amount);
        $depositId = Uuid4Generator::generate();
        $gateway = new PawaPayGateway(
            HttpClient::create(),
            new PaymentProviderResolver(),
            new PawaPayFailureMessageMapper(),
            $provider,
            $baseUrl,
            $apiToken,
            (string) (getenv('PAWAPAY_SIGNATURE_PRIVATE_KEY') ?: ''),
            (string) (getenv('PAWAPAY_SIGNATURE_KEY_ID') ?: ''),
        );

        try {
            $gateway->assertDepositAllowed((int) $amount);
            $gateway->requestToPay($depositId, $amount, $phoneNumber, $depositId);
        } catch (MobileMoneyException $exception) {
            self::fail('PawaPay sandbox deposit failed: ' . $exception->getMessage());
        }

        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{string, string}> */
    public static function congoleseTestNumbers(): iterable
    {
        yield 'MTN Congo' => [PaymentProvider::MTN_MOMO_COG->value, '242063456789'];
        yield 'Airtel Congo' => [PaymentProvider::AIRTEL_COG->value, '242053456789'];
    }
}
