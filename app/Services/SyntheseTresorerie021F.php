<?php
declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Les recettes V2 sont réparties par statut : seuls les crédits déclarés sont
 * comparés aux dépenses déclarées. Ce net n'est PAS un solde bancaire certifié.
 */
final class SyntheseTresorerie021F
{
    public function lire(int $societe, string $du, string $au): array
    {
        $base = DB::table('decaissements_021f')
            ->where('societe_id',$societe)->where('statut','actif')
            ->whereBetween('date_paiement',[$du,$au]);
        $depenses = (clone $base)->selectRaw('COUNT(*) AS nombre')
            ->selectRaw('COALESCE(SUM(montant),0) AS montant')
            ->selectRaw('COALESCE(SUM(CASE WHEN compte_id IS NULL THEN montant ELSE 0 END),0) AS sans_compte')
            ->first();
        $categories = (clone $base)->select('categorie')
            ->selectRaw('COUNT(*) AS nombre, COALESCE(SUM(montant),0) AS montant')
            ->groupBy('categorie')->orderByDesc('montant')->get();
        $encaissements = DB::table('encaissements')->where('societe_id',$societe)
            ->whereBetween('date_encaissement',[$du,$au])->selectRaw(
                "COALESCE(SUM(CASE WHEN statut = 'credite' THEN montant ELSE 0 END),0) AS credites"
            )->selectRaw(
                "COALESCE(SUM(CASE WHEN statut = 'recu_non_depose' THEN montant ELSE 0 END),0) AS non_deposes"
            )->selectRaw(
                "COALESCE(SUM(CASE WHEN statut = 'depose' THEN montant ELSE 0 END),0) AS deposes"
            )->first();
        $entrees = (string) $encaissements->credites;
        $sorties = (string) $depenses->montant;
        return [
            'entrees_creditees'=>$entrees,
            'encaissements_non_deposes'=>(string)$encaissements->non_deposes,
            'encaissements_deposes'=>(string)$encaissements->deposes,
            'sorties'=>$sorties,
            'nombre_sorties'=>(int)$depenses->nombre,
            'sans_compte'=>(string)$depenses->sans_compte,
            'net_indicatif'=>JournalDecaissements021F::netIndicatif($entrees,$sorties),
            'categories'=>$categories,
        ];
    }
}
