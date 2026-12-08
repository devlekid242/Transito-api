<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\PawaPayCallbackEvent;
use App\Service\MobileMoney\PawaPayCallbackVerifier;
use App\Service\MobileMoney\PawaPayPublicKeyProvider;
use App\Service\PawaPaySettlementService;
use App\Service\AdminNotificationService;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;

final class PawaPayCallbackVerifierTest extends TestCase
{
    private const DEPOSIT_ID = '4985d482-454d-4ebc-abc9-ad525eef21b6';
    private const CALLBACK_URL = 'https://example.com/callback';
    private const CALLBACK_KEY_ID = 'CALLBACK_TEST_KEY';
    private const CALLBACK_PRIVATE_KEY = <<<'PEM'
-----BEGIN PRIVATE KEY-----
MIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQgikHSHXwAuq6hzXkR
rDx+9q93ZzCHsD6YH1nB9Jnanr2hRANCAASCVEdZPKFkQQhodzX9yPKJR8gQtAWq
VEDecYrbiMz9KabAHvQwGGlBU7lP7hGDgpLyGsKuWI223KNqqCbGIwpk
-----END PRIVATE KEY-----
PEM;
    private const CALLBACK_PUBLIC_KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEglRHWTyhZEEIaHc1/cjyiUfIELQF
qlRA3nGK24jM/SmmwB70MBhpQVO5T+4Rg4KS8hrCrliNttyjaqgmxiMKZA==
-----END PUBLIC KEY-----
PEM;
    private const OFFICIAL_PUBLIC_KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAECYnUzBqAcmlf02uGp2VI7hwfDmZb
tI8pLu4eW+LJ35CyEEzHGJcChXho5Pwt58v1Kl+UfrJ9O/UrOv1TQuVEGA==
-----END PUBLIC KEY-----
PEM;
    private const OFFICIAL_URL = 'https://api.sandbox.pawapay.io/v2/deposits';

    public function testOfficialSignedCallbackVectorVerifies(): void
    {
        self::assertTrue($this->officialVerifier()->verify(
            'POST',
            [
                'content-type' => 'application/json; charset=UTF-8',
                'content-digest' => 'sha-512=:+x4BbZGGksz1OfnYiLzFmxuloipx4ET+6muTwXy/rh5bYv5l0+XDDBqTwdF/AKiyuoh6epotmFXFxfmECUtU8w==:',
                'signature-date' => '2024-05-02T15:36:45.058799Z',
                'signature' => 'sig-pp=:MEUCIHm2Q62D8mshnDauT03AWxoAzlZYFyCTkA8wGw91eSt0AiEAjOt8d2KVlQ2/x5j+hJEapqRFPjxNMpca4VlwvBbmRD0=:',
                'signature-input' => 'sig-pp=("@method" "@authority" "@path" "signature-date" "content-digest" "content-type");alg="ecdsa-p256-sha256";keyid="CUSTOMER_TEST_KEY";created=1714664205;expires=1714664265',
            ],
            $this->officialBody(),
            1714664206,
        ));
    }

    public function testExpiredAndTamperedCallbacksAreRejected(): void
    {
        $verifier = $this->verifier();
        self::assertFalse($verifier->verify('POST', $this->headers(), $this->body(), 1714668412));

        $tamperedHeaders = $this->headers();
        $tamperedHeaders['content-digest'][10] = $tamperedHeaders['content-digest'][10] === 'A' ? 'B' : 'A';
        self::assertFalse($verifier->verify('POST', $tamperedHeaders, $this->body(), 1714668352));

        $tamperedHeaders = $this->headers();
        $tamperedHeaders['signature'] = 'sig-pp=:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA==:';
        self::assertFalse($verifier->verify('POST', $tamperedHeaders, $this->body(), 1714668352));
    }

    public function testUnknownKeyIdTriggersRefreshAndIsRejected(): void
    {
        $headers = $this->headers();
        $headers['signature-input'] = str_replace(self::CALLBACK_KEY_ID, 'UNKNOWN_KEY', $headers['signature-input']);
        self::assertFalse($this->verifier()->verify('POST', $headers, $this->body(), 1714668352));
    }

    public function testProductionPublicKeyHostIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PawaPayPublicKeyProvider(
            new MockHttpClient(),
            new ArrayAdapter(),
            'https://api.pawapay.io',
            'sandbox-token',
        );
    }

    public function testSignatureRequiresPawaPayLabelAlgorithmAndCoveredDigest(): void
    {
        $verifier = $this->verifier();
        $headers = $this->headers();

        $withoutDigestCoverage = $headers;
        $withoutDigestCoverage['signature-input'] = str_replace('"content-digest" ', '', $headers['signature-input']);
        self::assertFalse($verifier->verify('POST', $withoutDigestCoverage, $this->body(), 1714668352));

        $wrongLabel = $headers;
        $wrongLabel['signature-input'] = str_replace('sig-pp=', 'other=', $headers['signature-input']);
        $wrongLabel['signature'] = str_replace('sig-pp=', 'other=', $headers['signature']);
        self::assertFalse($verifier->verify('POST', $wrongLabel, $this->body(), 1714668352));

        $wrongAlgorithm = $headers;
        $wrongAlgorithm['signature-input'] = str_replace(
            'ecdsa-p256-sha256',
            'rsa-pss-sha512',
            $headers['signature-input'],
        );
        self::assertFalse($verifier->verify('POST', $wrongAlgorithm, $this->body(), 1714668352));
    }

    public function testPublicKeyCacheKeysDifferByBaseUrl(): void
    {
        $method = new \ReflectionMethod(PawaPayPublicKeyProvider::class, 'cacheKeyForBaseUrl');
        $method->setAccessible(true);

        self::assertNotSame(
            $method->invoke(null, 'https://api.sandbox.pawapay.io'),
            $method->invoke(null, 'https://api.pawapay.io'),
        );
    }

    public function testPublicKeyFetchDoesNotFollowRedirectOffSandbox(): void
    {
        $requests = [];
        $provider = new PawaPayPublicKeyProvider(
            new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
                $requests[] = [$method, $url, $options];
                return new MockResponse('', [
                    'http_code' => 302,
                    'response_headers' => ['Location: https://api.pawapay.io/v2/public-key/http'],
                ]);
            }),
            new ArrayAdapter(),
            'https://api.sandbox.pawapay.io',
            'sandbox-token',
        );

        try {
            $provider->keysFor('UNKNOWN');
            self::fail('A redirected public-key request must fail closed.');
        } catch (\App\Service\MobileMoney\PawaPayPublicKeyFetchException) {
            self::assertCount(1, $requests);
            self::assertSame('api.sandbox.pawapay.io', parse_url($requests[0][1], PHP_URL_HOST));
            self::assertSame(0, $requests[0][2]['max_redirects']);
        }
    }

    public function testDuplicateSignedCallbacksAreStoredOnce(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement(
            'CREATE TABLE pawapay_callback_events (id INTEGER PRIMARY KEY AUTOINCREMENT, deposit_id VARCHAR(36) NOT NULL, final_status VARCHAR(40) NOT NULL, raw_body TEXT NOT NULL, processing_status VARCHAR(24) NOT NULL, attempt_count INTEGER NOT NULL, received_at DATETIME NOT NULL, UNIQUE (deposit_id, final_status))',
        );
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $controller = new \App\Controller\PawaPayCallbackController($em, $this->verifier());
        $first = $controller($this->request());
        $duplicate = $controller($this->request());

        self::assertSame(200, $first->getStatusCode());
        self::assertSame(200, $duplicate->getStatusCode());
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM pawapay_callback_events'));
        self::assertTrue(json_decode($duplicate->getContent(), true, 512, JSON_THROW_ON_ERROR)['duplicate']);
        $connection->close();
    }

    public function testCallbackForUnknownInternalPaymentRequiresAttention(): void
    {
        $paymentLogs = $this->createMock(EntityRepository::class);
        $paymentLogs->method('findOneBy')->willReturn(null);
        $paymentIntents = $this->createMock(EntityRepository::class);
        $paymentIntents->method('findOneBy')->willReturn(null);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(
            fn (string $entityClass) => $entityClass === \App\Entity\PaymentLog::class
                ? $paymentLogs
                : $paymentIntents,
        );
        $em->expects(self::once())->method('persist');
        $em->expects(self::once())->method('flush');
        $notifications = $this->createMock(AdminNotificationService::class);
        $notifications->expects(self::once())->method('notifyEvent')
            ->with('Dépôt PawaPay à vérifier', self::anything(), 'PAWAPAY_NEEDS_ATTENTION', self::anything());
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('critical');
        $gatewayFactory = (new \ReflectionClass(\App\Service\MobileMoney\PawaPayGatewayFactory::class))
            ->newInstanceWithoutConstructor();
        $paymentSettlement = (new \ReflectionClass(\App\Service\PaymentSettlementService::class))
            ->newInstanceWithoutConstructor();
        $rescheduleSettlement = (new \ReflectionClass(\App\Service\PawaPayRescheduleSettlementService::class))
            ->newInstanceWithoutConstructor();
        $settlement = new PawaPaySettlementService(
            $em,
            $gatewayFactory,
            $paymentSettlement,
            $rescheduleSettlement,
            new \App\Service\MobileMoney\PawaPayFailureMessageMapper(),
            $notifications,
            $logger,
        );
        $event = new PawaPayCallbackEvent(self::DEPOSIT_ID, 'COMPLETED', $this->body());

        self::assertSame('NEEDS_ATTENTION', $settlement->processCallback($event));
        self::assertSame(PawaPayCallbackEvent::STATUS_NEEDS_ATTENTION, $event->getProcessingStatus());
    }

    private function verifier(): PawaPayCallbackVerifier
    {
        $keys = new PawaPayPublicKeyProvider(
            new MockHttpClient([
                new MockResponse(json_encode([['id' => self::CALLBACK_KEY_ID, 'key' => self::CALLBACK_PUBLIC_KEY]], JSON_THROW_ON_ERROR)),
            ]),
            new ArrayAdapter(),
            'https://api.sandbox.pawapay.io',
            'sandbox-token',
        );

        return new PawaPayCallbackVerifier($keys, self::CALLBACK_URL);
    }

    private function officialVerifier(): PawaPayCallbackVerifier
    {
        $keys = new PawaPayPublicKeyProvider(
            new MockHttpClient([
                new MockResponse(json_encode([['id' => 'CUSTOMER_TEST_KEY', 'key' => self::OFFICIAL_PUBLIC_KEY]], JSON_THROW_ON_ERROR)),
            ]),
            new ArrayAdapter(),
            'https://api.sandbox.pawapay.io',
            'sandbox-token',
        );

        return new PawaPayCallbackVerifier($keys, self::OFFICIAL_URL);
    }

    private function request(): Request
    {
        $request = Request::create('/api/payments/pawapay/callback', 'POST', [], [], [], [], $this->body());
        foreach ($this->headers(time()) as $name => $value) {
            $request->headers->set($name, $value);
        }
        return $request;
    }

    private function headers(int $created = 1714668351): array
    {
        $components = '("@method" "@authority" "@path" "signature-date" "content-digest" "content-type")';
        $metadata = ';alg="ecdsa-p256-sha256";keyid="' . self::CALLBACK_KEY_ID . '";created=' . $created . ';expires=' . ($created + 60);
        $digest = 'sha-512=:' . base64_encode(hash('sha512', $this->body(), true)) . ':';
        $signatureDate = gmdate('Y-m-d\TH:i:s\Z', $created);
        $signatureBase = implode("\n", [
            '"@method": POST',
            '"@authority": example.com',
            '"@path": /callback',
            '"signature-date": ' . $signatureDate,
            '"content-digest": ' . $digest,
            '"content-type": application/json',
            '"@signature-params": ' . $components . $metadata,
        ]);
        self::assertTrue(openssl_sign($signatureBase, $signature, self::CALLBACK_PRIVATE_KEY, OPENSSL_ALGO_SHA256));

        return [
            'content-type' => 'application/json',
            'content-digest' => $digest,
            'signature-date' => $signatureDate,
            'signature' => 'sig-pp=:' . base64_encode($signature) . ':',
            'signature-input' => 'sig-pp=' . $components . $metadata,
        ];
    }

    private function officialBody(): string
    {
        return str_replace("\r\n", "\n", <<<'JSON'
{
    "depositId": "d6df5c10-bd43-408c-b622-f10f9eaa568b",
    "amount": "15",
    "currency": "ZMW",
    "payer": {
        "type": "MMO",
        "accountDetails": {
            "provider": "MTN_MOMO_ZMB",
            "phoneNumber": "260763456789"
        }
    }
}
JSON);
    }

    private function body(): string
    {
        return <<<'JSON'
{
  "amount" : "15",
  "country" : "ZMB",
  "created" : "2024-05-02T16:45:21Z",
  "currency" : "ZMW",
  "customerMessage" : "Signed deposit",
  "depositId" : "4985d482-454d-4ebc-abc9-ad525eef21b6",
  "payer" : {
    "accountDetails" : {
      "phoneNumber" : "260763456789",
      "provider" : "MTN_MOMO_ZMB"
    },
    "type" : "MMO"
  },
  "providerTransactionId" : "ABC123",
  "status" : "COMPLETED"
}
JSON;
    }
}
