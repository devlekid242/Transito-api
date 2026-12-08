<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use App\Controller\PaymentController;
use App\Repository\PaymentLogRepository;
use App\Service\XafAmount;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

#[ORM\Entity(repositoryClass: PaymentLogRepository::class)]
#[ORM\Table(name: '`payment_logs`')]
#[ApiResource(
    normalizationContext: ['groups' => ['payment:read']],
    // Généralement, on empêche l'écriture directe via l'API, ce sont nos webhooks internes qui créent les logs
    operations: [
        new Get(security: "is_granted('ROLE_ADMIN')"),
        new GetCollection(security: "is_granted('ROLE_ADMIN')"),
        new Get(
            uriTemplate: '/payments/methods',
            controller: PaymentController::class . '::methods',
            name: 'api_payments_methods'
        ),
        new Post(
            uriTemplate: '/payments/initiate',
            controller: PaymentController::class . '::initiate',
            name: 'api_payments_initiate'
        ),
        new Post(
            uriTemplate: '/payments/confirm',
            controller: PaymentController::class . '::confirm',
            name: 'api_payments_confirm'
        ),
        new Get(
            uriTemplate: '/payments/history',
            controller: PaymentController::class . '::history',
            name: 'api_payments_history'
        ),
        new Get(
            uriTemplate: '/payments/{id}',
            controller: PaymentController::class . '::detail',
            name: 'api_payments_detail'
        ),
        new Post(
            uriTemplate: '/payments/{id}/refund',
            controller: PaymentController::class . '::refund',
            name: 'api_payments_refund'
        ),
        new Post(
            uriTemplate: '/payments/validate-card',
            controller: PaymentController::class . '::validateCard',
            name: 'api_payments_validate_card'
        ),
        new Get(
            uriTemplate: '/payments/transaction/{transactionId}',
            controller: PaymentController::class . '::transactionStatus',
            name: 'api_payments_transaction_status'
        )
    ]
)]
class PaymentLog
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['payment:read'])]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Reservation::class)]
    #[ORM\JoinColumn(name: 'reservation_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    #[Groups(['payment:read'])]
    private ?Reservation $reservation = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    #[Groups(['payment:read'])]
    private ?User $user = null;

    #[ORM\Column(length: 50)]
    #[Groups(['payment:read'])]
    private ?string $operator = null; // Ex: MTN, AIRTEL

    #[ORM\Column(name: 'payment_gateway', length: 20, options: ['default' => 'legacy'])]
    private string $paymentGateway = 'legacy';

    #[ORM\Column(length: 100, unique: true)]
    #[Groups(['payment:read'])]
    private ?string $reference = null; // L'ID envoyé par l'opérateur GSM

    #[ORM\Column(name: 'provider_reference', length: 150, nullable: true, unique: true)]
    #[Groups(['payment:read'])]
    private ?string $providerReference = null;

    // Clé d'idempotence fournie par le client pour empêcher les doublons de paiement.
    #[ORM\Column(name: 'idempotency_key', length: 100, nullable: true, unique: true)]
    private ?string $idempotencyKey = null;

    #[ORM\Column(type: Types::BIGINT)]
    #[Groups(['payment:read'])]
    private ?int $amount = null;

    #[ORM\Column(length: 30)]
    #[Groups(['payment:read'])]
    private ?string $status = null; // Ex: SUCCESS, FAILED, PENDING

    #[ORM\Column(name: 'raw_response', type: Types::TEXT, nullable: true)]
    // On cache généralement la réponse brute dans l'API publique pour des raisons de sécurité
    private ?string $rawResponse = null; 

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_MUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
    #[Groups(['payment:read'])]
    private ?\DateTimeInterface $createdAt = null;

    /**
     * 👈 NOUVEAU : date à laquelle ce log a quitté son état PENDING initial
     * (SUCCESS, FAILED, REFUNDED, REFUNDED_COMPLETED, REFUNDED_FORCE...).
     * Manquait totalement auparavant : createdAt seul ne permet pas de
     * distinguer "quand la transaction a été initiée" de "quand elle a été
     * validée/rejetée", ce qui empêchait tout suivi correct du délai de
     * traitement d'un paiement/remboursement. Renseigné par
     * PaymentController::confirm() et PaymentController::refund().
     * Nécessite une migration ajoutant la colonne `processed_at`
     * (DATETIME NULL) à la table `payment_logs`.
     */
    #[ORM\Column(name: 'processed_at', type: Types::DATETIME_MUTABLE, nullable: true)]
    #[Groups(['payment:read'])]
    private ?\DateTimeInterface $processedAt = null;

    #[ORM\Column(name: 'provider_paid_at', type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $providerPaidAt = null;

    #[ORM\Column(name: 'reservation_expired_at', type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $reservationExpiredAt = null;

    #[ORM\Column(name: 'expiration_check_attempts', type: Types::SMALLINT, options: ['default' => 0])]
    private int $expirationCheckAttempts = 0;

    #[ORM\Column(name: 'expiration_status_unknown', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $expirationStatusUnknown = false;

    #[ORM\Column(name: 'late_payment_refund', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $latePaymentRefund = false;

    #[ORM\Column(name: 'late_refund_notified_at', type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $lateRefundNotifiedAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getReservation(): ?Reservation
    {
        return $this->reservation;
    }

    public function setReservation(?Reservation $reservation): static
    {
        $this->reservation = $reservation;
        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;
        return $this;
    }

    public function getOperator(): ?string
    {
        return $this->operator;
    }

    public function setOperator(string $operator): static
    {
        $this->operator = $operator;
        return $this;
    }

    public function getPaymentGateway(): string
    {
        return $this->paymentGateway;
    }

    public function setPaymentGateway(string $paymentGateway): static
    {
        if (!in_array($paymentGateway, ['legacy', 'pawapay'], true)) {
            throw new \InvalidArgumentException('Passerelle de paiement inconnue.');
        }
        $this->paymentGateway = $paymentGateway;
        return $this;
    }

    public function getProviderReference(): ?string
    {
        return $this->providerReference;
    }

    public function getIdempotencyKey(): ?string
    {
        return $this->idempotencyKey;
    }

    public function setIdempotencyKey(?string $idempotencyKey): static
    {
        $this->idempotencyKey = $idempotencyKey;
        return $this;
    }

    public function setProviderReference(?string $providerReference): static
    {
        $this->providerReference = $providerReference;
        return $this;
    }

    public function getReference(): ?string
    {
        return $this->reference;
    }

    public function setReference(string $reference): static
    {
        $this->reference = $reference;
        return $this;
    }

    public function getAmount(): ?int
    {
        return $this->amount;
    }

    public function setAmount(int|string $amount): static
    {
        $amount = XafAmount::parse($amount, 'paymentLog.amount');
        if ($amount < 0) {
            throw new \InvalidArgumentException('Le montant du paiement ne peut pas être négatif.');
        }
        $this->amount = $amount;
        return $this;
    }

    public function getStatus(): ?string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;
        return $this;
    }

    public function getRawResponse(): ?string
    {
        return $this->rawResponse;
    }

    public function setRawResponse(?string $rawResponse): static
    {
        $this->rawResponse = $rawResponse;
        return $this;
    }

    public function getCreatedAt(): ?\DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getProcessedAt(): ?\DateTimeInterface
    {
        return $this->processedAt;
    }

    public function setProcessedAt(?\DateTimeInterface $processedAt): static
    {
        $this->processedAt = $processedAt;
        return $this;
    }

    public function getProviderPaidAt(): ?\DateTimeInterface
    {
        return $this->providerPaidAt;
    }

    public function setProviderPaidAt(?\DateTimeInterface $providerPaidAt): static
    {
        $this->providerPaidAt = $providerPaidAt;
        return $this;
    }

    public function getReservationExpiredAt(): ?\DateTimeInterface
    {
        return $this->reservationExpiredAt;
    }

    public function setReservationExpiredAt(?\DateTimeInterface $reservationExpiredAt): static
    {
        $this->reservationExpiredAt = $reservationExpiredAt;
        return $this;
    }

    public function getExpirationCheckAttempts(): int
    {
        return $this->expirationCheckAttempts;
    }

    public function incrementExpirationCheckAttempts(): static
    {
        ++$this->expirationCheckAttempts;
        return $this;
    }

    public function isExpirationStatusUnknown(): bool
    {
        return $this->expirationStatusUnknown;
    }

    public function setExpirationStatusUnknown(bool $expirationStatusUnknown): static
    {
        $this->expirationStatusUnknown = $expirationStatusUnknown;
        return $this;
    }

    public function isLatePaymentRefund(): bool
    {
        return $this->latePaymentRefund;
    }

    public function setLatePaymentRefund(bool $latePaymentRefund): static
    {
        $this->latePaymentRefund = $latePaymentRefund;
        return $this;
    }

    public function getLateRefundNotifiedAt(): ?\DateTimeInterface
    {
        return $this->lateRefundNotifiedAt;
    }

    public function setLateRefundNotifiedAt(?\DateTimeInterface $lateRefundNotifiedAt): static
    {
        $this->lateRefundNotifiedAt = $lateRefundNotifiedAt;
        return $this;
    }
}