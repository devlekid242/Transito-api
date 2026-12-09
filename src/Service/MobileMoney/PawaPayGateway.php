<?php

declare(strict_types=1);

namespace App\Service\MobileMoney;

use App\Enum\PaymentProvider;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class PawaPayGateway implements MobileMoneyGatewayInterface
{
    private bool $signedRequestsOnly = false;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly PaymentProviderResolver $providerResolver,
        private readonly PawaPayFailureMessageMapper $failureMessages,
        private readonly string $provider,
        private readonly string $baseUrl,
        private readonly string $apiToken,
        private readonly string $privateKeyPem,
        private readonly string $keyId,
        private readonly float $requestTimeoutSeconds = 10.0,
    ) {
        $this->providerResolver->resolve($provider);
        $parts = parse_url($baseUrl);
        if (
            !is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || strtolower((string) ($parts['host'] ?? '')) !== 'api.sandbox.pawapay.io'
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || isset($parts['path']) && !in_array($parts['path'], ['', '/'], true)
        ) {
            throw new \InvalidArgumentException('PawaPay est limité à https://api.sandbox.pawapay.io.');
        }
    }

    public function getOperatorCode(): string
    {
        return $this->providerResolver->resolve($this->provider)->value;
    }

    public function assertDepositAllowed(int $amount): void
    {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Le montant PawaPay doit être un entier positif en XAF.');
        }

        $configuration = $this->requestJson('GET', '/v2/active-conf?country=COG&operationType=DEPOSIT');
        $this->signedRequestsOnly = (bool) ($configuration['signatureConfiguration']['signedRequestsOnly'] ?? false);
        if ($this->signedRequestsOnly && ($this->privateKeyPem === '' || $this->keyId === '')) {
            throw new MobileMoneyException('PawaPay exige une signature des dépôts, mais la clé privée ou son key ID manque.');
        }
        $provider = $this->providerResolver->resolve($this->provider)->value;
        $depositConfiguration = null;

        foreach ($configuration['countries'] ?? [] as $country) {
            if (($country['country'] ?? null) !== 'COG') {
                continue;
            }
            foreach ($country['providers'] ?? [] as $configuredProvider) {
                if (($configuredProvider['provider'] ?? null) !== $provider) {
                    continue;
                }
                foreach ($configuredProvider['currencies'] ?? [] as $currency) {
                    if (($currency['currency'] ?? null) === 'XAF') {
                        $depositConfiguration = $currency['operationTypes']['DEPOSIT'] ?? null;
                    }
                }
            }
        }

        if (!is_array($depositConfiguration)) {
            throw new MobileMoneyException(sprintf('PawaPay n’a pas activé %s pour les dépôts XAF au Congo.', $provider));
        }
        if (strtoupper((string) ($depositConfiguration['decimalsInAmount'] ?? '')) !== 'NONE') {
            throw new MobileMoneyException(sprintf('La configuration PawaPay de %s ne garantit pas les montants XAF sans décimales.', $provider));
        }

        $minimum = $this->configuredAmount(
            $depositConfiguration['minAmount'] ?? $depositConfiguration['minTransactionLimit'] ?? null,
            true,
        );
        $maximum = $this->configuredAmount(
            $depositConfiguration['maxAmount'] ?? $depositConfiguration['maxTransactionLimit'] ?? null,
            false,
        );
        if ($minimum === null || $maximum === null || $minimum > $maximum) {
            throw new MobileMoneyException(sprintf(
                'Les limites de dépôt PawaPay sont invalides pour %s (clés reçues : %s).',
                $provider,
                implode(', ', array_keys($depositConfiguration)),
            ));
        }
        if ($amount < $minimum || $amount > $maximum) {
            throw new PawaPayRejectedException(
                'AMOUNT_OUT_OF_BOUNDS',
                $this->failureMessages->message('AMOUNT_OUT_OF_BOUNDS'),
            );
        }

        $availability = $this->requestJson('GET', '/v2/availability?country=COG&operationType=DEPOSIT');
        $providerStatus = $this->depositStatusFromAvailability($availability, $provider);

        // Seul un CLOSED explicite bloque. Si la réponse est inattendue ou le fournisseur absent,
        // PawaPay refusera lui-même la demande s'il est réellement fermé.
        if ($providerStatus === 'CLOSED') {
            throw new PawaPayRejectedException(
                'PROVIDER_TEMPORARILY_UNAVAILABLE',
                $this->failureMessages->message('PROVIDER_TEMPORARILY_UNAVAILABLE'),
            );
        }
    }

    public function predictProvider(string $phoneNumber): array
    {
        $phoneNumber = self::normalizeCongoleseMsisdn($phoneNumber);
        $prediction = $this->requestJson('POST', '/v2/predict-provider', ['phoneNumber' => $phoneNumber]);
        $provider = $prediction['provider'] ?? null;
        if (!is_string($provider)) {
            throw new MobileMoneyException('La réponse PawaPay de prédiction opérateur est invalide.');
        }

        $resolvedProvider = $this->providerResolver->resolve($provider);
        if (!in_array($resolvedProvider, [PaymentProvider::MTN_MOMO_COG, PaymentProvider::AIRTEL_COG], true)) {
            throw new MobileMoneyException('La réponse PawaPay a renvoyé un opérateur non pris en charge au Congo.');
        }

        return [
            'phoneNumber' => self::normalizeCongoleseMsisdn((string) ($prediction['phoneNumber'] ?? $phoneNumber)),
            'provider' => $resolvedProvider->value,
        ];
    }

    public static function normalizeCongoleseMsisdn(string $phoneNumber): string
    {
        $digits = preg_replace('/\D+/', '', trim($phoneNumber));
        if (!is_string($digits) || $digits === '') {
            throw new \InvalidArgumentException('Numéro de téléphone invalide.');
        }

        if (strlen($digits) === 9) {
            $digits = '242' . $digits;
        }
        if (!preg_match('/^242\d{9}$/D', $digits)) {
            throw new \InvalidArgumentException('Le numéro doit être un numéro du Congo-Brazzaville valide.');
        }

        return $digits;
    }

    public function requestToPay(
        string $referenceId,
        string $amount,
        string $msisdn,
        string $externalId,
        string $payerMessage = 'Paiement billet',
        string $payeeNote = 'Reservation',
    ): void {
        if (!preg_match('/^[1-9]\d*$/D', $amount)) {
            throw new \InvalidArgumentException('Le montant PawaPay doit être une chaîne entière positive en XAF.');
        }

        $response = $this->requestJson(
            'POST',
            '/v2/deposits',
            [
                'depositId' => $referenceId,
                'amount' => $amount,
                'currency' => 'XAF',
                'country' => 'COG',
                'payer' => [
                    'type' => 'MMO',
                    'accountDetails' => [
                        'phoneNumber' => self::normalizeCongoleseMsisdn($msisdn),
                        'provider' => $this->providerResolver->resolve($this->provider)->value,
                    ],
                ],
            ],
            $this->signedRequestsOnly || $this->privateKeyPem !== '',
            true,
        );

        if (($response['status'] ?? null) === 'REJECTED') {
            $failureCode = (string) ($response['failureReason']['failureCode'] ?? 'UNKNOWN_ERROR');
            throw new PawaPayRejectedException(
                $failureCode,
                $this->failureMessages->message($failureCode),
            );
        }
        if (($response['failureReason']['failureCode'] ?? null) === 'UNKNOWN_ERROR') {
            throw new MobileMoneyException(
                'PawaPay n’a pas confirmé le résultat de la demande; le dépôt reste en attente de vérification.',
                500,
                null,
                500,
            );
        }
        if (!in_array($response['status'] ?? null, ['ACCEPTED', 'DUPLICATE_IGNORED'], true)) {
            throw new MobileMoneyException('Réponse d’initiation PawaPay inconnue; le dépôt reste en attente de réconciliation.');
        }
    }

    public function getCollectionStatus(string $referenceId): MobileMoneyStatus
    {
        $response = $this->requestJson('GET', '/v2/deposits/' . rawurlencode($referenceId), signed: false);
        $rawResponse = json_encode($response, JSON_THROW_ON_ERROR);
        if (($response['status'] ?? null) === 'NOT_FOUND') {
            return new MobileMoneyStatus(MobileMoneyStatus::FAILED, reason: 'NOT_FOUND', rawResponse: $rawResponse);
        }
        if (($response['status'] ?? null) !== 'FOUND' || !is_array($response['data'] ?? null)) {
            throw new MobileMoneyException('Réponse de vérification du dépôt PawaPay invalide.');
        }

        $deposit = $response['data'];
        if (
            ($deposit['depositId'] ?? null) !== $referenceId
            || ($deposit['country'] ?? null) !== 'COG'
            || ($deposit['currency'] ?? null) !== 'XAF'
            || ($deposit['payer']['accountDetails']['provider'] ?? null) !== $this->providerResolver->resolve($this->provider)->value
        ) {
            return new MobileMoneyStatus(
                MobileMoneyStatus::NEEDS_ATTENTION,
                reason: 'PAYMENT_DETAILS_MISMATCH',
                rawResponse: $rawResponse,
            );
        }
        $status = match (strtoupper((string) ($deposit['status'] ?? ''))) {
            'COMPLETED' => MobileMoneyStatus::SUCCESS,
            'FAILED' => MobileMoneyStatus::FAILED,
            'ACCEPTED', 'PROCESSING', 'SUBMITTED', 'IN_RECONCILIATION' => MobileMoneyStatus::PENDING,
            default => MobileMoneyStatus::NEEDS_ATTENTION,
        };

        return new MobileMoneyStatus(
            $status,
            isset($deposit['providerTransactionId']) ? (string) $deposit['providerTransactionId'] : null,
            isset($deposit['failureReason']['failureCode']) ? (string) $deposit['failureReason']['failureCode'] : null,
            $rawResponse,
        );
    }

    public function transfer(
        string $referenceId,
        string $amount,
        string $msisdn,
        string $externalId,
        string $payerMessage = 'Remboursement',
        string $payeeNote = 'Refund',
    ): void {
        throw new MobileMoneyException('Les décaissements PawaPay ne sont pas inclus dans cette phase.');
    }

    public function getDisbursementStatus(string $referenceId): MobileMoneyStatus
    {
        throw new MobileMoneyException('Les décaissements PawaPay ne sont pas inclus dans cette phase.');
    }

    private function configuredAmount(mixed $value, bool $roundUp): ?int
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        if (!preg_match('/^(\d+)(?:\.(\d+))?$/D', trim((string) $value), $m)) {
            return null;
        }
        $integer = filter_var($m[1], FILTER_VALIDATE_INT);
        if ($integer === false) {
            return null;
        }
        $hasFraction = isset($m[2]) && trim($m[2], '0') !== '';

        // Minimum arrondi vers le haut, maximum vers le bas : jamais plus permissif que PawaPay.
        return ($roundUp && $hasFraction) ? $integer + 1 : $integer;
    }

    /** @param array<string, mixed>|null $payload
     *  @return array<string, mixed>|list<mixed>
     */
    private function requestJson(
        string $method,
        string $path,
        ?array $payload = null,
        bool $signed = false,
        bool $returnRejectedResponse = false,
    ): array {
        if ($this->apiToken === '') {
            throw new MobileMoneyException('Le jeton API PawaPay sandbox n’est pas configuré.');
        }

        $body = $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $headers = [
            'Authorization' => 'Bearer ' . $this->apiToken,
            'Accept' => 'application/json',
        ];
        if ($payload !== null) {
            $headers['Content-Type'] = 'application/json; charset=UTF-8';
        }
        if ($signed) {
            $headers += $this->signatureHeaders($method, $path, $body);
        }

        try {
            $response = $this->httpClient->request($method, rtrim($this->baseUrl, '/') . $path, [
                'headers' => $headers,
                'body' => $body,
                'timeout' => max(1.0, $this->requestTimeoutSeconds),
                'max_redirects' => 0,
            ]);
            $statusCode = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (TransportExceptionInterface $exception) {
            throw new MobileMoneyException('Le service PawaPay sandbox est momentanément inaccessible.', 0, $exception);
        }

        try {
            $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new MobileMoneyException('Réponse JSON invalide du service PawaPay sandbox.', $statusCode, $exception, $statusCode);
        }
        if (!is_array($data)) {
            throw new MobileMoneyException('Réponse invalide du service PawaPay sandbox.', $statusCode, null, $statusCode);
        }

        if ($statusCode === 500 && ($data['failureReason']['failureCode'] ?? null) === 'UNKNOWN_ERROR') {
            return $data;
        }
        if ($returnRejectedResponse && ($data['status'] ?? null) === 'REJECTED') {
            return $data;
        }
        if ($statusCode >= 400) {
            $code = (string) ($data['failureReason']['failureCode'] ?? 'UNKNOWN_ERROR');
            throw new MobileMoneyException(
                sprintf('PawaPay sandbox a refusé la requête (%s).', $code),
                $statusCode,
                null,
                $statusCode,
            );
        }

        return $data;
    }

    /** @param array<string, mixed>|list<mixed> $availability */
    private function depositStatusFromAvailability(array $availability, string $provider): ?string
    {
        foreach ($availability as $country) {
            if (!is_array($country) || ($country['country'] ?? null) !== 'COG') {
                continue;
            }
            foreach ($country['providers'] ?? [] as $candidate) {
                if (!is_array($candidate) || ($candidate['provider'] ?? null) !== $provider) {
                    continue;
                }
                // operationTypes : liste d'objets {operationType, status}, ou objet indexé par type.
                foreach ($candidate['operationTypes'] ?? [] as $key => $operation) {
                    if (!is_array($operation)) {
                        continue;
                    }
                    $type = $operation['operationType'] ?? (is_string($key) ? $key : null);
                    if ($type === 'DEPOSIT' && isset($operation['status'])) {
                        return strtoupper((string) $operation['status']);
                    }
                }
            }
        }

        return null;
    }

    /** @return array<string, string> */
    private function signatureHeaders(string $method, string $pathAndQuery, string $body): array
    {
        if ($this->privateKeyPem === '' || $this->keyId === '') {
            throw new MobileMoneyException('La signature des requêtes PawaPay est obligatoire mais sa clé privée ou son key ID manque.');
        }

        $url = rtrim($this->baseUrl, '/') . $pathAndQuery;
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host'], $parts['path'])) {
            throw new MobileMoneyException('URL PawaPay invalide pour signer la requête.');
        }
        $authority = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $query = isset($parts['query']) ? '?' . $parts['query'] : null;
        $components = ['"@method"', '"@authority"', '"@path"'];
        if ($query !== null) {
            $components[] = '"@query"';
        }
        $components[] = '"signature-date"';
        $components[] = '"content-digest"';
        $components[] = '"content-type"';
        $created = time();
        $signatureParams = '(' . implode(' ', $components) . ')'
            . ';alg="ecdsa-p256-sha256";keyid="' . addcslashes($this->keyId, '"\\') . '"'
            . ';created=' . $created . ';expires=' . ($created + 60);
        $digest = 'sha-512=:' . base64_encode(hash('sha512', $body, true)) . ':';
        $signatureDate = gmdate('Y-m-d\TH:i:s\Z', $created);
        $baseLines = [
            '"@method": ' . strtoupper($method),
            '"@authority": ' . $authority,
            '"@path": ' . $parts['path'],
        ];
        if ($query !== null) {
            $baseLines[] = '"@query": ' . $query;
        }
        $baseLines[] = '"signature-date": ' . $signatureDate;
        $baseLines[] = '"content-digest": ' . $digest;
        $baseLines[] = '"content-type": application/json; charset=UTF-8';
        $baseLines[] = '"@signature-params": ' . $signatureParams;

        $privateKeyPem = str_replace('\\n', "\n", $this->privateKeyPem);
        $privateKey = openssl_pkey_get_private($privateKeyPem);
        if ($privateKey === false || !openssl_sign(implode("\n", $baseLines), $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new MobileMoneyException('Impossible de signer la requête PawaPay avec la clé configurée.');
        }

        return [
            'Content-Digest' => $digest,
            'Signature-Date' => $signatureDate,
            'Signature-Input' => 'sig-pp=' . $signatureParams,
            'Signature' => 'sig-pp=:' . base64_encode($signature) . ':',
        ];
    }
}
