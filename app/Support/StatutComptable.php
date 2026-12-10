<?php
declare(strict_types=1);

namespace App\Support;

final class StatutComptable
{
    public static function facture(string $statut): string
    {
        return match ($statut) {
            'en_retard' => 'En retard',
            'en_cours' => 'En cours',
            'a_echoir' => 'À échoir',
            'soldee' => 'Soldée',
            'credit_client' => 'Crédit client',
            'a_verifier' => 'À vérifier',
            default => $statut,
        };
    }

    public static function encaissement(string $statut): string
    {
        return match ($statut) {
            'recu_non_depose' => 'Reçu non déposé',
            'depose' => 'Déposé',
            'credite' => 'Crédité',
            'rejete' => 'Rejeté',
            default => $statut,
        };
    }
}
