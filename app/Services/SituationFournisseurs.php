<?php
declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class SituationFournisseurs
{
    /**
     * Les statuts sont calculés sur les dates du jour côté application.
     * Le délai de la facture prime sur le délai configuré de la société.
     */
    public function requete(int $societe, string $aujourdhui): Builder
    {
        $dateEcheance = 'DATE_ADD(f.date_facture, INTERVAL COALESCE(f.delai_jours, s.delai_fournisseur_jours) DAY)';
        $reste = '(f.montant_ttc - f.montant_paye)';
        $statut = "CASE WHEN {$reste} <= 0 THEN 'solde' "
            ."WHEN {$dateEcheance} < ? THEN 'en_retard' "
            ."WHEN {$dateEcheance} <= DATE_ADD(?, INTERVAL s.alerte_fournisseur_jours DAY) "
            ."THEN 'echeance_proche' ELSE 'a_jour' END";

        return DB::table('fournisseurs_factures as f')
            ->join('societes as s', 's.id', '=', 'f.societe_id')
            ->leftJoin('agences as a', static function ($jointure): void {
                $jointure->on('a.id', '=', 'f.agence_id')->on('a.societe_id', '=', 'f.societe_id');
            })
            ->where('f.societe_id', $societe)
            ->select(['f.*', 'a.nom as agence_nom'])
            ->selectRaw("{$dateEcheance} AS echeance")
            ->selectRaw("{$reste} AS reste_payer")
            ->selectRaw("{$statut} AS statut", [$aujourdhui, $aujourdhui]);
    }
}
