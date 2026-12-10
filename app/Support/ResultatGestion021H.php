<?php
declare(strict_types=1);

namespace App\Support;

use Brick\Math\BigDecimal;

/** Calculs en décimales exactes ; l'indicateur ne vaut PAS résultat net certifié. */
final class ResultatGestion021H
{
    public static function montant(string|int|null $valeur): BigDecimal
    {
        return BigDecimal::of((string) ($valeur ?? '0'))->toScale(2);
    }

    public static function indicateur(string $ventes, string $autres, string $reductions, string $charges): string
    {
        return (string) self::montant($ventes)->plus(self::montant($autres))
            ->minus(self::montant($reductions))->minus(self::montant($charges))->toScale(2);
    }

    public static function nomType(string $type): string
    {
        return match ($type) {
            'charge' => 'Charge d’exercice',
            'autre_produit' => 'Autre produit',
            'reduction_ventes_ht' => 'Réduction de ventes HT',
            default => 'Écriture',
        };
    }
}
