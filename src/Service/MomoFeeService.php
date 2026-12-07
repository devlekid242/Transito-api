<?php

namespace App\Service;

use App\Repository\SystemSettingRepository;
use App\Service\MobileMoney\PaymentProviderResolver;
use InvalidArgumentException;

/**
 * Calcule les frais que les opérateurs mobile money (MTN, Airtel, ...)
 * facturent à la plateforme sur chaque opération momo.
 *
 * Les taux sont configurables par opérateur depuis le back-office
 * (PUT /api/admin/settings, clé "momoOperators"), car ils varient dans le
 * temps et diffèrent d'un opérateur à l'autre.
 *
 * RÈGLE MÉTIER (validée le 04/09/2026 avec le porteur du projet) :
 *  - ENCAISSEMENT (paiement client) : le coût est répercuté sur le CLIENT,
 *    ajouté au total facturé au moment du paiement
 *    (prix billet + frais app + frais momo).
 *  - DÉCAISSEMENT (remboursement client ou retrait partenaire) : le coût
 *    est absorbé par la PLATEFORME. Le bénéficiaire reçoit toujours le
 *    montant net plein, jamais amputé du frais opérateur.
 *
 * Les frais XAF sont calculés en entiers; les taux sont convertis en points
 * de base avant tout calcul.
 */
class MomoFeeService
{
    public function __construct(
        private readonly SystemSettingRepository $systemSettingRepository,
        private readonly PaymentProviderResolver $providerResolver,
    ) {
    }

    /**
     * @return array<int, array{id:string,name:string,collectionFeeRate:int|float|string,disbursementFeeRate:int|float|string,enabled:bool}>
     */
    public function listOperators(bool $onlyEnabled = false): array
    {
        $setting = $this->systemSettingRepository->findOrCreateSystemSetting();
        $data = $setting->getData();
        $operators = is_array($data['momoOperators'] ?? null) ? $data['momoOperators'] : [];

        $normalized = [];
        foreach ($operators as $operator) {
            if (!is_array($operator) || !isset($operator['id'])) {
                throw new \LogicException('La configuration momo contient un opérateur sans identifiant.');
            }

            try {
                $provider = $this->providerResolver->resolve((string) $operator['id']);
            } catch (InvalidArgumentException $exception) {
                throw new \LogicException('La configuration momo contient un identifiant opérateur inconnu.', 0, $exception);
            }

            if (isset($normalized[$provider->value])) {
                throw new \LogicException(sprintf('La configuration momo contient plusieurs alias pour "%s".', $provider->value));
            }
            $operator['id'] = $provider->value;
            $normalized[$provider->value] = $operator;
        }

        $operators = array_values($normalized);

        if ($onlyEnabled) {
            $operators = array_values(array_filter(
                $operators,
                static fn (array $operator): bool => (bool) ($operator['enabled'] ?? true),
            ));
        }

        return $operators;
    }

    public function getOperator(string $operatorId): ?array
    {
        $provider = $this->providerResolver->resolve($operatorId);
        foreach ($this->listOperators() as $operator) {
            if (($operator['id'] ?? null) === $provider->value) {
                return $operator;
            }
        }

        return null;
    }

    public function isOperatorEnabled(string $operatorId): bool
    {
        $operator = $this->getOperator($operatorId);
        return $operator !== null && (bool) ($operator['enabled'] ?? true);
    }

    /**
     * Frais de DÉCAISSEMENT pour un opérateur, calculé sur le montant
     * transféré. C'est un coût plateforme : ne jamais le déduire du montant
     * reçu par le bénéficiaire (client remboursé / agence qui retire).
     */
    public function disbursementFee(string $operatorId, int|string $amount): int
    {
        return $this->applyRate(XafAmount::parse($amount, 'momo.disbursementAmount'), $this->rateFor($operatorId, 'disbursementFeeRate'));
    }

    private function rateFor(string $operatorId, string $field): int
    {
        $operator = $this->getOperator($operatorId);
        if (!$operator || !array_key_exists($field, $operator)) {
            throw new \LogicException(sprintf('Le taux de décaissement de l’opérateur "%s" n’est pas configuré.', $operatorId));
        }

        $rate = $operator[$field];
        if (is_float($rate)) {
            $rate = json_encode($rate, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        }
        if (!is_int($rate) && !is_string($rate)) {
            throw new \LogicException(sprintf('Le taux de décaissement de l’opérateur "%s" est invalide.', $operatorId));
        }
        if (!preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/D', (string) $rate, $matches)) {
            throw new \LogicException(sprintf('Le taux de décaissement de l’opérateur "%s" est hors limites.', $operatorId));
        }

        $wholePercent = (int) $matches[1];
        $fractionBps = (int) str_pad($matches[2] ?? '', 2, '0');
        $rateBps = $wholePercent * 100 + $fractionBps;
        if ($rateBps > 10000) {
            throw new \LogicException(sprintf('Le taux de décaissement de l’opérateur "%s" est hors limites.', $operatorId));
        }

        return $rateBps;
    }

    private function applyRate(int $baseAmount, int $rateBps): int
    {
        if ($baseAmount < 0) {
            throw new \InvalidArgumentException('Le montant du décaissement ne peut pas être négatif.');
        }

        return XafAmount::multiplyDivide($baseAmount, $rateBps, 10000, true);
    }
}
