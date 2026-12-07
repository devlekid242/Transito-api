<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Agency;
use App\Entity\Bus;
use App\Entity\Reservation;
use App\Entity\ReservationPriceSnapshot;
use App\Entity\Ticket;
use App\Entity\Trip;
use App\Service\PricingService;
use App\Service\RescheduleQuoteService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\TestCase;

final class ReschedulePricingTest extends TestCase
{
    public function testPriceIncreaseGrossesUpOnlyTheTicketDelta(): void
    {
        $quote = $this->quote(10_000, 11_000, 1);

        self::assertSame('PAYMENT', $quote['direction']);
        self::assertSame(1_000, $quote['ticketAmountDelta']);
        self::assertSame(1_042, $quote['adjustmentPaymentAmount']);
        self::assertSame(42, $quote['gatewayFeeDelta']);
        self::assertSame(0, $quote['refundAmount']);
        self::assertSame('11980.00', $quote['newTotal']);
    }

    public function testPriceDecreaseRefundsOnlyTheTicketDelta(): void
    {
        $quote = $this->quote(10_000, 9_000, 1);

        self::assertSame('REFUND', $quote['direction']);
        self::assertSame(-1_000, $quote['ticketAmountDelta']);
        self::assertSame(0, $quote['adjustmentPaymentAmount']);
        self::assertSame(0, $quote['gatewayFeeDelta']);
        self::assertSame(1_000, $quote['refundAmount']);
        self::assertSame('9938.00', $quote['newTotal']);
    }

    public function testEqualTicketPriceStillProducesAZeroFinancialAdjustment(): void
    {
        $quote = $this->quote(10_000, 10_000, 1);

        self::assertSame('NONE', $quote['direction']);
        self::assertSame(0, $quote['ticketAmountDelta']);
        self::assertSame(0, $quote['adjustmentPaymentAmount']);
        self::assertSame(0, $quote['gatewayFeeDelta']);
        self::assertSame(0, $quote['refundAmount']);
        self::assertSame('10938.00', $quote['newTotal']);
    }

    public function testMultiPassengerAdjustmentUsesTheAggregateTicketDelta(): void
    {
        $quote = $this->quote(10_000, 10_500, 2);

        self::assertSame(1_000, $quote['ticketAmountDelta']);
        self::assertSame(1_042, $quote['adjustmentPaymentAmount']);
        self::assertSame(42, $quote['gatewayFeeDelta']);
        self::assertSame(21_000, $quote['newTicketAmount']);
        self::assertSame('22917.00', $quote['newTotal']);
    }

    /**
     * @return array<string, mixed>
     */
    private function quote(int $oldPrice, int $newPrice, int $passengerCount): array
    {
        $agency = $this->createMock(Agency::class);
        $agency->method('getId')->willReturn(1);
        $agency->method('getStatus')->willReturn('active');

        $departure = new \DateTimeImmutable('+3 days');
        $fromTrip = $this->createMock(Trip::class);
        $fromTrip->method('getId')->willReturn(10);
        $fromTrip->method('getPrice')->willReturn((string) $oldPrice);
        $fromTrip->method('getDepartureTime')->willReturn($departure);
        $fromTrip->method('getAgency')->willReturn($agency);

        $bus = $this->createMock(Bus::class);
        $bus->method('getCapacity')->willReturn(20);
        $newTrip = $this->createMock(Trip::class);
        $newTrip->method('getId')->willReturn(11);
        $newTrip->method('getPrice')->willReturn((string) $newPrice);
        $newTrip->method('getStatus')->willReturn('planifie');
        $newTrip->method('getDepartureTime')->willReturn($departure);
        $newTrip->method('getAgency')->willReturn($agency);
        $newTrip->method('getBus')->willReturn($bus);

        $pricingService = new PricingService();
        $initialPrice = $pricingService->calculate($oldPrice, $passengerCount, 500, 400);
        $reservation = (new Reservation())
            ->setTrip($fromTrip)
            ->setPaymentStatus('paye')
            ->setPricingSnapshot(
                $initialPrice->ticketAmount,
                $initialPrice->serviceFeeAmount,
                $initialPrice->gatewayFeeAmount,
                $initialPrice->totalAmount,
                $initialPrice->gatewayRateBps,
            );
        $snapshot = new ReservationPriceSnapshot(
            reservation: $reservation,
            trip: $fromTrip,
            version: 1,
            reason: 'booking',
            ticketAmount: $initialPrice->ticketAmount,
            serviceFeeAmount: $initialPrice->serviceFeeAmount,
            gatewayFeeAmount: $initialPrice->gatewayFeeAmount,
            totalPaid: $initialPrice->totalAmount,
            gatewayRateBps: $initialPrice->gatewayRateBps,
            pricingVersion: PricingService::PRICING_VERSION,
        );
        $reservation->assignPriceSnapshot($snapshot);

        $tickets = [];
        for ($i = 0; $i < $passengerCount; ++$i) {
            $tickets[] = (new Ticket())
                ->setReservation($reservation)
                ->setTicketAmount($oldPrice)
                ->setServiceFeeAmount(500);
        }

        $tripRepository = $this->createMock(EntityRepository::class);
        $tripRepository->method('find')->with(11)->willReturn($newTrip);
        $ticketQuery = $this->createMock(Query::class);
        $ticketQuery->method('getResult')->willReturn([]);
        $ticketQueryBuilder = $this->createMock(QueryBuilder::class);
        foreach (['join', 'andWhere', 'setParameter'] as $method) {
            $ticketQueryBuilder->method($method)->willReturnSelf();
        }
        $ticketQueryBuilder->method('getQuery')->willReturn($ticketQuery);
        $ticketRepository = $this->createMock(EntityRepository::class);
        $ticketRepository->method('findBy')->willReturn($tickets);
        $ticketRepository->method('createQueryBuilder')->willReturn($ticketQueryBuilder);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturnCallback(
            static fn (string $class): EntityRepository => match ($class) {
                Trip::class => $tripRepository,
                Ticket::class => $ticketRepository,
                default => throw new \LogicException('Unexpected repository: ' . $class),
            },
        );

        return (new RescheduleQuoteService($entityManager, $pricingService))
            ->quote($reservation, 11, null);
    }
}
