<?php
declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Les prévisions sont manuelles et distinctes des écritures constatées V2.
 * Aucun taux de probabilité implicite ni projection de solde bancaire.
 */
final class TableauTresorerie
{
    /** @return array<int, array{entrees: string, sorties: string, net: string}> */
    public function horizons(int $societe, ?CarbonImmutable $date = null): array
    {
        $debut = ($date ?? CarbonImmutable::today())->startOfDay();
        $resultat = [];
        foreach ([7, 30, 90] as $jours) {
            $ligne = DB::table('previsions_tresorerie')
                ->where('societe_id', $societe)->where('statut', 'active')
                ->whereBetween('date_prevue', [
                    $debut->toDateString(), $debut->addDays($jours - 1)->toDateString(),
                ])
                ->selectRaw("COALESCE(SUM(CASE WHEN sens = 'entree' THEN montant_previsionnel ELSE 0 END), 0) AS entrees")
                ->selectRaw("COALESCE(SUM(CASE WHEN sens = 'sortie' THEN montant_previsionnel ELSE 0 END), 0) AS sorties")
                ->selectRaw("COALESCE(SUM(CASE WHEN sens = 'entree' THEN montant_previsionnel ELSE -montant_previsionnel END), 0) AS net")
                ->first();
            $resultat[$jours] = [
                'entrees' => (string) $ligne->entrees,
                'sorties' => (string) $ligne->sorties,
                'net' => (string) $ligne->net,
            ];
        }
        return $resultat;
    }

    /** @return array{encaissements: string, non_deposes: string, dette_fournisseurs: string, previsions_en_retard: int} */
    public function constat(int $societe, ?CarbonImmutable $date = null): array
    {
        $jour = ($date ?? CarbonImmutable::today())->startOfDay();
        $debut = $jour->subDays(29)->toDateString();
        $fin = $jour->toDateString();
        $encaissements = DB::table('encaissements')->where('societe_id', $societe)
            ->whereBetween('date_encaissement', [$debut, $fin])
            ->where('statut', '<>', 'rejete')
            ->selectRaw('COALESCE(SUM(montant), 0) AS total')
            ->selectRaw("COALESCE(SUM(CASE WHEN statut = 'recu_non_depose' THEN montant ELSE 0 END), 0) AS non_deposes")
            ->first();
        $dette = DB::table('fournisseurs_factures')->where('societe_id', $societe)
            ->selectRaw('COALESCE(SUM(GREATEST(montant_ttc - montant_paye, 0)), 0) AS reste')
            ->first()->reste;
        $retard = DB::table('previsions_tresorerie')->where('societe_id', $societe)
            ->where('statut', 'active')->whereDate('date_prevue', '<', $fin)->count();
        return [
            'encaissements' => (string) $encaissements->total,
            'non_deposes' => (string) $encaissements->non_deposes,
            'dette_fournisseurs' => (string) $dette,
            'previsions_en_retard' => $retard,
        ];
    }
}
