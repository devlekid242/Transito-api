<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\JobRun;
use App\EventSubscriber\JobRunTrackingSubscriber;
use App\Service\JobReportRecorder;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;

final class JobRunTrackingSubscriberTest extends TestCase
{
    public function testDatabasePlatformPreflightDoesNotRequireTheJobRunTable(): void
    {
        $command = new Command('transito:ops:check');
        $command->addOption('database-platform-only', null, InputOption::VALUE_NONE);
        $input = new ArrayInput(['--database-platform-only' => true], $command->getDefinition());
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist')->with(self::isInstanceOf(JobRun::class));
        $entityManager->expects(self::never())->method('flush');
        $subscriber = new JobRunTrackingSubscriber(new JobReportRecorder($entityManager));

        $subscriber->onCommand(new ConsoleCommandEvent($command, $input, new BufferedOutput()));
    }
}
