<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\PawaPayProcessCallbacksCommand;
use App\Entity\PawaPayCallbackEvent;
use App\Service\JobReportRecorder;
use App\Service\PawaPayCallbackSettlementInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class PawaPayProcessCallbacksCommandTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private string $stopFile;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConfiguration()->setUseSchemaEditorApi(true);
        $metadata = $this->em->getClassMetadata(PawaPayCallbackEvent::class);
        $schemaTool = new SchemaTool($this->em);
        if ($this->em->getConnection()->createSchemaManager()->tablesExist(['pawapay_callback_events'])) {
            $schemaTool->dropSchema([$metadata]);
        }
        $schemaTool->createSchema([$metadata]);
        $this->stopFile = sys_get_temp_dir().'/transito-pawapay-worker-'.bin2hex(random_bytes(8)).'.stop';
    }

    protected function tearDown(): void
    {
        if (is_file($this->stopFile)) {
            unlink($this->stopFile);
        }
        parent::tearDown();
    }

    public function testTimeLimitAndMemoryLimitExitSuccessfully(): void
    {
        $settlement = $this->createMock(PawaPayCallbackSettlementInterface::class);
        $settlement->expects(self::never())->method('processCallback');
        $command = $this->command($settlement);
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute(['--time-limit' => '0']));
        self::assertSame(0, $tester->execute(['--time-limit' => '3600', '--memory-limit' => '1M']));
    }

    public function testDueFailedEventIsResumedAfterWorkerRestart(): void
    {
        $event = $this->failedEvent('due-retry', new \DateTimeImmutable('-1 second'));
        $this->em->persist($event);
        $this->em->flush();

        $settlement = $this->createMock(PawaPayCallbackSettlementInterface::class);
        $settlement->expects(self::once())
            ->method('processCallback')
            ->willReturnCallback(function (PawaPayCallbackEvent $callback): string {
                $callback->markProcessed();
                $this->em->flush();
                return 'COMPLETED';
            });
        $tester = new CommandTester($this->command($settlement));

        self::assertSame(0, $tester->execute([
            '--time-limit' => '1',
            '--sleep' => '1',
            '--memory-limit' => '128M',
        ]));
        self::assertSame(
            PawaPayCallbackEvent::STATUS_PROCESSED,
            $this->em->getConnection()->fetchOne("SELECT processing_status FROM pawapay_callback_events WHERE deposit_id = 'due-retry'"),
        );
        self::assertSame(
            2,
            (int) $this->em->getConnection()->fetchOne("SELECT attempt_count FROM pawapay_callback_events WHERE deposit_id = 'due-retry'"),
        );
    }

    public function testFailedAttemptUsesPersistentBackoff(): void
    {
        $event = new PawaPayCallbackEvent('backoff-retry', 'COMPLETED', '{}');
        $this->em->persist($event);
        $this->em->flush();
        $settlement = $this->createMock(PawaPayCallbackSettlementInterface::class);
        $settlement->expects(self::once())
            ->method('processCallback')
            ->willThrowException(new \RuntimeException('sensitive provider detail'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');
        $tester = new CommandTester($this->command($settlement, 3, $logger));

        $beforeAttempt = time();
        self::assertSame(0, $tester->execute([
            '--time-limit' => '1',
            '--sleep' => '1',
            '--memory-limit' => '128M',
        ]));
        self::assertSame(
            PawaPayCallbackEvent::STATUS_FAILED,
            $this->em->getConnection()->fetchOne("SELECT processing_status FROM pawapay_callback_events WHERE deposit_id = 'backoff-retry'"),
        );
        self::assertGreaterThan(
            $beforeAttempt,
            strtotime((string) $this->em->getConnection()->fetchOne("SELECT next_attempt_at FROM pawapay_callback_events WHERE deposit_id = 'backoff-retry'")),
        );
        self::assertSame(
            \RuntimeException::class,
            $this->em->getConnection()->fetchOne("SELECT last_error FROM pawapay_callback_events WHERE deposit_id = 'backoff-retry'"),
        );
        self::assertStringNotContainsString('sensitive provider detail', $tester->getDisplay());
    }

    public function testStopFileFinishesCurrentEventAndExitsSuccessfully(): void
    {
        $event = new PawaPayCallbackEvent('term-retry', 'COMPLETED', '{}');
        $this->em->persist($event);
        $this->em->flush();

        $settlement = $this->createMock(PawaPayCallbackSettlementInterface::class);
        $settlement->expects(self::once())
            ->method('processCallback')
            ->willReturnCallback(function (PawaPayCallbackEvent $callback): string {
                $callback->markProcessed();
                $this->em->flush();
                touch($this->stopFile);
                return 'COMPLETED';
            });
        $command = $this->command($settlement);
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute([
            '--time-limit' => '3600',
            '--sleep' => '0',
            '--memory-limit' => '128M',
        ]));
        self::assertSame(
            PawaPayCallbackEvent::STATUS_PROCESSED,
            $this->em->getConnection()->fetchOne("SELECT processing_status FROM pawapay_callback_events WHERE deposit_id = 'term-retry'"),
        );
        self::assertFileDoesNotExist($this->stopFile);
    }

    public function testExistingStopFileIsRemovedBeforeProcessingAnyEvent(): void
    {
        $event = new PawaPayCallbackEvent('stop-before-event', 'COMPLETED', '{}');
        $this->em->persist($event);
        $this->em->flush();
        touch($this->stopFile);

        $settlement = $this->createMock(PawaPayCallbackSettlementInterface::class);
        $settlement->expects(self::never())->method('processCallback');
        $tester = new CommandTester($this->command($settlement));

        self::assertSame(0, $tester->execute([
            '--time-limit' => '3600',
            '--sleep' => '0',
            '--memory-limit' => '128M',
        ]));
        self::assertFileDoesNotExist($this->stopFile);
        self::assertSame(
            PawaPayCallbackEvent::STATUS_PENDING,
            $this->em->getConnection()->fetchOne("SELECT processing_status FROM pawapay_callback_events WHERE deposit_id = 'stop-before-event'"),
        );
    }

    public function testSecondWorkerDoesNotProcessAnEventClaimedByTheFirst(): void
    {
        $event = new PawaPayCallbackEvent('single-processing', 'COMPLETED', '{}');
        $this->em->persist($event);
        $this->em->flush();

        $settlement = $this->createMock(PawaPayCallbackSettlementInterface::class);
        $settlement->expects(self::once())
            ->method('processCallback')
            ->willReturnCallback(function (PawaPayCallbackEvent $callback) use ($settlement): string {
                self::assertSame(
                    PawaPayCallbackEvent::STATUS_PROCESSING,
                    $this->em->getConnection()->fetchOne("SELECT processing_status FROM pawapay_callback_events WHERE deposit_id = 'single-processing'"),
                );
                $secondTester = new CommandTester($this->command($settlement));
                self::assertSame(0, $secondTester->execute([
                    '--time-limit' => '1',
                    '--sleep' => '0',
                    '--memory-limit' => '128M',
                ]));
                $callback->markProcessed();
                $this->em->flush();
                return 'COMPLETED';
            });

        $tester = new CommandTester($this->command($settlement));
        self::assertSame(0, $tester->execute([
            '--time-limit' => '1',
            '--sleep' => '0',
            '--memory-limit' => '128M',
        ]));
        self::assertSame(
            PawaPayCallbackEvent::STATUS_PROCESSED,
            $this->em->getConnection()->fetchOne("SELECT processing_status FROM pawapay_callback_events WHERE deposit_id = 'single-processing'"),
        );
    }

    public function testRepeatedFailureIsEscalatedAfterConfiguredAttempts(): void
    {
        $event = $this->failedEvent('final-retry', null, 2);
        $event->requeue();
        $this->em->persist($event);
        $this->em->flush();

        $settlement = $this->createMock(PawaPayCallbackSettlementInterface::class);
        $settlement->expects(self::once())
            ->method('processCallback')
            ->willThrowException(new \RuntimeException('temporary'));
        $settlement->expects(self::once())
            ->method('markCallbackNeedsAttention')
            ->willReturnCallback(function (PawaPayCallbackEvent $callback): void {
                $callback->markNeedsAttention('retry limit reached');
                $this->em->flush();
            });
        $tester = new CommandTester($this->command($settlement, 3));

        self::assertSame(0, $tester->execute([
            '--time-limit' => '1',
            '--sleep' => '1',
            '--memory-limit' => '128M',
        ]));
        self::assertSame(
            PawaPayCallbackEvent::STATUS_NEEDS_ATTENTION,
            $this->em->getConnection()->fetchOne("SELECT processing_status FROM pawapay_callback_events WHERE deposit_id = 'final-retry'"),
        );
    }

    private function command(
        PawaPayCallbackSettlementInterface $settlement,
        int $maxAttempts = 5,
        ?LoggerInterface $logger = null,
    ): PawaPayProcessCallbacksCommand {
        return new PawaPayProcessCallbacksCommand(
            $this->em,
            $settlement,
            $logger ?? $this->createMock(LoggerInterface::class),
            new JobReportRecorder($this->em),
            $maxAttempts,
            $this->stopFile,
        );
    }

    private function failedEvent(
        string $depositId,
        ?\DateTimeImmutable $nextAttemptAt,
        int $attemptCount = 1,
    ): PawaPayCallbackEvent {
        $event = new PawaPayCallbackEvent($depositId, 'COMPLETED', '{}');
        for ($i = 0; $i < $attemptCount; ++$i) {
            $event->recordAttempt();
        }
        return $event->scheduleRetry('RuntimeException', $nextAttemptAt ?? new \DateTimeImmutable('+1 hour'));
    }
}
