<?php
declare(strict_types=1);

namespace App\Services;

use Brick\Math\BigDecimal;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * Complément lecture seule aux statistiques 009. Flux comptables sur leurs dates respectives.
 * Aucun paiement ne change d'exercice ; les délais sont analysés uniquement si la facture
 * d'origine est retrouvée par (societe_id, numero) et qu'elle n'est pas une reprise Sage.
 */
final class StatistiquesPeriode021D
{
    public function analyser(int $societe, array $rapport): array
    {
        $du = (string) $rapport['du'];
        $au = (string) $rapport['au'];
        $precedent = self::periodePrecedente($du, $au);

        $ancienne = [
            'encaisse' => $this->total(DB::table('encaissements')
                ->where('societe_id', $societe)
                ->where('statut', '<>', 'rejete')
                ->whereBetween('date_encaissement', [$precedent['du'], $precedent['au']]), 'montant'),
            'facture' => $this->total(DB::table('factures')
                ->where('societe_id', $societe)
                ->where('origine', 'facture')
                ->whereBetween('date_facture', [$precedent['du'], $precedent['au']]), 'montant_ht + tva'),
            'avoir' => $this->total(DB::table('avoirs')
                ->where('societe_id', $societe)
                ->whereBetween('date_avoir', [$precedent['du'], $precedent['au']]), 'montant'),
        ];

        // Calendrier complet, y compris les mois sans mouvement (zéro visible).
        $mois = [];
        $curseur = (new DateTimeImmutable($du, new DateTimeZone('UTC')))->modify('first day of this month');
        $dernierMois = (new DateTimeImmutable($au, new DateTimeZone('UTC')))->modify('first day of this month');
        while ($curseur <= $dernierMois) {
            $cle = $curseur->format('Y-m');
            $mois[$cle] = ['cle'=>$cle,'encaisse'=>'0.00','facture'=>'0.00','avoir'=>'0.00'];
            $curseur = $curseur->modify('+1 month');
        }
        // Agrégats mensuels SQL : ne jamais transférer la liste des écritures au navigateur.
        foreach (['encaisse' => ['encaissements','date_encaissement','montant'],
                  'facture' => ['factures','date_facture','montant_ht + tva'],
                  'avoir' => ['avoirs','date_avoir','montant']] as $type => [$table,$colonne,$expression]) {
            $q = DB::table($table)->where('societe_id', $societe)
                ->whereBetween($colonne, [$du,$au]);
            if ($type === 'encaisse') {
                $q->where('statut','<>','rejete');
            } elseif ($type === 'facture') {
                $q->where('origine','facture');
            }
            $lignes = $q->selectRaw("YEAR($colonne) AS annee, MONTH($colonne) AS mois")
                ->selectRaw("COALESCE(SUM($expression),0) AS total")
                ->groupByRaw("YEAR($colonne), MONTH($colonne)")->get();
            foreach ($lignes as $ligne) {
                $cle = sprintf('%04d-%02d', $ligne->annee, $ligne->mois);
                $mois[$cle] ??= ['cle'=>$cle, 'encaisse'=>'0.00','facture'=>'0.00','avoir'=>'0.00'];
                $mois[$cle][$type] = self::decimal($ligne->total);
            }
        }
        ksort($mois, SORT_STRING);

        // Un encaissement n'est joint qu'à une facture du même numéro ET de la même société.
        // UNIQUE(societe_id, numero) garantit l'absence de multiplication des règlements.
        $groupes = DB::table('encaissements as e')
            ->leftJoin('factures as f', static function ($join): void {
                $join->on('f.societe_id','=','e.societe_id')
                    ->on('f.numero','=','e.numero_facture')
                    ->where('f.origine','=','facture');
            })
            ->where('e.societe_id',$societe)
            ->whereBetween('e.date_encaissement',[$du,$au])
            ->where('e.statut','<>','rejete')
            ->selectRaw("CASE WHEN f.id IS NULL THEN 'sans_facture' "
                . "WHEN DATEDIFF(e.date_encaissement,f.date_facture) < 0 THEN 'avant_facture' "
                . "WHEN DATEDIFF(e.date_encaissement,f.date_facture) <= 30 THEN '0_30' "
                . "WHEN DATEDIFF(e.date_encaissement,f.date_facture) <= 60 THEN '31_60' "
                . "ELSE 'plus_60' END AS tranche")
            ->selectRaw('COUNT(*) AS nombre, COALESCE(SUM(e.montant),0) AS montant')
            ->groupBy('tranche')->get();
        $delais = [];
        foreach (['0_30','31_60','plus_60','avant_facture','sans_facture'] as $cle) {
            $delais[$cle] = ['cle'=>$cle,'nombre'=>0,'montant'=>'0.00'];
        }
        foreach ($groupes as $ligne) {
            if (isset($delais[$ligne->tranche])) {
                $delais[$ligne->tranche] = [
                    'cle'=>$ligne->tranche, 'nombre'=>(int)$ligne->nombre,
                    'montant'=>self::decimal($ligne->montant),
                ];
            }
        }

        return self::presenter($rapport, $ancienne, $precedent, array_values($mois), array_values($delais));
    }

    /** Conserve exactement le nombre de jours pour une comparaison équitable. */
    public static function periodePrecedente(string $du, string $au): array
    {
        $utc = new DateTimeZone('UTC');
        $debut = DateTimeImmutable::createFromFormat('!Y-m-d',$du,$utc);
        $fin = DateTimeImmutable::createFromFormat('!Y-m-d',$au,$utc);
        if (!$debut || !$fin || $debut->format('Y-m-d') !== $du || $fin->format('Y-m-d') !== $au || $fin < $debut) {
            throw new \InvalidArgumentException('Dates de comparaison invalides.');
        }
        $jours = (int) $debut->diff($fin)->days + 1;
        return [
            'du'=>$debut->modify("-$jours days")->format('Y-m-d'),
            'au'=>$debut->modify('-1 day')->format('Y-m-d'),
            'jours'=>$jours,
        ];
    }

    /** Les pourcentages sont uniquement indicatifs, jamais des montants comptables. */
    public static function variation(string $courant, string $ancien): ?float
    {
        $base=(float)$ancien;
        if (abs($base)<0.00000001) { return null; }
        return round(100.0 * ((float)$courant-$base) / abs($base), 1);
    }

    public static function decimal(mixed $valeur): string
    {
        return (string) BigDecimal::of((string)($valeur ?? '0'))->toScale(2);
    }

    public static function delta(string $courant, string $ancien): string
    {
        return (string) BigDecimal::of($courant)->minus($ancien)->toScale(2);
    }

    public static function addition(string $a, string $b): string
    {
        return (string) BigDecimal::of($a)->plus($b)->toScale(2);
    }

    /** Recompose les éléments d'affichage sans changer le moteur comptable historique. */
    public static function presenter(array $rapport, array $ancienne, array $periode, array $mois, array $delais): array
    {
        $comparaison=[];
        foreach (['encaisse','facture','avoir'] as $cle) {
            $nouveau=self::decimal($rapport[$cle]['total']);
            $ancien=self::decimal($ancienne[$cle] ?? '0');
            $comparaison[$cle]=[
                'courant'=>$nouveau,'precedent'=>$ancien,
                'ecart'=>self::delta($nouveau,$ancien),
                'pourcentage'=>self::variation($nouveau,$ancien),
            ];
        }
        $semaines=[];
        $dernier=null;
        foreach ($rapport['semaines'] as $ligne) {
            $ligne['evolution_encaisse']= $dernier === null ? null : self::variation((string)$ligne['encaisse'],$dernier);
            $dernier=(string)$ligne['encaisse'];
            $semaines[]=$ligne;
        }
        $maximum=0.0;
        foreach ($mois as $ligne) {
            $maximum=max($maximum,(float)$ligne['encaisse'],(float)$ligne['facture']);
        }
        foreach ($mois as &$ligne) {
            $ligne['largeur_encaisse']=$maximum>0 ? round(100*(float)$ligne['encaisse']/$maximum,2) : 0;
            $ligne['largeur_facture']=$maximum>0 ? round(100*(float)$ligne['facture']/$maximum,2) : 0;
        }
        unset($ligne);
        $sommesMois=['encaisse'=>'0.00','facture'=>'0.00','avoir'=>'0.00'];
        foreach ($mois as $ligne) {
            foreach ($sommesMois as $cle => $valeur) {
                $sommesMois[$cle] = self::addition($valeur, $ligne[$cle]);
            }
        }
        $delaisTotal='0.00';
        foreach ($delais as $ligne) {
            $delaisTotal = self::addition($delaisTotal, $ligne['montant']);
        }
        $controles021d=[];
        foreach ($sommesMois as $cle=>$valeur) {
            $controles021d['ecart_mensuel_'.$cle] = self::delta($comparaison[$cle]['courant'],$valeur);
        }
        $controles021d['ecart_delais_encaisse'] = self::delta($comparaison['encaisse']['courant'],$delaisTotal);
        return compact('comparaison','periode','mois','delais','semaines','controles021d');
    }

    private function total($query, string $expression): string
    {
        return self::decimal($query->selectRaw("COALESCE(SUM($expression),0) AS total")->first()?->total);
    }
}
