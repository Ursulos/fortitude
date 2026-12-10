<?php
declare(strict_types=1);

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

final class Montant
{
    public static function tva(string $montantHt, string $taux): string
    {
        return (string) BigDecimal::of($montantHt)->multipliedBy($taux)
            ->toScale(2, RoundingMode::HalfUp);
    }

    public static function addition(string $a, string $b): string
    {
        return (string) BigDecimal::of($a)->plus($b)->toScale(2);
    }

    public static function afficher(string|int|null $montant): string
    {
        $valeur = (string) BigDecimal::of($montant ?? '0')->toScale(0, RoundingMode::HalfUp);
        $groupes = preg_replace('/\B(?=(\d{3})+(?!\d))/', "\u{202F}", $valeur);

        return ($groupes ?? $valeur).' Ar';
    }
}
