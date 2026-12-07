<?php

namespace App\Dto\Partner;

use App\Entity\Reservation;
use App\Entity\Ticket;

final readonly class AgencyRecentBookingDto
{
    public function __construct(
        private ?int $id,
        private string $passengerName,
        private string $passengerPhone,
        private string $route,
        private string $departureCity,
        private string $arrivalCity,
        private ?string $departureTime,
        private ?string $estimatedArrivalTime,
        private ?int $seatNumber,
        private ?string $ticketCode,
        private ?int $ticketAmount,
        private string $paymentStatus,
        private ?string $paymentMethod,
        private ?string $ticketStatus,
        private ?string $bookingDate,
        private ?string $createdAt,
    ) {}

    public static function fromReservation(Reservation $reservation, ?Ticket $ticket): self
    {
        $trip = $reservation->getTrip();

        return new self(
            $reservation->getId(),
            $ticket?->getPassengerName() ?? 'N/A',
            $ticket?->getPassengerPhone() ?? 'N/A',
            $trip->getDepartureCity() . ' → ' . $trip->getArrivalCity(),
            $trip->getDepartureCity(),
            $trip->getArrivalCity(),
            $trip->getDepartureTime()?->format('c'),
            $trip->getEstimatedArrivalTime()?->format('c'),
            $ticket?->getSeatNumber(),
            $ticket?->getQrCodeToken(),
            $ticket?->getTicketAmount(),
            $reservation->getPaymentStatus(),
            $reservation->getPaymentMethod(),
            $ticket?->getStatus(),
            $reservation->getCreatedAt()?->format('c'),
            $reservation->getCreatedAt()?->format('Y-m-d H:i:s'),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'passengerName' => $this->passengerName,
            'passengerPhone' => $this->passengerPhone,
            'route' => $this->route,
            'departureCity' => $this->departureCity,
            'arrivalCity' => $this->arrivalCity,
            'departureTime' => $this->departureTime,
            'estimatedArrivalTime' => $this->estimatedArrivalTime,
            'seatNumber' => $this->seatNumber ?? 'N/A',
            'ticketCode' => $this->ticketCode ?? 'N/A',
            'ticketAmount' => $this->ticketAmount,
            'currency' => 'XAF',
            'paymentStatus' => $this->paymentStatus,
            'paymentMethod' => $this->paymentMethod ?? 'N/A',
            'ticketStatus' => $this->ticketStatus ?? 'pending',
            'bookingDate' => $this->bookingDate,
            'createdAt' => $this->createdAt,
        ];
    }
}
