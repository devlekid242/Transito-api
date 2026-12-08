<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\JobReportRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'transito:pawapay:purge-callbacks',
    description: 'Efface les corps des callbacks PawaPay conservés depuis trop longtemps.'
)]
final class PurgePawaPayCallbacksCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly JobReportRecorder $recorder,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'Âge minimal des callbacks à purger.', '30');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = filter_var($input->getOption('days'), FILTER_VALIDATE_INT);
        if ($days === false || $days < 1) {
            $output->writeln('<error>--days doit être un entier supérieur ou égal à 1.</error>');
            return Command::INVALID;
        }

        $cutoff = (new \DateTimeImmutable())->modify(sprintf('-%d days', $days));
        $purged = $this->em->getConnection()->executeStatement(
            'UPDATE pawapay_callback_events
             SET raw_body = \'\'
             WHERE received_at < :cutoff AND raw_body <> \'\'',
            ['cutoff' => $cutoff->format('Y-m-d H:i:s')],
        );

        $this->recorder->finish(
            'OK',
            summary: ['purgedBodies' => $purged, 'retentionDays' => $days],
        );
        $output->writeln(sprintf('%d corps de callback purgé(s).', $purged));

        return Command::SUCCESS;
    }
}
