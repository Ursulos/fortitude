<?php
declare(strict_types=1);

namespace App\Support;

/** Calculs d'affichage uniquement : les soldes restent déterminés par les vues V2. */
final class Indicateurs021C
{
    /** Somme exacte des DECIMAL MySQL, sans conversion monétaire en float. */
    public static function somme(iterable $lignes, string $champ): string
    {
        $total = \Brick\Math\BigDecimal::of('0.00');
        foreach ($lignes as $ligne) {
            $total = $total->plus((string) ($ligne->{$champ} ?? '0'));
        }
        return (string) $total->toScale(2, \Brick\Math\RoundingMode::HALF_UP);
    }

    public static function trancheEcheance(int $jours): string
    {
        if ($jours < 0) { return 'echu'; }
        if ($jours <= 7) { return '0_7'; }
        if ($jours <= 15) { return '8_15'; }
        if ($jours <= 30) { return '16_30'; }
        return 'plus_30';
    }

    public static function tauxCouverture(float $net, float $restant): ?float
    {
        if ($net <= 0) { return null; }
        return min(100.0, max(0.0, 100.0 * ($net - $restant) / $net));
    }

    public static function risque(float $echu, float $trente, float $soixante, float $credit = 0): string
    {
        if ($echu <= 0) { return $credit > 0 ? 'credit_client' : 'a_jour'; }
        if ($soixante > 0 && $soixante * 2 >= $echu) { return 'critique'; }
        if ($soixante > 0) { return 'eleve'; }
        if ($trente > 0) { return 'moyen'; }
        return 'faible';
    }
}
