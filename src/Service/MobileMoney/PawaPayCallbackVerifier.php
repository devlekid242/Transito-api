<?php

declare(strict_types=1);

namespace App\Service\MobileMoney;

final class PawaPayCallbackVerifier
{
    public function __construct(
        private readonly PawaPayPublicKeyProvider $publicKeyProvider,
        private readonly string $callbackUrl,
    ) {}

    /** @param array<string, string|string[]> $headers */
    public function verify(string $method, array $headers, string $rawBody, ?int $now = null): bool
    {
        $url = parse_url($this->callbackUrl);
        if (
            !is_array($url)
            || strtolower((string) ($url['scheme'] ?? '')) !== 'https'
            || !isset($url['host'])
            || isset($url['user'])
            || isset($url['pass'])
            || isset($url['fragment'])
        ) {
            return false;
        }

        $headers = array_change_key_case($headers, CASE_LOWER);
        $signatureInput = $this->header($headers, 'signature-input');
        $signatureHeader = $this->header($headers, 'signature');
        $contentDigest = $this->header($headers, 'content-digest');
        if ($signatureInput === null || $signatureHeader === null || $contentDigest === null) {
            return false;
        }

        if (!preg_match('/^sha-512=:([A-Za-z0-9+\/=]+):$/D', $contentDigest, $digestMatch)) {
            return false;
        }
        $expectedDigest = base64_encode(hash('sha512', $rawBody, true));
        if (!hash_equals($expectedDigest, $digestMatch[1])) {
            return false;
        }
        if (!preg_match('/^sig-pp=\(([^)]*)\)(.*)$/D', $signatureInput, $inputMatch)) {
            return false;
        }
        if (!preg_match('/^sig-pp=:([A-Za-z0-9+\/=]+):$/D', $signatureHeader, $signatureMatch)) {
            return false;
        }

        preg_match_all('/"([^"]+)"/', $inputMatch[1], $componentMatches);
        $components = $componentMatches[1] ?? [];
        $metadata = $inputMatch[2];
        if (
            $components === []
            || !str_contains($metadata, 'alg="ecdsa-p256-sha256"')
            || !preg_match('/;keyid="([^"]+)"/', $metadata, $keyMatch)
            || !preg_match('/;created=(\d+)/', $metadata, $createdMatch)
            || !preg_match('/;expires=(\d+)/', $metadata, $expiresMatch)
        ) {
            return false;
        }

        $now ??= time();
        if ((int) $expiresMatch[1] <= $now || (int) $createdMatch[1] > $now + 60) {
            return false;
        }

        $authority = $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '');
        $path = $url['path'] ?? '/';
        $query = isset($url['query']) ? '?' . $url['query'] : null;
        $required = ['@method', '@authority', '@path', 'content-digest'];
        if ($query !== null) {
            $required[] = '@query';
        }
        foreach ($required as $component) {
            if (!in_array($component, $components, true)) {
                return false;
            }
        }

        $derived = [
            '@method' => strtoupper($method),
            '@authority' => $authority,
            '@path' => $path,
            '@query' => $query,
        ];
        $lines = [];
        foreach ($components as $component) {
            if (str_starts_with($component, '@')) {
                $value = $derived[$component] ?? null;
            } else {
                $value = $this->header($headers, $component);
            }
            if ($value === null) {
                return false;
            }
            $lines[] = sprintf('"%s": %s', $component, $value);
        }
        $lines[] = '"@signature-params": (' . $inputMatch[1] . ')' . $metadata;

        $keys = $this->publicKeyProvider->keysFor($keyMatch[1]);
        $publicKeyPem = $keys[$keyMatch[1]] ?? null;
        if (!is_string($publicKeyPem)) {
            return false;
        }

        $publicKey = openssl_pkey_get_public($publicKeyPem);
        if ($publicKey === false) {
            return false;
        }
        $details = openssl_pkey_get_details($publicKey);
        if (($details['bits'] ?? null) !== 256 || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC) {
            return false;
        }
        $signature = base64_decode($signatureMatch[1], true);
        return is_string($signature)
            && openssl_verify(implode("\n", $lines), $signature, $publicKey, OPENSSL_ALGO_SHA256) === 1;
    }

    /** @param array<string, string|string[]> $headers */
    private function header(array $headers, string $name): ?string
    {
        $value = $headers[strtolower($name)] ?? null;
        if (is_array($value)) {
            if (count($value) !== 1) {
                return null;
            }
            $value = reset($value);
        }

        return is_string($value) ? trim($value) : null;
    }
}
