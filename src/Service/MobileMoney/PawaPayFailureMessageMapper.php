<?php

declare(strict_types=1);

namespace App\Service\MobileMoney;

final class PawaPayFailureMessageMapper
{
    public function message(string $failureCode): string
    {
        return match ($failureCode) {
            'PAYER_NOT_FOUND' => 'Ce numéro ne correspond pas à un compte Mobile Money valide.',
            'PAYMENT_NOT_APPROVED' => 'Le paiement n’a pas été autorisé sur votre téléphone.',
            'INSUFFICIENT_BALANCE' => 'Le solde de votre portefeuille Mobile Money est insuffisant.',
            'PAYER_LIMIT_REACHED', 'WALLET_LIMIT_REACHED' => 'La limite de votre portefeuille Mobile Money est atteinte.',
            'UNSPECIFIED_FAILURE' => 'Le fournisseur n’a pas pu traiter le paiement. Veuillez réessayer plus tard.',
            'INVALID_AMOUNT' => 'Le montant du paiement est invalide pour cet opérateur.',
            'AMOUNT_OUT_OF_BOUNDS' => 'Le montant est en dehors des limites autorisées par cet opérateur.',
            'INVALID_PHONE_NUMBER' => 'Le numéro de téléphone est invalide.',
            'INVALID_CURRENCY' => 'La devise n’est pas prise en charge par cet opérateur.',
            'INVALID_PROVIDER' => 'Cet opérateur Mobile Money n’est pas disponible.',
            'PROVIDER_TEMPORARILY_UNAVAILABLE' => 'Cet opérateur est temporairement indisponible.',
            'NOT_FOUND' => 'La demande de paiement est introuvable chez le fournisseur.',
            default => 'Le paiement n’a pas pu être traité. Contactez le support si le problème persiste.',
        };
    }
}
