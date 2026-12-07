<?php

namespace App\Tests;

use App\Controller\TicketController;
use App\Entity\Agency;
use App\Entity\Agent;
use App\Entity\PaymentLog;
use App\Entity\Reservation;
use App\Entity\ReservationPriceSnapshot;
use App\Entity\Ticket;
use App\Entity\Trip;
use App\Entity\Wallet;
use App\Entity\WalletTransaction;
use App\Service\StatusMapperService;
use App\Service\PricingService;
use App\Service\WalletService;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

class WalletServiceBoardingTest extends TestCase
{
    public function testProcessTicketBoardingRejectsUnpaidReservationEvenWhenAgencyHasOtherBlockedFunds(): void
    {
        $reservation = new Reservation();
        $reservation->setPaymentStatus('en_attente');

        $ticket = new Ticket();
        $ticket->setReservation($reservation);

        $unrelatedWallet = new Wallet();
        $unrelatedWallet->setBlockedBalance('500.00');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('getRepository');
        $walletService = new WalletService($entityManager);

        try {
            $walletService->processTicketBoarding($ticket);
            $this->fail('Unpaid reservation must not unlock any wallet funds.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Un billet ne peut pas être embarqué sans paiement confirmé.', $exception->getMessage());
        }

        $this->assertSame('500.00', $unrelatedWallet->getBlockedBalance());
    }

    public function testPaidReservationWithoutSuccessfulPaymentLogIsRejected(): void
    {
        $reservation = new Reservation();
        $reservation->setPaymentStatus('paye');
        $reservation->setTotalAmount('100.00');

        $ticket = new Ticket();
        $ticket->setReservation($reservation);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $paymentLogRepository = $this->createMock(EntityRepository::class);
        $paymentLogRepository->expects($this->once())
            ->method('findBy')
            ->with(['reservation' => $reservation, 'status' => 'SUCCESS'])
            ->willReturn([]);
        $entityManager->expects($this->once())
            ->method('getRepository')
            ->with(PaymentLog::class)
            ->willReturn($paymentLogRepository);

        $walletService = new WalletService($entityManager);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Un billet ne peut pas être embarqué sans paiement confirmé.');

        $walletService->processTicketBoarding($ticket);
    }

    public function testSuccessfulPaymentWithWrongAmountIsRejected(): void
    {
        $reservation = new Reservation();
        $reservation->setPaymentStatus('paye');
        $reservation->setTotalAmount('100.00');

        $paymentLog = new PaymentLog();
        $paymentLog->setReservation($reservation);
        $paymentLog->setAmount('99.00');
        $paymentLog->setStatus('SUCCESS');

        $paymentLogRepository = $this->createMock(EntityRepository::class);
        $paymentLogRepository->method('findBy')->willReturn([$paymentLog]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->with(PaymentLog::class)->willReturn($paymentLogRepository);

        $this->assertFalse((new WalletService($entityManager))->hasConfirmedReservationPayment($reservation));
    }

    public function testBoardingReleasesOnlyThisReservationsNetCreditAndReplayDoesNotReleaseTwice(): void
    {
        $agency = $this->createMock(Agency::class);
        $trip = $this->createMock(Trip::class);
        $trip->method('getAgency')->willReturn($agency);

        $reservation = new Reservation();
        $reservation->setPaymentStatus('paye');
        $reservation->setPricingSnapshot(80, 10, 10, 100, 400);
        $reservation->setTrip($trip);
        $priceSnapshot = new ReservationPriceSnapshot(
            reservation: $reservation,
            trip: $trip,
            version: 1,
            reason: 'booking',
            ticketAmount: 80,
            serviceFeeAmount: 10,
            gatewayFeeAmount: 10,
            totalPaid: 100,
            gatewayRateBps: 400,
            pricingVersion: PricingService::PRICING_VERSION,
        );
        $reservation->assignPriceSnapshot($priceSnapshot);

        $ticket = new Ticket();
        $ticket->setReservation($reservation);
        $ticket->setTicketAmount(80);
        $ticket->setServiceFeeAmount(10);
        (new \ReflectionProperty(Ticket::class, 'id'))->setValue($ticket, 1);

        $paymentLog = new PaymentLog();
        $paymentLog->setReservation($reservation);
        $paymentLog->setAmount('100.00');
        $paymentLog->setStatus('SUCCESS');

        $wallet = new Wallet();
        $wallet->setAgency($agency);
        $wallet->setBlockedBalance('150.00');
        $wallet->setAvailableBalance('10.00');

        $reservationCredit = new WalletTransaction();
        $reservationCredit->setWallet($wallet);
        $reservationCredit->setReservation($reservation);
        $reservationCredit->setType(WalletTransaction::TYPE_CREDIT);
        $reservationCredit->setSource(WalletTransaction::SOURCE_RESERVATION_PAYMENT);
        $reservationCredit->setAmount('80.00');

        $paymentLogRepository = $this->createMock(EntityRepository::class);
        $paymentLogRepository->method('findBy')->willReturn([$paymentLog]);

        $walletTransactionRepository = $this->createMock(EntityRepository::class);
        $walletTransactionRepository->method('findBy')->willReturnCallback(
            static fn (array $criteria): array => isset($criteria['type'])
                ? [$reservationCredit]
                : [$reservationCredit]
        );
        $walletTransactionRepository->expects($this->exactly(2))
            ->method('findOneBy')
            ->willReturnOnConsecutiveCalls(null, $boardingTransaction = new WalletTransaction());
        $walletRepository = $this->createMock(EntityRepository::class);
        $walletRepository->method('find')->willReturn($wallet);
        $ticketRepository = $this->createMock(EntityRepository::class);
        $ticketRepository->method('findBy')->willReturn([$ticket]);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturnCallback(
            static fn (string $class): EntityRepository => match ($class) {
                PaymentLog::class => $paymentLogRepository,
                WalletTransaction::class => $walletTransactionRepository,
                Wallet::class => $walletRepository,
                Ticket::class => $ticketRepository,
            }
        );

        $walletService = new WalletService($entityManager);

        $firstTransaction = $walletService->processTicketBoarding($ticket);
        $this->assertNull($ticket->getSettlementAmount());
        $this->assertSame(80, $ticket->getTicketAmount());
        $this->assertSame('70.00', $wallet->getBlockedBalance());
        $this->assertSame('90.00', $wallet->getAvailableBalance());
        $this->assertSame('80.00', $firstTransaction?->getAmount());

        $boardingTransaction->setAmount('80.00');
        $replayedTransaction = $walletService->processTicketBoarding($ticket);

        $this->assertSame($boardingTransaction, $replayedTransaction);
        $this->assertSame('70.00', $wallet->getBlockedBalance());
        $this->assertSame('90.00', $wallet->getAvailableBalance());
    }

    public function testCancelledTicketIsRejected(): void
    {
        $response = $this->boardingDenial('annule', expectedTripId: 17);

        $this->assertSame('CANCELLED', json_decode($response->getContent(), true)['boardingStatus']);
    }

    public function testExpiredTicketIsRejected(): void
    {
        $response = $this->boardingDenial('no_show', expectedTripId: 17);

        $this->assertSame('EXPIRED', json_decode($response->getContent(), true)['boardingStatus']);
    }

    public function testTicketWithPastTravelDateIsRejectedAsExpired(): void
    {
        $response = $this->boardingDenial(
            'en_attente',
            expectedTripId: 17,
            travelDate: new \DateTime('yesterday')
        );

        $this->assertSame('EXPIRED', json_decode($response->getContent(), true)['boardingStatus']);
    }

    public function testAlreadyBoardedTicketIsRejected(): void
    {
        $response = $this->boardingDenial('embarque', expectedTripId: 17);

        $this->assertSame('ALREADY_BOARDED', json_decode($response->getContent(), true)['boardingStatus']);
    }

    public function testTicketFromAnotherTripIsRejected(): void
    {
        $response = $this->boardingDenial('en_attente', expectedTripId: 18, actualTripId: 17);

        $this->assertSame('WRONG_TRIP', json_decode($response->getContent(), true)['boardingStatus']);
    }

    public function testTicketFromAnotherAgencyIsRejected(): void
    {
        $response = $this->boardingDenial('en_attente', expectedTripId: 17, agentAgencyId: 2);

        $this->assertSame('WRONG_AGENCY', json_decode($response->getContent(), true)['boardingStatus']);
    }

    public function testReservationWithoutPaymentSuccessIsRejectedByScanEligibility(): void
    {
        $response = $this->boardingDenial('en_attente', expectedTripId: 17);

        $this->assertSame('PAYMENT_NOT_CONFIRMED', json_decode($response->getContent(), true)['boardingStatus']);
    }

    public function testPaidTicketWithSuccessfulPaymentIsEligibleForScan(): void
    {
        $this->assertNull($this->boardingDenial(
            'en_attente',
            expectedTripId: 17,
            reservationPaymentStatus: 'paye',
            paymentConfirmed: true,
        ));
    }

    private function boardingDenial(
        string $ticketStatus,
        int $expectedTripId,
        int $actualTripId = 17,
        int $agentAgencyId = 1,
        string $reservationPaymentStatus = 'en_attente',
        bool $paymentConfirmed = false,
        ?\DateTimeInterface $travelDate = null,
    ): ?\Symfony\Component\HttpFoundation\JsonResponse {
        $ticketAgency = $this->createMock(Agency::class);
        $ticketAgency->method('getId')->willReturn(1);
        $agentAgency = $this->createMock(Agency::class);
        $agentAgency->method('getId')->willReturn($agentAgencyId);

        $trip = $this->createMock(Trip::class);
        $trip->method('getId')->willReturn($actualTripId);
        $trip->method('getAgency')->willReturn($ticketAgency);
        $trip->method('getTripDate')->willReturn($travelDate ?? new \DateTime('today'));

        $reservation = new Reservation();
        $reservation->setPaymentStatus($reservationPaymentStatus);
        $reservation->setTotalAmount('100.00');
        $reservation->setTrip($trip);

        $ticket = new Ticket();
        $ticket->setReservation($reservation);
        $ticket->setStatus($ticketStatus);

        $agent = $this->createMock(Agent::class);
        $agent->method('getAgency')->willReturn($agentAgency);

        $walletService = $this->createMock(WalletService::class);
        if ($reservationPaymentStatus === 'paye') {
            $walletService->expects($this->once())
                ->method('hasConfirmedReservationPayment')
                ->with($reservation)
                ->willReturn($paymentConfirmed);
        } else {
            $walletService->expects($this->never())->method('hasConfirmedReservationPayment');
        }
        $controller = (new \ReflectionClass(TicketController::class))->newInstanceWithoutConstructor();
        $walletServiceProperty = new \ReflectionProperty(TicketController::class, 'walletService');
        $walletServiceProperty->setValue($controller, $walletService);
        $statusMapperProperty = new \ReflectionProperty(TicketController::class, 'statusMapperService');
        $statusMapperProperty->setValue($controller, new StatusMapperService());

        $method = new \ReflectionMethod(TicketController::class, 'denyIfNotBoardable');
        $response = $method->invoke($controller, $ticket, $agent, $expectedTripId);
        if ($response !== null) {
            $this->assertInstanceOf(\Symfony\Component\HttpFoundation\JsonResponse::class, $response);
        }

        return $response;
    }
}
