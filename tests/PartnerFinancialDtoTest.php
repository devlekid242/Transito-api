<?php

declare(strict_types=1);

namespace App\Tests;

use App\Dto\Agent\AgentManifestTicketDto;
use App\Dto\Partner\AgencyReservationDto;
use App\Entity\Reservation;
use App\Entity\Ticket;
use PHPUnit\Framework\TestCase;

final class PartnerFinancialDtoTest extends TestCase
{
    public function testAgencyReservationDtoExposesTicketSnapshotOnly(): void
    {
        $reservation = $this->createMock(Reservation::class);
        $reservation->method('getId')->willReturn(4);
        $reservation->method('getTrip')->willReturn(null);
        $reservation->method('getUser')->willReturn(null);
        $reservation->method('getPaymentPhone')->willReturn('060000000');
        $reservation->method('getTicketAmount')->willReturn(10000);
        $reservation->method('getPaymentStatus')->willReturn('paye');
        $reservation->method('getBoardingPoint')->willReturn(null);
        $reservation->method('getDeboardingPoint')->willReturn(null);
        $reservation->method('getCreatedAt')->willReturn(null);

        $dto = AgencyReservationDto::fromReservation($reservation, [])->toArray();

        self::assertSame(10000, $dto['ticketAmount']);
        self::assertSame('XAF', $dto['currency']);
        self::assertArrayNotHasKey('totalPrice', $dto);
        self::assertArrayNotHasKey('serviceFeeAmount', $dto);
        self::assertArrayNotHasKey('gatewayFeeAmount', $dto);
    }

    public function testAgentManifestDtoDoesNotExposeLegacySettlement(): void
    {
        $ticket = $this->createMock(Ticket::class);
        $ticket->method('getId')->willReturn(9);
        $ticket->method('getPassengerName')->willReturn('Passenger');
        $ticket->method('getPassengerPhone')->willReturn('060000000');
        $ticket->method('getSeatNumber')->willReturn(1);
        $ticket->method('getStatus')->willReturn('en_attente');
        $ticket->method('getTicketAmount')->willReturn(10000);
        $ticket->method('getValidatedAt')->willReturn(null);

        $dto = AgentManifestTicketDto::fromTicket($ticket)->toArray();

        self::assertSame(10000, $dto['ticketAmount']);
        self::assertArrayNotHasKey('settlementAmount', $dto);
        self::assertArrayNotHasKey('serviceFeeAmount', $dto);
        self::assertArrayNotHasKey('gatewayFeeAmount', $dto);
    }
}
