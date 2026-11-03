<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'site_content_blocks')]
#[ORM\UniqueConstraint(name: 'uniq_site_block_key_per_page', columns: ['page_id', 'block_key'])]
#[ORM\Index(name: 'idx_site_block_page_position', columns: ['page_id', 'position'])]
class SiteContentBlock
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: SitePage::class, inversedBy: 'blocks')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private SitePage $page;

    #[ORM\Column(name: 'block_key', length: 80)]
    private string $blockKey = '';

    #[ORM\Column(length: 24, enumType: SiteContentBlockType::class)]
    private SiteContentBlockType $type;

    #[ORM\Column(type: Types::JSON)]
    private array $payload = [];

    #[ORM\Column]
    private int $position = 0;

    #[ORM\Column(length: 16, enumType: SitePublicationStatus::class)]
    private SitePublicationStatus $status = SitePublicationStatus::DRAFT;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    #[ORM\ManyToOne(targetEntity: Admin::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Admin $updatedBy = null;

    public function __construct(SitePage $page, string $blockKey, SiteContentBlockType $type, array $payload)
    {
        $this->page = $page;
        $this->blockKey = $blockKey;
        $this->type = $type;
        $this->payload = $payload;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getPage(): SitePage { return $this->page; }
    public function setPage(SitePage $page): static { $this->page = $page; $this->touch(); return $this; }
    public function getBlockKey(): string { return $this->blockKey; }
    public function setBlockKey(string $value): static { $this->blockKey = $value; $this->touch(); return $this; }
    public function getType(): SiteContentBlockType { return $this->type; }
    public function setType(SiteContentBlockType $type): static { $this->type = $type; $this->touch(); return $this; }
    public function getPayload(): array { return $this->payload; }
    public function setPayload(array $payload): static { $this->payload = $payload; $this->touch(); return $this; }
    public function getPosition(): int { return $this->position; }
    public function setPosition(int $position): static { $this->position = $position; $this->touch(); return $this; }
    public function getStatus(): SitePublicationStatus { return $this->status; }
    public function setStatus(SitePublicationStatus $status): static { $this->status = $status; $this->touch(); return $this; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function getUpdatedBy(): ?Admin { return $this->updatedBy; }
    public function setUpdatedBy(?Admin $admin): static { $this->updatedBy = $admin; $this->touch(); return $this; }
    public function touch(): void { $this->updatedAt = new \DateTimeImmutable(); }
}
