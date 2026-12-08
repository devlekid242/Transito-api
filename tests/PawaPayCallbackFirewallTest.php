<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\PawaPayCallbackEvent;
use App\Service\MobileMoney\PawaPayCallbackVerifier;
use App\Service\MobileMoney\PawaPayPublicKeyProvider;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class PawaPayCallbackFirewallTest extends WebTestCase
{
    private const CALLBACK_URL = 'https://callback.example.test/api/payments/pawapay/callback';
    private const PRIVATE_KEY = <<<'PEM'
-----BEGIN PRIVATE KEY-----
MIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQgikHSHXwAuq6hzXkR
rDx+9q93ZzCHsD6YH1nB9Jnanr2hRANCAASCVEdZPKFkQQhodzX9yPKJR8gQtAWq
VEDecYrbiMz9KabAHvQwGGlBU7lP7hGDgpLyGsKuWI223KNqqCbGIwpk
-----END PRIVATE KEY-----
PEM;
    private const PUBLIC_KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEglRHWTyhZEEIaHc1/cjyiUfIELQF
qlRA3nGK24jM/SmmwB70MBhpQVO5T+4Rg4KS8hrCrliNttyjaqgmxiMKZA==
-----END PUBLIC KEY-----
PEM;

    public function testPublicFirewallAcceptsOnlySignedPostAndStoresDuplicatesOnce(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->getConfiguration()->setUseSchemaEditorApi(true);
        $metadata = $entityManager->getClassMetadata(PawaPayCallbackEvent::class);
        $schemaTool = new SchemaTool($entityManager);
        if ($entityManager->getConnection()->createSchemaManager()->tablesExist(['pawapay_callback_events'])) {
            $schemaTool->dropSchema([$metadata]);
        }
        $schemaTool->createSchema([$metadata]);
        $connection = $entityManager->getConnection();

        $keyProvider = new PawaPayPublicKeyProvider(
            new MockHttpClient([
                new MockResponse(json_encode([[
                    'id' => 'WEBTEST_EC_P256',
                    'key' => self::PUBLIC_KEY,
                ]], JSON_THROW_ON_ERROR)),
            ]),
            new ArrayAdapter(),
            'https://api.sandbox.pawapay.io',
            'fake-test-token',
        );
        static::getContainer()->set(
            PawaPayCallbackVerifier::class,
            new PawaPayCallbackVerifier($keyProvider, self::CALLBACK_URL),
        );

        $body = $this->callbackBody();
        $client->request('GET', '/api/payments/pawapay/callback');
        self::assertResponseStatusCodeSame(405);

        $client->request(
            'POST',
            '/api/payments/pawapay/callback',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_HOST' => 'untrusted.example.test'],
            $body,
        );
        self::assertResponseStatusCodeSame(401);
        $unsignedError = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('242063456789', $unsignedError);
        self::assertStringNotContainsString('fake-test-token', $unsignedError);
        self::assertStringNotContainsString(self::PRIVATE_KEY, $unsignedError);

        $headers = $this->signedHeaders($body);
        $tamperedSignature = $headers['signature'];
        $headers['signature'] = 'sig-pp=:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA==:';
        $client->request(
            'POST',
            '/api/payments/pawapay/callback',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_HOST' => 'untrusted.example.test',
                'HTTP_CONTENT_DIGEST' => $headers['content-digest'],
                'HTTP_SIGNATURE_DATE' => $headers['signature-date'],
                'HTTP_SIGNATURE' => $headers['signature'],
                'HTTP_SIGNATURE_INPUT' => $headers['signature-input'],
            ],
            $body,
        );
        self::assertResponseStatusCodeSame(401);
        $signatureError = (string) $client->getResponse()->getContent();
        foreach (['242063456789', 'fake-test-token', self::PRIVATE_KEY, $tamperedSignature] as $sensitiveValue) {
            self::assertStringNotContainsString($sensitiveValue, $signatureError);
        }

        $headers = $this->signedHeaders($body);
        $client->request(
            'POST',
            '/api/payments/pawapay/callback',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_HOST' => 'untrusted.example.test',
                'HTTP_CONTENT_DIGEST' => $headers['content-digest'],
                'HTTP_SIGNATURE_DATE' => $headers['signature-date'],
                'HTTP_SIGNATURE' => $headers['signature'],
                'HTTP_SIGNATURE_INPUT' => $headers['signature-input'],
            ],
            $body,
        );
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['success' => true], json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR));

        $client->request(
            'POST',
            '/api/payments/pawapay/callback',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_HOST' => 'untrusted.example.test',
                'HTTP_CONTENT_DIGEST' => $headers['content-digest'],
                'HTTP_SIGNATURE_DATE' => $headers['signature-date'],
                'HTTP_SIGNATURE' => $headers['signature'],
                'HTTP_SIGNATURE_INPUT' => $headers['signature-input'],
            ],
            $body,
        );
        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            ['success' => true, 'duplicate' => true],
            json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM pawapay_callback_events'));

        $connection->executeStatement(
            "UPDATE pawapay_callback_events SET processing_status = 'failed', attempt_count = 1, next_attempt_at = '2030-01-01 00:00:00', last_error = 'temporary' WHERE deposit_id = ? AND final_status = ?",
            ['4985d482-454d-4ebc-abc9-ad525eef21b6', 'COMPLETED'],
        );
        $client->request(
            'POST',
            '/api/payments/pawapay/callback',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_HOST' => 'untrusted.example.test',
                'HTTP_CONTENT_DIGEST' => $headers['content-digest'],
                'HTTP_SIGNATURE_DATE' => $headers['signature-date'],
                'HTTP_SIGNATURE' => $headers['signature'],
                'HTTP_SIGNATURE_INPUT' => $headers['signature-input'],
            ],
            $body,
        );
        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            ['success' => true, 'duplicate' => true, 'requeued' => true],
            json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
        self::assertSame('pending', $connection->fetchOne('SELECT processing_status FROM pawapay_callback_events'));
        self::assertNull($connection->fetchOne('SELECT next_attempt_at FROM pawapay_callback_events'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM pawapay_callback_events'));
    }

    /** @return array<string, string> */
    private function signedHeaders(string $body): array
    {
        $created = time();
        $signatureDate = gmdate('Y-m-d\TH:i:s\Z', $created);
        $digest = 'sha-512=:' . base64_encode(hash('sha512', $body, true)) . ':';
        $components = '("@method" "@authority" "@path" "signature-date" "content-digest" "content-type")';
        $metadata = ';alg="ecdsa-p256-sha256";keyid="WEBTEST_EC_P256";created=' . $created . ';expires=' . ($created + 60);
        $params = $components . $metadata;
        $base = implode("\n", [
            '"@method": POST',
            '"@authority": callback.example.test',
            '"@path": /api/payments/pawapay/callback',
            '"signature-date": ' . $signatureDate,
            '"content-digest": ' . $digest,
            '"content-type": application/json',
            '"@signature-params": ' . $params,
        ]);
        $privateKey = openssl_pkey_get_private(self::PRIVATE_KEY);
        self::assertNotFalse($privateKey);
        self::assertTrue(openssl_sign($base, $signature, $privateKey, OPENSSL_ALGO_SHA256));

        return [
            'content-digest' => $digest,
            'signature-date' => $signatureDate,
            'signature' => 'sig-pp=:' . base64_encode($signature) . ':',
            'signature-input' => 'sig-pp=' . $params,
        ];
    }

    private function callbackBody(): string
    {
        return json_encode([
            'amount' => '10938',
            'country' => 'COG',
            'currency' => 'XAF',
            'depositId' => '4985d482-454d-4ebc-abc9-ad525eef21b6',
            'payer' => ['accountDetails' => ['phoneNumber' => '242063456789']],
            'status' => 'COMPLETED',
        ], JSON_THROW_ON_ERROR);
    }
}
