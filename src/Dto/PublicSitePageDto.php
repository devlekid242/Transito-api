<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\SiteContentBlock;
use App\Entity\SitePage;

final class PublicSitePageDto
{
    /** @param list<SiteContentBlock> $blocks */
    public static function fromPage(SitePage $page, array $blocks): array
    {
        return [
            'slug' => $page->getSlug()->value,
            'title' => $page->getTitle(),
            'metaTitle' => $page->getMetaTitle(),
            'metaDescription' => $page->getMetaDescription(),
            'publishedAt' => $page->getPublishedAt()?->format(\DateTimeInterface::ATOM),
            'blocks' => array_map(static fn (SiteContentBlock $block): array => [
                'blockKey' => $block->getBlockKey(),
                'type' => $block->getType()->value,
                'payload' => $block->getPayload(),
                'position' => $block->getPosition(),
            ], $blocks),
        ];
    }
}
