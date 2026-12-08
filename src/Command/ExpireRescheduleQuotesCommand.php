<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\JobRun;
use App\Entity\PaymentIntent;
use App\Entity\ReservationReschedule;
use App\Service\JobReportRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'transito:reschedules:expire-quotes',
    description: 'Expire les devis de report sans tentative de paiement.'
)]
final class ExpireRescheduleQuotesCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly JobReportRecorder $recorder,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $intents = $this->em->getRepository(PaymentIntent::class)->createQueryBuilder('i')
            ->join('i.reschedule', 'r')
            ->where('i.status = :pending')
            ->andWhere('i.initiatedAt IS NULL')
            ->andWhere('r.status = :paymentPending')
            ->andWhere('r.quoteExpiresAt IS NOT NULL')
            ->andWhere('r.quoteExpiresAt <= :now')
            ->setParameter('pending', PaymentIntent::STATUS_PENDING)
            ->setParameter('paymentPending', ReservationReschedule::STATUS_PAYMENT_PENDING)
            ->setParameter('now', new \DateTimeImmutable())
            ->getQuery()
            ->getResult();

        foreach ($intents as $intent) {
            /** @var PaymentIntent $intent */
            $intent->setStatus(PaymentIntent::STATUS_FAILED)->setProcessedAt(new \DateTimeImmutable());
            $intent->getReschedule()?->setStatus(ReservationReschedule::STATUS_FAILED);
        }
        $this->em->flush();
        $this->recorder->finish(
            JobRun::STATUS_OK,
            summary: ['expiredQuotes' => count($intents)],
        );
        $output->writeln(sprintf('%d devis de report expiré(s).', count($intents)));

        return Command::SUCCESS;
    }
}
