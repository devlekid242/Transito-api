<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\MobileMoney\AirtelMoneyGateway;
use App\Service\MobileMoney\MobileMoneyException;
use App\Service\MobileMoney\MtnMomoGateway;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class MobileMoneyTransferHttpStatusTest extends TestCase
{
    public function testMtnTransferPreservesDefinitiveAndAmbiguousHttpStatuses(): void
    {
        foreach ([400, 409] as $httpStatus) {
            $gateway = new MtnMomoGateway(
                new MockHttpClient([$this->jsonResponse($httpStatus, ['message' => 'provider response'])]),
                new ArrayAdapter(),
                new NullLogger(),
                'https://mtn.invalid',
                'sandbox',
                'collection-key',
                'collection-user',
                'collection-api-key',
                'disbursement-key',
                'disbursement-user',
                'disbursement-api-key',
            );

            $this->assertCallSurfacesStatusCode($gateway, '/disbursement/v1_0/transfer', 202, $httpStatus);
        }
    }

    public function testAirtelTransferPreservesDefinitiveAndAmbiguousHttpStatuses(): void
    {
        foreach ([400, 409] as $httpStatus) {
            $gateway = new AirtelMoneyGateway(
                new MockHttpClient([$this->jsonResponse($httpStatus, ['message' => 'provider response'])]),
                new ArrayAdapter(),
                new NullLogger(),
                'https://airtel.invalid',
                'client-id',
                'client-secret',
                'CG',
                'XAF',
            );

            $this->assertCallSurfacesStatusCode($gateway, '/standard/v1/disbursements/', 200, $httpStatus);
        }
    }

    private function assertCallSurfacesStatusCode(
        object $gateway,
        string $path,
        int $expectedStatus,
        int $providerStatus,
    ): void {
        $call = new \ReflectionMethod($gateway, 'call');

        try {
            $call->invoke($gateway, 'POST', $path, ['expectedStatus' => [$expectedStatus]]);
            self::fail('Expected the provider HTTP error to be surfaced.');
        } catch (\ReflectionException $exception) {
            throw $exception;
        } catch (MobileMoneyException $exception) {
            self::assertSame($providerStatus, $exception->getHttpStatusCode());
        }
    }

    private function jsonResponse(int $statusCode, array $body): MockResponse
    {
        return new MockResponse(
            json_encode($body, JSON_THROW_ON_ERROR),
            [
                'http_code' => $statusCode,
                'response_headers' => ['content-type' => 'application/json'],
            ],
        );
    }
}
