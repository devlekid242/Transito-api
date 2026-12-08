<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\OpsCheckCommand;
use App\Entity\JobRun;
use Doctrine\DBAL\DriverManager;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Metadata\AvailableMigrationsSet;
use Doctrine\Migrations\Metadata\ExecutedMigrationsList;
use Doctrine\Migrations\Metadata\Storage\MetadataStorage;
use Doctrine\Migrations\MigrationsRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class OpsCheckCommandTest extends KernelTestCase
{
    public function testValidConfigurationPassesReadinessCheck(): void
    {
        self::bootKernel();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->getConfiguration()->setUseSchemaEditorApi(true);
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema([$entityManager->getClassMetadata(JobRun::class)]);
        $schemaTool->createSchema([$entityManager->getClassMetadata(JobRun::class)]);

        $now = new \DateTimeImmutable();
        foreach ([
            'transito:bookings:expire-pending',
            'transito:momo:poll-payments',
            'transito:pawapay:reconcile',
            'transito:reschedules:expire-quotes',
            'transito:pawapay:process-callbacks',
            'transito:pawapay:purge-callbacks',
        ] as $commandName) {
            $run = (new JobRun())
                ->setCommandName($commandName)
                ->setStatus(JobRun::STATUS_OK)
                ->setStartedAt($now)
                ->setFinishedAt($now)
                ->setSummary(['heartbeatAt' => $now->format(\DateTimeInterface::ATOM)]);
            $entityManager->persist($run);
        }
        $entityManager->flush();

        $metadataStorage = $this->createMock(MetadataStorage::class);
        $metadataStorage->method('getExecutedMigrations')->willReturn(new ExecutedMigrationsList([]));
        $migrationRepository = $this->createMock(MigrationsRepository::class);
        $migrationRepository->method('getMigrations')->willReturn(new AvailableMigrationsSet([]));
        $migrationFactory = $this->createMock(DependencyFactory::class);
        $migrationFactory->method('getMetadataStorage')->willReturn($metadataStorage);
        $migrationFactory->method('getMigrationRepository')->willReturn($migrationRepository);

        $previous = $this->setEnvironment([
            'APP_SECRET' => 'app-secret-placeholder',
            'DEFAULT_URI' => 'https://api.example.test',
            'DATABASE_URL' => 'sqlite:///:memory:',
            'MOMO_BASE_URL' => 'https://momo.example.test',
            'MOMO_TARGET_ENVIRONMENT' => 'sandbox',
            'MOMO_CURRENCY' => 'XAF',
            'MOMO_COLLECTION_SUBSCRIPTION_KEY' => 'sandbox-placeholder',
            'MOMO_COLLECTION_API_USER' => 'sandbox-placeholder',
            'MOMO_COLLECTION_API_KEY' => 'sandbox-placeholder',
            'MOMO_DISBURSEMENT_SUBSCRIPTION_KEY' => 'sandbox-placeholder',
            'MOMO_DISBURSEMENT_API_USER' => 'sandbox-placeholder',
            'MOMO_DISBURSEMENT_API_KEY' => 'sandbox-placeholder',
            'MOMO_CALLBACK_HOST' => 'api.example.test',
            'AIRTEL_BASE_URL' => 'https://airtel.example.test',
            'AIRTEL_CLIENT_ID' => 'sandbox-placeholder',
            'AIRTEL_CLIENT_SECRET' => 'sandbox-placeholder',
            'AIRTEL_COUNTRY' => 'CG',
            'AIRTEL_CURRENCY' => 'XAF',
            'TRANSITO_PAYMENT_WEBHOOK_SECRET' => 'webhook-placeholder',
            'MOBILE_MONEY_REQUEST_TIMEOUT_SECONDS' => '5',
            'JWT_PRIVATE_KEY_PATH' => __FILE__,
            'JWT_PUBLIC_KEY_PATH' => __FILE__,
            'JWT_PASSPHRASE' => 'jwt-passphrase-placeholder',
            'PAYMENT_GATEWAY' => 'legacy',
            'PAWAPAY_BASE_URL' => 'https://api.sandbox.pawapay.io',
            'PAWAPAY_API_TOKEN' => 'sandbox-token-placeholder',
            'PAWAPAY_SIGNATURE_PRIVATE_KEY' => 'sandbox-key-placeholder',
            'PAWAPAY_SIGNATURE_KEY_ID' => 'sandbox-key-id-placeholder',
            'PAWAPAY_CALLBACK_URL' => 'https://api.example.test/api/payments/pawapay/callback',
            'PAWAPAY_REQUEST_TIMEOUT_SECONDS' => '10',
            'CORS_ALLOW_ORIGIN' => '^https://example\\.test$',
            'APP_ENV' => 'prod',
            'APP_DEBUG' => '0',
        ]);

        try {
            $command = new OpsCheckCommand(
                $entityManager->getConnection(),
                $migrationFactory,
                $entityManager,
                ['gd', 'intl', 'pdo_mysql', 'openssl', 'curl', 'mbstring', 'fileinfo'],
            );
            $tester = new CommandTester($command);

            self::assertSame(0, $tester->execute([]), $tester->getDisplay());
            self::assertSame('Configuration opérationnelle valide.', trim($tester->getDisplay()));
        } finally {
            $this->restoreEnvironment($previous);
        }
    }

    public function testBrokenConfigurationFailsWithoutPrintingValues(): void
    {
        $sentinel = 'ops-check-secret-sentinel';
        $values = [];
        foreach ([
            'APP_SECRET', 'DEFAULT_URI', 'DATABASE_URL', 'MOMO_BASE_URL', 'MOMO_TARGET_ENVIRONMENT',
            'MOMO_CURRENCY', 'MOMO_COLLECTION_SUBSCRIPTION_KEY', 'MOMO_COLLECTION_API_USER',
            'MOMO_COLLECTION_API_KEY', 'MOMO_DISBURSEMENT_SUBSCRIPTION_KEY',
            'MOMO_DISBURSEMENT_API_USER', 'MOMO_DISBURSEMENT_API_KEY', 'MOMO_CALLBACK_HOST',
            'AIRTEL_BASE_URL', 'AIRTEL_CLIENT_ID', 'AIRTEL_CLIENT_SECRET', 'AIRTEL_COUNTRY',
            'AIRTEL_CURRENCY', 'TRANSITO_PAYMENT_WEBHOOK_SECRET',
            'MOBILE_MONEY_REQUEST_TIMEOUT_SECONDS', 'JWT_PRIVATE_KEY_PATH', 'JWT_PUBLIC_KEY_PATH',
            'JWT_PASSPHRASE', 'PAYMENT_GATEWAY', 'PAWAPAY_BASE_URL', 'PAWAPAY_API_TOKEN',
            'PAWAPAY_SIGNATURE_PRIVATE_KEY', 'PAWAPAY_SIGNATURE_KEY_ID',
            'PAWAPAY_CALLBACK_URL', 'PAWAPAY_REQUEST_TIMEOUT_SECONDS', 'CORS_ALLOW_ORIGIN',
            'APP_ENV', 'APP_DEBUG',
        ] as $name) {
            $values[$name] = $sentinel;
        }
        $previous = $this->setEnvironment($values);

        try {
            $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $command = new OpsCheckCommand(
                $connection,
                $this->createMock(DependencyFactory::class),
                $this->createMock(EntityManagerInterface::class),
            );
            $tester = new CommandTester($command);

            self::assertSame(1, $tester->execute([]));
            self::assertStringContainsString('PAYMENT_GATEWAY', $tester->getDisplay());
            self::assertStringNotContainsString($sentinel, $tester->getDisplay());
            self::assertStringNotContainsString('database details', $tester->getDisplay());
        } finally {
            $this->restoreEnvironment($previous);
        }
    }

    /**
     * @param array<string, string> $values
     * @return array<string, string|null>
     */
    private function setEnvironment(array $values): array
    {
        $previous = [];
        foreach ($values as $name => $value) {
            $previous[$name] = $_SERVER[$name] ?? null;
            $_SERVER[$name] = $value;
        }

        return $previous;
    }

    /**
     * @param array<string, string|null> $previous
     */
    private function restoreEnvironment(array $previous): void
    {
        foreach ($previous as $name => $value) {
            if ($value === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $value;
            }
        }
    }
}
