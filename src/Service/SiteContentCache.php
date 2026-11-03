<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Contracts\Cache\CacheInterface;

final class SiteContentCache
{
    public function __construct(private readonly CacheInterface $cache) {}

    public function invalidatePage(string $slug): void
    {
        $this->cache->delete($this->pageKey($slug));
    }

    public function invalidateSettings(): void
    {
        $this->cache->delete('site_public_config');
    }

    public function pageKey(string $slug): string
    {
        return 'site_public_page_' . $slug;
    }
}
