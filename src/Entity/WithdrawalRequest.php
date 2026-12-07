<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use App\Controller\Partner\PartnerFinanceController;
use App\Controller\Admin\AdminWithdrawalController;
use App\Entity\Agency;
use App\Entity\User;
use App\Repository\WithdrawalRequestRepository;
use App\Service\XafAmount;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: WithdrawalRequestRepository::class)]
#[ORM\Table(name: '`withdrawal_requests`')]
#[ApiResource(
    normalizationContext: ['groups' => ['withdrawal:admin:read']],
    denormalizationContext: ['groups' => ['withdrawal:write']],
    operations: [
        new Get(security: "is_granted('ROLE_ADMIN')", normalizationContext: ['groups' => ['withdrawal:admin:read']]),
        new Post(
            uriTemplate: '/partner/withdrawals',
            controller: PartnerFinanceController::class . '::createWithdrawal',
            name: 'api_partner_withdrawals_create',
            security: "is_granted('AGENCY_ADMIN_ACCESS') or is_granted('ROLE_ADMIN')"
        ),
        new Get(
            uriTemplate: '/partner/withdrawals/{id}',
            controller: PartnerFinanceController::class . '::getWithdrawal',
            name: 'api_partner_withdrawals_detail',
            security: "is_granted('AGENCY_ADMIN_ACCESS') or is_granted('ROLE_ADMIN')",
            normalizationContext: ['groups' => ['withdrawal:partner:read']]
        ),
        new GetCollection(
            uriTemplate: '/partner/withdrawals',
            controller: PartnerFinanceController::class . '::listWithdrawals',
            name: 'api_partner_withdrawals_list',
            security: "is_granted('AGENCY_ADMIN_ACCESS') or is_granted('ROLE_ADMIN')",
            normalizationContext: ['groups' => ['withdrawal:partner:read']]
        ),
        // Traitement admin : ces routes gèrent les demandes de retrait côté administration
        new GetCollection(
            uriTemplate: '/admin/withdrawals',
            controller: AdminWithdrawalController::class . '::list',
            name: 'api_admin_withdrawals_list',
            security: "is_granted('ROLE_ADMIN')"
        ),
        new Get(
            uriTemplate: '/admin/withdrawals/{id}',
            controller: AdminWithdrawalController::class . '::detail',
            name: 'api_admin_withdrawals_detail',
            security: "is_granted('ROLE_ADMIN')"
        ),
        new Get(
            uriTemplate: '/admin/withdrawals/{id}/check-solvency',
            controller: AdminWithdrawalController::class . '::checkSolvency',
            name: 'api_admin_withdrawals_check_solvency',
            security: "is_granted('ROLE_ADMIN')"
        ),
        new Post(
            uriTemplate: '/admin/withdrawals/{id}/approve',
            controller: AdminWithdrawalController::class . '::approve',
            name: 'api_admin_withdrawals_approve',
            security: "is_granted('ROLE_ADMIN')"
        ),
        new Post(
            uriTemplate: '/admin/withdrawals/{id}/reject',
            controller: AdminWithdrawalController::class . '::reject',
            name: 'api_admin_withdrawals_reject',
            security: "is_granted('ROLE_ADMIN')"
        )
    ]
)]
class WithdrawalRequest
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['withdrawal:admin:read', 'withdrawal:partner:read'])]
    private ?int $id = null;

    // L'agence propriétaire du portefeuille débité. Tous les agents d'une même
    // agence (admin_agence ou agent_quai) partagent donc le même historique de
    // retraits, puisque c'est l'agence — et non l'agent — qui possède les fonds.
    #[ORM\ManyToOne(targetEntity: Agency::class)]
    #[ORM\JoinColumn(name: 'agency_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    #[Groups(['withdrawal:admin:read'])]
    private ?Agency $agency = null;

    // L'utilisateur (agent) qui a initié la demande — traçabilité uniquement,
    // n'est plus utilisé pour retrouver le solde ou l'historique.
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'requested_by_user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    #[Groups(['withdrawal:admin:read'])]
    private ?User $requestedBy = null;

    #[ORM\Column(type: Types::BIGINT)]
    #[Assert\NotBlank(message: 'Le montant est obligatoire.')]
    #[Assert\Positive(message: 'Le montant doit être positif.')]
    #[Groups(['withdrawal:admin:read', 'withdrawal:partner:read', 'withdrawal:write'])]
    private ?int $amount = null;

    #[ORM\Column(length: 50)]
    #[Assert\NotBlank(message: 'La méthode de retrait est obligatoire.')]
    #[Groups(['withdrawal:admin:read', 'withdrawal:partner:read', 'withdrawal:write'])]
    private ?string $method = null;

    // Empêche les doublons de demande lors d'un double clic ou d'un retry réseau.
    #[ORM\Column(name: 'idempotency_key', length: 100, nullable: true, unique: true)]
    #[Groups(['withdrawal:admin:read'])]
    private ?string $idempotencyKey = null;

    // pending | approved | rejected
    #[ORM\Column(length: 50)]
    #[Groups(['withdrawal:admin:read', 'withdrawal:partner:read'])]
    private ?string $status = 'pending';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Groups(['withdrawal:admin:read', 'withdrawal:partner:read', 'withdrawal:write'])]
    private ?string $notes = null;

    // Renseigné par l'admin lors de l'approbation ou du rejet
    #[ORM\Column(name: 'admin_note', type: Types::TEXT, nullable: true)]
    #[Groups(['withdrawal:admin:read'])]
    private ?string $adminNote = null;

    // L'admin qui a traité cette demande — pour la traçabilité
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'processed_by_admin_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    #[Groups(['withdrawal:admin:read'])]
    private ?User $processedByAdmin = null;

    // Flag pour autoriser le paiement forcé (contourne la vérification de solvabilité)
    #[ORM\Column(name: 'force_paid', type: Types::BOOLEAN, options: ['default' => false])]
    #[Groups(['withdrawal:admin:read'])]
    private bool $forcePaid = false;

    #[ORM\Column(name: 'processed_at', type: Types::DATETIME_MUTABLE, nullable: true)]
    #[Groups(['withdrawal:admin:read', 'withdrawal:partner:read'])]
    private ?\DateTimeInterface $processedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_MUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
    #[Groups(['withdrawal:admin:read', 'withdrawal:partner:read'])]
    private ?\DateTimeInterface $createdAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAgency(): ?Agency
    {
        return $this->agency;
    }

    public function setAgency(?Agency $agency): static
    {
        $this->agency = $agency;
        return $this;
    }

    public function getRequestedBy(): ?User
    {
        return $this->requestedBy;
    }

    public function setRequestedBy(?User $requestedBy): static
    {
        $this->requestedBy = $requestedBy;
        return $this;
    }

    public function getAmount(): ?int
    {
        return $this->amount;
    }

    public function setAmount(int|string $amount): static
    {
        $this->amount = XafAmount::parse($amount, 'withdrawal.amount');
        return $this;
    }

    public function getMethod(): ?string
    {
        return $this->method;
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

    public function setMethod(string $method): static
    {
        $this->method = $method;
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

    public function getNotes(): ?string
    {
        return $this->notes;
    }

    public function setNotes(?string $notes): static
    {
        $this->notes = $notes;
        return $this;
    }

    public function getAdminNote(): ?string
    {
        return $this->adminNote;
    }

    public function setAdminNote(?string $adminNote): static
    {
        $this->adminNote = $adminNote;
        return $this;
    }

    public function getProcessedByAdmin(): ?User
    {
        return $this->processedByAdmin;
    }

    public function setProcessedByAdmin(?User $processedByAdmin): static
    {
        $this->processedByAdmin = $processedByAdmin;
        return $this;
    }

    public function isForcePaid(): bool
    {
        return $this->forcePaid;
    }

    public function setForcePaid(bool $forcePaid): static
    {
        $this->forcePaid = $forcePaid;
        return $this;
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

    public function getCreatedAt(): ?\DateTimeInterface
    {
        return $this->createdAt;
    }
}
