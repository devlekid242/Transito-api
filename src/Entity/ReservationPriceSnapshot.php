<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(
    name: 'reservation_price_snapshots',
    uniqueConstraints: [
        new ORM\UniqueConstraint(name: 'UNIQ_RES_PRICE_SNAPSHOT_VERSION', columns: ['reservation_id', 'version']),
    ],
    indexes: [
        new ORM\Index(name: 'IDX_RES_PRICE_SNAPSHOT_TRIP', columns: ['trip_id']),
    ],
)]
class ReservationPriceSnapshot
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Reservation::class)]
    #[ORM\JoinColumn(name: 'reservation_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Reservation $reservation;

    #[ORM\Column(type: Types::INTEGER)]
    private int $version;

    #[ORM\Column(length: 24)]
    private string $reason;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'previous_snapshot_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?self $previousSnapshot;

    #[ORM\ManyToOne(targetEntity: Trip::class)]
    #[ORM\JoinColumn(name: 'previous_trip_id', referencedColumnName: 'id', nullable: true, onDelete: 'RESTRICT')]
    private ?Trip $previousTrip;

    #[ORM\ManyToOne(targetEntity: Trip::class)]
    #[ORM\JoinColumn(name: 'trip_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Trip $trip;

    #[ORM\Column(name: 'ticket_amount', type: Types::INTEGER)]
    private int $ticketAmount;

    #[ORM\Column(name: 'service_fee_amount', type: Types::INTEGER)]
    private int $serviceFeeAmount;

    #[ORM\Column(name: 'gateway_fee_amount', type: Types::INTEGER)]
    private int $gatewayFeeAmount;

    #[ORM\Column(name: 'total_paid', type: Types::INTEGER)]
    private int $totalPaid;

    #[ORM\Column(name: 'gateway_rate_bps', type: Types::INTEGER)]
    private int $gatewayRateBps;

    #[ORM\Column(name: 'pricing_version', length: 32)]
    private string $pricingVersion;

    #[ORM\Column(length: 3, options: ['default' => 'XAF'])]
    private string $currency;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        Reservation $reservation,
        Trip $trip,
        int $version,
        string $reason,
        int $ticketAmount,
        int $serviceFeeAmount,
        int $gatewayFeeAmount,
        int $totalPaid,
        int $gatewayRateBps,
        string $pricingVersion,
        ?self $previousSnapshot = null,
        ?Trip $previousTrip = null,
        string $currency = 'XAF',
    ) {
        if ($version < 1 || ($previousSnapshot === null && $version !== 1)
            || ($previousSnapshot !== null && $version !== $previousSnapshot->getVersion() + 1)) {
            throw new \InvalidArgumentException('La version du snapshot de prix est invalide.');
        }
        if ($reason === '' || $pricingVersion === '' || $currency !== 'XAF'
            || min($ticketAmount, $serviceFeeAmount, $gatewayFeeAmount, $gatewayRateBps) < 0
            || $gatewayRateBps >= 10_000
            || $ticketAmount > PHP_INT_MAX - $serviceFeeAmount
            || $ticketAmount + $serviceFeeAmount > PHP_INT_MAX - $gatewayFeeAmount
            || $totalPaid !== $ticketAmount + $serviceFeeAmount + $gatewayFeeAmount) {
            throw new \InvalidArgumentException('Les montants du snapshot de prix XAF sont invalides.');
        }

        $this->reservation = $reservation;
        $this->trip = $trip;
        $this->version = $version;
        $this->reason = $reason;
        $this->ticketAmount = $ticketAmount;
        $this->serviceFeeAmount = $serviceFeeAmount;
        $this->gatewayFeeAmount = $gatewayFeeAmount;
        $this->totalPaid = $totalPaid;
        $this->gatewayRateBps = $gatewayRateBps;
        $this->pricingVersion = $pricingVersion;
        $this->currency = $currency;
        $this->previousSnapshot = $previousSnapshot;
        $this->previousTrip = $previousTrip;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getReservation(): Reservation { return $this->reservation; }
    public function getVersion(): int { return $this->version; }
    public function getReason(): string { return $this->reason; }
    public function getPreviousSnapshot(): ?self { return $this->previousSnapshot; }
    public function getPreviousTrip(): ?Trip { return $this->previousTrip; }
    public function getTrip(): Trip { return $this->trip; }
    public function getTicketAmount(): int { return $this->ticketAmount; }
    public function getServiceFeeAmount(): int { return $this->serviceFeeAmount; }
    public function getGatewayFeeAmount(): int { return $this->gatewayFeeAmount; }
    public function getTotalPaid(): int { return $this->totalPaid; }
    public function getGatewayRateBps(): int { return $this->gatewayRateBps; }
    public function getPricingVersion(): string { return $this->pricingVersion; }
    public function getCurrency(): string { return $this->currency; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function assertAmounts(): void
    {
        if ($this->ticketAmount > PHP_INT_MAX - $this->serviceFeeAmount
            || $this->ticketAmount + $this->serviceFeeAmount > PHP_INT_MAX - $this->gatewayFeeAmount
            || $this->totalPaid !== $this->ticketAmount + $this->serviceFeeAmount + $this->gatewayFeeAmount) {
            throw new \LogicException('Le snapshot de prix ne respecte pas son invariant XAF.');
        }
    }
}
