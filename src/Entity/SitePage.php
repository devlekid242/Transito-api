<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'site_pages')]
#[ORM\UniqueConstraint(name: 'uniq_site_page_slug', columns: ['slug'])]
class SitePage
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 32, enumType: SitePageSlug::class)]
    private SitePageSlug $slug;

    #[ORM\Column(length: 255)]
    private string $title = '';

    #[ORM\Column(length: 70, nullable: true)]
    private ?string $metaTitle = null;

    #[ORM\Column(length: 160, nullable: true)]
    private ?string $metaDescription = null;

    #[ORM\Column(length: 16, enumType: SitePublicationStatus::class)]
    private SitePublicationStatus $status = SitePublicationStatus::DRAFT;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    #[ORM\ManyToOne(targetEntity: Admin::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Admin $updatedBy = null;

    /** @var Collection<int, SiteContentBlock> */
    #[ORM\OneToMany(mappedBy: 'page', targetEntity: SiteContentBlock::class, cascade: ['remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC', 'id' => 'ASC'])]
    private Collection $blocks;

    public function __construct(SitePageSlug $slug, string $title)
    {
        $this->slug = $slug;
        $this->title = $title;
        $this->updatedAt = new \DateTimeImmutable();
        $this->blocks = new ArrayCollection();
    }

    public function getId(): ?int { return $this->id; }
    public function getSlug(): SitePageSlug { return $this->slug; }
    public function setSlug(SitePageSlug $slug): static { $this->slug = $slug; $this->touch(); return $this; }
    public function getTitle(): string { return $this->title; }
    public function setTitle(string $title): static { $this->title = $title; $this->touch(); return $this; }
    public function getMetaTitle(): ?string { return $this->metaTitle; }
    public function setMetaTitle(?string $value): static { $this->metaTitle = $value; $this->touch(); return $this; }
    public function getMetaDescription(): ?string { return $this->metaDescription; }
    public function setMetaDescription(?string $value): static { $this->metaDescription = $value; $this->touch(); return $this; }
    public function getStatus(): SitePublicationStatus { return $this->status; }
    public function setStatus(SitePublicationStatus $status): static
    {
        $this->status = $status;
        $this->publishedAt = $status === SitePublicationStatus::PUBLISHED ? new \DateTimeImmutable() : null;
        $this->touch();
        return $this;
    }
    public function getPublishedAt(): ?\DateTimeImmutable { return $this->publishedAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function getUpdatedBy(): ?Admin { return $this->updatedBy; }
    public function setUpdatedBy(?Admin $admin): static { $this->updatedBy = $admin; $this->touch(); return $this; }
    /** @return Collection<int, SiteContentBlock> */
    public function getBlocks(): Collection { return $this->blocks; }
    public function touch(): void { $this->updatedAt = new \DateTimeImmutable(); }
}
