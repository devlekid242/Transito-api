<?php

declare(strict_types=1);

namespace App\Service\MobileMoney;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class PawaPayPublicKeyProvider
{
    private const CACHE_KEY_PREFIX = 'pawapay_public_keys_v2_';
    private const REFRESH_INTERVAL_SECONDS = 300;
    private const MAX_KEY_AGE_SECONDS = 86400;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheItemPoolInterface $cache,
        private readonly string $baseUrl,
        private readonly string $apiToken,
    ) {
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
            throw new \InvalidArgumentException('Les clés publiques PawaPay sont limitées à https://api.sandbox.pawapay.io.');
        }
    }

    /** @return array<string, string> */
    public function keysFor(?string $requestedKeyId): array
    {
        $item = $this->cache->getItem(self::cacheKeyForBaseUrl($this->baseUrl));
        $state = $item->isHit() && is_array($item->get()) ? $item->get() : [];
        $keys = is_array($state['keys'] ?? null) ? $state['keys'] : [];
        $fetchedAt = (int) ($state['fetchedAt'] ?? 0);
        $lastTriedAt = (int) ($state['lastTriedAt'] ?? 0);
        $now = time();
        $unknownKey = $requestedKeyId !== null && !isset($keys[$requestedKeyId]);
        $stale = $fetchedAt === 0 || $now - $fetchedAt >= self::MAX_KEY_AGE_SECONDS;

        if (($unknownKey || $stale) && $now - $lastTriedAt < self::REFRESH_INTERVAL_SECONDS) {
            if ($stale) {
                throw new PawaPayPublicKeyFetchException('Les clés publiques PawaPay doivent être actualisées.');
            }
            return $keys;
        }
        if (($unknownKey || $stale) && $now - $lastTriedAt >= self::REFRESH_INTERVAL_SECONDS) {
            $state['lastTriedAt'] = $now;
            $item->set($state);
            $item->expiresAfter(self::MAX_KEY_AGE_SECONDS * 2);
            $this->cache->save($item);

            try {
                $response = $this->httpClient->request('GET', rtrim($this->baseUrl, '/') . '/v2/public-key/http', [
                    'headers' => [
                        'Authorization' => 'Bearer ' . $this->apiToken,
                        'Accept' => 'application/json',
                    ],
                    'timeout' => 10,
                    'max_redirects' => 0,
                ]);
                $statusCode = $response->getStatusCode();
                $data = json_decode($response->getContent(false), true, 512, JSON_THROW_ON_ERROR);
                if ($statusCode !== 200 || !is_array($data) || $data === []) {
                    throw new \RuntimeException('Réponse de clés publiques PawaPay invalide.');
                }

                $keys = [];
                foreach ($data as $key) {
                    if (is_array($key) && is_string($key['id'] ?? null) && is_string($key['key'] ?? null)) {
                        $keys[$key['id']] = $key['key'];
                    }
                }
                if ($keys === []) {
                    throw new \RuntimeException('Aucune clé publique PawaPay exploitable.');
                }
                $state = ['keys' => $keys, 'fetchedAt' => $now, 'lastTriedAt' => $now];
                $item->set($state);
                $item->expiresAfter(self::MAX_KEY_AGE_SECONDS * 2);
                $this->cache->save($item);
            } catch (TransportExceptionInterface|\JsonException|\RuntimeException $exception) {
                if ($stale || $unknownKey) {
                    throw new PawaPayPublicKeyFetchException('Impossible de charger les clés de signature PawaPay.', 0, $exception);
                }
            }
        }

        return $keys;
    }

    private static function cacheKeyForBaseUrl(string $baseUrl): string
    {
        return self::CACHE_KEY_PREFIX . hash('sha256', rtrim($baseUrl, '/'));
    }
}
