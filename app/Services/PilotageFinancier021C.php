<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Indicateurs021C;
use Illuminate\Support\Facades\DB;

/**
 * Pilotage lecture seule de la société active.
 * Flux d'une année : facturation du millésime et règlements/avoirs imputés
 * au portefeuille correspondant, à date (pas les encaissements du calendrier).
 * Stock : créances impayées à la date de consultation, toutes années confondues.
 */
final class PilotageFinancier021C
{
    public function lire(int $societe, int $annee, ?int $agence): array
    {
        $du = sprintf('%04d-01-01', $annee);
        $au = sprintf('%04d-12-31', $annee);
        $date = now()->toDateString();
        $filtrerAgence = static function ($query) use ($agence) {
            return $agence === null ? $query : $query->where('c.agence_id', $agence);
        };

        // Une ligne par client : pas de multiplication des montants en joignant les factures.
        $portefeuille = DB::table('v_factures_calc')
            ->where('societe_id', $societe)->where('origine', 'facture')
            ->whereBetween('date_facture', [$du, $au])
            ->select('societe_id', 'client_id')
            ->selectRaw('COUNT(*) AS nombre_factures')
            ->selectRaw('COALESCE(SUM(ttc),0) AS facturation_ttc')
            ->selectRaw('COALESCE(SUM(ttc - avoirs_facture - credit_global_impute),0) AS facturation_nette')
            ->selectRaw('COALESCE(SUM(GREATEST(reste_net,0)),0) AS restant_cohorte')
            ->groupBy('societe_id', 'client_id');

        $agences = $filtrerAgence(DB::table('clients as c')
            ->leftJoin('agences as a', static function ($j): void {
                $j->on('a.id','=','c.agence_id')->on('a.societe_id','=','c.societe_id');
            })
            ->leftJoin('v_recouvrement_clients as v', static function ($j): void {
                $j->on('v.client_id','=','c.id')->on('v.societe_id','=','c.societe_id');
            })
            ->leftJoinSub($portefeuille, 'p', static function ($j): void {
                $j->on('p.client_id','=','c.id')->on('p.societe_id','=','c.societe_id');
            })
            ->where('c.societe_id', $societe)
            ->groupBy('c.agence_id', 'a.code', 'a.nom')
            ->select(['c.agence_id', 'a.code AS agence_code', 'a.nom AS agence_nom'])
            ->selectRaw('COUNT(c.id) AS nombre_clients')
            ->selectRaw('COALESCE(SUM(p.nombre_factures),0) AS nombre_factures')
            ->selectRaw('COALESCE(SUM(p.facturation_ttc),0) AS facturation_ttc')
            ->selectRaw('COALESCE(SUM(p.facturation_nette),0) AS facturation_nette')
            ->selectRaw('COALESCE(SUM(p.restant_cohorte),0) AS restant_cohorte')
            ->selectRaw('COALESCE(SUM(v.impaye_echu),0) AS impaye_echu')
            ->selectRaw('COALESCE(SUM(v.non_echu),0) AS non_echu')
            ->selectRaw('COALESCE(SUM(v.total_du),0) AS total_du')
            ->selectRaw('COALESCE(SUM(v.tranche_plus_60),0) AS plus_60')
            ->orderBy('a.nom')->get())->map(static function ($r): object {
                $r->taux_couverture = Indicateurs021C::tauxCouverture(
                    (float) $r->facturation_nette, (float) $r->restant_cohorte
                );
                return $r;
            });

        $derniereAction = DB::table('actions_recouvrement')
            ->where('societe_id', $societe)->select('societe_id', 'client_id')
            ->selectRaw('MAX(date_action) AS derniere_action')->groupBy('societe_id','client_id');

        $debiteurs = $filtrerAgence(DB::table('v_recouvrement_clients as v')
            ->join('clients as c', static function ($j): void {
                $j->on('c.id','=','v.client_id')->on('c.societe_id','=','v.societe_id');
            })
            ->leftJoin('recouvrement_dossiers as d', static function ($j): void {
                $j->on('d.client_id','=','v.client_id')->on('d.societe_id','=','v.societe_id');
            })
            ->leftJoinSub($derniereAction,'la',static function ($j): void {
                $j->on('la.client_id','=','v.client_id')->on('la.societe_id','=','v.societe_id');
            })
            ->where('v.societe_id',$societe)->where('v.total_du','>',0)
            ->select(['c.id AS client_id','c.code','c.nom','c.agence_id',
                'v.impaye_echu','v.non_echu','v.total_du','v.tranche_31_60','v.tranche_plus_60',
                'v.credit_client_disponible','d.prochaine_relance','d.promesse_date','la.derniere_action'])
            ->orderByDesc('v.total_du')->orderBy('c.nom')->limit(20)->get())
            ->map(static function ($r): object {
                $r->risque = Indicateurs021C::risque((float) $r->impaye_echu,
                    (float) $r->tranche_31_60, (float) $r->tranche_plus_60,
                    (float) $r->credit_client_disponible);
                return $r;
            });

        // Même définition du non-échu que la vue V2 : reste_net positif, échéance future.
        $facturesAvenir = $filtrerAgence(DB::table('v_factures_calc as f')
            ->join('clients as c', static function ($j): void {
                $j->on('c.id','=','f.client_id')->on('c.societe_id','=','f.societe_id');
            })
            ->where('f.societe_id',$societe)->where('f.reste_net','>',0)
            ->whereNotNull('f.echeance')->where('f.echeance','>=',$date));

        $tranches = (clone $facturesAvenir)
            ->selectRaw("CASE WHEN DATEDIFF(f.echeance,?) <= 7 THEN '0_7' WHEN DATEDIFF(f.echeance,?) <= 15 THEN '8_15' WHEN DATEDIFF(f.echeance,?) <= 30 THEN '16_30' ELSE 'plus_30' END AS horizon", [$date,$date,$date])
            ->selectRaw('COUNT(*) AS nombre, COALESCE(SUM(f.reste_net),0) AS montant')
            ->groupBy('horizon')->get()->keyBy('horizon');

        $factures = (clone $facturesAvenir)
            ->select(['f.id','f.numero','f.date_facture','f.echeance','f.reste_net','f.client_id','c.nom AS client_nom'])
            ->orderBy('f.echeance')->orderBy('f.id')->paginate(15)->withQueryString();

        $sansEcheance = $filtrerAgence(DB::table('v_factures_calc as f')
            ->join('clients as c', static function ($j): void {
                $j->on('c.id','=','f.client_id')->on('c.societe_id','=','f.societe_id');
            })
            ->where('f.societe_id',$societe)->where('f.reste_net','>',0)
            ->whereNull('f.echeance'))->count();

        return compact('agences','debiteurs','tranches','factures','sansEcheance','date');
    }
}
