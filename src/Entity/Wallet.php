<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use App\Repository\WalletRepository;
use App\Service\XafAmount;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * Portefeuille d'une agence.
 *
 * Règle d'or : ce solde ne doit JAMAIS être modifié directement depuis un
 * contrôleur. Toute écriture doit passer par App\Service\WalletService, qui
 * garantit que chaque variation de solde est accompagnée d'une ligne dans
 * WalletTransaction (le "ledger"), afin que le solde affiché soit toujours
 * expliqué par un historique traçable.
 */
#[ORM\Entity(repositoryClass: WalletRepository::class)]
#[ORM\Table(name: '`wallets`')]
#[ApiResource(
    normalizationContext: ['groups' => ['wallet:read']],
    operations: [
        new Get(security: "is_granted('ROLE_ADMIN')"),
    ]
)]
class Wallet
{
    public const TYPE_AGENCY = 'agency';
    public const TYPE_PLATFORM = 'platform';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['wallet:read'])]
    private ?int $id = null;

    #[ORM\OneToOne(inversedBy: 'wallet', targetEntity: Agency::class)]
    #[ORM\JoinColumn(name: 'agency_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE', unique: true)]
    #[Groups(['wallet:read'])]
    private ?Agency $agency = null;

    #[ORM\Column(length: 20, options: ['default' => 'agency'])]
    #[Groups(['wallet:read'])]
    private string $type = self::TYPE_AGENCY;

    // Solde immédiatement disponible pour une demande de retrait
    #[ORM\Column(name: 'available_balance', type: Types::BIGINT, options: ['default' => 0])]
    #[Groups(['wallet:read'])]
    private int $availableBalance = 0;

    // Fonds bloqués en attente d'embarquement des passagers (réservation payée mais billets non encore validés)
    #[ORM\Column(name: 'blocked_balance', type: Types::BIGINT, options: ['default' => 0])]
    #[Groups(['wallet:read'])]
    private int $blockedBalance = 0;

    // Fonds bloqués le temps qu'une demande de retrait en cours soit traitée par l'admin
    #[ORM\Column(name: 'reserved_balance', type: Types::BIGINT, options: ['default' => 0])]
    #[Groups(['wallet:read'])]
    private int $reservedBalance = 0;

    // Cumul historique des gains nets crédités (indicatif, ne diminue jamais)
    #[ORM\Column(name: 'total_earned', type: Types::BIGINT, options: ['default' => 0])]
    #[Groups(['wallet:read'])]
    private int $totalEarned = 0;

    // Cumul historique des montants effectivement versés à l'agence
    #[ORM\Column(name: 'total_withdrawn', type: Types::BIGINT, options: ['default' => 0])]
    #[Groups(['wallet:read'])]
    private int $totalWithdrawn = 0;

    // Statut de gel du portefeuille : false = actif, true = gelé
    #[ORM\Column(name: 'is_frozen', type: Types::BOOLEAN, options: ['default' => false])]
    #[Groups(['wallet:read'])]
    private bool $isFrozen = false;

    // Date à laquelle le portefeuille a été gelé/dégelé
    #[ORM\Column(name: 'frozen_at', type: Types::DATETIME_MUTABLE, nullable: true)]
    #[Groups(['wallet:read'])]
    private ?\DateTimeInterface $frozenAt = null;

    // Admin qui a gelé/dégelé le portefeuille (pour traçabilité)
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'frozen_by_admin_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    #[Groups(['wallet:read'])]
    private ?User $frozenByAdmin = null;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_MUTABLE)]
    #[Groups(['wallet:read'])]
    private ?\DateTimeImmutable $updatedAt = null;

    /**
     * 👈 NOUVEAU (audit intégrité financière) : verrouillage optimiste.
     * Aucune mutation de solde (WalletService, AdminWalletController,
     * AdminRefundController, AdminWithdrawalController) ne verrouillait la
     * ligne wallet — deux écritures concurrentes (ex: deux demandes de
     * retrait créées en même temps, ou un crédit manuel admin en même temps
     * qu'un remboursement) pouvaient toutes deux lire le même solde de
     * départ et écraser silencieusement l'une des deux mises à jour.
     * Avec #[ORM\Version], Doctrine lève une OptimisticLockException sur la
     * seconde écriture concurrente au lieu de la perdre silencieusement —
     * à traiter (retry) dans les contrôleurs appelants.
     * Nécessite une migration ajoutant la colonne `version` (INT NOT NULL
     * DEFAULT 1) à la table `wallets`.
     */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER)]
    private int $version = 1;

    public function __construct()
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getVersion(): int
    {
        return $this->version;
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

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): static
    {
        $this->type = $type;
        return $this;
    }

    public function isPlatform(): bool
    {
        return $this->type === self::TYPE_PLATFORM;
    }

    public function isAgency(): bool
    {
        return $this->type === self::TYPE_AGENCY;
    }

    public function getAvailableBalance(): int
    {
        return $this->availableBalance;
    }

    public function setAvailableBalance(int|string $availableBalance): static
    {
        $availableBalance = XafAmount::parse($availableBalance, 'wallet.availableBalance');
        $this->assertNonNegative($availableBalance);
        $this->availableBalance = $availableBalance;
        return $this;
    }

    public function getBlockedBalance(): int
    {
        return $this->blockedBalance;
    }

    public function setBlockedBalance(int|string $blockedBalance): static
    {
        $blockedBalance = XafAmount::parse($blockedBalance, 'wallet.blockedBalance');
        $this->assertNonNegative($blockedBalance);
        $this->blockedBalance = $blockedBalance;
        return $this;
    }

    public function getReservedBalance(): int
    {
        return $this->reservedBalance;
    }

    public function setReservedBalance(int|string $reservedBalance): static
    {
        $reservedBalance = XafAmount::parse($reservedBalance, 'wallet.reservedBalance');
        $this->assertNonNegative($reservedBalance);
        $this->reservedBalance = $reservedBalance;
        return $this;
    }

    public function getTotalEarned(): int
    {
        return $this->totalEarned;
    }

    public function setTotalEarned(int|string $totalEarned): static
    {
        $totalEarned = XafAmount::parse($totalEarned, 'wallet.totalEarned');
        $this->assertNonNegative($totalEarned);
        $this->totalEarned = $totalEarned;
        return $this;
    }

    public function getTotalWithdrawn(): int
    {
        return $this->totalWithdrawn;
    }

    public function setTotalWithdrawn(int|string $totalWithdrawn): static
    {
        $totalWithdrawn = XafAmount::parse($totalWithdrawn, 'wallet.totalWithdrawn');
        $this->assertNonNegative($totalWithdrawn);
        $this->totalWithdrawn = $totalWithdrawn;
        return $this;
    }

    public function isFrozen(): bool
    {
        return $this->isFrozen;
    }

    public function setIsFrozen(bool $isFrozen): static
    {
        $this->isFrozen = $isFrozen;
        return $this;
    }

    public function getFrozenAt(): ?\DateTimeInterface
    {
        return $this->frozenAt;
    }

    public function setFrozenAt(?\DateTimeInterface $frozenAt): static
    {
        $this->frozenAt = $frozenAt;
        return $this;
    }

    public function getFrozenByAdmin(): ?User
    {
        return $this->frozenByAdmin;
    }

    public function setFrozenByAdmin(?User $frozenByAdmin): static
    {
        $this->frozenByAdmin = $frozenByAdmin;
        return $this;
    }

    /**
     * Get the total balance (available + reserved + blocked).
     * Total value of all agency funds currently managed in the system.
     */
    public function getTotalBalance(): int
    {
        return XafAmount::add(XafAmount::add($this->availableBalance, $this->reservedBalance), $this->blockedBalance);
    }

    /**
     * Get the net accessible balance (available + reserved).
     */
    public function getNetAccessibleBalance(): int
    {
        return XafAmount::add($this->availableBalance, $this->reservedBalance);
    }

    /**
     * Freeze the wallet with admin traceability.
     */
    public function freeze(User $admin): static
    {
        $this->isFrozen = true;
        $this->frozenAt = new \DateTime();
        $this->frozenByAdmin = $admin;
        $this->touch();
        return $this;
    }

    /**
     * Unfreeze the wallet.
     */
    public function unfreeze(): static
    {
        $this->isFrozen = false;
        $this->frozenAt = null;
        $this->frozenByAdmin = null;
        $this->touch();
        return $this;
    }

    public function getUpdatedAt(): ?\DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function touch(): static
    {
        $this->updatedAt = new \DateTimeImmutable();
        return $this;
    }

    private function assertNonNegative(int $amount): void
    {
        if ($amount < 0) {
            throw new \InvalidArgumentException('Un solde XAF ne peut pas être négatif.');
        }
    }
}