<?php

namespace App\Command;

use App\Entity\JobRun;
use App\Entity\PaymentLog;
use App\Service\JobReportRecorder;
use App\Service\MobileMoney\MobileMoneyException;
use App\Service\MobileMoney\MobileMoneyGatewayFactory;
use App\Service\MobileMoney\MobileMoneyStatus;
use App\Service\PaymentSettlementService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'transito:momo:poll-payments',
    description: 'Interroge MTN/Airtel pour les paiements en attente et les paiements récemment expirés.'
)]
final class PollMobileMoneyPaymentsCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MobileMoneyGatewayFactory $gatewayFactory,
        private readonly PaymentSettlementService $paymentSettlement,
        private readonly JobReportRecorder $recorder,
        private readonly int $expiredPollWindowMinutes,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('watch', null, InputOption::VALUE_NONE, 'Boucle en continu (Ctrl+C pour arrêter)')
            ->addOption('interval', null, InputOption::VALUE_REQUIRED, 'Secondes entre deux passes en mode --watch', '5')
            ->addOption('max-age', null, InputOption::VALUE_REQUIRED, 'Âge maximum en minutes des paiements encore PENDING', '120')
            ->addOption(
                'expired-window',
                null,
                InputOption::VALUE_REQUIRED,
                'Fenêtre de polling en minutes après expiration.',
                (string) $this->expiredPollWindowMinutes,
            )
            ->addOption('retry-interval', null, InputOption::VALUE_REQUIRED, 'Délai minimum entre deux vérifications du même journal', '60');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $watch = (bool) $input->getOption('watch');
        $interval = max(1, (int) $input->getOption('interval'));
        $totals = ['checked' => 0, 'settled' => 0, 'stillPending' => 0];
        $issues = [];

        do {
            $pass = $this->pollOnce(
                $output,
                max(1, (int) $input->getOption('max-age')),
                min(43200, max(1, (int) $input->getOption('expired-window'))),
                max(1, (int) $input->getOption('retry-interval')),
            );
            foreach ($totals as $key => $count) {
                $totals[$key] += $pass[$key];
            }
            $issues = array_merge($issues, $pass['issues']);

            if ($watch) {
                sleep($interval);
            }
        } while ($watch);

        $this->recorder->finish(
            empty($issues) ? JobRun::STATUS_OK : JobRun::STATUS_WARNING,
            summary: $totals + ['gatewayErrors' => count($issues)],
            issues: $issues,
        );

        return Command::SUCCESS;
    }

    /**
     * @return array{checked: int, settled: int, stillPending: int, issues: array<int, array<string, mixed>>}
     */
    private function pollOnce(OutputInterface $output, int $maxAgeMinutes, int $expiredWindowMinutes, int $retryIntervalSeconds): array
    {
        $now = new \DateTimeImmutable();
        $pendingThreshold = $now->modify(sprintf('-%d minutes', $maxAgeMinutes));
        $expiredThreshold = $now->modify(sprintf('-%d minutes', $expiredWindowMinutes));
        $retryThreshold = $now->modify(sprintf('-%d seconds', $retryIntervalSeconds));

        $logs = $this->em->getRepository(PaymentLog::class)->createQueryBuilder('p')
            ->leftJoin('p.reservation', 'r')
            ->where('p.paymentGateway = :gateway')
            ->andWhere('((p.status = :pending AND p.createdAt >= :pendingThreshold) OR ((p.reservationExpiredAt >= :expiredThreshold OR (p.createdAt >= :expiredThreshold AND r.paymentStatus IN (:cancelledStatuses))) AND p.status IN (:expiredStatuses)))')
            ->andWhere('(p.processedAt IS NULL OR p.processedAt <= :retryThreshold)')
            ->setParameter('gateway', 'legacy')
            ->setParameter('pending', 'PENDING')
            ->setParameter('pendingThreshold', $pendingThreshold)
            ->setParameter('expiredThreshold', $expiredThreshold)
            ->setParameter('expiredStatuses', ['PENDING', 'FAILED'])
            ->setParameter('cancelledStatuses', ['echoue', 'annule', 'rembourse'])
            ->setParameter('retryThreshold', $retryThreshold)
            ->orderBy('p.createdAt', 'ASC')
            ->getQuery()
            ->getResult();

        $result = ['checked' => 0, 'settled' => 0, 'stillPending' => 0, 'issues' => []];
        foreach ($logs as $log) {
            /** @var PaymentLog $log */
            ++$result['checked'];
            try {
                $status = $this->gatewayFactory
                    ->get((string) $log->getOperator())
                    ->getCollectionStatus($log->getReference());
            } catch (MobileMoneyException $e) {
                $this->recordObservation($log, 'error', $e->getMessage());
                $result['issues'][] = [
                    'code' => 'MOMO_STATUS_CHECK_FAILED',
                    'paymentLogId' => $log->getId(),
                    'message' => $e->getMessage(),
                ];
                $output->writeln(sprintf('<error>Échec de vérification du journal #%d.</error>', $log->getId()));
                continue;
            }

            if ($status->status === MobileMoneyStatus::PENDING) {
                $this->recordObservation($log, 'pending', $status->reason);
                ++$result['stillPending'];
                $output->writeln(sprintf('[%s] toujours en attente côté opérateur.', $log->getReference()));
                continue;
            }

            try {
                $observedAt = new \DateTimeImmutable();
                $paidAt = $this->reportedPaidAt($status) ?? $observedAt;
                $rawResponse = json_encode([
                    'source' => 'provider_polling',
                    'observedAt' => $observedAt->format(\DateTimeInterface::ATOM),
                    'providerResponse' => $status->rawResponse,
                ], JSON_THROW_ON_ERROR);

                $settlement = $this->paymentSettlement->process(
                    $log,
                    $status->status,
                    $status->providerReference,
                    (string) $log->getAmount(),
                    $paidAt,
                    $rawResponse,
                );
                ++$result['settled'];
                $output->writeln(sprintf('[%s] résultat fournisseur enregistré (%s).', $log->getReference(), $settlement['status']));
            } catch (\RuntimeException $e) {
                $this->recordObservation($log, 'settlement_error', $e->getMessage());
                $result['issues'][] = [
                    'code' => 'MOMO_SETTLEMENT_FAILED',
                    'paymentLogId' => $log->getId(),
                    'message' => $e->getMessage(),
                ];
                $output->writeln(sprintf('<error>Résultat du journal #%d non enregistré.</error>', $log->getId()));
            }
        }

        if ($result['checked'] === 0) {
            $output->writeln('<comment>Aucun paiement à vérifier.</comment>');
        }

        return $result;
    }

    private function recordObservation(PaymentLog $paymentLog, string $result, ?string $detail): void
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $log = $this->em->getRepository(PaymentLog::class)->find(
                $paymentLog->getId(),
                LockMode::PESSIMISTIC_WRITE,
            );
            if (!$log) {
                throw new \RuntimeException('Journal de paiement introuvable pendant le polling.');
            }

            $raw = json_decode($log->getRawResponse() ?? '{}', true);
            if (!is_array($raw)) {
                $raw = [];
            }
            $raw['polling'] = [
                'result' => $result,
                'detail' => $detail,
                'checked_at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            ];
            $log->setProcessedAt(new \DateTime())->setRawResponse(json_encode($raw, JSON_THROW_ON_ERROR));
            $this->em->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $e;
        }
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
