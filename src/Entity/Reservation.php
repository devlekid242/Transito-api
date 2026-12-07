<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Get;
use App\Controller\BookingController;
use App\Entity\Ticket;
use App\Repository\ReservationRepository;
use App\Service\XafAmount;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: ReservationRepository::class)]
#[ORM\Table(name: '`reservations`')]
#[ApiResource(
    normalizationContext: ['groups' => ['reservation:read']],
    denormalizationContext: ['groups' => ['reservation:write']],
    operations: [
        new GetCollection(security: "is_granted('ROLE_ADMIN')"),
        new Get(
            uriTemplate: '/bookings/my-bookings',
            controller: BookingController::class . '::myBookings',
            name: 'api_my_bookings'
        ),
        new Get(
            uriTemplate: '/bookings/{id}',
            controller: BookingController::class . '::getBookingDetail',
            read: false,
            name: 'api_booking_detail'
        ),
        new Post(
            uriTemplate: '/bookings',
            controller: BookingController::class . '::create',
            name: 'api_bookings_create'
        ),
        new GetCollection(
            uriTemplate: '/bookings/history',
            controller: BookingController::class . '::bookingHistory',
            name: 'api_bookings_history'
        )
    ]
)]
class Reservation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['reservation:read', 'ticket:read'])]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull(message: "L'acheteur est obligatoire.")]
    #[Groups(['reservation:read', 'reservation:write'])]
    private ?User $user = null;

    #[ORM\ManyToOne(targetEntity: Trip::class, inversedBy: 'reservations')]
    #[ORM\JoinColumn(name: 'trip_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    #[Assert\NotNull(message: "Le trajet est obligatoire.")]
    #[Groups(['reservation:read', 'reservation:write'])]
    private ?Trip $trip = null;

    #[ORM\Column(name: 'total_amount_legacy', type: Types::DECIMAL, precision: 10, scale: 2, nullable: true)]
    private ?string $legacyTotalAmount = null;

    #[ORM\Column(name: 'ticket_amount', type: Types::INTEGER, nullable: true)]
    private ?int $ticketAmount = null;

    #[ORM\Column(name: 'service_fee_amount', type: Types::INTEGER, nullable: true)]
    private ?int $serviceFeeAmount = null;

    #[ORM\Column(name: 'gateway_fee_amount', type: Types::INTEGER, nullable: true)]
    private ?int $gatewayFeeAmount = null;

    #[ORM\Column(name: 'total_amount', type: Types::INTEGER, nullable: true)]
    #[Groups(['reservation:read'])]
    private ?int $totalAmount = null;

    #[ORM\Column(name: 'gateway_rate_bps', type: Types::INTEGER, nullable: true)]
    private ?int $gatewayRateBps = null;

    #[ORM\Column(name: 'pricing_version', length: 32, nullable: true)]
    private ?string $pricingVersion = null;

    #[ORM\Column(length: 3, options: ['default' => 'XAF'])]
    private string $currency = 'XAF';

    #[ORM\ManyToOne(targetEntity: ReservationPriceSnapshot::class)]
    #[ORM\JoinColumn(name: 'current_price_snapshot_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?ReservationPriceSnapshot $currentPriceSnapshot = null;

    /** @deprecated Legacy decimal field; new reservations use gateway_fee_amount. */
    #[ORM\Column(name: 'momo_fee_amount', type: Types::BIGINT, nullable: true)]
    private ?int $momoFeeAmount = null;

    #[ORM\Column(name: 'payment_phone', length: 20)]
    #[Assert\NotBlank(message: "Le numéro mobile utilisé pour le prélèvement est obligatoire.")]
    #[Groups(['reservation:read', 'reservation:write'])]
    private ?string $paymentPhone = null;

    #[ORM\Column(name: 'payment_method', length: 50)]
    // La liste des opérateurs acceptés n'est plus figée ici : elle est
    // pilotée dynamiquement par SystemSetting::data['momoOperators'] (un
    // admin peut en ajouter/désactiver un sans déploiement). La valider
    // Historical rows may contain operator aliases; new writes use canonical
    // identifiers resolved through PaymentProviderResolver. Validation that
    // the provider exists and is enabled uses the live momo operator config.
    // Ici on ne garde qu'une validation de FORMAT (garde-fou anti-injection).
    #[Assert\Regex(pattern: '/^[A-Z0-9_]{3,50}$/', message: "Le mode de paiement mobile est invalide.")]
    #[Groups(['reservation:read', 'reservation:write'])]
    private ?string $paymentMethod = null;

    #[ORM\Column(name: 'payment_status', length: 30, options: ['default' => 'en_attente'])]
    #[Assert\Choice(choices: ['en_attente', 'paye', 'echoue', 'rembourse', 'annule', 'no_show'], message: "Statut de paiement invalide.")]
    #[Groups(['reservation:read', 'reservation:write'])]
    private string $paymentStatus = 'en_attente';

    #[ORM\Column(name: 'payment_status_unknown', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $paymentStatusUnknown = false;

    #[ORM\Column(name: 'transaction_reference', length: 100, unique: true, nullable: true)]
    #[Groups(['reservation:read', 'reservation:write'])]
    private ?string $transactionReference = null;

    // Point d'embarquement choisi par le client lors de la réservation (ex :
    // "Talangaï - Gare Centrale"). Simple libellé texte : le front propose la
    // liste des points de l'agence (AgencyPoint) mais n'envoie que le nom
    // choisi, pas de relation stricte vers AgencyPoint. Doit être imprimé sur
    // le billet, l'agence/le chauffeur s'en sert pour savoir où récupérer le
    // passager.
    #[ORM\Column(name: 'boarding_point', length: 255, nullable: true)]
    #[Groups(['reservation:read', 'reservation:write'])]
    private ?string $boardingPoint = null;

    // Point de débarquement choisi par le client. Même logique que boardingPoint.
    #[ORM\Column(name: 'deboarding_point', length: 255, nullable: true)]
    #[Groups(['reservation:read', 'reservation:write'])]
    private ?string $deboardingPoint = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_MUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
    #[Groups(['reservation:read'])]
    private ?\DateTimeInterface $createdAt = null;

    #[ORM\Column(name: 'payment_expires_at', type: Types::DATETIME_MUTABLE, nullable: true)]
    #[Groups(['reservation:read'])]
    private ?\DateTimeInterface $paymentExpiresAt = null;

    #[ORM\Column(name: 'reschedule_count', type: 'integer', options: ['default' => 0])]
    private int $rescheduleCount = 0;

    #[ORM\Column(name: 'last_rescheduled_at', type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $lastRescheduledAt = null;

    #[ORM\OneToMany(targetEntity: \App\Entity\Ticket::class, mappedBy: 'reservation', cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $tickets;

    public function __construct()
    {
        $this->tickets = new ArrayCollection();
        $this->createdAt = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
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

    public function getTrip(): ?Trip
    {
        return $this->trip;
    }

    public function setTrip(?Trip $trip): static
    {
        $this->trip = $trip;
        return $this;
    }

    public function getTotalAmount(): ?int
    {
        if ($this->totalAmount !== null || $this->legacyTotalAmount === null) {
            return $this->totalAmount;
        }

        return XafAmount::parse($this->legacyTotalAmount, 'reservation.legacyTotalAmount');
    }

    public function getTotalAmountXaf(): ?int
    {
        return $this->totalAmount;
    }

    public function getTotalPaidXaf(): ?int
    {
        return $this->totalAmount;
    }

    public function getCurrentPriceSnapshot(): ?ReservationPriceSnapshot
    {
        return $this->currentPriceSnapshot;
    }

    public function assignPriceSnapshot(ReservationPriceSnapshot $snapshot): static
    {
        if ($snapshot->getReservation() !== $this) {
            throw new \InvalidArgumentException('Le snapshot appartient à une autre réservation.');
        }
        $snapshot->assertAmounts();

        if ($this->currentPriceSnapshot === null) {
            if ($snapshot->getVersion() !== 1
                || $this->ticketAmount !== $snapshot->getTicketAmount()
                || $this->serviceFeeAmount !== $snapshot->getServiceFeeAmount()
                || $this->gatewayFeeAmount !== $snapshot->getGatewayFeeAmount()
                || $this->totalAmount !== $snapshot->getTotalPaid()) {
                throw new \LogicException('Le premier snapshot doit correspondre aux montants de la réservation.');
            }
        } elseif (
            $snapshot->getPreviousSnapshot() !== $this->currentPriceSnapshot
            || $snapshot->getVersion() !== $this->currentPriceSnapshot->getVersion() + 1
        ) {
            throw new \LogicException('Le nouveau snapshot doit suivre la version courante.');
        }

        $this->currentPriceSnapshot = $snapshot;
        $this->ticketAmount = $snapshot->getTicketAmount();
        $this->serviceFeeAmount = $snapshot->getServiceFeeAmount();
        $this->gatewayFeeAmount = $snapshot->getGatewayFeeAmount();
        $this->totalAmount = $snapshot->getTotalPaid();
        $this->gatewayRateBps = $snapshot->getGatewayRateBps();
        $this->pricingVersion = $snapshot->getPricingVersion();
        $this->currency = $snapshot->getCurrency();

        return $this;
    }

    public function getLegacyTotalAmount(): ?string
    {
        return $this->legacyTotalAmount;
    }

    public function setTotalAmount(int|string $totalAmount): static
    {
        $rawAmount = trim((string) $totalAmount);
        if (!preg_match('/^(\d+)(?:\.0{1,2})?$/', $rawAmount, $matches)) {
            throw new \InvalidArgumentException('Le total doit être un montant entier en XAF.');
        }
        $digits = ltrim($matches[1], '0');
        $digits = $digits === '' ? '0' : $digits;
        $max = (string) PHP_INT_MAX;
        if (strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
            throw new \OverflowException('Le total dépasse la capacité de stockage XAF.');
        }
        $amount = (int) $digits;
        if ($this->totalAmount !== null && $this->totalAmount !== $amount) {
            throw new \LogicException('Le total d’une réservation tarifée est immuable.');
        }
        $this->totalAmount = $amount;
        return $this;
    }

    public function setPricingSnapshot(
        int $ticketAmount,
        int $serviceFeeAmount,
        int $gatewayFeeAmount,
        int $totalAmount,
        int $gatewayRateBps,
        string $pricingVersion = \App\Service\PricingService::PRICING_VERSION,
        string $currency = 'XAF',
    ): static {
        if ($this->totalAmount !== null) {
            $this->assertPricingSnapshotInvariant();
            if (
                $this->ticketAmount !== $ticketAmount
                || $this->serviceFeeAmount !== $serviceFeeAmount
                || $this->gatewayFeeAmount !== $gatewayFeeAmount
                || $this->totalAmount !== $totalAmount
                || $this->gatewayRateBps !== $gatewayRateBps
                || $this->pricingVersion !== $pricingVersion
                || $this->currency !== $currency
            ) {
                throw new \LogicException('Le snapshot de tarification d’une réservation est immuable.');
            }

            return $this;
        }

        if (
            min($ticketAmount, $serviceFeeAmount, $gatewayFeeAmount, $gatewayRateBps) < 0
            || $gatewayRateBps >= 10_000
            || $currency !== 'XAF'
            || $pricingVersion === ''
            || $ticketAmount > PHP_INT_MAX - $serviceFeeAmount
            || $ticketAmount + $serviceFeeAmount > PHP_INT_MAX - $gatewayFeeAmount
        ) {
            throw new \InvalidArgumentException('Le snapshot de tarification XAF est invalide.');
        }
        if ($totalAmount !== $ticketAmount + $serviceFeeAmount + $gatewayFeeAmount) {
            throw new \InvalidArgumentException('Le total doit être égal au billet, aux frais de service et aux frais passerelle.');
        }

        $this->ticketAmount = $ticketAmount;
        $this->serviceFeeAmount = $serviceFeeAmount;
        $this->gatewayFeeAmount = $gatewayFeeAmount;
        $this->totalAmount = $totalAmount;
        $this->gatewayRateBps = $gatewayRateBps;
        $this->pricingVersion = $pricingVersion;
        $this->currency = $currency;

        return $this;
    }

    public function assertPricingSnapshotInvariant(): void
    {
        if (
            $this->ticketAmount === null
            || $this->serviceFeeAmount === null
            || $this->gatewayFeeAmount === null
            || $this->totalAmount === null
            || $this->gatewayRateBps === null
            || $this->pricingVersion === null
            || $this->currentPriceSnapshot === null
            || $this->currency !== 'XAF'
        ) {
            throw new \LogicException('La réservation ne possède pas de snapshot de prix XAF complet.');
        }
        if ($this->totalAmount !== $this->ticketAmount + $this->serviceFeeAmount + $this->gatewayFeeAmount) {
            throw new \LogicException('Invariant financier invalide : le total diffère de la somme des snapshots.');
        }
        $this->currentPriceSnapshot->assertAmounts();
        if (
            $this->currentPriceSnapshot->getReservation() !== $this
            || $this->currentPriceSnapshot->getTicketAmount() !== $this->ticketAmount
            || $this->currentPriceSnapshot->getServiceFeeAmount() !== $this->serviceFeeAmount
            || $this->currentPriceSnapshot->getGatewayFeeAmount() !== $this->gatewayFeeAmount
            || $this->currentPriceSnapshot->getTotalPaid() !== $this->totalAmount
        ) {
            throw new \LogicException('Le snapshot courant et les montants de la réservation divergent.');
        }
    }

    public function getTicketAmount(): ?int
    {
        return $this->ticketAmount;
    }

    public function getServiceFeeAmount(): ?int
    {
        return $this->serviceFeeAmount;
    }

    public function getGatewayFeeAmount(): ?int
    {
        return $this->gatewayFeeAmount;
    }

    public function getGatewayRateBps(): ?int
    {
        return $this->gatewayRateBps;
    }

    public function getPricingVersion(): ?string
    {
        return $this->pricingVersion;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getMomoFeeAmount(): ?int
    {
        return $this->momoFeeAmount;
    }

    public function setMomoFeeAmount(?int $momoFeeAmount): static
    {
        if ($momoFeeAmount !== null && $momoFeeAmount < 0) {
            throw new \InvalidArgumentException('Le frais Mobile Money ne peut pas être négatif.');
        }
        $this->momoFeeAmount = $momoFeeAmount;
        return $this;
    }

    public function getPaymentPhone(): ?string
    {
        return $this->paymentPhone;
    }

    public function setPaymentPhone(string $paymentPhone): static
    {
        $this->paymentPhone = $paymentPhone;
        return $this;
    }

    public function getPaymentMethod(): ?string
    {
        return $this->paymentMethod;
    }

    public function setPaymentMethod(string $paymentMethod): static
    {
        $this->paymentMethod = $paymentMethod;
        return $this;
    }

    public function getPaymentStatus(): string
    {
        return $this->paymentStatus;
    }

    public function setPaymentStatus(string $paymentStatus): static
    {
        $this->paymentStatus = $paymentStatus;
        return $this;
    }

    public function isPaymentStatusUnknown(): bool
    {
        return $this->paymentStatusUnknown;
    }

    public function setPaymentStatusUnknown(bool $paymentStatusUnknown): static
    {
        $this->paymentStatusUnknown = $paymentStatusUnknown;
        return $this;
    }

    public function getTransactionReference(): ?string
    {
        return $this->transactionReference;
    }

    public function setTransactionReference(?string $transactionReference): static
    {
        $this->transactionReference = $transactionReference;
        return $this;
    }

    public function getBoardingPoint(): ?string
    {
        return $this->boardingPoint;
    }

    public function setBoardingPoint(?string $boardingPoint): static
    {
        $this->boardingPoint = $boardingPoint;
        return $this;
    }

    public function getDeboardingPoint(): ?string
    {
        return $this->deboardingPoint;
    }

    public function setDeboardingPoint(?string $deboardingPoint): static
    {
        $this->deboardingPoint = $deboardingPoint;
        return $this;
    }

    public function getPaymentExpiresAt(): ?\DateTimeInterface
    {
        return $this->paymentExpiresAt;
    }

    public function setPaymentExpiresAt(?\DateTimeInterface $paymentExpiresAt): static
    {
        $this->paymentExpiresAt = $paymentExpiresAt;
        return $this;
    }

    public function isPaymentExpired(?\DateTimeInterface $now = null): bool
    {
        $now ??= new \DateTime();
        return $this->paymentStatus === 'en_attente'
            && $this->paymentExpiresAt !== null
            && $this->paymentExpiresAt <= $now;
    }

    public function getRescheduleCount(): int
    {
        return $this->rescheduleCount;
    }

    public function incrementRescheduleCount(): static
    {
        ++$this->rescheduleCount;
        return $this;
    }

    public function getLastRescheduledAt(): ?\DateTimeInterface
    {
        return $this->lastRescheduledAt;
    }

    public function setLastRescheduledAt(?\DateTimeInterface $lastRescheduledAt): static
    {
        $this->lastRescheduledAt = $lastRescheduledAt;
        return $this;
    }

    public function getCreatedAt(): ?\DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getTickets(): Collection
    {
        return $this->tickets;
    }
}