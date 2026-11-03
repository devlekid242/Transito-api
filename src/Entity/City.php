<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use App\Repository\CityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: CityRepository::class)]
#[ORM\Table(name: '`cities`')]
#[ApiResource(
    normalizationContext: ['groups' => ['city:read']],
    denormalizationContext: ['groups' => ['city:write']],
    operations: [
        new \ApiPlatform\Metadata\GetCollection(security: "is_granted('IS_AUTHENTICATED_FULLY')"),
        new \ApiPlatform\Metadata\Get(security: "is_granted('IS_AUTHENTICATED_FULLY')"),
        new \ApiPlatform\Metadata\Post(security: "is_granted('ROLE_ADMIN')"),
        new \ApiPlatform\Metadata\Put(security: "is_granted('ROLE_ADMIN')"),
        new \ApiPlatform\Metadata\Patch(security: "is_granted('ROLE_ADMIN')"),
        new \ApiPlatform\Metadata\Delete(security: "is_granted('ROLE_ADMIN')")
    ]
)]
class City
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['city:read', 'point:read', 'trip:read'])]
    private ?int $id = null;

    #[ORM\Column(length: 100, unique: true)]
    #[Assert\NotBlank(message: "Le nom de la ville est obligatoire.")]
    #[Groups(['city:read', 'city:write'])]
    private ?string $name = null;

    #[ORM\Column(length: 10, nullable: true)]
    #[Groups(['city:read', 'city:write'])]
    private ?string $code = null; // Ex: BZV, PNR, DLA, YAO

    #[ORM\Column(length: 100, nullable: true)]
    #[Groups(['city:read', 'city:write'])]
    private ?string $country = 'Congo';

    #[ORM\Column(name: 'is_active', type: Types::SMALLINT, options: ['default' => 1])]
    #[Groups(['city:read', 'city:write'])]
    private int $isActive = 1;

    #[ORM\Column(name: 'show_on_site', type: Types::BOOLEAN, options: ['default' => false])]
    #[Groups(['city:read', 'city:write'])]
    private bool $showOnSite = false;

    #[ORM\Column(name: 'site_display_order', type: Types::INTEGER, nullable: true)]
    #[Assert\PositiveOrZero]
    #[Groups(['city:read', 'city:write'])]
    private ?int $siteDisplayOrder = null;

    #[ORM\Column(name: 'image_path', length: 255, nullable: true)]
    private ?string $imagePath = null;

    #[ORM\Column(name: 'image_updated_at', type: Types::DATETIME_IMMUTABLE, nullable: true, precision: 6)]
    private ?\DateTimeImmutable $imageUpdatedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_MUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
    #[Groups(['city:read'])]
    private ?\DateTimeInterface $createdAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;
        return $this;
    }

    public function getCode(): ?string
    {
        return $this->code;
    }

    public function setCode(?string $code): static
    {
        $this->code = $code;
        return $this;
    }

    public function getCountry(): ?string
    {
        return $this->country;
    }

    public function setCountry(?string $country): static
    {
        $this->country = $country;
        return $this;
    }

    public function getIsActive(): int
    {
        return $this->isActive;
    }

    public function setIsActive(int $isActive): static
    {
        $this->isActive = $isActive;
        return $this;
    }

    public function isShowOnSite(): bool
    {
        return $this->showOnSite;
    }

    public function setShowOnSite(bool $showOnSite): static
    {
        $this->showOnSite = $showOnSite;
        return $this;
    }

    public function getSiteDisplayOrder(): ?int
    {
        return $this->siteDisplayOrder;
    }

    public function setSiteDisplayOrder(?int $siteDisplayOrder): static
    {
        $this->siteDisplayOrder = $siteDisplayOrder;
        return $this;
    }

    public function getImagePath(): ?string
    {
        return $this->imagePath;
    }

    public function setImagePath(?string $imagePath): static
    {
        $this->imagePath = $imagePath;
        return $this;
    }

    public function getImageUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->imageUpdatedAt;
    }

    public function setImageUpdatedAt(?\DateTimeImmutable $imageUpdatedAt): static
    {
        $this->imageUpdatedAt = $imageUpdatedAt;
        return $this;
    }

    public function getCreatedAt(): ?\DateTimeInterface
    {
        return $this->createdAt;
    }
}