<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use App\Repository\WalletTransactionRepository;
use App\Service\XafAmount;
use Doctrine\DBAL\Types\Types;
use ReflectionClass;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * Une ligne du "ledger" d'un portefeuille : chaque variation de solde d'un
 * Wallet doit être accompagnée d'une WalletTransaction. C'est cette table
 * qui sert de source de vérité pour l'historique des transactions affiché
 * au partenaire (et qui remplace l'utilisation directe des PaymentLog pour
 * calculer un solde).
 */
#[ORM\Entity(repositoryClass: WalletTransactionRepository::class)]
#[ORM\Table(name: '`wallet_transactions`')]
#[ORM\UniqueConstraint(name: 'UNIQ_WALLET_TX_SOURCE_SCOPE', columns: ['source', 'idempotency_scope'])]
#[ORM\UniqueConstraint(name: 'UNIQ_WALLET_TX_SOURCE_TICKET', columns: ['source', 'ticket_id'])]
#[ORM\UniqueConstraint(name: 'UNIQ_WALLET_TX_SOURCE_WITHDRAWAL', columns: ['source', 'withdrawal_request_id'])]
#[ApiResource(
    normalizationContext: ['groups' => ['wallet_tx:read']],
    operations: [
        new GetCollection(security: "is_granted('ROLE_ADMIN')"),
    ]
)]
class WalletTransaction
{
    public const TYPE_CREDIT = 'CREDIT';
    public const TYPE_DEBIT = 'DEBIT';

    // Crédit suite au paiement confirmé d'une réservation (montant brut)
    public const SOURCE_RESERVATION_PAYMENT = 'RESERVATION_PAYMENT';
    // Crédit correspondant à la commission plateforme encaissée sur un paiement
    public const SOURCE_PLATFORM_FEE = 'PLATFORM_FEE';
    // Débit suite au remboursement d'une réservation déjà créditée
    public const SOURCE_REFUND = 'REFUND';
    // Déblocage des fonds suite à la validation du billet à l'embarquement (Solde Bloqué -> Solde Disponible)
    public const SOURCE_TICKET_BOARDED = 'TICKET_BOARDED';
    // Débit définitif du solde bloqué lorsqu'un passager ne se présente pas.
    public const SOURCE_TICKET_NO_SHOW = 'TICKET_NO_SHOW';
    // Crédit correspondant au montant net conservé par la plateforme après no-show.
    public const SOURCE_NO_SHOW_REVENUE = 'NO_SHOW_REVENUE';
    // Débit : fonds gelés le temps qu'une demande de retrait soit traitée
    public const SOURCE_WITHDRAWAL_HOLD = 'WITHDRAWAL_HOLD';
    // Débit définitif : le retrait a été approuvé et versé
    public const SOURCE_WITHDRAWAL_COMPLETED = 'WITHDRAWAL_COMPLETED';
    // Crédit : la demande de retrait a été rejetée, les fonds reviennent au solde disponible
    public const SOURCE_WITHDRAWAL_RELEASED = 'WITHDRAWAL_RELEASED';
    // Ajustement manuel (litige, correction...)
    public const SOURCE_ADJUSTMENT = 'ADJUSTMENT';

    // Frais momo d'ENCAISSEMENT (commission MTN/Airtel sur le paiement
    // client) : ligne de traçabilité/rapprochement UNIQUEMENT, ne modifie
    // aucun solde. Ce montant est un pass-through déjà facturé au client
    // (inclus dans reservation.totalAmount) censé compenser exactement la
    // retenue de l'opérateur au règlement — ce n'est ni un revenu ni une
    // dépense de la plateforme. Voir WalletService::recordMomoCollectionFee().
    public const SOURCE_MOMO_COLLECTION_FEE = 'MOMO_COLLECTION_FEE';
    public const SOURCE_GATEWAY_COLLECTION_FEE = 'GATEWAY_COLLECTION_FEE';
    // Frais momo de DÉCAISSEMENT (commission MTN/Airtel sur un remboursement
    // ou un retrait partenaire) : DÉBITE réellement le portefeuille
    // plateforme. Coût absorbé par la plateforme, jamais répercuté sur le
    // bénéficiaire du décaissement. Voir WalletService::recordMomoDisbursementFee()
    // et PayoutService::recordDisbursementFee().
    public const SOURCE_MOMO_DISBURSEMENT_FEE = 'MOMO_DISBURSEMENT_FEE';

    // Ajustement manuel par admin (crédit ou débit manuel)
    public const SOURCE_ADMIN_CREDIT = 'ADMIN_CREDIT';
    public const SOURCE_ADMIN_DEBIT = 'ADMIN_DEBIT';
    public const SOURCE_RESCHEDULE_ADJUSTMENT = 'RESCHEDULE_ADJUSTMENT';

    // Gel/dégel de portefeuille
    public const SOURCE_WALLET_FREEZE = 'WALLET_FREEZE';
    public const SOURCE_WALLET_UNFREEZE = 'WALLET_UNFREEZE';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['wallet_tx:read'])]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Wallet::class)]
    #[ORM\JoinColumn(name: 'wallet_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    #[Groups(['wallet_tx:read'])]
    private ?Wallet $wallet = null;

    #[ORM\Column(length: 10)]
    #[Groups(['wallet_tx:read'])]
    private ?string $type = null; // CREDIT | DEBIT

    #[ORM\Column(length: 40)]
    #[Groups(['wallet_tx:read'])]
    private ?string $source = null;

    #[ORM\Column(name: 'idempotency_scope', length: 150, nullable: true)]
    private ?string $idempotencyScope = null;

    #[ORM\Column(type: Types::BIGINT)]
    #[Groups(['wallet_tx:read'])]
    private ?int $amount = null;

    #[ORM\Column(name: 'fee_amount', type: Types::BIGINT, options: ['default' => 0])]
    #[Groups(['wallet_tx:read'])]
    private int $feeAmount = 0;

    // Solde disponible du portefeuille juste après ce mouvement (utile pour l'audit)
    #[ORM\Column(name: 'balance_after', type: Types::BIGINT)]
    #[Groups(['wallet_tx:read'])]
    private ?int $balanceAfter = null;

    // Snapshots des trois poches du wallet après chaque écriture.
    // Ils permettent une réconciliation réelle du ledger, y compris lorsque
    // le mouvement touche blocked/reserved sans modifier available.
    #[ORM\Column(name: 'available_after', type: Types::BIGINT, nullable: true)]
    #[Groups(['wallet_tx:read'])]
    private ?int $availableAfter = null;

    #[ORM\Column(name: 'blocked_after', type: Types::BIGINT, nullable: true)]
    #[Groups(['wallet_tx:read'])]
    private ?int $blockedAfter = null;

    #[ORM\Column(name: 'reserved_after', type: Types::BIGINT, nullable: true)]
    #[Groups(['wallet_tx:read'])]
    private ?int $reservedAfter = null;

    #[ORM\ManyToOne(targetEntity: Reservation::class)]
    #[ORM\JoinColumn(name: 'reservation_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    #[Groups(['wallet_tx:read'])]
    private ?Reservation $reservation = null;

    #[ORM\ManyToOne(targetEntity: ReservationPriceSnapshot::class)]
    #[ORM\JoinColumn(name: 'pricing_snapshot_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?ReservationPriceSnapshot $pricingSnapshot = null;

    #[ORM\ManyToOne(targetEntity: Ticket::class)]
    #[ORM\JoinColumn(name: 'ticket_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?Ticket $ticket = null;

    #[ORM\ManyToOne(targetEntity: WithdrawalRequest::class)]
    #[ORM\JoinColumn(name: 'withdrawal_request_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    #[Groups(['wallet_tx:read'])]
    private ?WithdrawalRequest $withdrawalRequest = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Groups(['wallet_tx:read'])]
    private ?string $description = null;

    // Admin qui a effectué cette transaction (pour les ajustements manuels)
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'admin_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    #[Groups(['wallet_tx:read'])]
    private ?User $admin = null;

    // Justification/raison pour les ajustements manuels
    #[ORM\Column(name: 'admin_reason', type: Types::TEXT, nullable: true)]
    #[Groups(['wallet_tx:read'])]
    private ?string $adminReason = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_MUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
    #[Groups(['wallet_tx:read'])]
    private ?\DateTimeInterface $createdAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getWallet(): ?Wallet
    {
        return $this->wallet;
    }

    public function setWallet(?Wallet $wallet): static
    {
        $this->wallet = $wallet;
        return $this;
    }

    public function getType(): ?string
    {
        return $this->type;
    }

    public function setType(string $type): static
    {
        $this->type = $type;
        return $this;
    }

    public function getSource(): ?string
    {
        return $this->source;
    }

    public function setSource(string $source): static
    {
        $this->source = $source;
        return $this;
    }

    public function getIdempotencyScope(): ?string
    {
        return $this->idempotencyScope;
    }

    public function setReservationIdempotencyScope(Reservation $reservation): static
    {
        $this->idempotencyScope = 'reservation:' . $this->requiredEntityId($reservation->getId());
        return $this;
    }

    public function setTicketIdempotencyScope(Ticket $ticket): static
    {
        $this->ticket = $ticket;
        $this->idempotencyScope = 'ticket:' . $this->requiredEntityId($ticket->getId());
        return $this;
    }

    public function setWithdrawalIdempotencyScope(WithdrawalRequest $withdrawal): static
    {
        $this->idempotencyScope = 'withdrawal:' . $this->requiredEntityId($withdrawal->getId());
        return $this;
    }

    public function setSnapshotIdempotencyScope(ReservationPriceSnapshot $snapshot): static
    {
        $this->pricingSnapshot = $snapshot;
        $this->idempotencyScope = 'snapshot:' . $this->requiredEntityId($snapshot->getId());
        return $this;
    }

    private function requiredEntityId(?int $id): int
    {
        if ($id === null) {
            throw new \LogicException('Un identifiant persistant est requis pour créer la clé idempotente du ledger.');
        }

        return $id;
    }

    public function getAmount(): ?int
    {
        return $this->amount;
    }

    public function setAmount(int|string $amount): static
    {
        $amount = XafAmount::parse($amount, 'walletTransaction.amount');
        if ($amount < 0) {
            throw new \InvalidArgumentException('Le montant du mouvement doit être positif ou nul.');
        }
        $this->amount = $amount;
        return $this;
    }

    public function getFeeAmount(): int
    {
        return $this->feeAmount;
    }

    public function setFeeAmount(int|string $feeAmount): static
    {
        $feeAmount = XafAmount::parse($feeAmount, 'walletTransaction.feeAmount');
        if ($feeAmount < 0) {
            throw new \InvalidArgumentException('Les frais du mouvement doivent être positifs ou nuls.');
        }
        $this->feeAmount = $feeAmount;
        return $this;
    }

    public function getBalanceAfter(): ?int
    {
        return $this->balanceAfter;
    }

    public function setBalanceAfter(int|string $balanceAfter): static
    {
        $balanceAfter = XafAmount::parse($balanceAfter, 'walletTransaction.balanceAfter');
        if ($balanceAfter < 0) {
            throw new \InvalidArgumentException('Le solde après mouvement ne peut pas être négatif.');
        }
        $this->balanceAfter = $balanceAfter;
        return $this;
    }

    public function getAvailableAfter(): ?int
    {
        return $this->availableAfter;
    }

    public function setAvailableAfter(int|string|null $availableAfter): static
    {
        $availableAfter = $availableAfter === null ? null : XafAmount::parse($availableAfter, 'walletTransaction.availableAfter');
        if ($availableAfter !== null && $availableAfter < 0) {
            throw new \InvalidArgumentException('Le solde disponible après mouvement ne peut pas être négatif.');
        }
        $this->availableAfter = $availableAfter;
        return $this;
    }

    public function getBlockedAfter(): ?int
    {
        return $this->blockedAfter;
    }

    public function setBlockedAfter(int|string|null $blockedAfter): static
    {
        $blockedAfter = $blockedAfter === null ? null : XafAmount::parse($blockedAfter, 'walletTransaction.blockedAfter');
        if ($blockedAfter !== null && $blockedAfter < 0) {
            throw new \InvalidArgumentException('Le solde bloqué après mouvement ne peut pas être négatif.');
        }
        $this->blockedAfter = $blockedAfter;
        return $this;
    }

    public function getReservedAfter(): ?int
    {
        return $this->reservedAfter;
    }

    public function setReservedAfter(int|string|null $reservedAfter): static
    {
        $reservedAfter = $reservedAfter === null ? null : XafAmount::parse($reservedAfter, 'walletTransaction.reservedAfter');
        if ($reservedAfter !== null && $reservedAfter < 0) {
            throw new \InvalidArgumentException('Le solde réservé après mouvement ne peut pas être négatif.');
        }
        $this->reservedAfter = $reservedAfter;
        return $this;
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

    public function getPricingSnapshot(): ?ReservationPriceSnapshot
    {
        return $this->pricingSnapshot;
    }

    public function setPricingSnapshot(?ReservationPriceSnapshot $snapshot): static
    {
        $this->pricingSnapshot = $snapshot;
        return $this;
    }

    public function getTicket(): ?Ticket
    {
        return $this->ticket;
    }

    public function setTicket(?Ticket $ticket): static
    {
        $this->ticket = $ticket;
        return $this;
    }

    public function getWithdrawalRequest(): ?WithdrawalRequest
    {
        return $this->withdrawalRequest;
    }

    public function setWithdrawalRequest(?WithdrawalRequest $withdrawalRequest): static
    {
        $this->withdrawalRequest = $withdrawalRequest;
        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;
        return $this;
    }

    public function getCreatedAt(): ?\DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getAdmin(): ?User
    {
        return $this->admin;
    }

    public function setAdmin(?User $admin): static
    {
        $this->admin = $admin;
        return $this;
    }

    public function getAdminReason(): ?string
    {
        return $this->adminReason;
    }

    public function setAdminReason(?string $adminReason): static
    {
        $this->adminReason = $adminReason;
        return $this;
    }
    /**
     * Retourne toutes les valeurs possibles pour `type` (CREDIT/DEBIT).
     */
    public static function getAvailableTypes(): array
    {
        return self::extractConstants('TYPE_');
    }

    /**
     * Retourne toutes les valeurs possibles pour `source`.
     */
    public static function getAvailableSources(): array
    {
        return self::extractConstants('SOURCE_');
    }

    private static function extractConstants(string $prefix): array
    {
        $reflection = new ReflectionClass(self::class);
        $constants = [];

        foreach ($reflection->getConstants() as $name => $value) {
            if (str_starts_with($name, $prefix)) {
                $constants[] = $value;
            }
        }

        sort($constants);

        return $constants;
    }
}
