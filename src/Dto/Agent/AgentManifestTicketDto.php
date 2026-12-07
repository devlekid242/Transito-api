<?php

namespace App\Dto\Agent;

use App\Entity\Ticket;

final readonly class AgentManifestTicketDto
{
    public function __construct(
        private ?int $id,
        private string $passengerName,
        private string $passengerPhone,
        private ?int $seatNumber,
        private string $status,
        private ?int $ticketAmount,
        private ?string $validatedAt,
    ) {}

    public static function fromTicket(Ticket $ticket): self
    {
        return new self(
            $ticket->getId(),
            $ticket->getPassengerName() ?? '',
            $ticket->getPassengerPhone() ?? '',
            $ticket->getSeatNumber(),
            $ticket->getStatus(),
            $ticket->getTicketAmount(),
            $ticket->getValidatedAt()?->format('c'),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'passengerName' => $this->passengerName,
            'passengerPhone' => $this->passengerPhone,
            'seatNumber' => $this->seatNumber,
            'status' => $this->status,
            'ticketAmount' => $this->ticketAmount,
            'currency' => 'XAF',
            'validatedAt' => $this->validatedAt,
        ];
    }
}
