<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'site_settings')]
class SiteSetting
{
    #[ORM\Id]
    #[ORM\Column(name: 'setting_key', length: 40, enumType: SiteSettingKey::class)]
    private SiteSettingKey $key;

    #[ORM\Column(type: Types::TEXT)]
    private string $value = '';

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    #[ORM\ManyToOne(targetEntity: Admin::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Admin $updatedBy = null;

    public function __construct(SiteSettingKey $key, string $value)
    {
        $this->key = $key;
        $this->value = $value;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getKey(): SiteSettingKey { return $this->key; }
    public function getValue(): string { return $this->value; }
    public function setValue(string $value): static { $this->value = $value; $this->touch(); return $this; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function getUpdatedBy(): ?Admin { return $this->updatedBy; }
    public function setUpdatedBy(?Admin $admin): static { $this->updatedBy = $admin; $this->touch(); return $this; }
    public function touch(): void { $this->updatedAt = new \DateTimeImmutable(); }
}
