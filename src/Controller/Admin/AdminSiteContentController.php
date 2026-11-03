<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Admin;
use App\Entity\AuditLog;
use App\Entity\SiteContentBlock;
use App\Entity\SiteContentBlockType;
use App\Entity\SitePage;
use App\Entity\SitePageSlug;
use App\Entity\SitePublicationStatus;
use App\Entity\SiteSetting;
use App\Entity\SiteSettingKey;
use App\Entity\User;
use App\Security\AdminRoleVoter;
use App\Service\AuditLoggerInterface;
use App\Service\SiteContentCache;
use App\Service\SiteContentPayloadValidator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/admin/site')]
#[IsGranted(AdminRoleVoter::MODERATION)]
final class AdminSiteContentController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SiteContentPayloadValidator $payloadValidator,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly SiteContentCache $cache,
    ) {}

    #[Route('/pages', name: 'api_admin_site_pages_list', methods: ['GET'])]
    public function listPages(): JsonResponse
    {
        $pages = $this->entityManager->getRepository(SitePage::class)->findBy([], ['slug' => 'ASC']);
        return $this->json(['success' => true, 'data' => array_map(fn (SitePage $page) => $this->pageData($page), $pages)]);
    }

    #[Route('/pages/{id}', name: 'api_admin_site_pages_detail', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function detailPage(int $id): JsonResponse
    {
        $page = $this->entityManager->getRepository(SitePage::class)->find($id);
        return $page instanceof SitePage
            ? $this->json(['success' => true, 'data' => $this->pageData($page)])
            : $this->notFound();
    }

    #[Route('/pages', name: 'api_admin_site_pages_create', methods: ['POST'])]
    public function createPage(Request $request): JsonResponse
    {
        $input = $this->jsonInput($request);
        $slug = is_string($input['slug'] ?? null) ? SitePageSlug::tryFrom($input['slug']) : null;
        $title = $input['title'] ?? null;
        $errors = $this->validatePageInput($input, false);
        if ($slug === null) {
            $errors['slug'][] = 'Le slug doit être home, agences, contact ou confidentialite.';
        }
        if ($errors !== []) {
            return $this->validationError($errors);
        }
        if ($this->entityManager->getRepository(SitePage::class)->findOneBy(['slug' => $slug])) {
            return $this->json(['success' => false, 'errors' => ['slug' => ['Ce slug existe déjà.']]], 409);
        }
        $page = new SitePage($slug, trim($title));
        $this->applyPageMetadata($page, $input);
        $page->setUpdatedBy($this->currentAdmin());
        $this->entityManager->persist($page);
        $this->recordAudit('SITE_PAGE_CREATED', 'SitePage', $slug->value, null, $this->pageAuditData($page));
        $this->entityManager->flush();
        return $this->json(['success' => true, 'data' => $this->pageData($page)], Response::HTTP_CREATED);
    }

    #[Route('/pages/{id}', name: 'api_admin_site_pages_update', requirements: ['id' => '\d+'], methods: ['PUT', 'PATCH'])]
    public function updatePage(int $id, Request $request): JsonResponse
    {
        $page = $this->entityManager->getRepository(SitePage::class)->find($id);
        if (!$page instanceof SitePage) {
            return $this->notFound();
        }
        $input = $this->jsonInput($request);
        $errors = $this->validatePageInput($input, true);
        if (array_key_exists('slug', $input)) {
            $slug = is_string($input['slug']) ? SitePageSlug::tryFrom($input['slug']) : null;
            if ($slug === null) {
                $errors['slug'][] = 'Le slug demandé est invalide.';
            } elseif ($slug !== $page->getSlug() && $this->entityManager->getRepository(SitePage::class)->findOneBy(['slug' => $slug])) {
                $errors['slug'][] = 'Ce slug existe déjà.';
            }
        }
        if ($errors !== []) {
            return $this->validationError($errors);
        }
        $before = $this->pageAuditData($page);
        $oldSlug = $page->getSlug()->value;
        if (array_key_exists('slug', $input)) {
            $page->setSlug(SitePageSlug::from($input['slug']));
        }
        if (isset($input['title'])) {
            $page->setTitle(trim($input['title']));
        }
        $this->applyPageMetadata($page, $input);
        $page->setUpdatedBy($this->currentAdmin());
        $this->recordAudit('SITE_PAGE_UPDATED', 'SitePage', (string) $id, $before, $this->pageAuditData($page));
        $this->entityManager->flush();
        $this->cache->invalidatePage($oldSlug);
        $this->cache->invalidatePage($page->getSlug()->value);
        return $this->json(['success' => true, 'data' => $this->pageData($page)]);
    }

    #[Route('/pages/{id}/publication', name: 'api_admin_site_pages_publication', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function setPagePublication(int $id, Request $request): JsonResponse
    {
        $page = $this->entityManager->getRepository(SitePage::class)->find($id);
        if (!$page instanceof SitePage) {
            return $this->notFound();
        }
        $input = $this->jsonInput($request);
        $status = is_string($input['status'] ?? null) ? SitePublicationStatus::tryFrom($input['status']) : null;
        if ($status === null || count($input) !== 1) {
            return $this->validationError(['status' => ['Le statut doit être DRAFT ou PUBLISHED.']]);
        }
        $before = $this->pageAuditData($page);
        $page->setStatus($status)->setUpdatedBy($this->currentAdmin());
        $this->recordAudit('SITE_PAGE_PUBLICATION_CHANGED', 'SitePage', (string) $id, $before, $this->pageAuditData($page));
        $this->entityManager->flush();
        $this->cache->invalidatePage($page->getSlug()->value);
        return $this->json(['success' => true, 'data' => $this->pageData($page)]);
    }

    #[Route('/pages/{id}', name: 'api_admin_site_pages_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function deletePage(int $id): JsonResponse
    {
        $page = $this->entityManager->getRepository(SitePage::class)->find($id);
        if (!$page instanceof SitePage) {
            return $this->notFound();
        }
        $slug = $page->getSlug()->value;
        $before = $this->pageAuditData($page);
        $this->entityManager->remove($page);
        $this->recordAudit('SITE_PAGE_DELETED', 'SitePage', (string) $id, $before);
        $this->entityManager->flush();
        $this->cache->invalidatePage($slug);
        return $this->json(['success' => true]);
    }

    #[Route('/blocks', name: 'api_admin_site_blocks_list', methods: ['GET'])]
    public function listBlocks(Request $request): JsonResponse
    {
        $pageId = $request->query->getInt('pageId');
        $criteria = $pageId > 0 ? ['page' => $pageId] : [];
        $blocks = $this->entityManager->getRepository(SiteContentBlock::class)->findBy($criteria, ['page' => 'ASC', 'position' => 'ASC', 'id' => 'ASC']);
        return $this->json(['success' => true, 'data' => array_map(fn (SiteContentBlock $block) => $this->blockData($block), $blocks)]);
    }

    #[Route('/blocks', name: 'api_admin_site_blocks_create', methods: ['POST'])]
    public function createBlock(Request $request): JsonResponse
    {
        $input = $this->jsonInput($request);
        $page = $this->findPage($input['pageId'] ?? null);
        $type = is_string($input['type'] ?? null) ? SiteContentBlockType::tryFrom($input['type']) : null;
        $errors = $this->validateBlockInput($input, $page, $type);
        if ($page === null) {
            $errors['pageId'][] = 'La page est introuvable.';
        }
        if ($type === null) {
            $errors['type'][] = 'Le type de bloc est inconnu.';
        }
        if ($errors !== []) {
            return $this->validationError($errors);
        }
        $block = new SiteContentBlock($page, trim($input['blockKey']), $type, $input['payload']);
        $block->setPosition($input['position'] ?? 0)->setUpdatedBy($this->currentAdmin());
        if (isset($input['status'])) {
            $block->setStatus(SitePublicationStatus::from($input['status']));
        }
        $this->entityManager->persist($block);
        $this->recordAudit('SITE_BLOCK_CREATED', 'SiteContentBlock', $block->getBlockKey(), null, $this->blockAuditData($block));
        $this->entityManager->flush();
        $this->cache->invalidatePage($page->getSlug()->value);
        return $this->json(['success' => true, 'data' => $this->blockData($block)], Response::HTTP_CREATED);
    }

    #[Route('/blocks/reorder', name: 'api_admin_site_blocks_reorder', methods: ['POST'])]
    public function reorderBlocks(Request $request): JsonResponse
    {
        $input = $this->jsonInput($request);
        $items = $input['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || $items === []) {
            return $this->validationError(['items' => ['Une liste de blocs à réordonner est obligatoire.']]);
        }
        $blocks = [];
        $seenIds = [];
        $page = null;
        foreach ($items as $index => $item) {
            if (!is_array($item) || !is_int($item['id'] ?? null) || !is_int($item['position'] ?? null) || $item['position'] < 0) {
                return $this->validationError([sprintf('items.%d', $index) => ['Chaque élément doit contenir un identifiant et une position entière positive.']]);
            }
            if (isset($seenIds[$item['id']])) {
                return $this->validationError(['items' => ['Un bloc ne peut être indiqué qu’une seule fois.']]);
            }
            $seenIds[$item['id']] = true;
            $block = $this->entityManager->getRepository(SiteContentBlock::class)->find($item['id']);
            if (!$block instanceof SiteContentBlock || ($page !== null && $block->getPage()->getId() !== $page->getId())) {
                return $this->validationError(['items' => ['Tous les blocs doivent appartenir à la même page.']]);
            }
            $page = $block->getPage();
            $blocks[] = [$block, $item['position']];
        }
        foreach ($blocks as [$block, $position]) {
            $before = ['position' => $block->getPosition()];
            $block->setPosition($position)->setUpdatedBy($this->currentAdmin());
            $this->recordAudit('SITE_BLOCK_REORDERED', 'SiteContentBlock', (string) $block->getId(), $before, ['position' => $position]);
        }
        $this->entityManager->flush();
        if ($page instanceof SitePage) {
            $this->cache->invalidatePage($page->getSlug()->value);
        }
        return $this->json(['success' => true]);
    }

    #[Route('/blocks/{id}', name: 'api_admin_site_blocks_update', requirements: ['id' => '\d+'], methods: ['PUT', 'PATCH'])]
    public function updateBlock(int $id, Request $request): JsonResponse
    {
        $block = $this->entityManager->getRepository(SiteContentBlock::class)->find($id);
        if (!$block instanceof SiteContentBlock) {
            return $this->notFound();
        }
        $input = $this->jsonInput($request);
        $page = array_key_exists('pageId', $input) ? $this->findPage($input['pageId']) : $block->getPage();
        $type = array_key_exists('type', $input)
            ? (is_string($input['type']) ? SiteContentBlockType::tryFrom($input['type']) : null)
            : $block->getType();
        $payload = array_key_exists('payload', $input) ? $input['payload'] : $block->getPayload();
        if ($input === []) {
            $errors['payload'][] = 'Aucune modification n’a été fournie.';
        }
        $errors = $this->validateBlockInput($input, $page, $type, true, $payload, $id);
        if ($page === null) {
            $errors['pageId'][] = 'La page est introuvable.';
        }
        if ($type === null) {
            $errors['type'][] = 'Le type de bloc est inconnu.';
        }
        if (isset($input['status']) && (!is_string($input['status']) || SitePublicationStatus::tryFrom($input['status']) === null)) {
            $errors['status'][] = 'Le statut doit être DRAFT ou PUBLISHED.';
        }
        if ($errors !== []) {
            return $this->validationError($errors);
        }
        $before = $this->blockAuditData($block);
        $oldSlug = $block->getPage()->getSlug()->value;
        if (isset($input['blockKey'])) {
            $block->setBlockKey(trim($input['blockKey']));
        }
        $block->setPage($page)->setType($type)->setPayload($payload)->setUpdatedBy($this->currentAdmin());
        if (isset($input['position'])) {
            $block->setPosition($input['position']);
        }
        if (isset($input['status'])) {
            $block->setStatus(SitePublicationStatus::from($input['status']));
        }
        $this->recordAudit('SITE_BLOCK_UPDATED', 'SiteContentBlock', (string) $id, $before, $this->blockAuditData($block));
        $this->entityManager->flush();
        $this->cache->invalidatePage($oldSlug);
        $this->cache->invalidatePage($page->getSlug()->value);
        return $this->json(['success' => true, 'data' => $this->blockData($block)]);
    }

    #[Route('/blocks/{id}/publication', name: 'api_admin_site_blocks_publication', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function setBlockPublication(int $id, Request $request): JsonResponse
    {
        $block = $this->entityManager->getRepository(SiteContentBlock::class)->find($id);
        if (!$block instanceof SiteContentBlock) {
            return $this->notFound();
        }
        $input = $this->jsonInput($request);
        $status = is_string($input['status'] ?? null) ? SitePublicationStatus::tryFrom($input['status']) : null;
        if ($status === null || count($input) !== 1) {
            return $this->validationError(['status' => ['Le statut doit être DRAFT ou PUBLISHED.']]);
        }
        $before = $this->blockAuditData($block);
        $block->setStatus($status)->setUpdatedBy($this->currentAdmin());
        $this->recordAudit('SITE_BLOCK_PUBLICATION_CHANGED', 'SiteContentBlock', (string) $id, $before, $this->blockAuditData($block));
        $this->entityManager->flush();
        $this->cache->invalidatePage($block->getPage()->getSlug()->value);
        return $this->json(['success' => true, 'data' => $this->blockData($block)]);
    }

    #[Route('/blocks/{id}', name: 'api_admin_site_blocks_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function deleteBlock(int $id): JsonResponse
    {
        $block = $this->entityManager->getRepository(SiteContentBlock::class)->find($id);
        if (!$block instanceof SiteContentBlock) {
            return $this->notFound();
        }
        $slug = $block->getPage()->getSlug()->value;
        $before = $this->blockAuditData($block);
        $this->entityManager->remove($block);
        $this->recordAudit('SITE_BLOCK_DELETED', 'SiteContentBlock', (string) $id, $before);
        $this->entityManager->flush();
        $this->cache->invalidatePage($slug);
        return $this->json(['success' => true]);
    }

    #[Route('/settings', name: 'api_admin_site_settings_list', methods: ['GET'])]
    public function listSettings(): JsonResponse
    {
        $settings = $this->entityManager->getRepository(SiteSetting::class)->findBy([], ['key' => 'ASC']);
        return $this->json(['success' => true, 'data' => array_map(static fn (SiteSetting $setting): array => [
            'key' => $setting->getKey()->value,
            'value' => $setting->getValue(),
            'updatedAt' => $setting->getUpdatedAt()->format(\DateTimeInterface::ATOM),
        ], $settings)]);
    }

    #[Route('/settings/{key}', name: 'api_admin_site_settings_upsert', requirements: ['key' => '[a-z_]+'], methods: ['PUT'])]
    public function upsertSetting(string $key, Request $request): JsonResponse
    {
        $settingKey = SiteSettingKey::tryFrom($key);
        if ($settingKey === null) {
            return $this->validationError(['key' => ['Cette clé de configuration n’est pas autorisée.']]);
        }
        $input = $this->jsonInput($request);
        $errors = array_merge([], $this->payloadValidator->validateSetting($settingKey, $input['value'] ?? null));
        if (count($input) !== 1) {
            $errors['payload'][] = 'Seul le champ value est autorisé.';
        }
        if ($errors !== []) {
            return $this->validationError($errors);
        }
        $setting = $this->entityManager->getRepository(SiteSetting::class)->find($settingKey);
        $before = $setting instanceof SiteSetting ? ['value' => $setting->getValue()] : null;
        if (!$setting instanceof SiteSetting) {
            $setting = new SiteSetting($settingKey, $input['value']);
            $this->entityManager->persist($setting);
        } else {
            $setting->setValue($input['value']);
        }
        $setting->setUpdatedBy($this->currentAdmin());
        $this->recordAudit('SITE_SETTING_UPDATED', 'SiteSetting', $settingKey->value, $before, ['value' => $setting->getValue()]);
        $this->entityManager->flush();
        $this->cache->invalidateSettings();
        return $this->json(['success' => true, 'data' => ['key' => $settingKey->value, 'value' => $setting->getValue()]]);
    }

    #[Route('/settings/{key}', name: 'api_admin_site_settings_delete', requirements: ['key' => '[a-z_]+'], methods: ['DELETE'])]
    public function deleteSetting(string $key): JsonResponse
    {
        $settingKey = SiteSettingKey::tryFrom($key);
        $setting = $settingKey === null ? null : $this->entityManager->getRepository(SiteSetting::class)->find($settingKey);
        if (!$setting instanceof SiteSetting) {
            return $this->notFound();
        }
        $this->entityManager->remove($setting);
        $this->recordAudit('SITE_SETTING_DELETED', 'SiteSetting', $settingKey->value, ['value' => $setting->getValue()]);
        $this->entityManager->flush();
        $this->cache->invalidateSettings();
        return $this->json(['success' => true]);
    }

    private function jsonInput(Request $request): array
    {
        try {
            $decoded = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        return is_array($decoded) && !array_is_list($decoded) ? $decoded : [];
    }

    private function validatePageInput(array $input, bool $partial): array
    {
        $errors = [];
        $allowed = ['slug', 'title', 'metaTitle', 'metaDescription'];
        if ($partial && $input === []) {
            $errors['payload'][] = 'Aucune modification n’a été fournie.';
        }
        if (array_diff(array_keys($input), $allowed) !== []) {
            $errors['payload'][] = 'Le payload contient un champ non autorisé.';
        }
        foreach (['title' => 255, 'metaTitle' => 70, 'metaDescription' => 160] as $field => $max) {
            if (!array_key_exists($field, $input)) {
                if (!$partial && $field === 'title') {
                    $errors[$field][] = 'Ce champ est obligatoire.';
                }
                continue;
            }
            $value = $input[$field];
            if ($field !== 'title' && $value === null) {
                continue;
            }
            if (!is_string($value) || trim($value) === '' || mb_strlen($value) > $max) {
                $errors[$field][] = sprintf('Ce champ est obligatoire et limité à %d caractères.', $max);
            } elseif (str_contains($value, '<') || str_contains($value, '>')) {
                $errors[$field][] = 'Les balises HTML ne sont pas autorisées.';
            }
        }
        return $errors;
    }

    private function applyPageMetadata(SitePage $page, array $input): void
    {
        if (array_key_exists('metaTitle', $input)) {
            $page->setMetaTitle($input['metaTitle']);
        }
        if (array_key_exists('metaDescription', $input)) {
            $page->setMetaDescription($input['metaDescription']);
        }
    }

    private function validateBlockInput(array $input, ?SitePage $page, ?SiteContentBlockType $type, bool $partial = false, mixed $existingPayload = null, ?int $ignoreId = null): array
    {
        $errors = [];
        $allowed = ['pageId', 'blockKey', 'type', 'payload', 'position', 'status'];
        if (array_diff(array_keys($input), $allowed) !== []) {
            $errors['payload'][] = 'Le payload contient un champ non autorisé.';
        }
        $blockKey = $input['blockKey'] ?? null;
        if ((!$partial || array_key_exists('blockKey', $input)) &&
            (!is_string($blockKey) || !preg_match('/^[a-z0-9][a-z0-9_-]{0,79}$/', $blockKey))) {
            $errors['blockKey'][] = 'La clé doit contenir 1 à 80 caractères minuscules, chiffres, tirets ou tirets bas.';
        }
        if (array_key_exists('position', $input) && (!is_int($input['position']) || $input['position'] < 0)) {
            $errors['position'][] = 'La position doit être un entier positif ou nul.';
        }
        if (array_key_exists('status', $input) && (!is_string($input['status']) || SitePublicationStatus::tryFrom($input['status']) === null)) {
            $errors['status'][] = 'Le statut doit être DRAFT ou PUBLISHED.';
        }
        $payload = array_key_exists('payload', $input) ? $input['payload'] : $existingPayload;
        if ($type !== null) {
            $errors = array_merge_recursive($errors, $this->payloadValidator->validateBlock($type, $payload));
        } elseif (!$partial && !array_key_exists('payload', $input)) {
            $errors['payload'][] = 'Le contenu du bloc est obligatoire.';
        }
        if ($page instanceof SitePage && is_string($blockKey) && trim($blockKey) !== '') {
            $duplicate = $this->entityManager->getRepository(SiteContentBlock::class)->findOneBy(['page' => $page, 'blockKey' => trim($blockKey)]);
            if ($duplicate instanceof SiteContentBlock && $ignoreId !== $duplicate->getId()) {
                $errors['blockKey'][] = 'Cette clé existe déjà sur la page.';
            }
        }
        return $errors;
    }

    private function findPage(mixed $id): ?SitePage
    {
        return is_int($id) ? $this->entityManager->getRepository(SitePage::class)->find($id) : null;
    }

    private function currentAdmin(): ?Admin
    {
        $user = $this->getUser();
        return $user instanceof User ? $user->getAdmin() : null;
    }

    private function recordAudit(string $action, string $targetType, string $targetId, ?array $before, ?array $after = null): void
    {
        $this->auditLogger->record(
            $action,
            $targetType,
            $targetId,
            $before,
            $after,
            [],
            AuditLog::ACTOR_ADMIN,
            $this->currentAdmin()?->getId(),
        );
    }

    private function pageData(SitePage $page): array
    {
        $admin = $page->getUpdatedBy();
        $user = $admin?->getUser();
        return $this->pageAuditData($page) + [
            'id' => $page->getId(),
            'updatedAt' => $page->getUpdatedAt()->format(\DateTimeInterface::ATOM),
            'updatedBy' => $admin === null ? null : [
                'id' => $admin->getId(),
                'name' => $user?->getFullName(),
            ],
        ];
    }

    private function pageAuditData(SitePage $page): array
    {
        return [
            'slug' => $page->getSlug()->value,
            'title' => $page->getTitle(),
            'metaTitle' => $page->getMetaTitle(),
            'metaDescription' => $page->getMetaDescription(),
            'status' => $page->getStatus()->value,
            'publishedAt' => $page->getPublishedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }

    private function blockData(SiteContentBlock $block): array
    {
        return $this->blockAuditData($block) + [
            'id' => $block->getId(),
            'pageId' => $block->getPage()->getId(),
            'updatedAt' => $block->getUpdatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    private function blockAuditData(SiteContentBlock $block): array
    {
        return [
            'blockKey' => $block->getBlockKey(),
            'type' => $block->getType()->value,
            'payload' => $block->getPayload(),
            'position' => $block->getPosition(),
            'status' => $block->getStatus()->value,
        ];
    }

    private function notFound(): JsonResponse
    {
        return $this->json(['success' => false, 'message' => 'Ressource introuvable.'], Response::HTTP_NOT_FOUND);
    }

    private function validationError(array $errors, int $status = Response::HTTP_UNPROCESSABLE_ENTITY): JsonResponse
    {
        return $this->json(['success' => false, 'errors' => $errors], $status);
    }
}
