<?php

namespace App\Tests;

use App\Entity\Agency;
use App\Entity\AgencyPoint;
use App\Entity\Bus;
use App\Entity\Reservation;
use App\Entity\Trip;
use App\Entity\User;
use App\Entity\Wallet;
use App\Entity\WalletTransaction;
use App\Entity\WithdrawalRequest;
use App\Service\FinancialReconciliationService;
use App\Service\WalletService;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class XafIntegerMysqlIntegrationTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Agency $agency;
    private User $user;
    private Trip $trip;
    private Wallet $wallet;
    private Reservation $reservation;

    protected function setUp(): void
    {
        if (getenv('TRANSITO_MYSQL_INTEGRATION') !== '1') {
            self::markTestSkipped('Set TRANSITO_MYSQL_INTEGRATION=1 to run against a disposable MySQL-compatible database.');
        }

        parent::setUp();

        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $database = (string) $this->entityManager->getConnection()->getDatabase();
        self::assertStringStartsWith('transito_verify', $database, 'Integration tests must use a disposable transito_verify database.');

        $this->entityManager->getConnection()->beginTransaction();
        $this->createFixtures();
    }

    protected function tearDown(): void
    {
        if (isset($this->entityManager) && $this->entityManager->getConnection()->isTransactionActive()) {
            $this->entityManager->getConnection()->rollBack();
        }

        parent::tearDown();
    }

    public function testPersistedFinancialAmountsHydrateAsPhpIntegers(): void
    {
        $wallet = $this->wallet;
        $reservation = $this->reservation;
        $withdrawal = (new WithdrawalRequest())
            ->setAgency($this->agency)
            ->setRequestedBy($this->user)
            ->setAmount(4_000)
            ->setMethod('MTN_MOMO_COG')
            ->setIdempotencyKey('integration-' . bin2hex(random_bytes(8)));

        $this->entityManager->persist($withdrawal);
        $this->entityManager->flush();

        $legacyReservation = (new Reservation())
            ->setUser($this->user)
            ->setTrip($this->trip)
            ->setPaymentPhone($this->user->getPhoneNumber())
            ->setPaymentMethod('MTN_MOMO_COG');
        $this->entityManager->persist($legacyReservation);
        $this->entityManager->flush();
        $legacyReservationId = $legacyReservation->getId();
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE reservations SET total_amount_legacy = :amount, total_amount = NULL WHERE id = :id',
            ['amount' => '10938.00', 'id' => $legacyReservationId],
        );

        $transaction = (new WalletTransaction())
            ->setWallet($wallet)
            ->setType(WalletTransaction::TYPE_CREDIT)
            ->setSource(WalletTransaction::SOURCE_RESERVATION_PAYMENT)
            ->setAmount(10_000)
            ->setBalanceAfter(12_345)
            ->setAvailableAfter(12_345)
            ->setBlockedAfter(2_345)
            ->setReservedAfter(345)
            ->setReservation($reservation)
            ->setReservationIdempotencyScope($reservation);

        $this->entityManager->persist($transaction);
        $this->entityManager->flush();
        $walletId = $wallet->getId();
        $transactionId = $transaction->getId();
        $reservationId = $reservation->getId();
        $withdrawalId = $withdrawal->getId();

        $this->entityManager->clear();

        $reloadedWallet = $this->entityManager->find(Wallet::class, $walletId);
        $reloadedTransaction = $this->entityManager->find(WalletTransaction::class, $transactionId);
        $reloadedReservation = $this->entityManager->find(Reservation::class, $reservationId);
        $reloadedWithdrawal = $this->entityManager->find(WithdrawalRequest::class, $withdrawalId);
        $reloadedLegacyReservation = $this->entityManager->find(Reservation::class, $legacyReservationId);

        self::assertSame(12_345, $reloadedWallet->getAvailableBalance());
        self::assertSame(2_345, $reloadedWallet->getBlockedBalance());
        self::assertSame(345, $reloadedWallet->getReservedBalance());
        self::assertSame(10_000, $reloadedTransaction->getAmount());
        self::assertSame(12_345, $reloadedTransaction->getBalanceAfter());
        self::assertSame(12_345, $reloadedTransaction->getAvailableAfter());
        self::assertSame(2_345, $reloadedTransaction->getBlockedAfter());
        self::assertSame(345, $reloadedTransaction->getReservedAfter());
        self::assertSame(10_000, $reloadedReservation->getTicketAmount());
        self::assertSame(500, $reloadedReservation->getServiceFeeAmount());
        self::assertSame(438, $reloadedReservation->getGatewayFeeAmount());
        self::assertSame(10_938, $reloadedReservation->getTotalAmountXaf());
        self::assertSame(10_938, $reloadedLegacyReservation->getTotalAmount());
        self::assertSame(
            $reloadedReservation->getTotalAmountXaf(),
            $reloadedReservation->getTicketAmount()
                + $reloadedReservation->getServiceFeeAmount()
                + $reloadedReservation->getGatewayFeeAmount(),
        );
        self::assertSame(4_000, $reloadedWithdrawal->getAmount());

        $reconciliation = static::getContainer()
            ->get(FinancialReconciliationService::class)
            ->reconcile($reloadedWallet);
        self::assertSame('OK', $reconciliation['status']);

        foreach ([
            $reloadedWallet->getAvailableBalance(),
            $reloadedWallet->getBlockedBalance(),
            $reloadedWallet->getReservedBalance(),
            $reloadedTransaction->getAmount(),
            $reloadedTransaction->getBalanceAfter(),
            $reloadedReservation->getTicketAmount(),
            $reloadedReservation->getTotalAmountXaf(),
            $reloadedLegacyReservation->getTotalAmount(),
            $reloadedWithdrawal->getAmount(),
        ] as $amount) {
            self::assertIsInt($amount);
        }
    }

    public function testManualDebitCannotMakeWalletNegative(): void
    {
        $this->wallet->setAvailableBalance(100);
        $this->entityManager->flush();

        try {
            static::getContainer()->get(WalletService::class)->debitWalletManually(
                $this->wallet,
                101,
                $this->user,
                'integration negative-balance guard',
            );
            self::fail('A debit larger than the available balance must be rejected.');
        } catch (\RuntimeException $exception) {
            self::assertStringStartsWith('Fonds insuffisants.', $exception->getMessage());
        }

        self::assertSame(100, $this->wallet->getAvailableBalance());
    }

    public function testLedgerUniqueConstraintRejectsDuplicateReservationMovement(): void
    {
        $firstTransaction = $this->reservationTransaction();
        $this->entityManager->persist($firstTransaction);
        $this->entityManager->flush();

        $duplicateTransaction = $this->reservationTransaction();
        $this->entityManager->persist($duplicateTransaction);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->entityManager->flush();
    }

    private function createFixtures(): void
    {
        $suffix = bin2hex(random_bytes(6));
        $this->agency = (new Agency())
            ->setName('XAF integration ' . $suffix)
            ->setPhone('+24206' . random_int(1000000, 9999999))
            ->setEmail('xaf-' . $suffix . '@example.test')
            ->setPasswordHash('integration-test');
        $this->user = (new User())
            ->setFullName('XAF integration user')
            ->setPhoneNumber('+24205' . random_int(1000000, 9999999))
            ->setPassword('integration-test');

        $bus = (new Bus())
            ->setAgency($this->agency)
            ->setRegistrationNumber('IT-' . strtoupper($suffix))
            ->setCapacity(10);
        $departurePoint = (new AgencyPoint())
            ->setAgency($this->agency)
            ->setCity('Brazzaville')
            ->setName('Integration departure');
        $arrivalPoint = (new AgencyPoint())
            ->setAgency($this->agency)
            ->setCity('Pointe-Noire')
            ->setName('Integration arrival');
        $this->trip = (new Trip())
            ->setAgency($this->agency)
            ->setBus($bus)
            ->setDeparturePoint($departurePoint)
            ->setArrivalPoint($arrivalPoint)
            ->setDepartureTime(new \DateTime('+10 days'))
            ->setPrice(10_000);

        foreach ([$this->agency, $this->user, $bus, $departurePoint, $arrivalPoint, $this->trip] as $entity) {
            $this->entityManager->persist($entity);
        }

        $this->wallet = (new Wallet())
            ->setAgency($this->agency)
            ->setAvailableBalance(12_345)
            ->setBlockedBalance(2_345)
            ->setReservedBalance(345)
            ->setTotalEarned(0)
            ->setTotalWithdrawn(0);
        $this->entityManager->persist($this->wallet);

        $this->reservation = (new Reservation())
            ->setUser($this->user)
            ->setTrip($this->trip)
            ->setPaymentPhone($this->user->getPhoneNumber())
            ->setPaymentMethod('MTN_MOMO_COG')
            ->setPricingSnapshot(10_000, 500, 438, 10_938, 400);
        $this->entityManager->persist($this->reservation);
        $this->entityManager->flush();
    }

    private function reservationTransaction(): WalletTransaction
    {
        return (new WalletTransaction())
            ->setWallet($this->wallet)
            ->setType(WalletTransaction::TYPE_CREDIT)
            ->setSource(WalletTransaction::SOURCE_RESERVATION_PAYMENT)
            ->setAmount(10_000)
            ->setBalanceAfter(12_345)
            ->setReservation($this->reservation)
            ->setReservationIdempotencyScope($this->reservation);
    }
}
