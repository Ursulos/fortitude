<?php
declare(strict_types=1);

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * Intègre les devis commerciaux natifs (025) au calcul de performance 021K, à côté des devis et proformas historiques.
 * - Cohorte « devis » : devis émis (envoyé, accepté, refusé) datés de la période, état actuel (même convention que la V2).
 * - Production signée : devis acceptés dont la DATE D'ACCEPTATION tombe dans la période (HT) = équivalent d'une proforma validée.
 * - Attribution : commercial explicite du devis ; sans commercial, le document est « non attribué » (jamais imputé par défaut).
 * - Filtre d'agence : agence du client ; sans client, le devis est exclu d'un filtre d'agence (même règle que les prospects).
 */
final class PerformanceDevisNatifs026
{
    /**
     * @param array<int, object> $lignes lignes par commercial (objets modifiés en place)
     * @param array<string, int> $nonAttribues
     */
    public static function integrer(int $societe, string $debut, string $fin, ?int $agence, array $lignes, array &$nonAttribues): void
    {
        foreach (self::cohorte($societe, $debut, $fin, $agence) as $r) {
            $id = $r->vendeur === null ? null : (int) $r->vendeur;
            if ($id !== null && isset($lignes[$id])) {
                $lignes[$id]->devis += (int) $r->n;
                $lignes[$id]->devis_valides += (int) $r->acceptes;
            } else {
                $nonAttribues['devis'] += (int) $r->n;
            }
        }
        foreach (self::signes($societe, $debut, $fin, $agence) as $r) {
            $id = $r->vendeur === null ? null : (int) $r->vendeur;
            if ($id !== null && isset($lignes[$id])) {
                $lignes[$id]->natifs_acceptes += (int) $r->n;
                $lignes[$id]->natifs_ht = self::plus((string) $lignes[$id]->natifs_ht, (string) $r->ht);
            } else {
                $nonAttribues['proformas'] += (int) $r->n;
            }
        }
        foreach (self::recurrent($societe, $debut, $fin, $agence) as $r) {
            $id = $r->vendeur === null ? null : (int) $r->vendeur;
            if ($id !== null && isset($lignes[$id])) {
                $lignes[$id]->natifs_recurrent = self::plus((string) $lignes[$id]->natifs_recurrent, (string) $r->mensuel);
            }
        }
    }

    /**
     * Ajoute la production signée native à la série mensuelle de la V2.
     *
     * @param iterable<object> $mensuels objets {mois, annee, montant}
     * @return list<object>
     */
    public static function fusionnerMensuels(iterable $mensuels, int $societe, string $debut, string $fin, ?int $agence): array
    {
        $parMois = [];
        foreach ($mensuels as $m) {
            $parMois[sprintf('%04d-%02d', $m->annee, $m->mois)] = (object) ['mois' => (int) $m->mois, 'annee' => (int) $m->annee, 'montant' => (string) $m->montant];
        }
        $natifs = self::base($societe, $agence)->where('d.statut', 'accepte')->whereBetween('d.date_decision', [$debut, $fin])
            ->selectRaw('YEAR(d.date_decision) AS annee, MONTH(d.date_decision) AS mois, SUM(d.total_ht) AS montant')
            ->groupByRaw('YEAR(d.date_decision), MONTH(d.date_decision)')->get();
        foreach ($natifs as $r) {
            $cle = sprintf('%04d-%02d', $r->annee, $r->mois);
            $parMois[$cle] ??= (object) ['mois' => (int) $r->mois, 'annee' => (int) $r->annee, 'montant' => '0.00'];
            $parMois[$cle]->montant = self::plus((string) $parMois[$cle]->montant, (string) $r->montant);
        }
        ksort($parMois);
        return array_values($parMois);
    }

    private static function base(int $societe, ?int $agence)
    {
        $q = DB::table('devis_commerciaux_025 as d')
            ->leftJoin('clients as c', static function ($j): void {
                $j->on('c.id', '=', 'd.client_id')->on('c.societe_id', '=', 'd.societe_id');
            })->where('d.societe_id', $societe);
        if ($agence !== null) {
            $q->where('c.agence_id', $agence);
        }
        return $q;
    }

    private static function cohorte(int $societe, string $debut, string $fin, ?int $agence)
    {
        return self::base($societe, $agence)->whereBetween('d.date_devis', [$debut, $fin])
            ->whereIn('d.statut', ['envoye', 'accepte', 'refuse'])
            ->selectRaw("d.commercial_id AS vendeur, COUNT(*) AS n, SUM(CASE WHEN d.statut = 'accepte' THEN 1 ELSE 0 END) AS acceptes")
            ->groupBy('d.commercial_id')->get();
    }

    private static function signes(int $societe, string $debut, string $fin, ?int $agence)
    {
        return self::base($societe, $agence)->where('d.statut', 'accepte')->whereBetween('d.date_decision', [$debut, $fin])
            ->selectRaw('d.commercial_id AS vendeur, COUNT(*) AS n, SUM(d.total_ht) AS ht')->groupBy('d.commercial_id')->get();
    }

    private static function recurrent(int $societe, string $debut, string $fin, ?int $agence)
    {
        return self::base($societe, $agence)->join('lignes_devis_commerciaux_025 as l', 'l.devis_id', '=', 'd.id')
            ->where('d.statut', 'accepte')->whereBetween('d.date_decision', [$debut, $fin])
            ->selectRaw("d.commercial_id AS vendeur, SUM(CASE l.frequence WHEN 'mensuel' THEN l.total_ht WHEN 'trimestriel' THEN l.total_ht / 3 WHEN 'annuel' THEN l.total_ht / 12 ELSE 0 END) AS mensuel")
            ->groupBy('d.commercial_id')->get();
    }

    private static function plus(string $a, string $b): string
    {
        return (string) BigDecimal::of($a)->plus($b)->toScale(2, RoundingMode::HalfUp);
    }
}
