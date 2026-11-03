<?php

declare(strict_types=1);

namespace App\Tests;

use App\Controller\PublicSiteContentController;
use App\Controller\Admin\AdminSiteContentController;
use App\Command\SeedSiteContentDraftsCommand;
use App\Entity\Admin;
use App\Entity\SiteContentBlock;
use App\Entity\SiteContentBlockType;
use App\Entity\SitePage;
use App\Entity\SitePageSlug;
use App\Entity\SitePublicationStatus;
use App\Entity\SiteSettingKey;
use App\Dto\PublicSitePageDto;
use App\Service\SiteContentCache;
use App\Entity\User;
use App\Security\AdminRoleVoter;
use App\Service\SiteContentPayloadValidator;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Component\Yaml\Yaml;

final class SiteContentEditorialTest extends TestCase
{
    private SiteContentPayloadValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new SiteContentPayloadValidator();
    }

    public function testBlockTypeSchemaAcceptsTextAndRejectsHtml(): void
    {
        self::assertSame([], $this->validator->validateBlock(SiteContentBlockType::TEXT, [
            'title' => 'Présentation',
            'body' => 'Contenu texte brut.',
        ]));

        $errors = $this->validator->validateBlock(SiteContentBlockType::TEXT, [
            'body' => '<script>unsafe</script>',
        ]);

        self::assertArrayHasKey('payload.body', $errors);
    }

    public function testUnknownPayloadFieldsAndUnknownBlockTypesAreRejected(): void
    {
        $errors = $this->validator->validateBlock(SiteContentBlockType::TEXT, [
            'body' => 'Texte valide',
            'html' => '<b>non</b>',
        ]);

        self::assertArrayHasKey('payload', $errors);
        self::assertNull(SiteContentBlockType::tryFrom('CUSTOM_HTML'));
    }

    public function testMediaReferencesRequireHttpsOrExplicitAssetPath(): void
    {
        self::assertSame([], $this->validator->validateBlock(SiteContentBlockType::IMAGE, [
            'imageUrl' => '/brand/logo-full-trans.png',
            'alt' => 'Logo Transito',
        ]));
        self::assertArrayHasKey('payload.imageUrl', $this->validator->validateBlock(SiteContentBlockType::IMAGE, [
            'imageUrl' => 'http://example.org/image.png',
            'alt' => 'Illustration',
        ]));
    }

    public function testOnlyListedPageSlugsAndSettingKeysCanBeRepresented(): void
    {
        self::assertSame(['home', 'agences', 'contact', 'confidentialite'], array_map(
            static fn (SitePageSlug $slug): string => $slug->value,
            SitePageSlug::cases(),
        ));
        self::assertNull(SitePageSlug::tryFrom('admin'));
        self::assertCount(12, SiteSettingKey::cases());
        self::assertNull(SiteSettingKey::tryFrom('mail_password'));
    }

    public function testPublicPageDtoContainsOnlyApprovedPageAndBlockFields(): void
    {
        $page = new SitePage(SitePageSlug::HOME, 'Accueil');
        $page->setStatus(SitePublicationStatus::PUBLISHED);
        $block = (new SiteContentBlock($page, 'hero', SiteContentBlockType::TEXT, ['body' => 'Texte']))
            ->setStatus(SitePublicationStatus::PUBLISHED);

        $dto = PublicSitePageDto::fromPage($page, [$block]);

        self::assertSame(['slug', 'title', 'metaTitle', 'metaDescription', 'publishedAt', 'blocks'], array_keys($dto));
        self::assertSame(['blockKey', 'type', 'payload', 'position'], array_keys($dto['blocks'][0]));
        self::assertArrayNotHasKey('updatedBy', $dto);
        self::assertArrayNotHasKey('status', $dto);
    }

    public function testUnpublishedPageIsReturnedAsNotFound(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::once())
            ->method('findOneBy')
            ->with(['slug' => SitePageSlug::HOME, 'status' => SitePublicationStatus::PUBLISHED])
            ->willReturn(null);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('getRepository')->with(SitePage::class)->willReturn($repository);
        $controller = new PublicSiteContentController(
            $entityManager,
            $this->createMock(CacheInterface::class),
            new SiteContentCache($this->createMock(CacheInterface::class)),
        );
        $controller->setContainer(new Container());

        $response = $controller->page('home', Request::create('/api/public/pages/home'));

        self::assertSame(404, $response->getStatusCode());
    }

    public function testSiteAdminControllerRequiresModerationVoter(): void
    {
        $attributes = (new \ReflectionClass(AdminSiteContentController::class))->getAttributes(IsGranted::class);
        self::assertCount(1, $attributes);
        self::assertSame(AdminRoleVoter::MODERATION, $attributes[0]->newInstance()->attribute);
    }

    public function testOnlyTheRequestedEditorialReadRoutesArePublic(): void
    {
        $config = Yaml::parseFile(dirname(__DIR__) . '/config/packages/security.yaml');
        $rules = $config['security']['access_control'];
        $publicRules = array_values(array_filter($rules, static fn (array $rule): bool => ($rule['roles'] ?? null) === 'PUBLIC_ACCESS'));

        self::assertContains([
            'path' => '^/api/public/site-config$',
            'methods' => ['GET'],
            'roles' => 'PUBLIC_ACCESS',
        ], $publicRules);
        self::assertContains([
            'path' => '^/api/public/pages/(?:home|agences|contact|confidentialite)$',
            'methods' => ['GET'],
            'roles' => 'PUBLIC_ACCESS',
        ], $publicRules);
    }

    public function testOnlyModerationAndSuperAdminsPassTheContentVoter(): void
    {
        $voter = new AdminRoleVoter();
        foreach (['FINANCE_ADMIN' => false, 'SUPPORT_ADMIN' => false, 'MODERATION_ADMIN' => true, 'SUPER_ADMIN' => true] as $role => $allowed) {
            $admin = (new Admin())->setAdminRole($role)->setStatus('active');
            $user = (new User())->setAdmin($admin);
            $token = new UsernamePasswordToken($user, 'api', ['ROLE_ADMIN']);
            self::assertSame($allowed, $voter->vote($token, null, [AdminRoleVoter::MODERATION]) === \Symfony\Component\Security\Core\Authorization\Voter\VoterInterface::ACCESS_GRANTED, $role);
        }
    }

    public function testSeedCreatesOnlyValidDraftContent(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturn(null);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->with(SitePage::class)->willReturn($repository);
        $persisted = [];
        $entityManager->expects(self::exactly(18))
            ->method('persist')
            ->willReturnCallback(static function (object $entity) use (&$persisted): void {
                $persisted[] = $entity;
            });
        $entityManager->expects(self::once())->method('flush');
        $command = new SeedSiteContentDraftsCommand($entityManager);
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute([]));
        self::assertSame(4, count(array_filter($persisted, static fn (object $entity): bool => $entity instanceof SitePage)));
        $blocks = array_values(array_filter($persisted, static fn (object $entity): bool => $entity instanceof SiteContentBlock));
        self::assertCount(14, $blocks);
        foreach ($persisted as $entity) {
            if ($entity instanceof SitePage) {
                self::assertSame(SitePublicationStatus::DRAFT, $entity->getStatus());
            }
        }
        foreach ($blocks as $block) {
            self::assertSame(SitePublicationStatus::DRAFT, $block->getStatus());
            self::assertSame([], $this->validator->validateBlock($block->getType(), $block->getPayload()), $block->getBlockKey());
        }
    }

    public function testCacheKeysAreInvalidatedAfterEditorialChanges(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::exactly(2))->method('delete')->willReturnCallback(
            static function (string $key): bool {
                self::assertContains($key, ['site_public_page_home', 'site_public_config']);
                return true;
            },
        );

        $siteCache = new SiteContentCache($cache);
        $siteCache->invalidatePage('home');
        $siteCache->invalidateSettings();
    }
}
