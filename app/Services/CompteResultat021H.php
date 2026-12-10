<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\ResultatGestion021H as R;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Résultat de gestion PARTIEL : ventes HT facturées + autres produits saisis
 * moins réductions HT saisies et charges HT constatées/saisies.
 * Pas d'assimilation des décaissements TTC aux charges, ni certification comptable.
 */
final class CompteResultat021H
{
    public const CATEGORIES = [
        'achat' => 'Achats et sous-traitance', 'personnel' => 'Personnel',
        'loyer' => 'Loyers et locaux', 'energie' => 'Énergie et télécoms',
        'administratif' => 'Administration', 'fiscal_hors_tva' => 'Impôts et taxes hors TVA',
        'financier' => 'Charges financières', 'amortissement' => 'Amortissements',
        'autre_charge' => 'Autres charges', 'autre_produit' => 'Autres produits',
        'avoir_ht' => 'Avoir / remise HT',
    ];

    public static function categoriePour(string $type): array
    {
        return match ($type) {
            'charge' => array_diff_key(self::CATEGORIES, array_flip(['autre_produit','avoir_ht'])),
            'autre_produit' => ['autre_produit'=>self::CATEGORIES['autre_produit']],
            'reduction_ventes_ht' => ['avoir_ht'=>self::CATEGORIES['avoir_ht']],
            default => [],
        };
    }

    public function lire(int $societe, int $annee): array
    {
        $du=sprintf('%04d-01-01',$annee); $au=sprintf('%04d-12-31',$annee);
        $lignesFactures=DB::table('factures')->where('societe_id',$societe)
            ->where('origine','facture')->whereBetween('date_facture',[$du,$au])
            ->selectRaw('MONTH(date_facture) AS mois, COALESCE(SUM(montant_ht),0) AS montant')
            ->groupByRaw('MONTH(date_facture)')->get();
        $journal=DB::table('ecritures_resultat_021h')->where('societe_id',$societe)
            ->where('statut','actif')->whereBetween('date_comptable',[$du,$au])
            ->selectRaw('MONTH(date_comptable) AS mois, type, categorie, COALESCE(SUM(montant_ht),0) AS montant')
            ->groupByRaw('MONTH(date_comptable), type, categorie')->get();
        $mois=[];
        for($m=1;$m<=12;$m++) {
            $mois[$m]=['mois'=>$m,'ventes'=>'0.00','autres'=>'0.00','reductions'=>'0.00','charges'=>'0.00','produits'=>'0.00','sorties'=>'0.00','indicateur'=>'0.00'];
        }
        foreach($lignesFactures as $f) {
            $m=(int)$f->mois;
            $mois[$m]['ventes']=(string) R::montant((string)$f->montant);
        }
        $categories=[];
        foreach($journal as $e) {
            $m=(int)$e->mois;
            $cle=match ($e->type) { 'charge'=>'charges', 'autre_produit'=>'autres', default=>'reductions' };
            $mois[$m][$cle]=(string)R::montant($mois[$m][$cle])->plus(R::montant((string)$e->montant))->toScale(2);
            if($e->type==='charge') {
                $cat=(string)$e->categorie;
                $categories[$cat]=(string)R::montant($categories[$cat]??'0')->plus(R::montant((string)$e->montant))->toScale(2);
            }
        }
        $total=['ventes'=>'0.00','autres'=>'0.00','reductions'=>'0.00','charges'=>'0.00'];
        foreach($mois as &$m) {
            foreach(array_keys($total) as $k) {
                $total[$k]=(string)R::montant($total[$k])->plus(R::montant($m[$k]))->toScale(2);
            }
            $m['produits']=(string)R::montant($m['ventes'])->plus(R::montant($m['autres']))->toScale(2);
            $m['sorties']=(string)R::montant($m['reductions'])->plus(R::montant($m['charges']))->toScale(2);
            $m['indicateur']=R::indicateur($m['ventes'],$m['autres'],$m['reductions'],$m['charges']);
        }
        unset($m);
        $total['indicateur']=R::indicateur($total['ventes'],$total['autres'],$total['reductions'],$total['charges']);

        // Contrôles de complétude : une pièce non rapprochée ne peut être assimilée à une charge HT.
        $fournisseursSansClassement=DB::table('fournisseurs_factures as f')
            ->leftJoin('ecritures_resultat_021h as j', static function ($join): void {
                $join->on('j.societe_id','=','f.societe_id')->on('j.source_id','=','f.id')
                    ->where('j.source_type','=','facture_fournisseur')->where('j.statut','=','actif');
            })->where('f.societe_id',$societe)->whereBetween('f.date_facture',[$du,$au])
            ->whereNull('j.id')->count('f.id');
        $avoirsSansClassement=DB::table('avoirs as a')
            ->leftJoin('ecritures_resultat_021h as j', static function ($join): void {
                $join->on('j.societe_id','=','a.societe_id')->on('j.source_id','=','a.id')
                    ->where('j.source_type','=','avoir_client')->where('j.statut','=','actif');
            })->where('a.societe_id',$societe)->whereBetween('a.date_avoir',[$du,$au])
            ->whereNull('j.id')->count('a.id');
        return compact('mois','total','categories','fournisseursSansClassement','avoirsSansClassement');
    }

    public function enregistrer(int $societe,array $donnees,?int $auteur): void
    {
        DB::transaction(function () use ($societe,$donnees,$auteur): void {
            $type=$donnees['type']; $source=$donnees['source_type']??'aucune';
            $id=isset($donnees['source_id']) ? (int)$donnees['source_id'] : null;
            $categorie=$donnees['categorie'];
            if(!array_key_exists($categorie,self::categoriePour($type))) {
                throw ValidationException::withMessages(['categorie'=>'Catégorie incohérente avec le type de l’écriture.']);
            }
            $unique=null;
            if($source==='facture_fournisseur' && $type==='charge' && $id) {
                if(!DB::table('fournisseurs_factures')->where('id',$id)->where('societe_id',$societe)->exists()) {
                    throw ValidationException::withMessages(['source_id'=>'Facture fournisseur absente de la société active.']);
                }
                $unique='F'.$id;
            } elseif($source==='avoir_client' && $type==='reduction_ventes_ht' && $id) {
                if(!DB::table('avoirs')->where('id',$id)->where('societe_id',$societe)->exists()) {
                    throw ValidationException::withMessages(['source_id'=>'Avoir absent de la société active.']);
                }
                $unique='A'.$id;
            } elseif($source!=='aucune' || $id!==null) {
                throw ValidationException::withMessages(['source_type'=>'La source doit correspondre au type et avoir un identifiant valide.']);
            }
            if($unique!==null && DB::table('ecritures_resultat_021h')->where('societe_id',$societe)
                ->where('source_active_unique',$unique)->exists()) {
                throw ValidationException::withMessages(['source_id'=>'Cette pièce possède déjà une écriture active.']);
            }
            DB::table('ecritures_resultat_021h')->insert([
                'societe_id'=>$societe,'date_comptable'=>$donnees['date_comptable'],
                'reference'=>$donnees['reference'],'type'=>$type,'categorie'=>$categorie,
                'libelle'=>$donnees['libelle'],'montant_ht'=>(string)R::montant((string)$donnees['montant_ht']),
                'reference_piece'=>$donnees['reference_piece']??null,
                'source_type'=>$source,'source_id'=>$id,'source_active_unique'=>$unique,
                'created_by'=>$auteur,'created_at'=>now(),'updated_at'=>now(),
            ]);
        });
    }

    public function annuler(int $societe,int $id,?int $auteur,string $motif): void
    {
        DB::transaction(function () use ($societe,$id,$auteur,$motif): void {
            $ligne=DB::table('ecritures_resultat_021h')->where('societe_id',$societe)
                ->where('id',$id)->lockForUpdate()->first();
            if(!$ligne || $ligne->statut!=='actif') { abort(404); }
            DB::table('ecritures_resultat_021h')->where('societe_id',$societe)->where('id',$id)->update([
                'statut'=>'annule','source_active_unique'=>null,'annule_par'=>$auteur,
                'annule_le'=>now(),'motif_annulation'=>$motif,'updated_at'=>now(),
            ]);
        });
    }
}
