<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\IndicateursDirection021L as I;
use Illuminate\Support\Facades\DB;

/**
 * Tableau de bord de direction : lecture uniquement, chaque source limitée à la société.
 * Les flux TTC, production HT, créances à date et résultat partiel sont séparés.
 */
final class PilotageDirection021L
{
    public function __construct(
        private readonly PerformanceCommerciale021K $commercial,
        private readonly CompteResultat021H $resultat,
        private readonly SyntheseTresorerie021F $tresorerie,
        private readonly StockMateriel021I $stock,
    ) {}

    public function lire(int $societe,int $annee): array
    {
        $debut=sprintf('%04d-01-01',$annee);
        $fin=sprintf('%04d-12-31',$annee);
        $precedent=sprintf('%04d-01-01',$annee-1);
        $precedentFin=sprintf('%04d-12-31',$annee-1);
        $factures=DB::table('factures')->where('societe_id',$societe)->where('origine','facture');
        $factureHt=(string)(clone $factures)->whereBetween('date_facture',[$debut,$fin])->sum('montant_ht');
        $facturePrec=(string)(clone $factures)->whereBetween('date_facture',[$precedent,$precedentFin])->sum('montant_ht');
        $groupesMois=(clone $factures)->whereBetween('date_facture',[$debut,$fin])
            ->selectRaw('MONTH(date_facture) AS mois, COALESCE(SUM(montant_ht),0) AS ht')
            ->groupByRaw('MONTH(date_facture)')->get()->keyBy('mois');
        $mois=[];
        for ($m=1;$m<=12;$m++) {
            $mois[]=['numero'=>$m,'label'=>sprintf('%02d',$m),'ht'=>(string)($groupesMois->get($m)->ht??'0.00')];
        }
        $tres=$this->tresorerie->lire($societe,$debut,$fin);
        $creances=DB::table('v_recouvrement_clients')->where('societe_id',$societe)
            ->selectRaw('COALESCE(SUM(impaye_echu),0) AS impaye_echu')
            ->selectRaw('COALESCE(SUM(total_du),0) AS total_du')->first();
        $res=$this->resultat->lire($societe,$annee);
        $ventes=$this->commercial->lire($societe,sprintf('%04d-01',$annee),sprintf('%04d-12',$annee),null);
        $stock=$this->stock->inventaire($societe);
        $installe=$this->stock->materielClients($societe);
        $alerte=0;
        $sansPrix=0;
        $stockVal='0.00';
        foreach ($stock as $article) {
            if ((bool)$article->actif && (float)$article->disponible <= (float)($article->seuil_alerte??-1)) { $alerte++; }
            if ($article->prix_achat === null && (float)$article->disponible > 0) { $sansPrix++; }
            if ($article->prix_achat !== null && (float)$article->disponible > 0) {
                $stockVal=I::ajouter($stockVal,I::produit((string)$article->disponible,(string)$article->prix_achat));
            }
        }
        $quantiteInstallee='0.00';
        foreach($installe as $article) { $quantiteInstallee=I::ajouter($quantiteInstallee,(string)$article->installe); }
        $resiliations=DB::table('dossiers_resiliation_021j')->where('societe_id',$societe)
            ->where('nature','resiliation')->whereIn('statut',['validee','cloturee'])
            ->whereBetween('date_effet',[$debut,$fin])->count();
        $dossiersRestitution=DB::table('dossiers_resiliation_021j')->where('societe_id',$societe)
            ->whereIn('nature',['resiliation','retrait'])->where('statut','validee')->count();
        $tickets=DB::table('tickets_services')->where('societe_id',$societe)
            ->whereIn('statut',['ouvert','en_cours'])->count();
        $commerciaux=$ventes['rows'];
        usort($commerciaux,static fn(object $a,object $b): int => (float)$b->proformas_ht + (float)$b->natifs_ht <=> (float)$a->proformas_ht + (float)$a->natifs_ht);
        $productionTotale='0.00';
        foreach($ventes['months'] as $m){$productionTotale=I::ajouter($productionTotale,(string)$m['montant']);}
        return [
            'annee'=>$annee,'mois'=>$mois,'facture_ht'=>I::ajouter('0.00',$factureHt),
            'facture_precedent_ht'=>I::ajouter('0.00',$facturePrec),
            'variation_facture'=>I::variation($factureHt,$facturePrec),
            'encaisse_credite'=>(string)$tres['entrees_creditees'],'decaisse_ttc'=>(string)$tres['sorties'],
            'impaye_echu'=>(string)$creances->impaye_echu,'total_du'=>(string)$creances->total_du,
            'resultat_provisoire'=>(string)$res['total']['indicateur'],
            'factures_fournisseur_non_classees'=>(int)$res['fournisseursSansClassement'],
            'avoirs_non_classes'=>(int)$res['avoirsSansClassement'],
            'production_validee_ht'=>$productionTotale,
            'production_attribuee_ht'=>$ventes['total_attribue'],
            'proformas_non_attribuees'=>(int)$ventes['non_attribues']['proformas'],
            'recurrent_expose_mensuel'=>$ventes['recurrent_perdu'],
            'resiliations'=>(int)$resiliations,'dossiers_restitution'=>(int)$dossiersRestitution,
            'articles_alerte'=>$alerte,'stock_valeur_indicative'=>$stockVal,
            'articles_sans_prix'=>$sansPrix,'materiel_installe'=>$quantiteInstallee,
            'tickets_ouverts'=>(int)$tickets,'commerciaux'=>array_slice($commerciaux,0,8),
        ];
    }
}
