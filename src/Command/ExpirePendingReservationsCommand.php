<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\JobRun;
use App\Entity\Notification;
use App\Entity\PaymentLog;
use App\Entity\Reservation;
use App\Entity\Ticket;
use App\Service\JobReportRecorder;
use App\Service\MobileMoney\MobileMoneyGatewayFactory;
use App\Service\MobileMoney\PawaPayGatewayFactory;
use App\Service\MobileMoney\MobileMoneyStatus;
use App\Service\NotificationBroadcastService;
use App\Service\PaymentSettlementService;
use App\Service\PawaPaySettlementService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'transito:bookings:expire-pending',
    description: 'Expire les réservations impayées après une dernière vérification auprès du fournisseur.'
)]
final class ExpirePendingReservationsCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NotificationBroadcastService $broadcaster,
        private readonly JobReportRecorder $recorder,
        private readonly MobileMoneyGatewayFactory $gatewayFactory,
        private readonly PawaPayGatewayFactory $pawaPayGatewayFactory,
        private readonly PawaPaySettlementService $pawaPaySettlement,
        private readonly PaymentSettlementService $paymentSettlement,
        private readonly LoggerInterface $logger,
        private readonly int $maxExpirationChecks,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'max-checks',
            null,
            InputOption::VALUE_REQUIRED,
            'Nombre maximum de vérifications fournisseur en erreur/PENDING avant expiration marquée inconnue.',
            (string) $this->maxExpirationChecks,
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $now = new \DateTime();
        $maxChecks = min(10, max(1, (int) $input->getOption('max-checks')));
        $reservations = $this->em->getRepository(Reservation::class)->createQueryBuilder('r')
            ->andWhere('r.paymentStatus IN (:statuses)')
            ->andWhere('r.paymentExpiresAt IS NOT NULL')
            ->andWhere('r.paymentExpiresAt <= :now')
            ->setParameter('statuses', ['en_attente', 'echoue'])
            ->setParameter('now', $now)
            ->orderBy('r.paymentExpiresAt', 'ASC')
            ->getQuery()
            ->getResult();

        $expired = 0;
        $deferred = 0;
        $issues = [];

        foreach ($reservations as $candidate) {
            /** @var Reservation $candidate */
            try {
                $paymentLog = $this->em->getRepository(PaymentLog::class)->findOneBy(
                    ['reservation' => $candidate],
                    ['createdAt' => 'DESC'],
                );

                if ($paymentLog?->getReservationExpiredAt() !== null) {
                    continue;
                }

                if ($paymentLog?->getStatus() === 'PENDING') {
                    try {
                        $status = $paymentLog->getPaymentGateway() === 'pawapay'
                            ? $this->pawaPayGatewayFactory->get((string) $paymentLog->getOperator())
                                ->getCollectionStatus($paymentLog->getReference())
                            : $this->gatewayFactory
                                ->get((string) $paymentLog->getOperator())
                                ->getCollectionStatus($paymentLog->getReference());
                    } catch (\Throwable $e) {
                        $attempts = $this->recordCheckAttempt($paymentLog, 'error', $e->getMessage());
                        $issues[] = [
                            'code' => 'EXPIRATION_STATUS_CHECK_FAILED',
                            'reservationId' => $candidate->getId(),
                            'attempt' => $attempts,
                            'message' => $e->getMessage(),
                        ];
                        $this->logger->error('Dernière vérification Mobile Money en échec avant expiration.', [
                            'reservationId' => $candidate->getId(),
                            'paymentLogId' => $paymentLog->getId(),
                            'attempt' => $attempts,
                            'exception' => $e,
                        ]);
                        if ($attempts < $maxChecks) {
                            ++$deferred;
                            continue;
                        }
                        $unknown = true;
                    }

                    if (isset($status)) {
                        if ($status->status === MobileMoneyStatus::NEEDS_ATTENTION) {
                            $this->pawaPaySettlement->markPaymentLogNeedsAttention(
                                $paymentLog,
                                'Statut inconnu pendant le contrôle final avant expiration.',
                            );
                            $unknown = true;
                        } elseif ($status->status === MobileMoneyStatus::SUCCESS || $status->status === MobileMoneyStatus::FAILED) {
                            $paidAt = $this->reportedPaidAt($status) ?? new \DateTimeImmutable();
                            $rawResponse = json_encode([
                                'source' => 'final_expiration_check',
                                'observedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                                'providerResponse' => $status->rawResponse,
                            ], JSON_THROW_ON_ERROR);
                            try {
                                $settlement = $this->paymentSettlement->process(
                                    $paymentLog,
                                    $status->status,
                                    $status->providerReference,
                                    (string) $paymentLog->getAmount(),
                                    $paidAt,
                                    $rawResponse,
                                    true,
                                );
                            } catch (\RuntimeException $e) {
                                $attempts = $this->recordCheckAttempt($paymentLog, 'settlement_error', $e->getMessage());
                                $issues[] = [
                                    'code' => 'EXPIRATION_SETTLEMENT_FAILED',
                                    'reservationId' => $candidate->getId(),
                                    'attempt' => $attempts,
                                    'message' => $e->getMessage(),
                                ];
                                if ($attempts < $maxChecks) {
                                    ++$deferred;
                                    continue;
                                }
                                $unknown = true;
                                $settlement = null;
                            }

                            if (in_array($settlement['status'] ?? null, ['SUCCESS', 'DUPLICATE'], true)) {
                                continue;
                            }
                            if ($settlement !== null) {
                                $unknown = false;
                            }
                        } else {
                            $attempts = $this->recordCheckAttempt($paymentLog, 'pending', $status->reason);
                            if ($attempts < $maxChecks) {
                                ++$deferred;
                                continue;
                            }
                            $unknown = true;
                            $issues[] = [
                                'code' => 'EXPIRATION_STATUS_STILL_PENDING',
                                'reservationId' => $candidate->getId(),
                                'attempt' => $attempts,
                            ];
                        }
                    }
                } elseif (in_array($paymentLog?->getStatus(), ['FAILED', 'REFUND_PENDING', 'REFUND_REJECTED'], true)) {
                    $unknown = false;
                } elseif (in_array($paymentLog?->getStatus(), ['SUCCESS', 'DUPLICATE'], true)) {
                    $issues[] = [
                        'code' => 'RESERVATION_PAYMENT_STATE_INCONSISTENT',
                        'reservationId' => $candidate->getId(),
                        'paymentLogId' => $paymentLog->getId(),
                    ];
                    continue;
                } else {
                    $unknown = true;
                    $issues[] = [
                        'code' => 'EXPIRATION_PAYMENT_LOG_MISSING',
                        'reservationId' => $candidate->getId(),
                    ];
                }

                if ($this->expireReservation($candidate, $paymentLog, $unknown ?? true)) {
                    ++$expired;
                }
            } catch (\Throwable $e) {
                $issues[] = [
                    'code' => 'EXPIRE_RESERVATION_FAILED',
                    'reservationId' => $candidate->getId(),
                    'message' => $e->getMessage(),
                ];
                $this->logger->error('Expiration de réservation impossible.', [
                    'reservationId' => $candidate->getId(),
                    'exception' => $e,
                ]);
                $output->writeln(sprintf('<error>Réservation #%d : %s</error>', $candidate->getId(), $e->getMessage()));
            } finally {
                unset($status, $unknown);
            }
        }

        $output->writeln(sprintf('<info>%d réservation(s) expirée(s), %d reportée(s).</info>', $expired, $deferred));
        $this->recorder->finish(
            empty($issues) ? JobRun::STATUS_OK : JobRun::STATUS_WARNING,
            summary: [
                'candidateCount' => count($reservations),
                'expiredCount' => $expired,
                'deferredCount' => $deferred,
                'errorCount' => count($issues),
            ],
            issues: $issues,
        );

        return Command::SUCCESS;
    }

    private function recordCheckAttempt(PaymentLog $paymentLog, string $result, ?string $detail): int
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $lockedLog = $this->em->getRepository(PaymentLog::class)->find(
                $paymentLog->getId(),
                LockMode::PESSIMISTIC_WRITE,
            );
            if (!$lockedLog) {
                throw new \RuntimeException('Journal de paiement introuvable pendant le contrôle final.');
            }

            $attempts = $lockedLog->incrementExpirationCheckAttempts()->getExpirationCheckAttempts();
            $raw = json_decode($lockedLog->getRawResponse() ?? '{}', true);
            if (!is_array($raw)) {
                $raw = [];
            }
            $raw['expiration_check'] = [
                'result' => $result,
                'detail' => $detail,
                'attempt' => $attempts,
                'checked_at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            ];
            $lockedLog->setProcessedAt(new \DateTime())->setRawResponse(json_encode($raw, JSON_THROW_ON_ERROR));
            $this->em->flush();
            $connection->commit();

            return $attempts;
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $e;
        }
    }

    private function expireReservation(Reservation $candidate, ?PaymentLog $paymentLog, bool $statusUnknown): bool
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        $notification = null;
        try {
            /** @var Reservation|null $reservation */
            $reservation = $this->em->getRepository(Reservation::class)->find(
                $candidate->getId(),
                LockMode::PESSIMISTIC_WRITE,
            );
            if (!$reservation || !in_array($reservation->getPaymentStatus(), ['en_attente', 'echoue'], true)
                || !$reservation->getPaymentExpiresAt()
                || $reservation->getPaymentExpiresAt() > new \DateTime()) {
                $connection->rollBack();
                return false;
            }

            $logId = $paymentLog?->getId();
            $lockedLog = $logId
                ? $this->em->getRepository(PaymentLog::class)->find($logId, LockMode::PESSIMISTIC_WRITE)
                : null;
            if ($lockedLog?->getReservationExpiredAt() !== null) {
                $connection->rollBack();
                return false;
            }

            $trip = $reservation->getTrip();
            if ($trip) {
                $trip = $this->em->getRepository(\App\Entity\Trip::class)->find($trip->getId(), LockMode::PESSIMISTIC_WRITE);
            }

            $tickets = $this->em->getRepository(Ticket::class)->findBy(['reservation' => $reservation]);
            $freed = 0;
            foreach ($tickets as $ticket) {
                if ($ticket->getStatus() === 'en_attente') {
                    $ticket->setStatus('annule')->setQrCodeToken(null);
                    ++$freed;
                    $this->em->persist($ticket);
                }
            }
            if ($trip && $freed > 0) {
                $trip->setSeatsReserved(max(0, $trip->getSeatsReserved() - $freed));
                $this->em->persist($trip);
            }

            if ($reservation->getPaymentStatus() === 'en_attente') {
                $reservation->setPaymentStatus('echoue');
            }
            $reservation->setPaymentExpiresAt(null)->setPaymentStatusUnknown($statusUnknown);
            $this->em->persist($reservation);

            if ($lockedLog) {
                if ($lockedLog->getStatus() === 'PENDING') {
                    $lockedLog->setStatus('FAILED');
                }
                $lockedLog
                    ->setReservationExpiredAt(new \DateTime())
                    ->setExpirationStatusUnknown($statusUnknown)
                    ->setProcessedAt(new \DateTime());
                $raw = json_decode($lockedLog->getRawResponse() ?? '{}', true);
                if (!is_array($raw)) {
                    $raw = [];
                }
                $raw['reservation_expiration'] = [
                    'status_unknown' => $statusUnknown,
                    'expired_at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                    'check_attempts' => $lockedLog->getExpirationCheckAttempts(),
                ];
                $lockedLog->setRawResponse(json_encode($raw, JSON_THROW_ON_ERROR));
                $this->em->persist($lockedLog);
            }

            if ($reservation->getUser()) {
                $notification = new Notification();
                $notification->setRecipientType('user')
                    ->setRecipientId($reservation->getUser()->getId())
                    ->setTitle('Réservation expirée')
                    ->setContent(sprintf(
                        'Votre réservation #%d a expiré car le paiement n’a pas été confirmé dans le délai imparti. Les places ont été libérées.',
                        $reservation->getId(),
                    ))
                    ->setCategory('PAYMENT');
                $this->em->persist($notification);
            }

            $this->em->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $e;
        }

        if ($notification) {
            $this->broadcaster->broadcast($notification);
        }

        return true;
    }

    private function reportedPaidAt(MobileMoneyStatus $status): ?\DateTimeImmutable
    {
        $payload = json_decode($status->rawResponse ?? '{}', true);
        if (!is_array($payload)) {
            return null;
        }
        foreach (['paidAt', 'paid_at', 'transactionDate', 'transaction_date', 'financialTransactionDate'] as $key) {
            if (isset($payload[$key]) && is_string($payload[$key])) {
                try {
                    return new \DateTimeImmutable($payload[$key]);
                } catch (\Throwable) {
                    return null;
                }
            }
        }

        return null;
    }
}
