<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ContactMessageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ContactMessageRepository::class)]
#[ORM\Table(name: 'contact_messages')]
#[ORM\Index(name: 'idx_contact_message_status_created', columns: ['status', 'created_at'])]
#[ORM\Index(name: 'idx_contact_message_email', columns: ['email'])]
class ContactMessage
{
    public const STATUS_NEW = 'NEW';
    public const STATUS_READ = 'READ';
    public const STATUS_ARCHIVED = 'ARCHIVED';
    public const STATUSES = [self::STATUS_NEW, self::STATUS_READ, self::STATUS_ARCHIVED];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100)]
    private string $name;

    #[ORM\Column(length: 180)]
    private string $email;

    #[ORM\Column(length: 150)]
    private string $subject;

    #[ORM\Column(type: Types::TEXT)]
    private string $message;

    #[ORM\Column(length: 16, options: ['default' => self::STATUS_NEW])]
    private string $status = self::STATUS_NEW;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'read_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $readAt = null;

    #[ORM\ManyToOne(targetEntity: Admin::class)]
    #[ORM\JoinColumn(name: 'read_by_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?Admin $readBy = null;

    #[ORM\Column(name: 'ip_hash', length: 64)]
    private string $ipHash;

    #[ORM\Column(name: 'user_agent', length: 512, nullable: true)]
    private ?string $userAgent;

    public function __construct(
        string $name,
        string $email,
        string $subject,
        string $message,
        string $ipHash,
        ?string $userAgent,
    ) {
        $this->name = $name;
        $this->email = $email;
        $this->subject = $subject;
        $this->message = $message;
        $this->ipHash = $ipHash;
        $this->userAgent = $userAgent;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function getEmail(): string { return $this->email; }
    public function getSubject(): string { return $this->subject; }
    public function getMessage(): string { return $this->message; }
    public function getStatus(): string { return $this->status; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getReadAt(): ?\DateTimeImmutable { return $this->readAt; }
    public function getReadBy(): ?Admin { return $this->readBy; }
    public function getIpHash(): string { return $this->ipHash; }
    public function getUserAgent(): ?string { return $this->userAgent; }

    public function changeStatus(string $status, ?Admin $admin = null): void
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('Invalid contact message status.');
        }

        $this->status = $status;
        $this->readAt = $status === self::STATUS_READ ? new \DateTimeImmutable() : null;
        $this->readBy = $status === self::STATUS_READ ? $admin : null;
    }
}
