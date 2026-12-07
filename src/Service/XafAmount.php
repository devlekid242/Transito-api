<?php

declare(strict_types=1);

namespace App\Service;

final class XafAmount
{
    public static function parse(mixed $value, string $field = 'amount', bool $allowNegative = false): int
    {
        if (is_int($value)) {
            $amount = $value;
        } elseif (is_string($value) && preg_match('/^([+-]?)(\d+)(?:\.0{1,2})?$/D', trim($value), $matches)) {
            $negative = $matches[1] === '-';
            $digits = ltrim($matches[2], '0');
            $digits = $digits === '' ? '0' : $digits;
            $limit = $negative ? substr((string) PHP_INT_MIN, 1) : (string) PHP_INT_MAX;
            if (strlen($digits) > strlen($limit) || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) {
                throw new \OverflowException(sprintf('%s dépasse la capacité entière XAF.', $field));
            }
            if ($negative && $digits === $limit) {
                $amount = PHP_INT_MIN;
            } else {
                $amount = (int) $digits * ($negative ? -1 : 1);
            }
        } else {
            throw new \InvalidArgumentException(sprintf('%s doit être un montant entier XAF.', $field));
        }

        if (!$allowNegative && $amount < 0) {
            throw new \InvalidArgumentException(sprintf('%s ne peut pas être négatif.', $field));
        }

        return $amount;
    }

    public static function add(int $left, int $right): int
    {
        if (($right > 0 && $left > PHP_INT_MAX - $right)
            || ($right < 0 && $left < PHP_INT_MIN - $right)) {
            throw new \OverflowException('Le calcul dépasse la capacité entière XAF.');
        }

        return $left + $right;
    }

    public static function subtract(int $left, int $right): int
    {
        if (($right < 0 && $left > PHP_INT_MAX + $right)
            || ($right > 0 && $left < PHP_INT_MIN + $right)) {
            throw new \OverflowException('Le calcul dépasse la capacité entière XAF.');
        }

        return $left - $right;
    }

    public static function multiplyDivide(int $amount, int $numerator, int $denominator, bool $roundUp): int
    {
        if ($amount < 0 || $numerator < 0 || $denominator <= 0) {
            throw new \InvalidArgumentException('Les paramètres du calcul XAF sont invalides.');
        }
        if ($numerator === 0 || $amount === 0) {
            return 0;
        }

        $whole = intdiv($amount, $denominator);
        $remainder = $amount % $denominator;
        if ($whole > intdiv(PHP_INT_MAX, $numerator)) {
            throw new \OverflowException('Le calcul dépasse la capacité entière XAF.');
        }

        $result = $whole * $numerator;
        if ($remainder > intdiv(PHP_INT_MAX, $numerator)) {
            throw new \OverflowException('Le calcul dépasse la capacité entière XAF.');
        }

        $fractionNumerator = $remainder * $numerator;
        $fraction = intdiv($fractionNumerator, $denominator);
        if ($roundUp && $fractionNumerator % $denominator !== 0) {
            ++$fraction;
        }

        return self::add($result, $fraction);
    }

    public static function providerAmount(int $amount): string
    {
        return $amount . '.00';
    }
}
