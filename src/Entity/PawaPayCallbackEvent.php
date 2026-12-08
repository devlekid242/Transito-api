<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(
    name: 'pawapay_callback_events',
    uniqueConstraints: [new ORM\UniqueConstraint(name: 'uniq_pawapay_callback_deposit_status', columns: ['deposit_id', 'final_status'])],
    indexes: [new ORM\Index(name: 'idx_pawapay_callback_pending', columns: ['processing_status', 'received_at'])],
)]
class PawaPayCallbackEvent
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSED = 'processed';
    public const STATUS_NEEDS_ATTENTION = 'needs_attention';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(name: 'deposit_id', length: 36)]
    private string $depositId;

    #[ORM\Column(name: 'final_status', length: 40)]
    private string $finalStatus;

    #[ORM\Column(name: 'raw_body', type: Types::TEXT)]
    private string $rawBody;

    #[ORM\Column(name: 'processing_status', length: 24, options: ['default' => self::STATUS_PENDING])]
    private string $processingStatus = self::STATUS_PENDING;

    #[ORM\Column(name: 'attempt_count', options: ['default' => 0])]
    private int $attemptCount = 0;

    #[ORM\Column(name: 'last_error', type: Types::TEXT, nullable: true)]
    private ?string $lastError = null;

    #[ORM\Column(name: 'received_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $receivedAt;

    #[ORM\Column(name: 'processed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $processedAt = null;

    public function __construct(string $depositId, string $finalStatus, string $rawBody)
    {
        $this->depositId = $depositId;
        $this->finalStatus = $finalStatus;
        $this->rawBody = $rawBody;
        $this->receivedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getDepositId(): string { return $this->depositId; }
    public function getFinalStatus(): string { return $this->finalStatus; }
    public function getRawBody(): string { return $this->rawBody; }
    public function getProcessingStatus(): string { return $this->processingStatus; }
    public function getAttemptCount(): int { return $this->attemptCount; }
    public function getLastError(): ?string { return $this->lastError; }
    public function getReceivedAt(): \DateTimeImmutable { return $this->receivedAt; }

    public function recordAttempt(?string $error = null): static
    {
        ++$this->attemptCount;
        $this->lastError = $error;
        return $this;
    }

    public function setLastError(string $error): static
    {
        $this->lastError = $error;
        return $this;
    }

    public function markProcessed(): static
    {
        $this->processingStatus = self::STATUS_PROCESSED;
        $this->processedAt = new \DateTimeImmutable();
        $this->lastError = null;
        return $this;
    }

    public function markNeedsAttention(string $reason): static
    {
        $this->processingStatus = self::STATUS_NEEDS_ATTENTION;
        $this->processedAt = new \DateTimeImmutable();
        $this->lastError = $reason;
        return $this;
    }
}
