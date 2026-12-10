<?php
declare(strict_types=1);

namespace App\Services;

use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

final class RapprochementFinancier
{
    /** @return array<string, string|int> */
    public function totauxAnnuels(int $societeId, int $annee): array
    {
        $debut = sprintf('%04d-01-01', $annee);
        $fin = sprintf('%04d-12-31', $annee);
        $factures = DB::table('factures')
            ->where('societe_id', $societeId)->where('origine', 'facture')
            ->whereBetween('date_facture', [$debut, $fin]);

        $chiffres = (clone $factures)
            ->selectRaw('COUNT(*) AS nombre, COALESCE(SUM(montant_ht + tva), 0) AS total')
            ->first();

        $avoirsImputes = DB::table('v_factures_calc')
            ->where('societe_id', $societeId)->where('origine', 'facture')
            ->whereBetween('date_facture', [$debut, $fin])
            ->selectRaw('COALESCE(SUM(avoirs_facture + credit_global_impute), 0) AS total')
            ->value('total');

        $encaissements = DB::table('encaissements')
            ->where('societe_id', $societeId)
            ->where('statut', '<>', 'rejete')
            ->whereBetween('date_encaissement', [$debut, $fin])
            ->selectRaw('COALESCE(SUM(montant), 0) AS total')
            ->value('total');

        // Encaissements, toutes dates confondues, attribués à une facture émise pendant N.
        $encaisseSurFactures = DB::table('encaissements as e')
            ->join('factures as f', static function ($join): void {
                $join->on('f.societe_id', '=', 'e.societe_id')
                    ->on('f.numero', '=', 'e.numero_facture');
            })
            ->where('e.societe_id', $societeId)
            ->where('e.statut', '<>', 'rejete')
            ->where('f.origine', 'facture')
            ->whereBetween('f.date_facture', [$debut, $fin])
            ->selectRaw('COALESCE(SUM(e.montant), 0) AS total')
            ->value('total');

        $reprises = DB::table('factures')
            ->where('societe_id', $societeId)->where('origine', 'reprise_solde')
            ->whereBetween('date_facture', [$debut, $fin])
            ->selectRaw('COUNT(*) AS nombre, COALESCE(SUM(montant_ht + tva), 0) AS total')
            ->first();

        $brut = $this->decimal($chiffres?->total);
        $imputes = $this->decimal($avoirsImputes);
        $net = (string) BigDecimal::of($brut)->minus($imputes)->toScale(2);

        return [
            'nombre_factures' => (int) ($chiffres?->nombre ?? 0),
            'facture_ttc' => $brut,
            'avoirs_imputes' => $imputes,
            'facture_net' => $net,
            'encaisse_annee' => $this->decimal($encaissements),
            'encaisse_sur_factures' => $this->decimal($encaisseSurFactures),
            'nombre_reprises' => (int) ($reprises?->nombre ?? 0),
            'reprises_ttc' => $this->decimal($reprises?->total),
        ];
    }

    /** @return array<string, string> */
    public function situation(int $societeId): array
    {
        $ligne = DB::table('v_recouvrement_clients')
            ->where('societe_id', $societeId)
            ->selectRaw('COALESCE(SUM(impaye_echu), 0) AS echu')
            ->selectRaw('COALESCE(SUM(non_echu), 0) AS non_echu')
            ->selectRaw('COALESCE(SUM(total_du), 0) AS total_du')
            ->selectRaw('COALESCE(SUM(tranche_0_30), 0) AS tranche_0_30')
            ->selectRaw('COALESCE(SUM(tranche_31_60), 0) AS tranche_31_60')
            ->selectRaw('COALESCE(SUM(tranche_plus_60), 0) AS tranche_plus_60')
            ->selectRaw('COALESCE(SUM(credit_client_disponible), 0) AS credit')
            ->first();

        $res = [];
        foreach (['echu','non_echu','total_du','tranche_0_30','tranche_31_60','tranche_plus_60','credit'] as $cle) {
            $res[$cle] = $this->decimal($ligne->{$cle} ?? null);
        }
        $res['ecart_total'] = $this->difference($res['total_du'], $this->somme([$res['echu'], $res['non_echu']]));
        $res['ecart_tranches'] = $this->difference($res['echu'], $this->somme([
            $res['tranche_0_30'], $res['tranche_31_60'], $res['tranche_plus_60'],
        ]));

        return $res;
    }

    /** @return array<string, int> */
    public function anomalies(int $societeId): array
    {
        $sansFacture = DB::table('encaissements as e')
            ->where('e.societe_id', $societeId)
            ->whereNotNull('e.numero_facture')
            ->whereNotExists(static function ($q): void {
                $q->selectRaw('1')->from('factures as f')
                    ->whereColumn('f.societe_id', 'e.societe_id')
                    ->whereColumn('f.numero', 'e.numero_facture');
            })->count();

        $paiementsNonRattaches = DB::table('encaissements')
            ->where('societe_id', $societeId)->whereNull('numero_facture')->count();

        $avoirsSansFacture = DB::table('avoirs as a')
            ->where('a.societe_id', $societeId)->whereNotNull('a.facture_numero')
            ->whereNotExists(static function ($q): void {
                $q->selectRaw('1')->from('factures as f')
                    ->whereColumn('f.societe_id', 'a.societe_id')
                    ->whereColumn('f.numero', 'a.facture_numero');
            })->count();

        $clientsIncoherents = DB::table('factures as f')
            ->join('clients as c', 'c.id', '=', 'f.client_id')
            ->where('f.societe_id', $societeId)
            ->whereColumn('c.societe_id', '<>', 'f.societe_id')
            ->count();

        return [
            'encaissements_sans_facture' => $sansFacture,
            'encaissements_non_rattaches' => $paiementsNonRattaches,
            'avoirs_sans_facture' => $avoirsSansFacture,
            'factures_client_autre_societe' => $clientsIncoherents,
        ];
    }

    /** @param array<string, string> $references @param array<string, string> $valeurs
     *  @return array<string, array{reference: string, application: string, ecart: string}>
     */
    public function comparer(array $references, array $valeurs): array
    {
        $resultats = [];
        foreach ($references as $cle => $reference) {
            if ($reference === '') {
                continue;
            }
            $referenceNormalisee = $this->decimal($reference);
            $resultats[$cle] = [
                'reference' => $referenceNormalisee,
                'application' => $valeurs[$cle],
                'ecart' => $this->difference($valeurs[$cle], $referenceNormalisee),
            ];
        }

        return $resultats;
    }

    private function decimal(mixed $valeur): string
    {
        return (string) BigDecimal::of((string) ($valeur ?? '0'))->toScale(2);
    }

    /** @param list<string> $valeurs */
    private function somme(array $valeurs): string
    {
        $total = BigDecimal::of('0');
        foreach ($valeurs as $valeur) {
            $total = $total->plus($valeur);
        }
        return (string) $total->toScale(2);
    }

    private function difference(string $a, string $b): string
    {
        return (string) BigDecimal::of($a)->minus($b)->toScale(2);
    }
}
