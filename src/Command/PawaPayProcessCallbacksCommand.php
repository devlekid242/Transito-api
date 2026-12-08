<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\PawaPayCallbackEvent;
use App\Entity\JobRun;
use App\Service\JobReportRecorder;
use App\Service\PawaPayCallbackSettlementInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'transito:pawapay:process-callbacks',
    description: 'Vérifie et traite les callbacks PawaPay stockés en base.'
)]
final class PawaPayProcessCallbacksCommand extends Command implements SignalableCommandInterface
{
    private bool $stopRequested = false;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PawaPayCallbackSettlementInterface $settlement,
        private readonly LoggerInterface $logger,
        private readonly JobReportRecorder $recorder,
        private readonly int $maxAttempts = 5,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Nombre maximal de callbacks par passe.', '100')
            ->addOption('sleep', null, InputOption::VALUE_REQUIRED, 'Secondes entre les passes sans travail.', '2')
            ->addOption('time-limit', null, InputOption::VALUE_REQUIRED, 'Durée maximale du processus en secondes.', '3600')
            ->addOption('memory-limit', null, InputOption::VALUE_REQUIRED, 'Seuil de mémoire avant arrêt propre.', '128M');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = filter_var($input->getOption('limit'), FILTER_VALIDATE_INT);
        $sleep = filter_var($input->getOption('sleep'), FILTER_VALIDATE_INT);
        $timeLimit = filter_var($input->getOption('time-limit'), FILTER_VALIDATE_INT);
        $memoryLimit = $this->parseMemoryLimit((string) $input->getOption('memory-limit'));
        if ($limit === false || $limit < 1 || $sleep === false || $sleep < 0 || $timeLimit === false || $timeLimit < 0 || $memoryLimit === null) {
            $output->writeln('<error>Options invalides: limit/sleep/time-limit doivent être des entiers valides et memory-limit une taille PHP valide.</error>');
            return Command::INVALID;
        }

        $startedAt = microtime(true);
        $totals = ['processed' => 0, 'retryScheduled' => 0, 'needsAttention' => 0];
        $maxAttempts = max(1, $this->maxAttempts);
        $this->recorder->heartbeat($totals);

        while (!$this->stopRequested
            && microtime(true) - $startedAt < $timeLimit
            && memory_get_usage(true) < $memoryLimit
        ) {
            $events = $this->em->getRepository(PawaPayCallbackEvent::class)->createQueryBuilder('event')
                ->where('event.processingStatus IN (:statuses)')
                ->andWhere('(event.nextAttemptAt IS NULL OR event.nextAttemptAt <= :now)')
                ->setParameter('statuses', [
                    PawaPayCallbackEvent::STATUS_PENDING,
                    PawaPayCallbackEvent::STATUS_FAILED,
                ])
                ->setParameter('now', new \DateTimeImmutable())
                ->orderBy('event.receivedAt', 'ASC')
                ->setMaxResults($limit)
                ->getQuery()
                ->getResult();

            if ($events === []) {
                $this->recorder->heartbeat($totals);
                if ($sleep > 0) {
                    sleep($sleep);
                }
                continue;
            }

            foreach ($events as $event) {
                /** @var PawaPayCallbackEvent $event */
                if ($this->stopRequested) {
                    break;
                }
                $event->recordAttempt();
                $this->em->flush();
                try {
                    $status = $this->settlement->processCallback($event);
                    ++$totals['processed'];
                    $output->writeln(sprintf('Callback #%d traité (%s).', $event->getId(), $status));
                } catch (\Throwable $exception) {
                    if ($event->getProcessingStatus() === PawaPayCallbackEvent::STATUS_NEEDS_ATTENTION) {
                        ++$totals['needsAttention'];
                    } elseif ($event->getAttemptCount() >= $maxAttempts) {
                        ++$totals['needsAttention'];
                        $this->settlement->markCallbackNeedsAttention(
                            $event,
                            sprintf('Échec du traitement après %d tentative(s) (%s).', $event->getAttemptCount(), $exception::class),
                        );
                    } else {
                        ++$totals['retryScheduled'];
                        $delay = min(300, 2 ** min(8, $event->getAttemptCount()));
                        $event->scheduleRetry(
                            $exception::class,
                            (new \DateTimeImmutable())->modify(sprintf('+%d seconds', $delay)),
                        );
                        $this->em->flush();
                    }
                    $this->logger->error('Traitement du callback PawaPay différé; une nouvelle tentative sera effectuée.', [
                        'callbackEventId' => $event->getId(),
                        'exceptionClass' => $exception::class,
                        'attempt' => $event->getAttemptCount(),
                    ]);
                    $output->writeln(sprintf('<error>Callback #%d: nouvelle tentative planifiée ou intervention requise.</error>', $event->getId()));
                }
                $this->recorder->heartbeat($totals);
                $this->em->clear(PawaPayCallbackEvent::class);
                if (microtime(true) - $startedAt >= $timeLimit || memory_get_usage(true) >= $memoryLimit) {
                    break;
                }
            }
        }

        $this->recorder->finish(JobRun::STATUS_OK, summary: $totals);
        $output->writeln(sprintf(
            '%d callback(s) traité(s), %d nouvelle(s) tentative(s), %d intervention(s) requise(s).',
            $totals['processed'],
            $totals['retryScheduled'],
            $totals['needsAttention'],
        ));
        return Command::SUCCESS;
    }

    public function getSubscribedSignals(): array
    {
        return [defined('SIGTERM') ? SIGTERM : 15];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->stopRequested = true;
        return false;
    }

    private function parseMemoryLimit(string $value): ?int
    {
        if (!preg_match('/^(\d+)([KMG]?)$/iD', trim($value), $matches)) {
            return null;
        }
        $size = (int) $matches[1];
        $multiplier = match (strtoupper($matches[2])) {
            'K' => 1024,
            'M' => 1024 ** 2,
            'G' => 1024 ** 3,
            default => 1,
        };
        if ($size < 1 || $size > intdiv(PHP_INT_MAX, $multiplier)) {
            return null;
        }
        return $size * $multiplier;
    }
}
