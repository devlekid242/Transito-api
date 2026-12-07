<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Reservation;
use App\Entity\ReservationPriceSnapshot;
use App\Entity\ReservationReschedule;
use App\Entity\Ticket;
use App\Entity\Trip;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

final class RescheduleService
{
    public function __construct(
        private EntityManagerInterface $em,
        private WalletService $walletService,
        private AuditLogger $auditLogger,
        private PricingService $pricingService,
    ) {}

    public function finalize(ReservationReschedule $adjustment): ?\App\Entity\WalletTransaction
    {
        $connection = $this->em->getConnection();
        $startedHere = !$connection->isTransactionActive();
        if ($startedHere) {
            $connection->beginTransaction();
        }

        try {
            $reservation = $this->em->getRepository(Reservation::class)->find(
                $adjustment->getReservation()?->getId(),
                LockMode::PESSIMISTIC_WRITE,
            );
            if (!$reservation || $reservation->getPaymentStatus() !== 'paye') {
                throw new RuntimeException('La réservation n’est plus éligible au report.');
            }
            if ($reservation->getRescheduleCount() >= 1) {
                throw new RuntimeException('Cette réservation a déjà été reportée.');
            }

            $fromTrip = $this->em->getRepository(Trip::class)->find($adjustment->getFromTrip()?->getId(), LockMode::PESSIMISTIC_WRITE);
            $toTrip = $this->em->getRepository(Trip::class)->find($adjustment->getToTrip()?->getId(), LockMode::PESSIMISTIC_WRITE);
            if (!$fromTrip || !$toTrip || $reservation->getTrip()?->getId() !== $fromTrip->getId()
                || $toTrip->getStatus() !== 'planifie' || $toTrip->getAgency()?->getStatus() !== 'active'
                || $toTrip->getAgency()?->getId() !== $fromTrip->getAgency()?->getId()) {
                throw new RuntimeException('Le voyage cible n’est plus disponible pour cette agence.');
            }

            $previous = $reservation->getCurrentPriceSnapshot();
            if (!$previous) {
                throw new RuntimeException('Le snapshot de prix courant est absent; le report est bloqué.');
            }
            $reservation->assertPricingSnapshotInvariant();
            if ($previous->getTrip()->getId() !== $fromTrip->getId()) {
                throw new RuntimeException('Le voyage courant ne correspond pas au snapshot de prix.');
            }

            $allTickets = $this->em->getRepository(Ticket::class)->findBy(['reservation' => $reservation], ['id' => 'ASC']);
            $tickets = array_values(array_filter(
                $allTickets,
                static fn (Ticket $ticket) => in_array($ticket->getStatus(), ['en_attente', 'embarque'], true),
            ));
            if ($tickets === [] || count($tickets) !== count($allTickets)) {
                throw new RuntimeException('Le report exige que tous les billets de la réservation soient actifs.');
            }
            if ($adjustment->getStatus() === ReservationReschedule::STATUS_COMPLETED) {
                throw new RuntimeException('Ce report a déjà été finalisé.');
            }
            $expectedStatus = $adjustment->getDirection() === 'REFUND'
                ? ReservationReschedule::STATUS_REFUND_REQUIRED
                : ReservationReschedule::STATUS_READY;
            if ($adjustment->getStatus() !== $expectedStatus) {
                throw new RuntimeException('Le paiement ou le remboursement du report n’est pas validé.');
            }
            if ($adjustment->getReservation()?->getId() !== $reservation->getId()
                || $adjustment->getDirection() !== $this->directionFor($adjustment->getTicketAmountDelta())) {
                throw new RuntimeException('L’ajustement financier du report est incohérent.');
            }

            $newTicketPrice = $this->pricingService->parseXafAmount($toTrip->getPrice());
            if ($newTicketPrice > intdiv(PHP_INT_MAX, count($tickets))) {
                throw new \OverflowException('Le total billet dépasse la capacité de calcul XAF.');
            }
            $oldTicketPrice = $tickets[0]->getTicketAmount();
            if ($oldTicketPrice === null) {
                throw new RuntimeException('Le snapshot XAF du billet est absent.');
            }
            if ($oldTicketPrice > intdiv(PHP_INT_MAX, count($tickets))) {
                throw new \OverflowException('Le total billet courant dépasse la capacité de calcul XAF.');
            }
            $unitDelta = $newTicketPrice - $oldTicketPrice;
            if ($unitDelta > intdiv(PHP_INT_MAX, count($tickets))
                || $unitDelta < -intdiv(PHP_INT_MAX, count($tickets))) {
                throw new \OverflowException('Le delta billet dépasse la capacité de calcul XAF.');
            }
            $currentTicketTotal = 0;
            $currentServiceTotal = 0;
            foreach ($tickets as $ticket) {
                if ($ticket->getTicketAmount() !== $oldTicketPrice || $ticket->getServiceFeeAmount() === null) {
                    throw new RuntimeException('Les snapshots par billet sont incomplets ou incohérents.');
                }
                if ($currentTicketTotal > PHP_INT_MAX - $ticket->getTicketAmount()
                    || $currentServiceTotal > PHP_INT_MAX - $ticket->getServiceFeeAmount()) {
                    throw new \OverflowException('Le total des snapshots par billet dépasse la capacité XAF.');
                }
                $currentTicketTotal += $ticket->getTicketAmount();
                $currentServiceTotal += $ticket->getServiceFeeAmount();
            }
            if ($currentTicketTotal !== $previous->getTicketAmount()
                || $currentServiceTotal !== $previous->getServiceFeeAmount()) {
                throw new RuntimeException('Les snapshots par billet ne correspondent pas au snapshot de réservation.');
            }

            $delta = $unitDelta * count($tickets);
            $this->assertAdjustmentAmounts($adjustment, $delta, $previous->getGatewayRateBps());
            $newTicketAmount = $newTicketPrice * count($tickets);
            if ($adjustment->getAdjustmentPaymentAmount() > 0
                && $previous->getTotalPaid() > PHP_INT_MAX - $adjustment->getAdjustmentPaymentAmount()) {
                throw new \OverflowException('Le total payé après report dépasse la capacité XAF.');
            }
            $grossTotalPaid = $previous->getTotalPaid() + $adjustment->getAdjustmentPaymentAmount();
            if ($adjustment->getRefundAmount() > $grossTotalPaid) {
                throw new RuntimeException('Le remboursement de report dépasse le total encaissé.');
            }
            $newTotalPaid = $grossTotalPaid - $adjustment->getRefundAmount();
            $newGatewayFee = $previous->getGatewayFeeAmount() + $adjustment->getGatewayFeeDelta();
            $newServiceFee = $previous->getServiceFeeAmount();
            if ($newTicketAmount > PHP_INT_MAX - $newServiceFee
                || $newTicketAmount + $newServiceFee > PHP_INT_MAX - $newGatewayFee
                || $newTotalPaid !== $newTicketAmount + $newServiceFee + $newGatewayFee) {
                throw new RuntimeException('Le snapshot après report ne respecte pas l’invariant financier.');
            }

            $seats = $adjustment->getRequestedSeats();
            if (count($seats) !== count($tickets) || count(array_unique($seats)) !== count($seats)) {
                throw new RuntimeException('Le nombre ou l’unicité des sièges du report est incohérent.');
            }

            $capacity = $toTrip->getBus()?->getCapacity() ?? 0;
            $occupied = $this->em->getRepository(Ticket::class)->createQueryBuilder('t')
                ->join('t.reservation', 'r')
                ->andWhere('r.trip = :trip')
                ->andWhere('r.id != :reservation')
                ->andWhere('r.paymentStatus IN (:statuses)')
                ->andWhere('t.status IN (:ticketStatuses)')
                ->setParameter('trip', $toTrip)
                ->setParameter('reservation', $reservation->getId())
                ->setParameter('statuses', ['en_attente', 'paye'])
                ->setParameter('ticketStatuses', ['en_attente', 'embarque'])
                ->getQuery()->getResult();
            $occupiedSeats = [];
            foreach ($occupied as $ticket) {
                if ($ticket->getSeatNumber() !== null) {
                    $occupiedSeats[(int) $ticket->getSeatNumber()] = true;
                }
            }
            foreach ($seats as $seat) {
                if ($seat < 1 || $seat > $capacity || isset($occupiedSeats[$seat])) {
                    throw new RuntimeException(sprintf('Le siège %d n’est plus disponible.', $seat));
                }
            }
            if (count($occupiedSeats) + count($tickets) > $capacity) {
                throw new RuntimeException('Le nouveau voyage ne dispose plus d’assez de places.');
            }

            $snapshot = new ReservationPriceSnapshot(
                reservation: $reservation,
                trip: $toTrip,
                version: $previous->getVersion() + 1,
                reason: 'reschedule',
                ticketAmount: $newTicketAmount,
                serviceFeeAmount: $newServiceFee,
                gatewayFeeAmount: $newGatewayFee,
                totalPaid: $newTotalPaid,
                gatewayRateBps: $previous->getGatewayRateBps(),
                pricingVersion: $previous->getPricingVersion(),
                previousSnapshot: $previous,
                previousTrip: $fromTrip,
                currency: $previous->getCurrency(),
            );
            $this->em->persist($snapshot);
            $this->em->flush();

            $oldTripId = $fromTrip->getId();
            foreach ($tickets as $index => $ticket) {
                $ticket->setSeatNumber((int) $seats[$index])
                    ->applyRescheduledTicketAmount($newTicketPrice);
                $this->em->persist($ticket);
            }

            $remaining = (int) $this->em->getRepository(Ticket::class)->createQueryBuilder('t')
                ->select('COUNT(t.id)')
                ->join('t.reservation', 'r')
                ->andWhere('r.trip = :trip')
                ->andWhere('r.id != :reservation')
                ->andWhere('r.paymentStatus IN (:statuses)')
                ->andWhere('t.status IN (:ticketStatuses)')
                ->setParameter('trip', $fromTrip)
                ->setParameter('reservation', $reservation->getId())
                ->setParameter('statuses', ['en_attente', 'paye'])
                ->setParameter('ticketStatuses', ['en_attente', 'embarque'])
                ->getQuery()->getSingleScalarResult();
            $fromTrip->setSeatsReserved($remaining);
            $toTrip->setSeatsReserved(count($occupiedSeats) + count($tickets));

            $reservation->setTrip($toTrip)
                ->assignPriceSnapshot($snapshot)
                ->incrementRescheduleCount()
                ->setLastRescheduledAt(new \DateTimeImmutable());
            $ledgerTransaction = $this->walletService->applyRescheduleAdjustment($reservation, $delta, $snapshot);
            if ($adjustment->getGatewayFeeDelta() > 0) {
                $this->walletService->recordGatewayCollectionFee(
                    $reservation,
                    $adjustment->getGatewayFeeDelta() . '.00',
                    $snapshot,
                );
            }

            $adjustment->setStatus(ReservationReschedule::STATUS_COMPLETED);
            $this->em->persist($adjustment);
            $this->em->persist($reservation);
            $this->em->persist($fromTrip);
            $this->em->persist($toTrip);
            $this->em->flush();

            $this->auditLogger->record(
                'BOOKING_RESCHEDULED',
                'Reservation',
                (string) $reservation->getId(),
                ['tripId' => $oldTripId, 'rescheduleCount' => $reservation->getRescheduleCount() - 1],
                ['tripId' => $toTrip->getId(), 'rescheduleCount' => $reservation->getRescheduleCount()],
                [
                    'source' => 'reschedule.financial.finalize',
                    'rescheduleAdjustmentId' => $adjustment->getId(),
                    'ticketAmountDelta' => $delta,
                    'snapshotVersion' => $snapshot->getVersion(),
                ],
            );
            $this->em->flush();

            if ($startedHere) {
                $connection->commit();
            }

            return $ledgerTransaction;
        } catch (\Throwable $exception) {
            if ($startedHere && $connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    private function assertAdjustmentAmounts(ReservationReschedule $adjustment, int $delta, int $gatewayRateBps): void
    {
        $expectedPayment = 0;
        $expectedGatewayFee = 0;
        $expectedRefund = 0;
        if ($delta > 0) {
            $payment = $this->pricingService->calculate($delta, 1, 0, $gatewayRateBps);
            $expectedPayment = $payment->totalAmount;
            $expectedGatewayFee = $payment->gatewayFeeAmount;
        } elseif ($delta < 0) {
            $expectedRefund = -$delta;
        }

        if ($adjustment->getTicketAmountDelta() !== $delta
            || $adjustment->getAdjustmentPaymentAmount() !== $expectedPayment
            || $adjustment->getGatewayFeeDelta() !== $expectedGatewayFee
            || $adjustment->getRefundAmount() !== $expectedRefund) {
            throw new RuntimeException('Les montants de paiement ou remboursement du report ne correspondent pas au delta billet.');
        }
    }

    private function directionFor(int $delta): string
    {
        return $delta > 0 ? 'PAYMENT' : ($delta < 0 ? 'REFUND' : 'NONE');
    }
}
