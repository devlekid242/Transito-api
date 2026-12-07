<?php

namespace App\Dto\Partner;

use App\Entity\Reservation;
use App\Entity\Ticket;

final readonly class AgencyReservationDto
{
    public function __construct(
        private ?int $id,
        private string $reference,
        private string $passengerName,
        private ?string $passengerPhone,
        private string $passengerEmail,
        private string $seatNumber,
        private ?int $ticketAmount,
        private string $status,
        private ?string $boardingPoint,
        private ?string $deboardingPoint,
        private ?array $trip,
        private array $tickets,
        private ?string $createdAt,
    ) {}

    public static function fromReservation(Reservation $reservation, array $tickets): self
    {
        $trip = $reservation->getTrip();
        $firstTicket = $tickets[0] ?? null;

        return new self(
            $reservation->getId(),
            'RES-' . $reservation->getId(),
            $firstTicket instanceof Ticket ? ($firstTicket->getPassengerName() ?? '') : '',
            $firstTicket instanceof Ticket ? ($firstTicket->getPassengerPhone() ?? '') : $reservation->getPaymentPhone(),
            $reservation->getUser()?->getEmail() ?? '',
            implode(', ', array_map(static fn(Ticket $ticket): string => (string) $ticket->getSeatNumber(), $tickets)),
            $reservation->getTicketAmount(),
            match ($reservation->getPaymentStatus()) {
                'paye' => 'Confirmé',
                'en_attente' => 'En attente',
                'echoue', 'annule' => 'Annulé',
                'rembourse' => 'Remboursé',
                default => 'En attente',
            },
            $reservation->getBoardingPoint(),
            $reservation->getDeboardingPoint(),
            $trip ? [
                'id' => $trip->getId(),
                'departureCity' => $trip->getDepartureCity(),
                'arrivalCity' => $trip->getArrivalCity(),
                'departureDate' => $trip->getDepartureTime()?->format('Y-m-d'),
                'departureTime' => $trip->getDepartureTime()?->format('c'),
            ] : null,
            array_map(static fn(Ticket $ticket): array => [
                'id' => $ticket->getId(),
                'seatNumber' => $ticket->getSeatNumber(),
                'passengerName' => $ticket->getPassengerName(),
                'passengerPhone' => $ticket->getPassengerPhone(),
                'status' => $ticket->getStatus(),
            ], $tickets),
            $reservation->getCreatedAt()?->format('c'),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'passengerName' => $this->passengerName,
            'passengerPhone' => $this->passengerPhone,
            'passengerEmail' => $this->passengerEmail,
            'seatNumber' => $this->seatNumber,
            'ticketAmount' => $this->ticketAmount,
            'currency' => 'XAF',
            'status' => $this->status,
            'boardingPoint' => $this->boardingPoint,
            'deboardingPoint' => $this->deboardingPoint,
            'trip' => $this->trip,
            'tickets' => $this->tickets,
            'createdAt' => $this->createdAt,
        ];
    }
}
