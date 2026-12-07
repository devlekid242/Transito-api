<?php

namespace App\Controller\Admin;

use App\Entity\Wallet;
use App\Entity\WalletTransaction;
use App\Repository\WalletRepository;
use App\Repository\WalletTransactionRepository;
use App\Repository\RefundRequestRepository;
use App\Security\AdminRoleVoter;
use App\Service\XafAmount;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Vue admin du portefeuille de la PLATEFORME (type = platform).
 *
 * Ce wallet n'a pas d'agence : il est donc exclu de GET /api/admin/wallets
 * (findAllAgencyWalletsWithSummary filtre sur type = agency) et GET
 * /api/admin/wallets/{id} le rejette ("Agence introuvable").
 * Les actions de crédit/débit manuels réutilisent les routes existantes
 * /api/admin/wallets/{id}/credit|debit avec l'id renvoyé ici.
 */
#[Route('/api/admin/platform-wallet')]
#[IsGranted(AdminRoleVoter::FINANCE)]
#[IsGranted('ROLE_ADMIN')]
class AdminPlatformWalletController extends AbstractController
{
    /**
     * Sources qui modifient réellement le solde disponible du wallet
     * plateforme (CREDIT = +, DEBIT = -).
     * Les autres (MOMO_COLLECTION_FEE, WALLET_FREEZE/UNFREEZE) sont des
     * lignes mémo : elles ne doivent PAS compter dans les entrées/sorties.
     */
    private const BALANCE_SOURCES = [
        WalletTransaction::SOURCE_PLATFORM_FEE,
        WalletTransaction::SOURCE_NO_SHOW_REVENUE,
        WalletTransaction::SOURCE_MOMO_DISBURSEMENT_FEE,
        WalletTransaction::SOURCE_ADMIN_CREDIT,
        WalletTransaction::SOURCE_ADMIN_DEBIT,
    ];

    public function __construct(
        private WalletRepository $walletRepository,
        private WalletTransactionRepository $walletTransactionRepository,
        private RefundRequestRepository $refundRequestRepository,
    ) {
    }

    #[Route('', name: 'api_admin_platform_wallet', methods: ['GET'])]
    public function overview(Request $request): JsonResponse
    {
        $wallet = $this->walletRepository->findOneBy(['type' => Wallet::TYPE_PLATFORM]);

        // Le wallet plateforme est créé à la volée au premier paiement
        // (WalletService::getOrCreatePlatformWallet) : il peut ne pas exister.
        if (!$wallet) {
            return new JsonResponse(['message' => 'Le portefeuille plateforme n\'existe pas encore.'], Response::HTTP_NOT_FOUND);
        }

        $page = max(1, (int) $request->query->get('page', 1));
        $perPage = min(100, max(1, (int) $request->query->get('perPage', 20)));
        $source = $request->query->get('source') ?: null;
        $type = $request->query->get('type') ?: null;
        $from = $this->parseDate($request->query->get('from'), false);
        $to = $this->parseDate($request->query->get('to'), true);

        // --- Répartition par source (toute l'histoire du wallet) ---
        $breakdown = $this->walletTransactionRepository->getSourceBreakdown($wallet);
        $sum = [];   // [source][type] => total
        $count = []; // [source][type] => nb
        foreach ($breakdown as $row) {
            $sum[$row['source']][$row['type']] = XafAmount::parse($row['total'], 'platformWallet.sourceTotal');
            $count[$row['source']][$row['type']] = (int) $row['cnt'];
        }
        $get = fn (string $s, string $t): int => $sum[$s][$t] ?? 0;

        $commissions = $get(WalletTransaction::SOURCE_PLATFORM_FEE, WalletTransaction::TYPE_CREDIT);
        $noShow = $get(WalletTransaction::SOURCE_NO_SHOW_REVENUE, WalletTransaction::TYPE_CREDIT);
        $disbursementFees = $get(WalletTransaction::SOURCE_MOMO_DISBURSEMENT_FEE, WalletTransaction::TYPE_DEBIT);
        $adminCredits = $get(WalletTransaction::SOURCE_ADMIN_CREDIT, WalletTransaction::TYPE_CREDIT);
        $adminDebits = $get(WalletTransaction::SOURCE_ADMIN_DEBIT, WalletTransaction::TYPE_DEBIT);
        $collectionFeesMemo = $get(WalletTransaction::SOURCE_MOMO_COLLECTION_FEE, WalletTransaction::TYPE_CREDIT);

        // --- Réconciliation : le ledger explique-t-il le solde disponible ? ---
        $ledgerBalance = 0;
        foreach (self::BALANCE_SOURCES as $s) {
            $ledgerBalance += $get($s, WalletTransaction::TYPE_CREDIT) - $get($s, WalletTransaction::TYPE_DEBIT);
        }
        $available = $wallet->getAvailableBalance();
        $delta = $available - $ledgerBalance;

        $now = new \DateTimeImmutable();
        $monthRevenue = XafAmount::parse($this->walletTransactionRepository->getPlatformEconomicRevenue(
            $now->modify('first day of this month 00:00:00'),
            $now->modify('last day of this month 23:59:59')
        ), 'platformWallet.monthRevenue');

        // --- Ledger paginé + filtré ---
        $ledger = $this->walletTransactionRepository->findLedgerPage($wallet, $page, $perPage, $source, $type, $from, $to);

        $items = [];
        foreach ($ledger['items'] as $tx) {
            /** @var WalletTransaction $tx */
            $items[] = [
                'id' => $tx->getId(),
                'type' => $tx->getType(),
                'source' => $tx->getSource(),
                'label' => $tx->getDescription() ?? $tx->getSource(),
                'amount' => $tx->getAmount(),
                'affectsBalance' => in_array($tx->getSource(), self::BALANCE_SOURCES, true),
                'balanceAfter' => $tx->getBalanceAfter(),
                'reservationId' => $tx->getReservation()?->getId(),
                'date' => $tx->getCreatedAt()?->format(\DateTimeInterface::ATOM),
                'adminId' => $tx->getAdmin()?->getId(),
                'adminName' => $tx->getAdmin()?->getFullName(),
                'adminReason' => $tx->getAdminReason(),
            ];
        }

        return $this->json([
            'success' => true,
            'data' => [
                'wallet' => [
                    'id' => $wallet->getId(),
                    'available' => $available,
                    'reserved' => $wallet->getReservedBalance(),
                    'blocked' => $wallet->getBlockedBalance(),
                    'total' => $wallet->getTotalBalance(),
                    'totalEarned' => $wallet->getTotalEarned(),
                    'totalWithdrawn' => $wallet->getTotalWithdrawn(),
                    'currency' => 'XAF',
                    'updatedAt' => $wallet->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
                ],
                'kpis' => [
                    'commissions' => $commissions,
                    'noShowRevenue' => $noShow,
                    'disbursementFees' => $disbursementFees,
                    'netRevenue' => $commissions + $noShow - $disbursementFees,
                    'monthEconomicRevenue' => $monthRevenue,
                    'adminCredits' => $adminCredits,
                    'adminDebits' => $adminDebits,
                    'collectionFeesMemo' => $collectionFeesMemo,
                    'collectionFeesMemoCount' => $count[WalletTransaction::SOURCE_MOMO_COLLECTION_FEE][WalletTransaction::TYPE_CREDIT] ?? 0,
                    'lateRefundsPending' => XafAmount::parse($this->refundRequestRepository->getPendingLateRefundsAmount(), 'platformWallet.lateRefunds'),
                ],
                'reconciliation' => [
                    'ledgerBalance' => $ledgerBalance,
                    'walletAvailable' => $available,
                    'delta' => $delta,
                    'ok' => $delta === 0,
                ],
                'sources' => WalletTransaction::getAvailableSources(),
                'transactions' => $items,
            ],
            'pagination' => [
                'total' => $ledger['total'],
                'page' => $page,
                'perPage' => $perPage,
                'totalPages' => (int) ceil($ledger['total'] / $perPage),
            ],
        ]);
    }

    private function parseDate(mixed $value, bool $endOfDay): ?\DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('Y-m-d', $value);
        if (!$date) {
            return null;
        }

        return $endOfDay ? $date->setTime(23, 59, 59) : $date->setTime(0, 0, 0);
    }
}