<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\PawaPayCallbackEvent;
use App\Service\PawaPaySettlementService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'transito:pawapay:process-callbacks',
    description: 'Vérifie et traite les callbacks PawaPay stockés en base.'
)]
final class PawaPayProcessCallbacksCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PawaPaySettlementService $settlement,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Nombre maximal de callbacks par passe.', '100')
            ->addOption('watch', null, InputOption::VALUE_NONE, 'Boucle en continu pour un worker Supervisor.')
            ->addOption('interval', null, InputOption::VALUE_REQUIRED, 'Secondes entre deux passes en mode --watch.', '2');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $watch = (bool) $input->getOption('watch');
        $interval = max(1, (int) $input->getOption('interval'));
        $limit = min(1000, max(1, (int) $input->getOption('limit')));
        $totals = ['processed' => 0, 'failed' => 0];

        do {
            $events = $this->em->getRepository(PawaPayCallbackEvent::class)->findBy(
                ['processingStatus' => PawaPayCallbackEvent::STATUS_PENDING],
                ['receivedAt' => 'ASC'],
                $limit,
            );
            foreach ($events as $event) {
                /** @var PawaPayCallbackEvent $event */
                $event->recordAttempt();
                $this->em->flush();
                try {
                    $status = $this->settlement->processCallback($event);
                    ++$totals['processed'];
                    $output->writeln(sprintf('Callback #%d traité (%s).', $event->getId(), $status));
                } catch (\Throwable $exception) {
                    ++$totals['failed'];
                    $event->setLastError($exception::class . ': ' . $exception->getMessage());
                    $this->em->flush();
                    $this->logger->error('Traitement du callback PawaPay différé; une nouvelle tentative sera effectuée.', [
                        'callbackEventId' => $event->getId(),
                        'exceptionClass' => $exception::class,
                    ]);
                    $output->writeln(sprintf('<error>Callback #%d différé.</error>', $event->getId()));
                }
            }

            if ($watch) {
                sleep($interval);
            }
        } while ($watch);

        $output->writeln(sprintf('%d callback(s) traité(s), %d en erreur.', $totals['processed'], $totals['failed']));
        return $totals['failed'] === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
