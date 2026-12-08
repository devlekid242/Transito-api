<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\PurgePawaPayCallbacksCommand;
use App\Service\JobReportRecorder;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class PurgePawaPayCallbacksCommandTest extends TestCase
{
    public function testPurgesOnlyOldBodiesAndIsIdempotent(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement(
            'CREATE TABLE pawapay_callback_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                deposit_id VARCHAR(36) NOT NULL,
                final_status VARCHAR(40) NOT NULL,
                raw_body TEXT NOT NULL,
                processing_status VARCHAR(24) NOT NULL,
                attempt_count INTEGER NOT NULL,
                received_at DATETIME NOT NULL,
                next_attempt_at DATETIME DEFAULT NULL,
                UNIQUE (deposit_id, final_status)
            )',
        );
        $oldDate = (new \DateTimeImmutable('-31 days'))->format('Y-m-d H:i:s');
        $recentDate = (new \DateTimeImmutable('-2 days'))->format('Y-m-d H:i:s');
        $connection->insert('pawapay_callback_events', [
            'deposit_id' => 'old-deposit',
            'final_status' => 'COMPLETED',
            'raw_body' => '{"phoneNumber":"private"}',
            'processing_status' => 'processed',
            'attempt_count' => 1,
            'received_at' => $oldDate,
        ]);
        $connection->insert('pawapay_callback_events', [
            'deposit_id' => 'recent-deposit',
            'final_status' => 'COMPLETED',
            'raw_body' => '{"recent":true}',
            'processing_status' => 'processed',
            'attempt_count' => 1,
            'received_at' => $recentDate,
        ]);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $command = new PurgePawaPayCallbacksCommand($entityManager, new JobReportRecorder($entityManager));
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute(['--days' => '30']));
        self::assertSame('', $connection->fetchOne("SELECT raw_body FROM pawapay_callback_events WHERE deposit_id = 'old-deposit'"));
        self::assertSame(
            '{"recent":true}',
            $connection->fetchOne("SELECT raw_body FROM pawapay_callback_events WHERE deposit_id = 'recent-deposit'"),
        );
        self::assertSame('COMPLETED', $connection->fetchOne("SELECT final_status FROM pawapay_callback_events WHERE deposit_id = 'old-deposit'"));

        self::assertSame(0, $tester->execute(['--days' => '30']));
        self::assertStringContainsString('0 corps', $tester->getDisplay());
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM pawapay_callback_events'));
        $connection->close();
    }
}
