<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\IndicateursCommerciaux021K as I;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Reporting de la société active : aucune attribution financière déduite du seul client. */
final class PerformanceCommerciale021K
{
    private const SOURCES = [
        'prospect'=>'prospects','opportunite'=>'opportunites','devis'=>'devis',
        'proforma'=>'proformas','contrat'=>'contrats_clients',
    ];

    private static function journal(int $societe, string $action, string $objetType, ?int $objetId, mixed $avant, mixed $apres, ?int $user): void
    {
        DB::table('journal_performance_021k')->insert([
            'societe_id'=>$societe,'action'=>$action,'objet_type'=>$objetType,'objet_id'=>$objetId,
            'avant'=>$avant===null?null:json_encode($avant,JSON_THROW_ON_ERROR),
            'apres'=>$apres===null?null:json_encode($apres,JSON_THROW_ON_ERROR),
            'created_by'=>$user,'created_at'=>now(),
        ]);
    }

    public function objectif(int $societe, array $d, ?int $user): void
    {
        $this->verifierCommercial($societe,(int)$d['commercial_id']);
        [$debut] = I::dates($d['periode'],$d['periode']);
        DB::transaction(static function () use ($societe,$d,$user,$debut): void {
            $existe = DB::table('objectifs_commerciaux_021k')
                ->where('societe_id',$societe)->where('commercial_id',$d['commercial_id'])
                ->where('periode_debut',$debut)->lockForUpdate()->first();
            $valeurs = [
                'objectif_proformas_ht'=>$d['objectif_proformas_ht'],
                'objectif_contrats'=>$d['objectif_contrats'],
                'objectif_visites'=>$d['objectif_visites'],
                'updated_by'=>$user,'updated_at'=>now(),
            ];
            if ($existe) {
                DB::table('objectifs_commerciaux_021k')->where('id',$existe->id)->update($valeurs);
            } else {
                DB::table('objectifs_commerciaux_021k')->insert($valeurs+[
                    'societe_id'=>$societe,'commercial_id'=>$d['commercial_id'],
                    'periode_debut'=>$debut,'created_by'=>$user,'created_at'=>now(),
                ]);
            }
            self::journal($societe,$existe?'objectif_modifie':'objectif_cree','objectif',
                (int)$d['commercial_id'],$existe,$valeurs+['periode_debut'=>$debut],$user);
        });
    }

    public function affecter(int $societe, string $type, int $source, int $commercial, ?int $user): void
    {
        if (!isset(self::SOURCES[$type])) { throw ValidationException::withMessages(['source_type'=>'Type de source invalide.']); }
        DB::transaction(function () use ($societe,$type,$source,$commercial,$user): void {
            $this->verifierCommercial($societe,$commercial);
            $document = DB::table(self::SOURCES[$type])->where('societe_id',$societe)
                ->where('id',$source)->first();
            if (!$document) { throw ValidationException::withMessages(['source_id'=>'Document introuvable dans cette société.']); }
            // Une référence avec un commercial V2 explicite n'est pas réattribuée silencieusement.
            if (in_array($type,['devis','proforma'],true) && $document->commercial_id !== null
                && (int)$document->commercial_id !== $commercial) {
                throw ValidationException::withMessages(['commercial_id'=>'Document déjà attribué à un commercial V2.']);
            }
            $cle = ['societe_id'=>$societe,'source_type'=>$type,'source_id'=>$source];
            $existe = DB::table('affectations_commerciales_021k')->where($cle)->lockForUpdate()->first();
            $valeurs=['commercial_id'=>$commercial,'updated_by'=>$user,'updated_at'=>now()];
            if ($existe) {
                DB::table('affectations_commerciales_021k')->where('id',$existe->id)->update($valeurs);
            } else {
                DB::table('affectations_commerciales_021k')->insert($cle+$valeurs+['created_by'=>$user,'created_at'=>now()]);
            }
            self::journal($societe,$existe?'attribution_modifiee':'attribution_creee',$type,$source,
                $existe,$cle+$valeurs,$user);
        });
    }

    public function creerCommercial(int $societe, string $nom, ?int $user=null): void
    {
        DB::transaction(static function () use ($societe,$nom,$user): void {
            $id=(int)DB::table('commerciaux')->insertGetId(['societe_id'=>$societe,'nom'=>$nom,'actif'=>1]);
            self::journal($societe,'commercial_cree','commercial',$id,null,['nom'=>$nom],$user);
        });
    }

    private function verifierCommercial(int $societe, int $commercial): void
    {
        if (!DB::table('commerciaux')->where('societe_id',$societe)->where('id',$commercial)->where('actif',1)->exists()) {
            throw ValidationException::withMessages(['commercial_id'=>'Commercial actif introuvable dans la société sélectionnée.']);
        }
    }

    private static function ajouter(object $ligne, string $cle, object $source, string $champ): void
    {
        $ligne->{$cle} = I::somme((string)$ligne->{$cle}, (string)$source->{$champ});
    }

    /** Regroupements SQL par type : évite de charger les lignes source une par une. */
    public function lire(int $societe, string $du, string $au, ?int $agence): array
    {
        [$debut,$fin]=I::dates($du,$au);
        $commerciaux=DB::table('commerciaux')->where('societe_id',$societe)->orderBy('nom')->get(['id','nom','actif']);
        $lignes=[];
        foreach ($commerciaux as $c) {
            $lignes[(int)$c->id]=(object)[
                'id'=>(int)$c->id,'nom'=>$c->nom,'actif'=>(bool)$c->actif,
                'prospects'=>0,'prospects_convertis'=>0,'taux_conversion'=>null,'devis'=>0,'devis_valides'=>0,'proformas'=>0,
                'proformas_ht'=>'0.00','visites'=>0,'contrats'=>0,'resiliations'=>0,
                'recurrent_perdu'=>'0.00','objectif_ht'=>'0.00','objectif_contrats'=>0,
                'objectif_visites'=>0,'taux_objectif'=>null,'taux_contrats'=>null,'taux_visites'=>null,
                'taux_devis'=>null,'natifs_acceptes'=>0,'natifs_ht'=>'0.00','natifs_recurrent'=>'0.00',
            ];
        }
        $nonAttribues=['proformas'=>0,'devis'=>0,'prospects'=>0,'visites'=>0,'contrats'=>0,'resiliations'=>0];
        $aff = static function ($j, string $type, string $alias, string $pk) use ($societe): void {
            $j->on('a.source_id','=',$pk)->where('a.source_type',$type)->where('a.societe_id',$societe);
        };
        $p=DB::table('proformas as p')->leftJoin('clients as c',static function ($j): void {
            $j->on('c.id','=','p.client_id')->on('c.societe_id','=','p.societe_id');
        })->leftJoin('affectations_commerciales_021k as a',static function ($j) use ($aff): void {
            $aff($j,'proforma','a','p.id');
        })->where('p.societe_id',$societe)->whereBetween('p.date_validation',[$debut,$fin]);
        if($agence!==null){$p->whereRaw('COALESCE(p.agence_id,c.agence_id) = ?',[$agence]);}
        $ps=(clone $p)->selectRaw('COALESCE(p.commercial_id,a.commercial_id) AS vendeur, COUNT(*) AS nombre')
            ->selectRaw('COALESCE(SUM(p.vente_ht+p.location_ht+p.ponctuels_ht+p.dispositif_humain_ht),0) AS montant')
            ->groupByRaw('COALESCE(p.commercial_id,a.commercial_id)')->get();
        foreach($ps as $r){$id=$r->vendeur===null?null:(int)$r->vendeur;
            if($id!==null && isset($lignes[$id])){$lignes[$id]->proformas+=(int)$r->nombre;self::ajouter($lignes[$id],'proformas_ht',$r,'montant');}
            else{$nonAttribues['proformas']+=(int)$r->nombre;}}
        $mensuels=(clone $p)->selectRaw('MONTH(p.date_validation) AS mois, YEAR(p.date_validation) AS annee')
            ->selectRaw('COALESCE(SUM(p.vente_ht+p.location_ht+p.ponctuels_ht+p.dispositif_humain_ht),0) AS montant')
            ->groupByRaw('YEAR(p.date_validation),MONTH(p.date_validation)')
            ->orderByRaw('YEAR(p.date_validation),MONTH(p.date_validation)')->get();
        $d=DB::table('devis as d')->leftJoin('affectations_commerciales_021k as a',static function($j)use($aff):void{
            $aff($j,'devis','a','d.id');
        })->where('d.societe_id',$societe)->whereBetween('d.date_devis',[$debut,$fin]);
        if($agence!==null){$d->where('d.agence_id',$agence);}
        foreach($d->selectRaw('COALESCE(d.commercial_id,a.commercial_id) AS vendeur, COUNT(*) AS nombre')
            ->selectRaw("SUM(CASE WHEN d.etat='valide' THEN 1 ELSE 0 END) AS valides")
            ->groupByRaw('COALESCE(d.commercial_id,a.commercial_id)')->get() as $r){
            $id=$r->vendeur===null?null:(int)$r->vendeur;
            if($id!==null&&isset($lignes[$id])){$lignes[$id]->devis+=(int)$r->nombre;$lignes[$id]->devis_valides+=(int)$r->valides;}
            else{$nonAttribues['devis']+=(int)$r->nombre;}
        }
        // Prospects et opportunités : attribution explicite, jamais dérivée du créateur par défaut.
        $pr=DB::table('prospects as pr')->leftJoin('affectations_commerciales_021k as a',static function($j)use($aff):void{
            $aff($j,'prospect','a','pr.id');
        })->leftJoin('clients as c',static function($j):void{
            $j->on('c.id','=','pr.client_id')->on('c.societe_id','=','pr.societe_id');
        })->where('pr.societe_id',$societe)->whereBetween('pr.created_at',[$debut.' 00:00:00',$fin.' 23:59:59']);
        if($agence!==null){$pr->where('c.agence_id',$agence);}
        foreach($pr->selectRaw('a.commercial_id AS vendeur, COUNT(*) AS nombre')->groupBy('a.commercial_id')->get() as $r){
            $id=$r->vendeur===null?null:(int)$r->vendeur;
            if($id!==null&&isset($lignes[$id])){$lignes[$id]->prospects+=(int)$r->nombre;}
            else{$nonAttribues['prospects']+=(int)$r->nombre;}
        }
        $convertis=DB::table('prospects as pr')->join('affectations_commerciales_021k as a',static function($j)use($societe):void{
            $j->on('a.source_id','=','pr.id')->where('a.source_type','prospect')->where('a.societe_id',$societe);
        })->leftJoin('clients as c',static function($j):void{
            $j->on('c.id','=','pr.client_id')->on('c.societe_id','=','pr.societe_id');
        })->where('pr.societe_id',$societe)
            ->whereBetween('pr.created_at',[$debut.' 00:00:00',$fin.' 23:59:59'])
            ->whereExists(static function($q):void{
                $q->selectRaw('1')->from('opportunites as op')->join('contrats_clients as ct',static function($j):void{
                    $j->on('ct.opportunite_id','=','op.id')->on('ct.societe_id','=','op.societe_id');
                })->whereColumn('op.prospect_id','pr.id')->whereColumn('op.societe_id','pr.societe_id')
                  ->whereIn('ct.statut',['actif','suspendu','clos']);
            });
        if($agence!==null){$convertis->where('c.agence_id',$agence);}
        foreach($convertis->selectRaw('a.commercial_id AS vendeur, COUNT(*) AS nombre')
            ->groupBy('a.commercial_id')->get() as $r){
            $id=(int)$r->vendeur;
            if(isset($lignes[$id])){$lignes[$id]->prospects_convertis+=(int)$r->nombre;}
        }
        $v=DB::table('activites_commerciales as ac')->join('opportunites as op',static function($j):void{
            $j->on('op.id','=','ac.opportunite_id')->on('op.societe_id','=','ac.societe_id');
        })->join('prospects as pr',static function($j):void{
            $j->on('pr.id','=','op.prospect_id')->on('pr.societe_id','=','op.societe_id');
        })->leftJoin('clients as c',static function($j):void{
            $j->on('c.id','=','pr.client_id')->on('c.societe_id','=','pr.societe_id');
        })->leftJoin('affectations_commerciales_021k as ao',static function($j)use($societe):void{
            $j->on('ao.source_id','=','op.id')->where('ao.source_type','opportunite')->where('ao.societe_id',$societe);
        })->leftJoin('affectations_commerciales_021k as ap',static function($j)use($societe):void{
            $j->on('ap.source_id','=','pr.id')->where('ap.source_type','prospect')->where('ap.societe_id',$societe);
        })->where('ac.societe_id',$societe)->where('ac.type','visite')
          ->whereBetween('ac.date_activite',[$debut.' 00:00:00',$fin.' 23:59:59']);
        if($agence!==null){$v->where('c.agence_id',$agence);}
        foreach($v->selectRaw('COALESCE(ao.commercial_id,ap.commercial_id) AS vendeur, COUNT(*) AS nombre')
            ->groupByRaw('COALESCE(ao.commercial_id,ap.commercial_id)')->get() as $r){
            $id=$r->vendeur===null?null:(int)$r->vendeur;
            if($id!==null&&isset($lignes[$id])){$lignes[$id]->visites+=(int)$r->nombre;}
            else{$nonAttribues['visites']+=(int)$r->nombre;}
        }
        $ct=DB::table('contrats_clients as ct')->join('clients as cl',static function($j):void{
            $j->on('cl.id','=','ct.client_id')->on('cl.societe_id','=','ct.societe_id');
        })->leftJoin('proformas as p',static function($j):void{
            $j->on('p.id','=','ct.proforma_id')->on('p.societe_id','=','ct.societe_id');
        })->leftJoin('affectations_commerciales_021k as a',static function($j)use($aff):void{
            $aff($j,'contrat','a','ct.id');
        })->leftJoin('affectations_commerciales_021k as ap',static function($j)use($societe):void{
            $j->on('ap.source_id','=','p.id')->where('ap.source_type','proforma')->where('ap.societe_id',$societe);
        })->where('ct.societe_id',$societe)->whereBetween('ct.date_debut',[$debut,$fin]);
        if($agence!==null){$ct->where('cl.agence_id',$agence);}
        $contratVendeur='COALESCE(a.commercial_id,p.commercial_id,ap.commercial_id)';
        foreach($ct->selectRaw($contratVendeur.' AS vendeur,COUNT(*) AS nombre')->groupByRaw($contratVendeur)->get() as $r){
            $id=$r->vendeur===null?null:(int)$r->vendeur;
            if($id!==null&&isset($lignes[$id])){$lignes[$id]->contrats+=(int)$r->nombre;}
            else{$nonAttribues['contrats']+=(int)$r->nombre;}
        }
        // Résiliations confirmées, jamais demandes/annulations, mois de date d'effet.
        $re=DB::table('dossiers_resiliation_021j as r')->join('contrats_clients as ct',static function($j):void{
            $j->on('ct.id','=','r.contrat_id')->on('ct.societe_id','=','r.societe_id');
        })->join('clients as cl',static function($j):void{
            $j->on('cl.id','=','r.client_id')->on('cl.societe_id','=','r.societe_id');
        })->leftJoin('proformas as p',static function($j):void{
            $j->on('p.id','=','ct.proforma_id')->on('p.societe_id','=','ct.societe_id');
        })->leftJoin('affectations_commerciales_021k as a',static function($j)use($aff):void{
            $aff($j,'contrat','a','ct.id');
        })->leftJoin('affectations_commerciales_021k as ap',static function($j)use($societe):void{
            $j->on('ap.source_id','=','p.id')->where('ap.source_type','proforma')->where('ap.societe_id',$societe);
        })->where('r.societe_id',$societe)->where('r.nature','resiliation')
          ->whereIn('r.statut',['validee','cloturee'])->whereBetween('r.date_effet',[$debut,$fin]);
        if($agence!==null){$re->where('cl.agence_id',$agence);}
        foreach($re->selectRaw($contratVendeur.' AS vendeur,ct.montant_ht_previsionnel,ct.periodicite')
            ->get() as $r){
            $id=$r->vendeur===null?null:(int)$r->vendeur;
            if($id!==null&&isset($lignes[$id])){
                $lignes[$id]->resiliations++;
                self::ajouter($lignes[$id],'recurrent_perdu',(object)['montant'=>I::equivalenceMensuelle((string)$r->montant_ht_previsionnel,$r->periodicite)],'montant');
            } else {$nonAttribues['resiliations']++;}
        }
        \App\Support\PerformanceDevisNatifs026::integrer($societe,$debut,$fin,$agence,$lignes,$nonAttribues);
        $goals=DB::table('objectifs_commerciaux_021k')->where('societe_id',$societe)
            ->whereBetween('periode_debut',[$debut,$fin])->select('commercial_id')
            ->selectRaw('SUM(objectif_proformas_ht) AS ht,SUM(objectif_contrats) AS contrats,SUM(objectif_visites) AS visites')
            ->groupBy('commercial_id')->get();
        foreach($goals as $r){$id=(int)$r->commercial_id;if(!isset($lignes[$id]))continue;
            $lignes[$id]->objectif_ht=(string)$r->ht;
            $lignes[$id]->objectif_contrats=(int)$r->contrats;
            $lignes[$id]->objectif_visites=(int)$r->visites;}
        foreach($lignes as $r){
            $r->taux_objectif=I::pourcentage(I::somme($r->proformas_ht,$r->natifs_ht),$r->objectif_ht);
            $r->taux_contrats=I::pourcentage((string)$r->contrats,(string)$r->objectif_contrats);
            $r->taux_visites=I::pourcentage((string)$r->visites,(string)$r->objectif_visites);
            $r->taux_devis=I::pourcentage((string)$r->devis_valides,(string)$r->devis);
            $r->taux_conversion=I::pourcentage((string)$r->prospects_convertis,(string)$r->prospects);
        }
        $total='0.00';$totalPerdu='0.00';
        foreach($lignes as $r){$total=I::somme($total,I::somme($r->proformas_ht,$r->natifs_ht));$totalPerdu=I::somme($totalPerdu,$r->recurrent_perdu);}
        // Non attribué = document sans propriétaire; on ne l'ajoute pas artificiellement à un commercial.
        $mensuels=\App\Support\PerformanceDevisNatifs026::fusionnerMensuels($mensuels,$societe,$debut,$fin,$agence);
        $months=[];
        foreach($mensuels as $m){$months[]=['label'=>sprintf('%02d/%d',$m->mois,$m->annee),'montant'=>(string)$m->montant];}
        return ['rows'=>array_values($lignes),'months'=>$months,'total_attribue'=>$total,
            'recurrent_perdu'=>$totalPerdu,'non_attribues'=>$nonAttribues,
            'du'=>$debut,'au'=>$fin,'agence'=>$agence];
    }
}
