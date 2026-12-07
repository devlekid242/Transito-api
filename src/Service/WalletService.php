<?php

namespace App\Service;

use App\Entity\Agency;
use App\Entity\PaymentLog;
use App\Entity\RefundRequest;
use App\Entity\Reservation;
use App\Entity\ReservationPriceSnapshot;
use App\Entity\Ticket;
use App\Entity\User;
use App\Entity\Wallet;
use App\Entity\WalletTransaction;
use App\Entity\WithdrawalRequest;
use App\Repository\RefundRequestRepository;
use App\Repository\TicketRepository;
use App\Repository\WithdrawalRequestRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\LockMode;

/**
 * Centralise TOUTES les écritures sur les portefeuilles d'agence et de plateforme.
 *
 * RÈGLE D'OR : Le solde d'un Wallet ne doit JAMAIS être modifié directement dans
 * un contrôleur. Toute mutation passe EXCLUSIVEMENT par ce service qui garantit :
 *  1) L'utilisation de BCMath pour une précision au centime près sans erreur de flottant.
 *  2) La saisie immuable dans le Ledger (WalletTransaction).
 *  3) L'étanchéité du Solde Bloqué (crédité au paiement) et son déblocage vers le Solde
 *     Disponible lors de la validation à l'embarquement du billet.
 */
class WalletService
{
    public function __construct(
        private EntityManagerInterface $em,
        private ?RefundRequestRepository $refundRequestRepository = null,
    ) {}

    /**
     * Frais momo d'ENCAISSEMENT figé sur cette réservation (voir
     * Reservation::getMomoFeeAmount() pour pourquoi c'est figé et non
     * recalculé). Retourne '0.00' pour les réservations créées avant
     * l'ajout de ce champ (jamais null).
     */
    public function getMomoFeeAmount(Reservation $reservation): string
    {
        return $reservation->getMomoFeeAmount() !== null
            ? $this->money($reservation->getMomoFeeAmount())
            : '0.00';
    }

    /**
     * SOURCE DE VÉRITÉ UNIQUE pour "quel est le montant net dû à l'agence
     * pour cette réservation" = total payé par le client - frais plateforme
     * - frais momo d'encaissement (pass-through, jamais dû à l'agence).
     *
     * Utilisé par creditForReservationPayment() au moment du paiement, et
     * DOIT être utilisé par tout calcul de remboursement (ex.
     * AdminRefundController::processRefund) au lieu de
     * RefundRequest::getNetAmount(), qui ne connaît pas le frais plateforme
     * réellement configuré (voir docblock de cette méthode).
     */
    public function computeReservationNetAmount(Reservation $reservation): string
    {
        $reservation->assertPricingSnapshotInvariant();
        return $this->money((string) $reservation->getTicketAmount());
    }

    public function hasConfirmedReservationPayment(Reservation $reservation): bool
    {
        $totalAmount = $reservation->getTotalAmountXaf();
        if ($reservation->getPaymentStatus() !== 'paye' || $totalAmount === null) {
            return false;
        }

        $paymentLogs = $this->em->getRepository(PaymentLog::class)->findBy([
            'reservation' => $reservation,
            'status' => 'SUCCESS',
        ]);

        foreach ($paymentLogs as $paymentLog) {
            if (
                $paymentLog->getAmount() !== null
                && preg_match('/^\d+(?:\.\d{1,2})?$/', $paymentLog->getAmount())
                && preg_match('/^\d+(?:\.\d{1,2})?$/', $totalAmount)
                && bccomp($paymentLog->getAmount(), $totalAmount, 2) === 0
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A reservation snapshot is payable only when per-ticket snapshots match
     * the exact ticket and service-fee totals stored on the parent.
     *
     * @param Ticket[] $tickets
     */
    private function assertTicketPricingSnapshots(Reservation $reservation, array $tickets): void
    {
        $reservation->assertPricingSnapshotInvariant();
        if ($tickets === []) {
            throw new \RuntimeException('Aucune ligne de billet ne correspond au snapshot de la réservation.');
        }

        $ticketTotal = 0;
        $serviceFeeTotal = 0;
        foreach ($tickets as $ticket) {
            $ticketAmount = $ticket->getTicketAmount();
            $serviceFeeAmount = $ticket->getServiceFeeAmount();
            if ($ticketAmount === null || $serviceFeeAmount === null) {
                throw new \RuntimeException('Un billet ne possède pas de snapshot de prix XAF complet.');
            }
            if ($ticketTotal > PHP_INT_MAX - $ticketAmount || $serviceFeeTotal > PHP_INT_MAX - $serviceFeeAmount) {
                throw new \OverflowException('Le total des snapshots de billets dépasse la capacité XAF.');
            }
            $ticketTotal += $ticketAmount;
            $serviceFeeTotal += $serviceFeeAmount;
        }

        if ($ticketTotal !== $reservation->getTicketAmount() || $serviceFeeTotal !== $reservation->getServiceFeeAmount()) {
            throw new \RuntimeException('Les snapshots des billets ne correspondent pas au snapshot de la réservation.');
        }
    }

    /** Normalise un montant décimal sans utiliser de float pour les calculs financiers. */
    private function money(mixed $value): string
    {
        $value = trim((string) $value);
        if ($value === '' || !preg_match('/^\d+(?:\.\d{1,2})?$/', $value)) {
            throw new \InvalidArgumentException('Montant financier invalide.');
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $fraction = substr(str_pad($fraction, 2, '0'), 0, 2);
        return ltrim($whole, '0') === '' ? '0.' . $fraction : ltrim($whole, '0') . '.' . $fraction;
    }

    /**
     * Capture l'état complet du wallet dans le ledger. balanceAfter reste
     * compatible avec l'ancien schéma et représente le solde disponible.
     */
    private function snapshotTransaction(WalletTransaction $transaction, Wallet $wallet): void
    {
        $transaction->setBalanceAfter($wallet->getAvailableBalance());
        $transaction->setAvailableAfter($wallet->getAvailableBalance());
        $transaction->setBlockedAfter($wallet->getBlockedBalance());
        $transaction->setReservedAfter($wallet->getReservedBalance());
    }

    public function getOrCreateWallet(Agency $agency): Wallet
    {
        $wallet = $this->em->getRepository(Wallet::class)->findOneBy(['agency' => $agency]);
        if (!$wallet) {
            $wallet = new Wallet();
            $wallet->setAgency($agency);
            $wallet->setType(Wallet::TYPE_AGENCY);
            $this->em->persist($wallet);
            $this->em->flush();
        }
        return $wallet;
    }

    public function getOrCreatePlatformWallet(): Wallet
    {
        $wallet = $this->em->getRepository(Wallet::class)->findOneBy(['type' => Wallet::TYPE_PLATFORM]);
        if (!$wallet) {
            $wallet = new Wallet();
            $wallet->setType(Wallet::TYPE_PLATFORM);
            $this->em->persist($wallet);
            $this->em->flush();
        }
        return $wallet;
    }

    /**
     * Crédite le portefeuille suite au paiement CONFIRMÉ d'une réservation.
     *  - La commission plateforme (ex: 500 FCFA) est immédiatement créditée au Solde Disponible de la Plateforme.
     *  - Le montant net de la course est crédité au SOLDE BLOQUÉ (blockedBalance) de l'agence.
     *  - L'argent reste indisponible au retrait jusqu'à la validation du billet à l'embarquement.
     *
     * @return array{credit: ?WalletTransaction, fee: ?WalletTransaction}
     */
    public function creditForReservationPayment(Reservation $reservation): array
    {
        $reservation->assertPricingSnapshotInvariant();
        $pricingSnapshot = $reservation->getCurrentPriceSnapshot();
        if (!$pricingSnapshot) {
            throw new \RuntimeException('Le snapshot versionné de prix est absent.');
        }
        $trip = $reservation->getTrip();
        $agency = $trip?->getAgency();
        if (!$agency) {
            throw new \RuntimeException('Agence introuvable pour le règlement de la réservation.');
        }
        $tickets = $this->em->getRepository(Ticket::class)->findBy(['reservation' => $reservation], ['id' => 'ASC']);
        $this->assertTicketPricingSnapshots($reservation, $tickets);

        $existingCredit = $this->em->getRepository(WalletTransaction::class)->findOneBy([
            'reservation' => $reservation,
            'type' => WalletTransaction::TYPE_CREDIT,
            'source' => WalletTransaction::SOURCE_RESERVATION_PAYMENT,
        ]);
        if ($existingCredit) {
            $existingFee = $this->em->getRepository(WalletTransaction::class)->findOneBy([
                'reservation' => $reservation,
                'source' => WalletTransaction::SOURCE_PLATFORM_FEE,
            ]);
            return ['credit' => $existingCredit, 'fee' => $existingFee];
        }

        $wallet = $this->getOrCreateWallet($agency);
        $wallet = $this->em->getRepository(Wallet::class)->find($wallet->getId(), LockMode::PESSIMISTIC_WRITE) ?? $wallet;

        $platformFee = $this->money((string) $reservation->getServiceFeeAmount());
        $gatewayFee = $this->money((string) $reservation->getGatewayFeeAmount());
        $netAmount = $this->money((string) $reservation->getTicketAmount());

        // 1) Crédit au Solde Bloqué de l'agence (fonds indisponibles en attente d'embarquement)
        $newBlocked = bcadd($wallet->getBlockedBalance(), $netAmount, 2);
        $wallet->setBlockedBalance($newBlocked);
        $wallet->touch();

        $creditTx = new WalletTransaction();
        $creditTx->setWallet($wallet);
        $creditTx->setType(WalletTransaction::TYPE_CREDIT);
        $creditTx->setSource(WalletTransaction::SOURCE_RESERVATION_PAYMENT);
        $creditTx->setAmount($netAmount);
        $creditTx->setFeeAmount($platformFee);
        $this->snapshotTransaction($creditTx, $wallet);
        $creditTx->setReservation($reservation);
        $creditTx->setPricingSnapshot($pricingSnapshot);
        $creditTx->setReservationIdempotencyScope($reservation);
        $creditTx->setDescription(sprintf('Paiement réservation #%d (net crédité au solde bloqué agence en attente embarquement)', $reservation->getId()));
        $this->em->persist($creditTx);

        // 2) Commission plateforme créditée immédiatement dans le portefeuille de la plateforme
        $platformWallet = $this->getOrCreatePlatformWallet();
        $platformWallet = $this->em->getRepository(Wallet::class)->find($platformWallet->getId(), LockMode::PESSIMISTIC_WRITE) ?? $platformWallet;
        $platformBalanceAfter = bcadd($platformWallet->getAvailableBalance(), $platformFee, 2);
        $platformWallet->setAvailableBalance($platformBalanceAfter);
        $platformWallet->touch();

        $platformFeeTx = new WalletTransaction();
        $platformFeeTx->setWallet($platformWallet);
        $platformFeeTx->setType(WalletTransaction::TYPE_CREDIT);
        $platformFeeTx->setSource(WalletTransaction::SOURCE_PLATFORM_FEE);
        $platformFeeTx->setAmount($platformFee);
        $this->snapshotTransaction($platformFeeTx, $platformWallet);
        $platformFeeTx->setReservation($reservation);
        $platformFeeTx->setPricingSnapshot($pricingSnapshot);
        $platformFeeTx->setReservationIdempotencyScope($reservation);
        $platformFeeTx->setDescription(sprintf('Commission plateforme réservation #%d', $reservation->getId()));
        $this->em->persist($platformFeeTx);

        $this->em->persist($wallet);
        $this->em->persist($platformWallet);

        $this->recordGatewayCollectionFee($reservation, $gatewayFee, $pricingSnapshot);

        return ['credit' => $creditTx, 'fee' => $platformFeeTx];
    }

    /**
     * Enregistre (pour traçabilité/rapprochement) le frais d'encaissement
     * momo facturé au client et déjà inclus dans reservation.totalAmount.
     * N'affecte PAS le solde plateforme (voir docblock de creditForReservationPayment).
     *
     * /!\ Nécessite WalletTransaction::SOURCE_MOMO_COLLECTION_FEE (voir notes de migration).
     */
    public function recordMomoCollectionFee(Reservation $reservation, string $operatorId, string $feeAmount): ?WalletTransaction
    {
        $feeAmount = $this->money($feeAmount);
        if (bccomp($feeAmount, '0.00', 2) <= 0) {
            return null;
        }

        $existing = $this->em->getRepository(WalletTransaction::class)->findOneBy([
            'reservation' => $reservation,
            'source' => WalletTransaction::SOURCE_MOMO_COLLECTION_FEE,
        ]);
        if ($existing) {
            return $existing;
        }

        $platformWallet = $this->getOrCreatePlatformWallet();

        $tx = new WalletTransaction();
        $tx->setWallet($platformWallet);
        $tx->setType(WalletTransaction::TYPE_CREDIT);
        $tx->setSource(WalletTransaction::SOURCE_MOMO_COLLECTION_FEE);
        $tx->setAmount($feeAmount);
        $this->snapshotTransaction($tx, $platformWallet); // pas de mutation de solde : ligne mémo de rapprochement
        $tx->setReservation($reservation);
        $tx->setDescription(sprintf(
            'Frais momo (%s) facturé au client, réservation #%d — pass-through, hors marge plateforme',
            $operatorId,
            $reservation->getId()
        ));
        $this->em->persist($tx);

        return $tx;
    }

    public function recordGatewayCollectionFee(
        Reservation $reservation,
        string $feeAmount,
        ?ReservationPriceSnapshot $snapshot = null,
    ): WalletTransaction
    {
        $feeAmount = $this->money($feeAmount);
        $snapshot ??= $reservation->getCurrentPriceSnapshot();
        if (!$snapshot || $snapshot->getReservation() !== $reservation) {
            throw new \RuntimeException('Le snapshot de prix est requis pour tracer les frais de collecte.');
        }
        $existing = $this->em->getRepository(WalletTransaction::class)->findOneBy([
            'pricingSnapshot' => $snapshot,
            'source' => WalletTransaction::SOURCE_GATEWAY_COLLECTION_FEE,
        ]);
        if ($existing) {
            return $existing;
        }

        $platformWallet = $this->getOrCreatePlatformWallet();
        $tx = new WalletTransaction();
        $tx->setWallet($platformWallet);
        $tx->setType(WalletTransaction::TYPE_DEBIT);
        $tx->setSource(WalletTransaction::SOURCE_GATEWAY_COLLECTION_FEE);
        $tx->setAmount($feeAmount);
        $this->snapshotTransaction($tx, $platformWallet);
        $tx->setReservation($reservation);
        $tx->setSnapshotIdempotencyScope($snapshot);
        $tx->setDescription(sprintf('Frais de collecte passerelle réservation #%d', $reservation->getId()));
        $this->em->persist($tx);

        return $tx;
    }

    /**
     * Enregistre le coût réel d'un décaissement momo (remboursement client
     * ou retrait partenaire). Débite RÉELLEMENT le portefeuille plateforme :
     * ce coût n'est jamais répercuté sur le bénéficiaire, qui reçoit
     * toujours le montant net plein (règle validée avec le porteur du projet).
     *
     * À appeler depuis PayoutService une fois le décaissement confirmé par
     * l'opérateur (jamais avant, pour ne pas facturer un coût sur un
     * transfert qui a finalement échoué).
     *
     * /!\ Nécessite WalletTransaction::SOURCE_MOMO_DISBURSEMENT_FEE (voir notes de migration).
     */
    public function recordMomoDisbursementFee(string $operatorId, string $feeAmount, string $description): ?WalletTransaction
    {
        $feeAmount = $this->money($feeAmount);
        if (bccomp($feeAmount, '0.00', 2) <= 0) {
            return null;
        }

        $platformWallet = $this->getOrCreatePlatformWallet();
        $platformWallet = $this->em->getRepository(Wallet::class)->find($platformWallet->getId(), LockMode::PESSIMISTIC_WRITE) ?? $platformWallet;

        $newAvailable = bcsub($platformWallet->getAvailableBalance(), $feeAmount, 2);
        $platformWallet->setAvailableBalance($newAvailable);
        $platformWallet->touch();

        $tx = new WalletTransaction();
        $tx->setWallet($platformWallet);
        $tx->setType(WalletTransaction::TYPE_DEBIT);
        $tx->setSource(WalletTransaction::SOURCE_MOMO_DISBURSEMENT_FEE);
        $tx->setAmount($feeAmount);
        $this->snapshotTransaction($tx, $platformWallet);
        $tx->setDescription(sprintf('%s — frais opérateur %s (%s FCFA), absorbé par la plateforme', $description, $operatorId, $feeAmount));

        $this->em->persist($tx);
        $this->em->persist($platformWallet);

        return $tx;
    }

    /**
     * Valide l'embarquement d'un billet : transfère la valeur nette du billet
     * du Solde Bloqué (blockedBalance) vers le Solde Disponible (availableBalance)
     * et incrémente totalEarned.
     */
    public function processTicketBoarding(Ticket $ticket): ?WalletTransaction
    {
        $reservation = $ticket->getReservation();
        if (!$reservation) {
            return null;
        }

        if (!$this->hasConfirmedReservationPayment($reservation)) {
            throw new \RuntimeException('Un billet ne peut pas être embarqué sans paiement confirmé.');
        }
        $reservation->assertPricingSnapshotInvariant();
        $this->assertTicketPricingSnapshots(
            $reservation,
            $this->em->getRepository(Ticket::class)->findBy(['reservation' => $reservation], ['id' => 'ASC']),
        );

        $trip = $reservation->getTrip();
        $agency = $trip?->getAgency();
        if (!$agency) {
            return null;
        }

        $reservationCredits = $this->em->getRepository(WalletTransaction::class)->findBy([
            'reservation' => $reservation,
            'type' => WalletTransaction::TYPE_CREDIT,
            'source' => WalletTransaction::SOURCE_RESERVATION_PAYMENT,
        ]);
        if (count($reservationCredits) !== 1) {
            throw new \RuntimeException('Crédit bloqué introuvable ou ambigu pour cette réservation.');
        }

        /** @var WalletTransaction $reservationCredit */
        $reservationCredit = $reservationCredits[0];
        $wallet = $reservationCredit->getWallet();
        if (!$wallet || $wallet->getAgency() !== $agency) {
            throw new \RuntimeException('Le crédit de cette réservation est associé à un autre portefeuille.');
        }

        $creditAmount = $reservationCredit->getAmount();
        if ($creditAmount === null || !preg_match('/^\d+(?:\.\d{1,2})?$/', $creditAmount) || bccomp($creditAmount, '0.00', 2) <= 0) {
            throw new \RuntimeException('Le montant crédité pour cette réservation est invalide.');
        }

        // Le verrou du billet pris par TicketController sérialise les scans du
        // même billet; le verrou wallet ci-dessous sérialise ceux de billets
        // différents appartenant à la même agence.
        $wallet = $this->em->getRepository(Wallet::class)->find($wallet->getId(), LockMode::PESSIMISTIC_WRITE) ?? $wallet;

        // Idempotence de la ligne de déblocage pour ce billet précis.
        $existingBoarding = $this->em->getRepository(WalletTransaction::class)->findOneBy([
            'ticket' => $ticket,
            'source' => WalletTransaction::SOURCE_TICKET_BOARDED,
        ]);
        if ($existingBoarding) {
            return $existingBoarding;
        }

        $ticketSettlement = $ticket->getTicketAmount();
        if ($ticketSettlement === null) {
            throw new \RuntimeException('Le snapshot de montant du billet est absent.');
        }
        $ticketNetAmount = $this->money((string) $ticketSettlement);

        $reservationTransactions = $this->em->getRepository(WalletTransaction::class)->findBy([
            'reservation' => $reservation,
            'wallet' => $wallet,
        ]);
        $reservationBlocked = '0.00';
        foreach ($reservationTransactions as $transaction) {
            $amount = $transaction->getAmount();
            if ($amount === null || !preg_match('/^\d+(?:\.\d{1,2})?$/', $amount)) {
                continue;
            }

            $amount = $this->money($amount);
            if (
                $transaction->getSource() === WalletTransaction::SOURCE_RESERVATION_PAYMENT
                && $transaction->getType() === WalletTransaction::TYPE_CREDIT
            ) {
                $reservationBlocked = bcadd($reservationBlocked, $amount, 2);
            } elseif (
                $transaction->getSource() === WalletTransaction::SOURCE_RESCHEDULE_ADJUSTMENT
                && $transaction->getType() === WalletTransaction::TYPE_CREDIT
            ) {
                $reservationBlocked = bcadd($reservationBlocked, $amount, 2);
            } elseif (
                in_array($transaction->getSource(), [
                    WalletTransaction::SOURCE_TICKET_BOARDED,
                    WalletTransaction::SOURCE_TICKET_NO_SHOW,
                    WalletTransaction::SOURCE_REFUND,
                    WalletTransaction::SOURCE_RESCHEDULE_ADJUSTMENT,
                ], true)
                && $transaction->getType() === WalletTransaction::TYPE_DEBIT
            ) {
                $reservationBlocked = bcsub($reservationBlocked, $amount, 2);
            }
        }

        if (bccomp($reservationBlocked, $ticketNetAmount, 2) < 0) {
            throw new \RuntimeException(sprintf(
                'Fonds bloqués insuffisants pour la réservation #%d : %s FCFA restants, %s FCFA requis pour ce billet.',
                $reservation->getId(),
                $reservationBlocked,
                $ticketNetAmount,
            ));
        }

        // 1. Débit du Solde Bloqué
        $currentBlocked = $wallet->getBlockedBalance();
        // Le billet ne peut être embarqué que si ses fonds sont encore
        // intégralement bloqués. On ne masque jamais une incohérence en
        // ramenant artificiellement le solde à zéro.
        if (bccomp($currentBlocked, $ticketNetAmount, 2) < 0) {
            throw new \RuntimeException(sprintf(
                'Solde bloqué insuffisant pour le billet #%d : %s FCFA disponibles, %s FCFA requis.',
                $ticket->getId(),
                $currentBlocked,
                $ticketNetAmount,
            ));
        }
        $newBlocked = bcsub($currentBlocked, $ticketNetAmount, 2);
        $wallet->setBlockedBalance($newBlocked);

        // 2. Crédit du Solde Disponible
        $currentAvailable = $wallet->getAvailableBalance();
        $newAvailable = bcadd($currentAvailable, $ticketNetAmount, 2);
        $wallet->setAvailableBalance($newAvailable);

        // 3. Incrémentation de totalEarned
        $currentEarned = $wallet->getTotalEarned();
        $newEarned = bcadd($currentEarned, $ticketNetAmount, 2);
        $wallet->setTotalEarned($newEarned);

        $wallet->touch();

        // 4. Ledger Transaction
        // Type comptable = DEBIT : ce mouvement représente un débit du Solde
        // Bloqué de l'agence (même si sa contrepartie crédite le Solde
        // Disponible). C'est la même convention que TICKET_NO_SHOW,
        // WITHDRAWAL_HOLD et REFUND. Un CREDIT ici cassait la réconciliation
        // (transito:finance:reconcile) qui attend systématiquement DEBIT
        // pour cette source.
        $tx = new WalletTransaction();
        $tx->setWallet($wallet);
        $tx->setType(WalletTransaction::TYPE_DEBIT);
        $tx->setSource(WalletTransaction::SOURCE_TICKET_BOARDED);
        $tx->setAmount($ticketNetAmount);
        $this->snapshotTransaction($tx, $wallet);
        $tx->setReservation($reservation);
        $tx->setPricingSnapshot($reservation->getCurrentPriceSnapshot());
        $tx->setTicketIdempotencyScope($ticket);
        $tx->setDescription(sprintf('Embarquement validé billet #%d', $ticket->getId()));

        $this->em->persist($wallet);
        $this->em->persist($tx);

        return $tx;
    }

    /**
     * Débite le portefeuille suite au remboursement d'une réservation.
     * En cas d'annulation avant embarquement, le montant net est débité prioritairement
     * du Solde Bloqué (blockedBalance).
     * Les frais de plateforme conservés par Transito ne sont JAMAIS remboursés du wallet agence.
     */
    public function debitForRefund(Reservation $reservation, ?string $reason = null, bool $allowNegative = false): ?WalletTransaction
    {
        $trip = $reservation->getTrip();
        $agency = $trip?->getAgency();
        if (!$agency) {
            return null;
        }

        $reservation->assertPricingSnapshotInvariant();
        $creditTx = $this->em->getRepository(WalletTransaction::class)->findOneBy([
            'reservation' => $reservation,
            'type' => WalletTransaction::TYPE_CREDIT,
            'source' => WalletTransaction::SOURCE_RESERVATION_PAYMENT,
        ]);
        if (!$creditTx) {
            return null;
        }

        $existingRefund = $this->em->getRepository(WalletTransaction::class)->findOneBy([
            'reservation' => $reservation,
            'type' => WalletTransaction::TYPE_DEBIT,
            'source' => WalletTransaction::SOURCE_REFUND,
        ]);
        if ($existingRefund) {
            return $existingRefund;
        }

        $wallet = $this->getOrCreateWallet($agency);
        $wallet = $this->em->getRepository(Wallet::class)->find($wallet->getId(), LockMode::PESSIMISTIC_WRITE) ?? $wallet;
        $snapshotAmount = $reservation->getTicketAmount();
        if ($snapshotAmount === null) {
            throw new \RuntimeException('Le snapshot du montant billet de la réservation est absent.');
        }
        $netAmount = $this->money((string) $snapshotAmount);
        if ($creditTx->getAmount() === null || bccomp($this->money($creditTx->getAmount()), $netAmount, 2) !== 0) {
            throw new \RuntimeException('Le crédit agence ne correspond pas au snapshot ticket_amount.');
        }

        $blocked = $wallet->getBlockedBalance();
        $available = $wallet->getAvailableBalance();

        // Si la réservation était encore en Solde Bloqué (non encore embarquée)
        if (bccomp($blocked, $netAmount, 2) >= 0) {
            $newBlocked = bcsub($blocked, $netAmount, 2);
            $wallet->setBlockedBalance($newBlocked);
            $balanceAfter = $wallet->getAvailableBalance();
        } else {
            // Si les fonds avaient déjà été débloqués ou solde insuffisant
            $remainingToDebit = bcsub($netAmount, $blocked, 2);
            $wallet->setBlockedBalance('0.00');

            if ($allowNegative) {
                $newAvailable = bcsub($available, $remainingToDebit, 2);
            } else {
                if (bccomp($available, $remainingToDebit, 2) === -1) {
                    throw new \RuntimeException('Solde agence insuffisant pour effectuer ce remboursement.');
                }
                $newAvailable = bcsub($available, $remainingToDebit, 2);
            }
            $wallet->setAvailableBalance($newAvailable);
            $balanceAfter = $newAvailable;
        }

        $wallet->touch();

        $tx = new WalletTransaction();
        $tx->setWallet($wallet);
        $tx->setType(WalletTransaction::TYPE_DEBIT);
        $tx->setSource(WalletTransaction::SOURCE_REFUND);
        $tx->setAmount($netAmount);
        $this->snapshotTransaction($tx, $wallet);
        $tx->setReservation($reservation);
        $tx->setPricingSnapshot($reservation->getCurrentPriceSnapshot());
        $tx->setReservationIdempotencyScope($reservation);
        $tx->setDescription(sprintf('Remboursement réservation #%d (%s)', $reservation->getId(), $reason ?? 'Annulation'));

        $this->em->persist($wallet);
        $this->em->persist($tx);

        return $tx;
    }

    /**
     * Applique la différence de prix d'un report au wallet agence.
     * Positive = supplément payé par le client -> solde bloqué.
     * Negative = différence à rembourser -> débit du solde bloqué.
     * Aucun frais plateforme supplémentaire n'est créé : les 500 FCFA ont déjà
     * été encaissés sur la réservation initiale.
     */
    public function applyRescheduleAdjustment(
        Reservation $reservation,
        int $ticketAmountDelta,
        ReservationPriceSnapshot $snapshot,
    ): ?WalletTransaction {
        if ($snapshot->getReservation() !== $reservation) {
            throw new \InvalidArgumentException('Le snapshot de report appartient à une autre réservation.');
        }
        if ($ticketAmountDelta === 0) {
            return null;
        }

        $agency = $reservation->getTrip()?->getAgency();
        if (!$agency) {
            throw new \RuntimeException('Agence introuvable pour le report.');
        }

        $wallet = $this->getOrCreateWallet($agency);
        $wallet = $this->em->getRepository(Wallet::class)->find($wallet->getId(), LockMode::PESSIMISTIC_WRITE) ?? $wallet;
        $absoluteDelta = $ticketAmountDelta > 0 ? $ticketAmountDelta : -$ticketAmountDelta;
        $ledgerAmount = $this->money((string) $absoluteDelta);

        if ($ticketAmountDelta > 0) {
            $wallet->setBlockedBalance(bcadd($wallet->getBlockedBalance(), $ledgerAmount, 2));
            $type = WalletTransaction::TYPE_CREDIT;
        } else {
            if (bccomp($wallet->getBlockedBalance(), $ledgerAmount, 2) < 0) {
                throw new \RuntimeException('Solde bloqué insuffisant pour le remboursement de la différence de report.');
            }
            $wallet->setBlockedBalance(bcsub($wallet->getBlockedBalance(), $ledgerAmount, 2));
            $type = WalletTransaction::TYPE_DEBIT;
        }

        $wallet->touch();
        $tx = new WalletTransaction();
        $tx->setWallet($wallet)
            ->setType($type)
            ->setSource(WalletTransaction::SOURCE_RESCHEDULE_ADJUSTMENT)
            ->setAmount($ledgerAmount)
            ->setReservation($reservation)
            ->setPricingSnapshot($snapshot)
            ->setDescription(sprintf(
                'Ajustement billet report réservation #%d (%s)',
                $reservation->getId(),
                $ticketAmountDelta > 0 ? 'supplément' : 'remboursement différence',
            ));
        $tx->setSnapshotIdempotencyScope($snapshot);
        $this->snapshotTransaction($tx, $wallet);
        $this->em->persist($wallet);
        $this->em->persist($tx);

        return $tx;
    }

    /**
     * Réserve le montant d'un retrait : passe le montant du Solde Disponible au Solde Réservé.
     */
    /**
     * Finalise un billet non présenté après le départ du voyage.
     *
     * Le montant net agence, auparavant bloqué, est définitivement retiré du
     * wallet agence et crédité au wallet plateforme. Les frais de plateforme
     * déjà encaissés ne sont jamais recrédités une seconde fois.
     */
    public function processTicketNoShow(Ticket $ticket): ?WalletTransaction
    {
        $reservation = $ticket->getReservation();
        $trip = $reservation?->getTrip();
        $agency = $trip?->getAgency();
        if (!$reservation || !$trip || !$agency) {
            return null;
        }

        $reservation->assertPricingSnapshotInvariant();
        $existing = $this->em->getRepository(WalletTransaction::class)->findOneBy([
            'ticket' => $ticket,
            'source' => WalletTransaction::SOURCE_TICKET_NO_SHOW,
        ]);
        if ($existing) {
            return $existing;
        }

        $creditTx = $this->em->getRepository(WalletTransaction::class)->findOneBy([
            'reservation' => $reservation,
            'type' => WalletTransaction::TYPE_CREDIT,
            'source' => WalletTransaction::SOURCE_RESERVATION_PAYMENT,
        ]);
        if (!$creditTx) {
            return null;
        }

        $ticketAmount = $ticket->getTicketAmount();
        if ($ticketAmount === null) {
            throw new \RuntimeException('Le snapshot du montant billet est absent.');
        }
        $ticketNetAmount = $this->money((string) $ticketAmount);

        $wallet = $this->getOrCreateWallet($agency);
        $wallet = $this->em->getRepository(Wallet::class)->find($wallet->getId(), LockMode::PESSIMISTIC_WRITE) ?? $wallet;
        if (bccomp($wallet->getBlockedBalance(), $ticketNetAmount, 2) < 0) {
            throw new \RuntimeException(sprintf(
                'Incohérence financière : solde bloqué insuffisant pour le no-show du billet #%d.',
                $ticket->getId()
            ));
        }

        $wallet->setBlockedBalance(bcsub($wallet->getBlockedBalance(), $ticketNetAmount, 2));
        $wallet->touch();

        $agencyTx = new WalletTransaction();
        $agencyTx->setWallet($wallet);
        $agencyTx->setType(WalletTransaction::TYPE_DEBIT);
        $agencyTx->setSource(WalletTransaction::SOURCE_TICKET_NO_SHOW);
        $agencyTx->setAmount($ticketNetAmount);
        $this->snapshotTransaction($agencyTx, $wallet);
        $agencyTx->setReservation($reservation);
        $agencyTx->setPricingSnapshot($reservation->getCurrentPriceSnapshot());
        $agencyTx->setTicketIdempotencyScope($ticket);
        $agencyTx->setDescription(sprintf('No-show billet #%d', $ticket->getId()));
        $this->em->persist($agencyTx);
        $this->em->persist($wallet);

        $platformWallet = $this->getOrCreatePlatformWallet();
        $platformWallet = $this->em->getRepository(Wallet::class)->find($platformWallet->getId(), LockMode::PESSIMISTIC_WRITE) ?? $platformWallet;
        $platformAvailable = bcadd($platformWallet->getAvailableBalance(), $ticketNetAmount, 2);
        $platformWallet->setAvailableBalance($platformAvailable);
        $platformWallet->touch();

        $platformTx = new WalletTransaction();
        $platformTx->setWallet($platformWallet);
        $platformTx->setType(WalletTransaction::TYPE_CREDIT);
        $platformTx->setSource(WalletTransaction::SOURCE_NO_SHOW_REVENUE);
        $platformTx->setAmount($ticketNetAmount);
        $this->snapshotTransaction($platformTx, $platformWallet);
        $platformTx->setReservation($reservation);
        $platformTx->setPricingSnapshot($reservation->getCurrentPriceSnapshot());
        $platformTx->setTicket($ticket);
        $platformTx->setTicketIdempotencyScope($ticket);
        $platformTx->setDescription(sprintf('Revenu no-show billet #%d', $ticket->getId()));
        $this->em->persist($platformTx);
        $this->em->persist($platformWallet);

        return $agencyTx;
    }

    public function reserveForWithdrawal(WithdrawalRequest $withdrawal): WalletTransaction
    {
        $existing = $this->em->getRepository(WalletTransaction::class)->findOneBy([
            'source' => WalletTransaction::SOURCE_WITHDRAWAL_HOLD,
            'withdrawalRequest' => $withdrawal,
        ]);
        if ($existing) {
            return $existing;
        }
        $agency = $withdrawal->getAgency();
        if (!$agency) {
            throw new \RuntimeException('Agence introuvable pour la demande de retrait.');
        }
        $wallet = $this->getOrCreateWallet($agency);
        $wallet = $this->em->getRepository(Wallet::class)->find($wallet->getId(), LockMode::PESSIMISTIC_WRITE) ?? $wallet;
        $amount = $this->money($withdrawal->getAmount());
        $available = $wallet->getAvailableBalance();

        if (bccomp($amount, $available, 2) === 1) {
            throw new \RuntimeException('Solde disponible insuffisant pour cette demande de retrait.');
        }

        $newAvailable = bcsub($available, $amount, 2);
        $newReserved = bcadd($wallet->getReservedBalance(), $amount, 2);

        $wallet->setAvailableBalance($newAvailable);
        $wallet->setReservedBalance($newReserved);
        $wallet->touch();

        $tx = new WalletTransaction();
        $tx->setWallet($wallet);
        $tx->setType(WalletTransaction::TYPE_DEBIT);
        $tx->setSource(WalletTransaction::SOURCE_WITHDRAWAL_HOLD);
        $tx->setAmount($amount);
        $this->snapshotTransaction($tx, $wallet);
        $tx->setWithdrawalRequest($withdrawal);
        $tx->setWithdrawalIdempotencyScope($withdrawal);
        $tx->setDescription('Fonds réservés pour une demande de retrait');

        $this->em->persist($wallet);
        $this->em->persist($tx);

        return $tx;
    }

    /**
     * Retrait APPROUVÉ par l'admin : déduit le montant du Solde Réservé et incrémente totalWithdrawn.
     */
    public function completeWithdrawal(WithdrawalRequest $withdrawal): WalletTransaction
    {
        $existing = $this->em->getRepository(WalletTransaction::class)->findOneBy([
            'source' => WalletTransaction::SOURCE_WITHDRAWAL_COMPLETED,
            'withdrawalRequest' => $withdrawal,
        ]);
        if ($existing) {
            return $existing;
        }
        $agency = $withdrawal->getAgency();
        if (!$agency) {
            throw new \RuntimeException('Agence introuvable pour la demande de retrait.');
        }
        $wallet = $this->getOrCreateWallet($agency);
        $wallet = $this->em->getRepository(Wallet::class)->find($wallet->getId(), LockMode::PESSIMISTIC_WRITE) ?? $wallet;
        $amount = $this->money($withdrawal->getAmount());

        $reserved = $wallet->getReservedBalance();
        $newReserved = bcsub($reserved, $amount, 2);
        if (bccomp($newReserved, '0.00', 2) === -1) {
            $newReserved = '0.00';
        }

        $newTotalWithdrawn = bcadd($wallet->getTotalWithdrawn(), $amount, 2);

        $wallet->setReservedBalance($newReserved);
        $wallet->setTotalWithdrawn($newTotalWithdrawn);
        $wallet->touch();

        $tx = new WalletTransaction();
        $tx->setWallet($wallet);
        $tx->setType(WalletTransaction::TYPE_DEBIT);
        $tx->setSource(WalletTransaction::SOURCE_WITHDRAWAL_COMPLETED);
        $tx->setAmount($amount);
        $this->snapshotTransaction($tx, $wallet);
        $tx->setWithdrawalRequest($withdrawal);
        $tx->setWithdrawalIdempotencyScope($withdrawal);
        $tx->setDescription('Retrait approuvé et versé à l\'agence');

        $this->em->persist($wallet);
        $this->em->persist($tx);

        return $tx;
    }

    /**
     * Retrait REJETÉ par l'admin : remet les fonds du Solde Réservé dans le Solde Disponible.
     */
    public function releaseWithdrawal(WithdrawalRequest $withdrawal): WalletTransaction
    {
        $existing = $this->em->getRepository(WalletTransaction::class)->findOneBy([
            'source' => WalletTransaction::SOURCE_WITHDRAWAL_RELEASED,
            'withdrawalRequest' => $withdrawal,
        ]);
        if ($existing) {
            return $existing;
        }
        $agency = $withdrawal->getAgency();
        if (!$agency) {
            throw new \RuntimeException('Agence introuvable pour la demande de retrait.');
        }
        $wallet = $this->getOrCreateWallet($agency);
        $wallet = $this->em->getRepository(Wallet::class)->find($wallet->getId(), LockMode::PESSIMISTIC_WRITE) ?? $wallet;
        $amount = $this->money($withdrawal->getAmount());

        $reserved = $wallet->getReservedBalance();
        $newReserved = bcsub($reserved, $amount, 2);
        if (bccomp($newReserved, '0.00', 2) === -1) {
            $newReserved = '0.00';
        }

        $newAvailable = bcadd($wallet->getAvailableBalance(), $amount, 2);

        $wallet->setReservedBalance($newReserved);
        $wallet->setAvailableBalance($newAvailable);
        $wallet->touch();

        $tx = new WalletTransaction();
        $tx->setWallet($wallet);
        $tx->setType(WalletTransaction::TYPE_CREDIT);
        $tx->setSource(WalletTransaction::SOURCE_WITHDRAWAL_RELEASED);
        $tx->setAmount($amount);
        $this->snapshotTransaction($tx, $wallet);
        $tx->setWithdrawalRequest($withdrawal);
        $tx->setWithdrawalIdempotencyScope($withdrawal);
        $tx->setDescription('Demande de retrait rejetée — fonds libérés');

        $this->em->persist($wallet);
        $this->em->persist($tx);

        return $tx;
    }


    /**
     * Vérifie qu'un retrait peut être payé sans mettre en péril les
     * remboursements déjà en attente pour l'agence.
     *
     * Le retrait est déjà réservé dans reservedBalance : on ne retire donc
     * pas ce montant une seconde fois du disponible. La réserve de sécurité
     * porte sur le disponible restant après le retrait.
     */
    public function checkWithdrawalSolvency(WithdrawalRequest $withdrawal): array
    {
        $agency = $withdrawal->getAgency();
        if (!$agency) {
            throw new \RuntimeException('Agence introuvable.');
        }

        $wallet = $this->getOrCreateWallet($agency);
        $wallet = $this->em->getRepository(Wallet::class)->find($wallet->getId(), LockMode::PESSIMISTIC_WRITE) ?? $wallet;
        $amount = $this->money($withdrawal->getAmount());

        $pendingRefunds = '0.00';
        if ($this->refundRequestRepository) {
            $pendingRefunds = $this->money($this->refundRequestRepository->getPendingRefundsAmountForAgency($agency));
        }

        $available = $wallet->getAvailableBalance();
        $effective = bcsub($available, $pendingRefunds, 2);
        $solvent = bccomp($effective, $amount, 2) >= 0;

        return [
            'solvent' => $solvent,
            'availableBalance' => $available,
            'pendingRefunds' => $pendingRefunds,
            'withdrawalAmount' => $amount,
            'remainingBalance' => bcsub($effective, $amount, 2),
            'totalPendingRefunds' => $pendingRefunds,
            'message' => $solvent
                ? 'La réserve financière de l’agence reste suffisante.'
                : 'Retrait refusé : les fonds disponibles ne couvrent pas suffisamment les remboursements en attente.',
        ];
    }

    /**
     * Calcule le solde bloqué pour une agence.
     */
    public function calculateBlockedBalance(Wallet $wallet): float
    {
        return (float) $wallet->getBlockedBalance();
    }

    /**
     * Crédit manuel par administrateur.
     */
    public function creditWalletManually(Wallet $wallet, float $amount, User $admin, string $reason): WalletTransaction
    {
        $formattedAmount = number_format($amount, 2, '.', '');
        if (bccomp($formattedAmount, '0.00', 2) <= 0) {
            throw new \InvalidArgumentException('Le montant du crédit doit être positif.');
        }

        $oldBalance = $wallet->getAvailableBalance();
        $newBalance = bcadd($oldBalance, $formattedAmount, 2);
        
        $wallet->setAvailableBalance($newBalance);
        $wallet->touch();

        $tx = new WalletTransaction();
        $tx->setWallet($wallet);
        $tx->setType(WalletTransaction::TYPE_CREDIT);
        $tx->setSource(WalletTransaction::SOURCE_ADMIN_CREDIT);
        $tx->setAmount($formattedAmount);
        $this->snapshotTransaction($tx, $wallet);
        $tx->setAdmin($admin);
        $tx->setAdminReason($reason);
        $tx->setDescription(sprintf('Crédit manuel par admin: %s (ID: %d)', $reason, $admin->getId()));

        $this->em->persist($wallet);
        $this->em->persist($tx);

        return $tx;
    }

    /**
     * Débit manuel par administrateur.
     */
    public function debitWalletManually(Wallet $wallet, float $amount, User $admin, string $reason): WalletTransaction
    {
        $formattedAmount = number_format($amount, 2, '.', '');
        if (bccomp($formattedAmount, '0.00', 2) <= 0) {
            throw new \InvalidArgumentException('Le montant du débit doit être positif.');
        }

        $availableBalance = $wallet->getAvailableBalance();
        if (bccomp($formattedAmount, $availableBalance, 2) === 1) {
            throw new \RuntimeException(sprintf('Fonds insuffisants. Disponible: %s, Tentative: %s', $availableBalance, $formattedAmount));
        }

        $newBalance = bcsub($availableBalance, $formattedAmount, 2);
        $wallet->setAvailableBalance($newBalance);
        $wallet->touch();

        $tx = new WalletTransaction();
        $tx->setWallet($wallet);
        $tx->setType(WalletTransaction::TYPE_DEBIT);
        $tx->setSource(WalletTransaction::SOURCE_ADMIN_DEBIT);
        $tx->setAmount($formattedAmount);
        $this->snapshotTransaction($tx, $wallet);
        $tx->setAdmin($admin);
        $tx->setAdminReason($reason);
        $tx->setDescription(sprintf('Débit manuel par admin: %s (ID: %d)', $reason, $admin->getId()));

        $this->em->persist($wallet);
        $this->em->persist($tx);

        return $tx;
    }

    /**
     * Gel du portefeuille.
     */
    public function freezeWallet(Wallet $wallet, User $admin, ?string $reason = null): void
    {
        $wallet->freeze($admin);
        
        $tx = new WalletTransaction();
        $tx->setWallet($wallet);
        $tx->setType(WalletTransaction::TYPE_DEBIT);
        $tx->setSource(WalletTransaction::SOURCE_WALLET_FREEZE);
        $tx->setAmount('0.00');
        $this->snapshotTransaction($tx, $wallet);
        $tx->setAdmin($admin);
        $tx->setAdminReason($reason ?? 'Portefeuille gelé par administrateur');
        $tx->setDescription(sprintf('Portefeuille gelé par admin ID: %d', $admin->getId()));

        $this->em->persist($wallet);
        $this->em->persist($tx);
    }

    /**
     * Dégel du portefeuille.
     */
    public function unfreezeWallet(Wallet $wallet, User $admin, ?string $reason = null): void
    {
        $wallet->unfreeze();
        
        $tx = new WalletTransaction();
        $tx->setWallet($wallet);
        $tx->setType(WalletTransaction::TYPE_CREDIT);
        $tx->setSource(WalletTransaction::SOURCE_WALLET_UNFREEZE);
        $tx->setAmount('0.00');
        $this->snapshotTransaction($tx, $wallet);
        $tx->setAdmin($admin);
        $tx->setAdminReason($reason ?? 'Portefeuille dégelé par administrateur');
        $tx->setDescription(sprintf('Portefeuille dégelé par admin ID: %d', $admin->getId()));

        $this->em->persist($wallet);
        $this->em->persist($tx);
    }


    /**
     * Synthèse complète des soldes du portefeuille.
     */
    public function getWalletBalanceSummary(Wallet $wallet): array
    {
        $available = (float) $wallet->getAvailableBalance();
        $reserved = (float) $wallet->getReservedBalance();
        $blocked = (float) $wallet->getBlockedBalance();
        $total = (float) $wallet->getTotalBalance();

        return [
            'available' => $available,
            'reserved' => $reserved,
            'blocked' => $blocked,
            'total' => $total,
            'availableForWithdrawal' => $available, // <-- ADDED KEY
            'totalEarned' => (float) $wallet->getTotalEarned(),
            'totalWithdrawn' => (float) $wallet->getTotalWithdrawn(),
        ];
    }

    public function setRefundRequestRepository(RefundRequestRepository $refundRequestRepository): self
    {
        $this->refundRequestRepository = $refundRequestRepository;

        return $this;
    }
}