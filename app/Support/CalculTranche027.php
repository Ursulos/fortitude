<?php
declare(strict_types=1);

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Facturation par tranches des lignes ponctuelles d'un devis, en décimal exact.
 * La TVA de chaque tranche est la part du total proportionnelle au HT cumulé facturé, arrondie sur le CUMUL :
 * la dernière tranche (solde) rétablit exactement le total de TVA du devis, sans dérive d'arrondi.
 */
final class CalculTranche027
{
    public const MAX_TRANCHES = 12;

    /** Montant HT d'un acompte exprimé en pourcentage du total ponctuel HT (arrondi au centime, demi supérieur). */
    public static function htDepuisPourcentage(string $totalHt, string $pourcent): string
    {
        return (string) BigDecimal::of($totalHt)->multipliedBy($pourcent)->dividedBy('100', 2, RoundingMode::HalfUp);
    }

    /** TVA de la tranche qui porte le HT facturé cumulé à $factureHtApres. */
    public static function tva(string $totalHt, string $totalTva, string $factureHtApres, string $factureTvaAvant): string
    {
        $apres = BigDecimal::of($factureHtApres);
        if ($apres->isGreaterThanOrEqualTo($totalHt)) {
            $cumul = BigDecimal::of($totalTva)->toScale(2);
        } else {
            $cumul = BigDecimal::of($totalTva)->multipliedBy($apres)->dividedBy($totalHt, 2, RoundingMode::HalfUp);
        }
        $tranche = $cumul->minus($factureTvaAvant);
        return (string) ($tranche->isNegative() ? BigDecimal::zero()->toScale(2) : $tranche->toScale(2));
    }

    /** « solde » si la tranche épuise le reste, sinon « acompte » pour la première et « intermediaire » ensuite. */
    public static function nature(string $resteHtAvant, string $trancheHt, int $rang): string
    {
        if (BigDecimal::of($trancheHt)->isEqualTo($resteHtAvant)) {
            return 'solde';
        }
        return $rang === 1 ? 'acompte' : 'intermediaire';
    }
}
