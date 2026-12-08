<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\JobRun;
use App\Entity\PaymentIntent;
use App\Entity\PaymentLog;
use App\Service\JobReportRecorder;
use App\Service\MobileMoney\MobileMoneyException;
use App\Service\PawaPaySettlementService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'transito:pawapay:reconcile',
    description: 'Réconcilie les dépôts PawaPay en attente jusqu’à 60 minutes après leur création.'
)]
final class PawaPayReconcileCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PawaPaySettlementService $settlement,
        private readonly JobReportRecorder $recorder,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $now = new \DateTimeImmutable();
        $dueBefore = $now->modify('-2 minutes');
        $tooOldBefore = $now->modify('-60 minutes');
        $logs = $this->em->getRepository(PaymentLog::class)->createQueryBuilder('p')
            ->where('p.paymentGateway = :gateway')
            ->andWhere('(p.status = :pending OR (p.status = :failed AND p.reservationExpiredAt IS NOT NULL))')
            ->andWhere('p.createdAt <= :dueBefore')
            ->andWhere('p.createdAt > :tooOldBefore')
            ->setParameter('gateway', 'pawapay')
            ->setParameter('pending', 'PENDING')
            ->setParameter('failed', 'FAILED')
            ->setParameter('dueBefore', $dueBefore)
            ->setParameter('tooOldBefore', $tooOldBefore)
            ->orderBy('p.createdAt', 'ASC')
            ->setMaxResults(500)
            ->getQuery()
            ->getResult();
        $intents = $this->em->getRepository(PaymentIntent::class)->createQueryBuilder('i')
            ->where('i.paymentGateway = :gateway')
            ->andWhere('i.status = :pending')
            ->andWhere('i.initiatedAt IS NOT NULL')
            ->andWhere('i.initiatedAt <= :dueBefore')
            ->andWhere('i.initiatedAt > :tooOldBefore')
            ->setParameter('gateway', 'pawapay')
            ->setParameter('pending', PaymentIntent::STATUS_PENDING)
            ->setParameter('dueBefore', $dueBefore)
            ->setParameter('tooOldBefore', $tooOldBefore)
            ->orderBy('i.initiatedAt', 'ASC')
            ->setMaxResults(500)
            ->getQuery()
            ->getResult();

        $reconciled = 0;
        $pending = 0;
        $issues = [];
        foreach ($logs as $log) {
            /** @var PaymentLog $log */
            try {
                $status = $this->settlement->reconcilePaymentLog($log);
                $status === 'PENDING' ? ++$pending : ++$reconciled;
            } catch (\Throwable $exception) {
                ++$pending;
                $issues[] = ['type' => 'payment_log', 'id' => $log->getId(), 'error' => $exception::class];
                $this->logger->error('Réconciliation PawaPay du paiement différée.', [
                    'paymentLogId' => $log->getId(),
                    'exceptionClass' => $exception::class,
                ]);
            }
        }
        foreach ($intents as $intent) {
            /** @var PaymentIntent $intent */
            try {
                $status = $this->settlement->reconcilePaymentIntent($intent);
                $status === 'PENDING' ? ++$pending : ++$reconciled;
            } catch (\Throwable $exception) {
                ++$pending;
                $issues[] = ['type' => 'payment_intent', 'id' => $intent->getId(), 'error' => $exception::class];
                $this->logger->error('Réconciliation PawaPay du report différée.', [
                    'paymentIntentId' => $intent->getId(),
                    'exceptionClass' => $exception::class,
                ]);
            }
        }

        $expiredLogs = $this->em->getRepository(PaymentLog::class)->createQueryBuilder('p')
            ->where('p.paymentGateway = :gateway')
            ->andWhere('(p.status = :pending OR (p.status = :failed AND p.reservationExpiredAt IS NOT NULL))')
            ->andWhere('p.createdAt <= :tooOldBefore')
            ->setParameter('gateway', 'pawapay')
            ->setParameter('pending', 'PENDING')
            ->setParameter('failed', 'FAILED')
            ->setParameter('tooOldBefore', $tooOldBefore)
            ->getQuery()
            ->getResult();
        foreach ($expiredLogs as $log) {
            /** @var PaymentLog $log */
            $this->settlement->markPaymentLogNeedsAttention(
                $log,
                'La fenêtre de réconciliation PawaPay de 60 minutes est dépassée.',
            );
        }
        $expiredIntents = $this->em->getRepository(PaymentIntent::class)->createQueryBuilder('i')
            ->where('i.paymentGateway = :gateway')
            ->andWhere('i.status = :pending')
            ->andWhere('i.initiatedAt IS NOT NULL')
            ->andWhere('i.initiatedAt <= :tooOldBefore')
            ->setParameter('gateway', 'pawapay')
            ->setParameter('pending', PaymentIntent::STATUS_PENDING)
            ->setParameter('tooOldBefore', $tooOldBefore)
            ->getQuery()
            ->getResult();
        foreach ($expiredIntents as $intent) {
            /** @var PaymentIntent $intent */
            $this->settlement->markPaymentIntentNeedsAttention(
                $intent,
                'La fenêtre de réconciliation PawaPay de 60 minutes est dépassée.',
            );
        }

        $issuesCount = count($issues);
        $this->recorder->finish(
            $issuesCount === 0 ? JobRun::STATUS_OK : JobRun::STATUS_WARNING,
            summary: [
                'paymentLogsChecked' => count($logs),
                'paymentIntentsChecked' => count($intents),
                'reconciled' => $reconciled,
                'stillPending' => $pending,
                'beyondWindow' => count($expiredLogs) + count($expiredIntents),
            ],
            issues: $issues,
        );

        $output->writeln(sprintf(
            '%d paiement(s) contrôlé(s), %d en attente, %d au-delà de 60 minutes.',
            count($logs) + count($intents),
            $pending,
            count($expiredLogs) + count($expiredIntents),
        ));
        return $issuesCount === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
