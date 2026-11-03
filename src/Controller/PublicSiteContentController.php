<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\PublicSitePageDto;
use App\Entity\SiteContentBlock;
use App\Entity\SitePage;
use App\Entity\SiteSetting;
use App\Entity\SitePageSlug;
use App\Entity\SitePublicationStatus;
use App\Service\SiteContentCache;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/public')]
final class PublicSiteContentController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CacheInterface $cache,
        private readonly SiteContentCache $siteContentCache,
    ) {}

    #[Route('/site-config', name: 'api_public_site_config', methods: ['GET'])]
    public function config(Request $request): JsonResponse
    {
        /** @var array<string, string> $data */
        $data = $this->cache->get('site_public_config', function (ItemInterface $item): array {
            $item->expiresAfter(60);
            $settings = $this->entityManager->getRepository(SiteSetting::class)->findBy([], ['key' => 'ASC']);
            $data = [];
            foreach ($settings as $setting) {
                $data[$setting->getKey()->value] = $setting->getValue();
            }
            return $data;
        });

        return $this->conditionalResponse($request, ['data' => $data]);
    }

    #[Route('/pages/{slug}', name: 'api_public_site_page', requirements: ['slug' => 'home|agences|contact|confidentialite'], methods: ['GET'])]
    public function page(string $slug, Request $request): JsonResponse
    {
        $slugEnum = SitePageSlug::tryFrom($slug);
        if ($slugEnum === null) {
            return $this->json(['success' => false, 'message' => 'Page introuvable.'], 404);
        }
        $page = $this->entityManager->getRepository(SitePage::class)->findOneBy([
            'slug' => $slugEnum,
            'status' => SitePublicationStatus::PUBLISHED,
        ]);
        if (!$page instanceof SitePage) {
            return $this->json(['success' => false, 'message' => 'Page introuvable.'], 404);
        }

        /** @var array<string, mixed> $data */
        $data = $this->cache->get($this->siteContentCache->pageKey($slug), function (ItemInterface $item) use ($page): array {
            $item->expiresAfter(60);
            $blocks = $this->entityManager->getRepository(SiteContentBlock::class)->findBy(
                ['page' => $page, 'status' => SitePublicationStatus::PUBLISHED],
                ['position' => 'ASC', 'id' => 'ASC'],
            );

            return PublicSitePageDto::fromPage($page, $blocks);
        });

        return $this->conditionalResponse($request, ['data' => $data]);
    }

    private function conditionalResponse(Request $request, array $body): JsonResponse
    {
        $response = $this->json(['success' => true] + $body);
        $response->setPublic()->setMaxAge(60);
        $response->setEtag(hash('sha256', (string) $response->getContent()));
        $response->isNotModified($request);
        return $response;
    }
}
