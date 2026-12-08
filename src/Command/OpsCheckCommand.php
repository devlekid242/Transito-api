<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\JobRun;
use App\Service\DatabaseServerVersionMatcher;
use Doctrine\DBAL\Connection;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'transito:ops:check', description: 'Vérifie les prérequis opérationnels sans afficher les secrets.')]
final class OpsCheckCommand extends Command
{
    private const SANDBOX_HOST = 'api.sandbox.pawapay.io';
    private const CALLBACK_PATH = '/api/payments/pawapay/callback';
    private const REQUIRED_ENV = [
        'APP_SECRET',
        'DEFAULT_URI',
        'DATABASE_URL',
        'MOMO_BASE_URL',
        'MOMO_TARGET_ENVIRONMENT',
        'MOMO_CURRENCY',
        'MOMO_COLLECTION_SUBSCRIPTION_KEY',
        'MOMO_COLLECTION_API_USER',
        'MOMO_COLLECTION_API_KEY',
        'MOMO_DISBURSEMENT_SUBSCRIPTION_KEY',
        'MOMO_DISBURSEMENT_API_USER',
        'MOMO_DISBURSEMENT_API_KEY',
        'MOMO_CALLBACK_HOST',
        'AIRTEL_BASE_URL',
        'AIRTEL_CLIENT_ID',
        'AIRTEL_CLIENT_SECRET',
        'AIRTEL_COUNTRY',
        'AIRTEL_CURRENCY',
        'TRANSITO_PAYMENT_WEBHOOK_SECRET',
        'MOBILE_MONEY_REQUEST_TIMEOUT_SECONDS',
        'JWT_PRIVATE_KEY_PATH',
        'JWT_PUBLIC_KEY_PATH',
        'JWT_PASSPHRASE',
        'PAYMENT_GATEWAY',
        'PAWAPAY_BASE_URL',
        'PAWAPAY_API_TOKEN',
        'PAWAPAY_SIGNATURE_PRIVATE_KEY',
        'PAWAPAY_SIGNATURE_KEY_ID',
        'PAWAPAY_CALLBACK_URL',
        'PAWAPAY_REQUEST_TIMEOUT_SECONDS',
        'CORS_ALLOW_ORIGIN',
    ];
    private const REQUIRED_EXTENSIONS = ['gd', 'intl', 'pdo_mysql', 'openssl', 'curl', 'mbstring', 'fileinfo'];
    private const EXPECTED_JOBS = [
        'transito:bookings:expire-pending' => 5,
        'transito:momo:poll-payments' => 5,
        'transito:pawapay:reconcile' => 5,
        'transito:reschedules:expire-quotes' => 5,
        'transito:pawapay:process-callbacks' => 5,
        'transito:pawapay:purge-callbacks' => 26 * 60,
    ];

    public function __construct(
        private readonly Connection $connection,
        #[Autowire(service: 'doctrine.migrations.dependency_factory')]
        private readonly DependencyFactory $migrations,
        private readonly EntityManagerInterface $entityManager,
        private readonly ?array $loadedExtensions = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'database-platform-only',
            null,
            InputOption::VALUE_NONE,
            'Vérifie uniquement la compatibilité serveur/configuration de la base.',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $failures = [];
        $environment = $this->environment();
        $databasePlatformOnly = (bool) $input->getOption('database-platform-only');

        foreach (self::REQUIRED_ENV as $name) {
            if (($environment[$name] ?? '') === '') {
                $failures[] = sprintf('Variable requise absente: %s.', $name);
            }
        }

        if (!in_array($environment['PAYMENT_GATEWAY'] ?? '', ['legacy', 'pawapay'], true)) {
            $failures[] = 'PAYMENT_GATEWAY doit être legacy ou pawapay.';
        }

        $callbackUrl = parse_url($environment['PAWAPAY_CALLBACK_URL'] ?? '');
        if (!is_array($callbackUrl)
            || strtolower((string) ($callbackUrl['scheme'] ?? '')) !== 'https'
            || ($callbackUrl['path'] ?? '') !== self::CALLBACK_PATH
        ) {
            $failures[] = 'PAWAPAY_CALLBACK_URL doit utiliser HTTPS et le chemin de callback attendu.';
        }

        $baseUrl = parse_url($environment['PAWAPAY_BASE_URL'] ?? '');
        if (!is_array($baseUrl)
            || strtolower((string) ($baseUrl['scheme'] ?? '')) !== 'https'
            || strtolower((string) ($baseUrl['host'] ?? '')) !== self::SANDBOX_HOST
        ) {
            $failures[] = 'PAWAPAY_BASE_URL doit rester sur l’hôte sandbox.';
        }

        foreach (self::REQUIRED_EXTENSIONS as $extension) {
            if ($this->loadedExtensions !== null
                ? !in_array($extension, $this->loadedExtensions, true)
                : !extension_loaded($extension)
            ) {
                $failures[] = sprintf('Extension PHP requise absente: %s.', $extension);
            }
        }

        foreach (['JWT_PRIVATE_KEY_PATH', 'JWT_PUBLIC_KEY_PATH'] as $name) {
            $path = $environment[$name] ?? '';
            $resolvedPath = $path !== '' ? realpath($path) : false;
            $publicRoot = realpath(dirname(__DIR__, 2).'/public');
            if ($resolvedPath === false || !is_readable($resolvedPath)) {
                $failures[] = sprintf('Fichier de clé JWT absent ou illisible: %s.', $name);
            } elseif ($publicRoot !== false && str_starts_with($resolvedPath, $publicRoot.DIRECTORY_SEPARATOR)) {
                $failures[] = sprintf('Le fichier de clé JWT doit rester hors de public/: %s.', $name);
            }
        }

        if (($environment['APP_ENV'] ?? '') === 'prod' && ($environment['APP_DEBUG'] ?? '') !== '0') {
            $failures[] = 'APP_DEBUG doit être égal à 0 en production.';
        }

        if ($failures !== []) {
            foreach ($failures as $failure) {
                $output->writeln('<error>ÉCHEC: '.$failure.'</error>');
            }
            return Command::FAILURE;
        }

        $databaseAvailable = true;
        try {
            $this->connection->executeQuery('SELECT 1')->free();
        } catch (\Throwable) {
            $failures[] = 'Base de données inaccessible.';
            $databaseAvailable = false;
        }

        if ($databaseAvailable) {
            try {
                $this->checkDatabasePlatform($failures);
            } catch (\Throwable) {
                $failures[] = 'Plateforme de base de données impossible à vérifier.';
            }

            if (!$databasePlatformOnly) {
                try {
                    $this->checkMigrations($failures);
                } catch (\Throwable) {
                    $failures[] = 'État des migrations impossible à vérifier.';
                }

                try {
                    $this->checkJobHeartbeats($failures);
                } catch (\Throwable) {
                    $failures[] = 'Battements de cœur des tâches impossibles à vérifier.';
                }
            }
        }

        if ($failures !== []) {
            foreach ($failures as $failure) {
                $output->writeln('<error>ÉCHEC: '.$failure.'</error>');
            }
            return Command::FAILURE;
        }

        $output->writeln('<info>Configuration opérationnelle valide.</info>');
        return Command::SUCCESS;
    }

    /**
     * @param list<string> $failures
     */
    private function checkDatabasePlatform(array &$failures): void
    {
        $params = $this->connection->getParams();
        $driver = $params['driver'] ?? '';
        if (!in_array($driver, ['pdo_mysql', 'mysqli'], true)) {
            return;
        }

        $configuredVersion = $params['serverVersion'] ?? '';
        $actualVersion = (string) $this->connection->fetchOne('SELECT VERSION()');
        if (!DatabaseServerVersionMatcher::matches((string) $configuredVersion, $actualVersion)) {
            $failures[] = 'La famille ou la version majeure de la base ne correspond pas à DATABASE_URL serverVersion.';
        }
    }

    /**
     * @return array<string, string>
     */
    private function environment(): array
    {
        $values = [];
        foreach (array_merge(self::REQUIRED_ENV, ['APP_ENV', 'APP_DEBUG']) as $name) {
            $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);
            $values[$name] = is_string($value) ? trim($value) : '';
        }

        return $values;
    }

    /**
     * @param list<string> $failures
     */
    private function checkMigrations(array &$failures): void
    {
        $this->migrations->getMetadataStorage()->ensureInitialized();
        $available = $this->migrations->getMigrationRepository()->getMigrations()->getItems();
        $executed = $this->migrations->getMetadataStorage()->getExecutedMigrations()->getItems();
        $executedVersions = array_map(
            static fn ($migration): string => (string) $migration->getVersion(),
            $executed,
        );
        $pending = [];
        foreach ($available as $migration) {
            $version = (string) $migration->getVersion();
            if (!in_array($version, $executedVersions, true)) {
                $pending[] = $version;
            }
        }

        if ($pending !== []) {
            $failures[] = 'Migrations en attente: '.implode(', ', $pending).'.';
        }
    }

    /**
     * @param list<string> $failures
     */
    private function checkJobHeartbeats(array &$failures): void
    {
        $now = new \DateTimeImmutable();
        foreach (self::EXPECTED_JOBS as $commandName => $maxSilenceMinutes) {
            $run = $this->entityManager->getRepository(JobRun::class)->createQueryBuilder('run')
                ->where('run.commandName = :commandName')
                ->setParameter('commandName', $commandName)
                ->orderBy('run.startedAt', 'DESC')
                ->setMaxResults(1)
                ->getQuery()
                ->getOneOrNullResult();

            if (!$run instanceof JobRun) {
                $failures[] = sprintf('Aucune exécution enregistrée pour %s.', $commandName);
                continue;
            }

            $heartbeat = $run->getSummary()['heartbeatAt'] ?? null;
            $lastSeen = is_string($heartbeat)
                ? new \DateTimeImmutable($heartbeat)
                : ($run->getFinishedAt() ?? $run->getStartedAt());

            if ($lastSeen < $now->modify(sprintf('-%d minutes', $maxSilenceMinutes))) {
                $failures[] = sprintf('Tâche silencieuse depuis plus de %d minute(s): %s.', $maxSilenceMinutes, $commandName);
            }
        }
    }
}
