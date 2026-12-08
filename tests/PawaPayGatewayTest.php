<?php

declare(strict_types=1);

namespace App\Tests;

use App\Enum\PaymentProvider;
use App\Service\MobileMoney\MobileMoneyException;
use App\Service\MobileMoney\MobileMoneyStatus;
use App\Service\MobileMoney\PawaPayFailureMessageMapper;
use App\Service\MobileMoney\PawaPayGateway;
use App\Service\MobileMoney\PawaPayRejectedException;
use App\Service\MobileMoney\PaymentProviderResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class PawaPayGatewayTest extends TestCase
{
    private const DEPOSIT_ID = 'f4401bd2-1568-4140-bf2d-eb77d2b2b639';

    public function testAcceptedDepositSendsIntegerXafAndSelectedProvider(): void
    {
        $captured = [];
        $responses = [
            $this->jsonResponse(200, $this->activeConfiguration()),
            $this->jsonResponse(200, $this->availability()),
            $this->jsonResponse(200, ['depositId' => self::DEPOSIT_ID, 'status' => 'ACCEPTED']),
        ];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured, &$responses): MockResponse {
            $captured[] = [$method, $url, $options];
            return array_shift($responses);
        });
        $gateway = $this->gateway($client);

        $gateway->assertDepositAllowed(10938);
        $gateway->requestToPay(self::DEPOSIT_ID, '10938', '06 345 6789', self::DEPOSIT_ID);

        self::assertSame('POST', $captured[2][0]);
        self::assertSame('https://api.sandbox.pawapay.io/v2/deposits', $captured[2][1]);
        foreach ($captured as [, $url]) {
            self::assertSame('api.sandbox.pawapay.io', parse_url($url, PHP_URL_HOST));
        }
        $body = json_decode($captured[2][2]['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('10938', $body['amount']);
        self::assertSame('XAF', $body['currency']);
        self::assertSame('COG', $body['country']);
        self::assertSame('242063456789', $body['payer']['accountDetails']['phoneNumber']);
        self::assertSame(PaymentProvider::MTN_MOMO_COG->value, $body['payer']['accountDetails']['provider']);
        self::assertSame(self::DEPOSIT_ID, $body['depositId']);
    }

    public function testRejectedDepositSurfacesFrenchFailureCode(): void
    {
        $client = new MockHttpClient([
            $this->jsonResponse(200, $this->activeConfiguration()),
            $this->jsonResponse(200, $this->availability()),
            $this->jsonResponse(200, [
                'depositId' => self::DEPOSIT_ID,
                'status' => 'REJECTED',
                'failureReason' => ['failureCode' => 'INSUFFICIENT_BALANCE', 'failureMessage' => 'Do not expose this.'],
            ]),
        ]);
        $gateway = $this->gateway($client);
        $gateway->assertDepositAllowed(10938);

        try {
            $gateway->requestToPay(self::DEPOSIT_ID, '10938', '242063456789', self::DEPOSIT_ID);
            self::fail('A rejected deposit must be explicit.');
        } catch (PawaPayRejectedException $exception) {
            self::assertSame('INSUFFICIENT_BALANCE', $exception->getFailureCode());
            self::assertSame('Le solde de votre portefeuille Mobile Money est insuffisant.', $exception->getMessage());
            self::assertStringNotContainsString('Do not expose this.', $exception->getMessage());
        }
    }

    public function testHttp400RejectedDepositIsDefinitivelyMapped(): void
    {
        $gateway = $this->gateway(new MockHttpClient([
            $this->jsonResponse(400, [
                'depositId' => self::DEPOSIT_ID,
                'status' => 'REJECTED',
                'failureReason' => ['failureCode' => 'INVALID_INPUT', 'failureMessage' => 'Do not expose this.'],
            ]),
        ]));

        try {
            $gateway->requestToPay(self::DEPOSIT_ID, '10938', '242063456789', self::DEPOSIT_ID);
            self::fail('A documented HTTP 400 rejection must be definitive.');
        } catch (PawaPayRejectedException $exception) {
            self::assertSame('INVALID_INPUT', $exception->getFailureCode());
            self::assertStringNotContainsString('Do not expose this.', $exception->getMessage());
        }
    }

    public function testDuplicateIgnoredIsNotTreatedAsFailure(): void
    {
        $client = new MockHttpClient([
            $this->jsonResponse(200, ['depositId' => self::DEPOSIT_ID, 'status' => 'DUPLICATE_IGNORED']),
        ]);
        $this->gateway($client)->requestToPay(self::DEPOSIT_ID, '10938', '242063456789', self::DEPOSIT_ID);
        self::assertTrue(true);
    }

    public function testUnknownServerErrorRemainsAnAmbiguousPendingOutcome(): void
    {
        $gateway = $this->gateway(new MockHttpClient([
            $this->jsonResponse(500, [
                'failureReason' => ['failureCode' => 'UNKNOWN_ERROR', 'failureMessage' => 'Do not expose this.'],
            ]),
        ]));

        try {
            $gateway->requestToPay(self::DEPOSIT_ID, '10938', '242063456789', self::DEPOSIT_ID);
            self::fail('An unknown server outcome must trigger a status check path.');
        } catch (MobileMoneyException $exception) {
            self::assertSame(500, $exception->getHttpStatusCode());
            self::assertStringNotContainsString('Do not expose this.', $exception->getMessage());
        }
    }

    public function testBoundsAndClosedProviderAreRejectedBeforeDeposit(): void
    {
        $boundsGateway = $this->gateway(new MockHttpClient([
            $this->jsonResponse(200, $this->activeConfiguration()),
        ]));
        try {
            $boundsGateway->assertDepositAllowed(200001);
            self::fail('Amounts above the configured limit must be refused.');
        } catch (PawaPayRejectedException $exception) {
            self::assertSame('AMOUNT_OUT_OF_BOUNDS', $exception->getFailureCode());
        }

        $closed = $this->availability();
        $closed[0]['providers'][0]['operationTypes'][0]['status'] = 'CLOSED';
        $closedGateway = $this->gateway(new MockHttpClient([
            $this->jsonResponse(200, $this->activeConfiguration()),
            $this->jsonResponse(200, $closed),
        ]));
        try {
            $closedGateway->assertDepositAllowed(10938);
            self::fail('A closed provider must be refused.');
        } catch (PawaPayRejectedException $exception) {
            self::assertSame('PROVIDER_TEMPORARILY_UNAVAILABLE', $exception->getFailureCode());
        }
    }

    public function testStatusMappingIncludesCompletedFailedNotFoundAndUnknown(): void
    {
        foreach ([
            ['COMPLETED', MobileMoneyStatus::SUCCESS, null],
            ['FAILED', MobileMoneyStatus::FAILED, 'PAYMENT_NOT_APPROVED'],
            ['IN_RECONCILIATION', MobileMoneyStatus::PENDING, null],
            ['ACCEPTED', MobileMoneyStatus::PENDING, null],
            ['UNRECOGNIZED', MobileMoneyStatus::NEEDS_ATTENTION, null],
        ] as [$providerStatus, $expectedStatus, $expectedReason]) {
            $gateway = $this->gateway(new MockHttpClient([
                $this->jsonResponse(200, [
                    'status' => 'FOUND',
                    'data' => $this->deposit($providerStatus),
                ]),
            ]));

            $status = $gateway->getCollectionStatus(self::DEPOSIT_ID);
            self::assertSame($expectedStatus, $status->status);
            self::assertSame($expectedReason, $status->reason);
        }

        $notFound = $this->gateway(new MockHttpClient([
            $this->jsonResponse(200, ['status' => 'NOT_FOUND']),
        ]))->getCollectionStatus(self::DEPOSIT_ID);
        self::assertSame(MobileMoneyStatus::FAILED, $notFound->status);
        self::assertSame('NOT_FOUND', $notFound->reason);
    }

    public function testPredictProviderNormalizesLocalCongolesePhoneNumber(): void
    {
        $capturedBody = null;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedBody): MockResponse {
            $capturedBody = json_decode($options['body'], true, 512, JSON_THROW_ON_ERROR);
            return $this->jsonResponse(200, [
                'country' => 'COG',
                'provider' => PaymentProvider::AIRTEL_COG->value,
                'phoneNumber' => '242063456789',
            ]);
        });

        $prediction = $this->gateway($client)->predictProvider('+242 06 345 6789');
        self::assertSame(['phoneNumber' => '242063456789', 'provider' => PaymentProvider::AIRTEL_COG->value], $prediction);
        self::assertSame(['phoneNumber' => '242063456789'], $capturedBody);
    }

    public function testProductionHostIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PawaPayGateway(
            new MockHttpClient(),
            new PaymentProviderResolver(),
            new PawaPayFailureMessageMapper(),
            PaymentProvider::MTN_MOMO_COG->value,
            'https://api.pawapay.io',
            'sandbox-token',
            '',
            '',
        );
    }

    public function testRedirectCannotSendRequestsToAnotherHost(): void
    {
        $requests = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options];
            return new MockResponse('', [
                'http_code' => 302,
                'response_headers' => ['Location: https://api.pawapay.io/v2/predict-provider'],
            ]);
        });

        try {
            $this->gateway($client)->predictProvider('242063456789');
            self::fail('A redirect response must not be followed.');
        } catch (MobileMoneyException) {
            self::assertCount(1, $requests);
            self::assertSame('api.sandbox.pawapay.io', parse_url($requests[0][1], PHP_URL_HOST));
            self::assertSame(0, $requests[0][2]['max_redirects']);
        }
    }

    private function gateway(MockHttpClient $client): PawaPayGateway
    {
        return new PawaPayGateway(
            $client,
            new PaymentProviderResolver(),
            new PawaPayFailureMessageMapper(),
            PaymentProvider::MTN_MOMO_COG->value,
            'https://api.sandbox.pawapay.io',
            'sandbox-token',
            '',
            '',
        );
    }

    private function activeConfiguration(): array
    {
        return [
            'signatureConfiguration' => ['signedRequestsOnly' => false],
            'countries' => [[
                'country' => 'COG',
                'providers' => [[
                    'provider' => PaymentProvider::MTN_MOMO_COG->value,
                    'currencies' => [[
                        'currency' => 'XAF',
                        'operationTypes' => [
                            'DEPOSIT' => [
                                'decimalsInAmount' => 'NONE',
                                'minTransactionLimit' => '1',
                                'maxTransactionLimit' => '200000',
                            ],
                        ],
                    ]],
                ]],
            ]],
        ];
    }

    private function availability(): array
    {
        return [[
            'country' => 'COG',
            'providers' => [[
                'provider' => PaymentProvider::MTN_MOMO_COG->value,
                'operationTypes' => [[
                    'operationType' => 'DEPOSIT',
                    'status' => 'OPERATIONAL',
                ]],
            ]],
        ]];
    }

    private function deposit(string $status): array
    {
        $deposit = [
            'depositId' => self::DEPOSIT_ID,
            'status' => $status,
            'amount' => '10938',
            'currency' => 'XAF',
            'country' => 'COG',
            'payer' => [
                'type' => 'MMO',
                'accountDetails' => [
                    'phoneNumber' => '242063456789',
                    'provider' => PaymentProvider::MTN_MOMO_COG->value,
                ],
            ],
            'providerTransactionId' => 'provider-transaction',
        ];
        if ($status === 'FAILED') {
            $deposit['failureReason'] = ['failureCode' => 'PAYMENT_NOT_APPROVED'];
        }

        return $deposit;
    }

    private function jsonResponse(int $statusCode, array $body): MockResponse
    {
        return new MockResponse(json_encode($body, JSON_THROW_ON_ERROR), ['http_code' => $statusCode]);
    }
}
